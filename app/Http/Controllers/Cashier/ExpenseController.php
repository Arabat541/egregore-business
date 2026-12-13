<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cashier;

use App\Exceptions\HasHttpStatus;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\CashRegister;
use App\Services\ExpenseCategoryService;
use App\Services\ExpenseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ExpenseController extends Controller
{
    private const NOT_OWNER = 'Seule la caissière qui a saisi cette dépense peut la modifier ou la supprimer.';

    public function __construct(
        private readonly ExpenseService $expenseService,
        private readonly ExpenseCategoryService $categoryService,
    ) {}

    /**
     * Afficher la liste des dépenses
     */
    public function index(Request $request)
    {
        $shopId = Auth::user()->shop_id;
        
        $query = Expense::where('shop_id', $shopId)
            ->with(['category', 'user'])
            ->orderBy('expense_date', 'desc')
            ->orderBy('created_at', 'desc');

        // Filtres
        if ($request->filled('category')) {
            $query->where('expense_category_id', $request->category);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_method')) {
            $query->where('payment_method', $request->payment_method);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('expense_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('expense_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('reference', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('beneficiary', 'like', "%{$search}%");
            });
        }

        $expenses = $query->paginate(20)->withQueryString();

        // Statistiques
        $todayTotal = Expense::where('shop_id', $shopId)
            ->today()
            ->approved()
            ->sum('amount');

        $monthTotal = Expense::where('shop_id', $shopId)
            ->currentMonth()
            ->approved()
            ->sum('amount');

        $pendingCount = Expense::where('shop_id', $shopId)
            ->pending()
            ->count();

        // Catégories pour filtre
        $categories = ExpenseCategory::where('shop_id', $shopId)
            ->active()
            ->orderBy('name')
            ->get();

        return view('cashier.expenses.index', compact(
            'expenses',
            'categories',
            'todayTotal',
            'monthTotal',
            'pendingCount'
        ));
    }

    /**
     * Formulaire de création
     */
    public function create()
    {
        $shopId = Auth::user()->shop_id;

        $categories = ExpenseCategory::where('shop_id', $shopId)
            ->active()
            ->orderBy('name')
            ->get();

        // Vérifier si une caisse est ouverte
        $openCashRegister = CashRegister::where('shop_id', $shopId)
            ->where('user_id', Auth::id())
            ->where('status', 'open')
            ->first();

        return view('cashier.expenses.create', compact('categories', 'openCashRegister'));
    }

    /**
     * Enregistrer une nouvelle dépense
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'expense_category_id' => 'required|exists:expense_categories,id',
            'amount' => 'required|numeric|min:0.01',
            'description' => 'required|string|max:255',
            'notes' => 'nullable|string|max:1000',
            'beneficiary' => 'nullable|string|max:255',
            'expense_date' => 'required|date|before_or_equal:today',
            'receipt_number' => 'nullable|string|max:100',
            'receipt_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048', // pas de SVG : il peut contenir du code
            'payment_method' => 'required|in:cash,bank_transfer,mobile_money,check',
        ]);

        $receiptPath = $request->hasFile('receipt_image')
            ? $request->file('receipt_image')->store('receipts', 'public')
            : null;

        try {
            $expense = $this->expenseService->create($validated, Auth::user(), $receiptPath);

            $message = $expense->status === 'pending'
                ? 'Dépense enregistrée et en attente d\'approbation.'
                : 'Dépense enregistrée avec succès.';

            return redirect()->route('cashier.expenses.index')->with('success', $message);

        } catch (\Throwable $e) {
            // Dépense refusée : la photo envoyée ne doit pas rester sur le serveur.
            if ($receiptPath) {
                Storage::disk('public')->delete($receiptPath);
            }
            if ($e instanceof HasHttpStatus) {
                throw $e;
            }

            return back()->withInput()->with('error', $this->handleException($e, 'expense.store'));
        }
    }

    /**
     * Afficher une dépense
     */
    public function show(Expense $expense)
    {
        // Vérifier que l'utilisateur peut voir cette dépense (même boutique)
        if ($expense->shop_id !== Auth::user()->shop_id) {
            abort(403, 'Accès non autorisé.');
        }

        $expense->load(['category', 'user', 'approver', 'cashRegister.user']);

        return view('cashier.expenses.show', compact('expense'));
    }

    /**
     * Formulaire d'édition
     */
    public function edit(Expense $expense)
    {
        // Seules les dépenses en attente, et seulement par la caissière qui les a saisies
        if ($expense->status !== 'pending' || $expense->shop_id !== Auth::user()->shop_id) {
            return back()->with('error', 'Cette dépense ne peut pas être modifiée.');
        }
        if ($expense->user_id !== Auth::id()) {
            return back()->with('error', self::NOT_OWNER);
        }

        $shopId = Auth::user()->shop_id;

        $categories = ExpenseCategory::where('shop_id', $shopId)
            ->active()
            ->orderBy('name')
            ->get();

        return view('cashier.expenses.edit', compact('expense', 'categories'));
    }

    /**
     * Mettre à jour une dépense
     */
    public function update(Request $request, Expense $expense)
    {
        if ($expense->shop_id !== Auth::user()->shop_id) {
            abort(403);
        }
        if ($expense->user_id !== Auth::id()) {
            return back()->with('error', self::NOT_OWNER);
        }

        $validated = $request->validate([
            // Seulement une catégorie de sa boutique (comme à la création)
            'expense_category_id' => ['required', Rule::exists('expense_categories', 'id')->where('shop_id', Auth::user()->shop_id)],
            'amount' => 'required|numeric|min:0.01',
            'description' => 'required|string|max:255',
            'notes' => 'nullable|string|max:1000',
            'beneficiary' => 'nullable|string|max:255',
            'expense_date' => 'required|date|before_or_equal:today',
            'receipt_number' => 'nullable|string|max:100',
            'receipt_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048', // pas de SVG : il peut contenir du code
            'payment_method' => 'required|in:cash,bank_transfer,mobile_money,check',
        ]);

        $newReceiptPath = $request->hasFile('receipt_image')
            ? $request->file('receipt_image')->store('receipts', 'public')
            : null;

        try {
            $this->expenseService->update($expense, $validated, $newReceiptPath);

            return redirect()->route('cashier.expenses.show', $expense)
                ->with('success', 'Dépense mise à jour avec succès.');

        } catch (\Throwable $e) {
            if ($newReceiptPath) {
                Storage::disk('public')->delete($newReceiptPath);
            }
            if ($e instanceof HasHttpStatus) {
                throw $e;
            }

            return back()->withInput()->withErrors(['error' => $this->handleException($e, 'Erreur lors de la mise à jour')]);
        }
    }

    /**
     * Supprimer une dépense
     */
    public function destroy(Expense $expense)
    {
        if ($expense->shop_id !== Auth::user()->shop_id) {
            abort(403);
        }
        if ($expense->user_id !== Auth::id()) {
            return back()->with('error', self::NOT_OWNER);
        }

        try {
            $this->expenseService->delete($expense);

            return redirect()->route('cashier.expenses.index')
                ->with('success', 'Dépense supprimée avec succès.');

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->withErrors(['error' => $this->handleException($e, 'Erreur lors de la suppression')]);
        }
    }

    /**
     * Gestion des catégories
     */
    public function categories()
    {
        $shopId = Auth::user()->shop_id;

        // Dépenses du mois : approuvées seulement, comme le budget (une requête pour toutes les catégories).
        $categories = ExpenseCategory::where('shop_id', $shopId)
            ->withCount('expenses')
            ->withSum(['expenses as month_total' => fn($q) => $q->where('status', 'approved')
                ->whereMonth('expense_date', now()->month)
                ->whereYear('expense_date', now()->year)], 'amount')
            ->orderBy('name')
            ->get();

        return view('cashier.expenses.categories', compact('categories'));
    }

    /**
     * Enregistrer une nouvelle catégorie
     */
    public function storeCategory(Request $request)
    {
        // Approbation et budget sont réservés à l'admin : une catégorie créée en caisse
        // demande l'approbation admin tant que l'admin n'en décide pas autrement.
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'icon' => 'nullable|string|max:50',
            'color' => 'required|string|max:20',
            'description' => 'nullable|string|max:500',
        ]);

        try {
            $this->categoryService->create($validated + ['requires_approval' => true], Auth::user()->shop_id);

            return back()->with('success', 'Catégorie créée avec succès.');
        } catch (HasHttpStatus $e) {
            return back()->withErrors(['name' => $e->getMessage()]);
        }
    }

    /**
     * Mettre à jour une catégorie
     */
    public function updateCategory(Request $request, ExpenseCategory $category)
    {
        $shopId = Auth::user()->shop_id;

        if ($category->shop_id !== $shopId) {
            abort(403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'icon' => 'nullable|string|max:50',
            'color' => 'required|string|max:20',
            'description' => 'nullable|string|max:500',
            'is_active' => 'boolean',
            // requires_approval et monthly_budget : réservés à l'admin (non modifiables ici)
        ]);

        try {
            $this->categoryService->update($category, $validated, $shopId);

            return back()->with('success', 'Catégorie mise à jour avec succès.');
        } catch (HasHttpStatus $e) {
            return back()->withErrors(['name' => $e->getMessage()]);
        }
    }

    /**
     * Supprimer une catégorie
     */
    public function destroyCategory(ExpenseCategory $category)
    {
        if ($category->shop_id !== Auth::user()->shop_id) {
            abort(403);
        }

        try {
            $this->categoryService->delete($category);

            return back()->with('success', 'Catégorie supprimée avec succès.');
        } catch (HasHttpStatus $e) {
            return back()->withErrors(['category' => $e->getMessage()]);
        }
    }
}
