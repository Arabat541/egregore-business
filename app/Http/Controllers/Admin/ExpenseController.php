<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Support\Csv;
use App\Exceptions\HasHttpStatus;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Shop;
use App\Services\ExpenseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ExpenseController extends Controller
{
    public function __construct(
        private readonly ExpenseService $expenseService,
    ) {}

    /**
     * Afficher la liste des dépenses (toutes les boutiques pour super admin, ou sa boutique)
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $shops = $user->shop_id ? collect() : Shop::orderBy('name')->get();

        $query = $this->filteredQuery($request);

        // Total de toute la sélection filtrée (toutes les pages, pas seulement celle affichée)
        $selection = (clone $query)->toBase()->selectRaw(
            "COUNT(*) as count,
             COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) as approved_total,
             COALESCE(SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END), 0) as pending_total"
        )->first();

        $expenses = $query->with(['category', 'user', 'shop', 'approver'])
            ->orderBy('expense_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate(25)->withQueryString();

        // Statistiques
        $statsQuery = Expense::query();
        if ($user->shop_id) {
            $statsQuery->where('shop_id', $user->shop_id);
        } elseif ($request->filled('shop_id')) {
            $statsQuery->where('shop_id', $request->shop_id);
        }

        $todayTotal = (clone $statsQuery)->whereDate('expense_date', today())->approved()->sum('amount');
        $monthTotal = (clone $statsQuery)->currentMonth()->approved()->sum('amount');
        $pendingCount = (clone $statsQuery)->pending()->count();
        $pendingTotal = (clone $statsQuery)->pending()->sum('amount');

        // Catégories pour filtre
        $categoriesQuery = ExpenseCategory::query();
        if ($user->shop_id) {
            $categoriesQuery->where('shop_id', $user->shop_id);
        }
        $categories = $categoriesQuery->orderBy('name')->get()->unique('name');

        return view('admin.expenses.index', compact(
            'expenses',
            'selection',
            'categories',
            'shops',
            'todayTotal',
            'monthTotal',
            'pendingCount',
            'pendingTotal'
        ));
    }

    /**
     * Export PDF des dépenses
     */
    public function exportPdf(Request $request)
    {
        $user = Auth::user();
        $shop = $user->shop_id
            ? $user->shop
            : ($request->filled('shop_id') ? Shop::find($request->shop_id) : null);

        $expenses = $this->filteredQuery($request)
            ->with(['category', 'user', 'shop', 'approver'])
            ->orderBy('expense_date', 'desc')
            ->get();

        $totalApproved = $expenses->where('status', 'approved')->sum('amount');
        $totalPending  = $expenses->where('status', 'pending')->sum('amount');
        $totalAll      = $expenses->sum('amount');

        $byCategory = $expenses->where('status', 'approved')
            ->groupBy(fn($e) => $e->category->name ?? 'Sans catégorie')
            ->map(fn($g) => ['count' => $g->count(), 'total' => $g->sum('amount')]);

        $dateFrom = $request->filled('date_from') ? $request->date_from : null;
        $dateTo   = $request->filled('date_to')   ? $request->date_to   : null;

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.expenses.pdf', compact(
            'expenses', 'shop', 'dateFrom', 'dateTo',
            'totalApproved', 'totalPending', 'totalAll', 'byCategory'
        ))->setPaper('a4', 'portrait');

        return $pdf->download('depenses_' . date('Y-m-d') . '.pdf');
    }

    /**
     * Afficher une dépense
     */
    public function show(Expense $expense)
    {
        $user = Auth::user();
        
        // Vérifier l'accès
        if ($user->shop_id && $expense->shop_id !== $user->shop_id) {
            abort(403);
        }

        $expense->load(['category', 'user', 'approver', 'cashRegister.user', 'shop']);

        return view('admin.expenses.show', compact('expense'));
    }

    /**
     * Approuver une dépense
     */
    public function approve(Expense $expense)
    {
        $user = Auth::user();

        if ($user->shop_id && $expense->shop_id !== $user->shop_id) {
            abort(403);
        }

        try {
            $this->expenseService->approve($expense, $user);

            return back()->with('success', 'Dépense approuvée avec succès.');
        } catch (HasHttpStatus $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Rejeter une dépense
     */
    public function reject(Expense $expense)
    {
        $user = Auth::user();

        if ($user->shop_id && $expense->shop_id !== $user->shop_id) {
            abort(403);
        }

        try {
            $this->expenseService->reject($expense, $user);

            return back()->with('success', 'Dépense rejetée.');
        } catch (HasHttpStatus $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Tableau de bord des dépenses avec statistiques
     */
    public function dashboard(Request $request)
    {
        $user = Auth::user();
        // Un admin rattaché à une boutique reste sur sa boutique, quel que soit le paramètre.
        $shopId = $user->shop_id ?: $request->get('shop_id');

        // Boutiques pour le filtre
        $shops = $user->shop_id ? collect() : Shop::orderBy('name')->get();

        // Période par défaut : mois en cours
        $startDate = $request->get('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->get('end_date', now()->format('Y-m-d'));

        $query = Expense::approved()->forPeriod($startDate, $endDate);
        if ($shopId) {
            $query->where('shop_id', $shopId);
        }

        // Total des dépenses
        $totalExpenses = (clone $query)->sum('amount');

        // Dépenses par catégorie : chaque boutique a sa propre « Divers », « Loyer »…
        // on regroupe par nom pour ne pas afficher la même catégorie une fois par boutique.
        $expensesByCategory = (clone $query)
            ->select('expense_category_id', DB::raw('SUM(amount) as total'))
            ->groupBy('expense_category_id')
            ->with('category')
            ->get()
            ->groupBy(fn($item) => $item->category->name ?? 'Sans catégorie')
            ->map(function ($items, $name) {
                $category = $items->first()->category;
                return [
                    'name' => $name,
                    'color' => $category->color ?? '#6c757d',
                    'icon' => $category->icon ?? 'bi-tag',
                    'total' => $items->sum('total'),
                ];
            })
            ->sortByDesc('total')
            ->values();

        // Dépenses par mode de paiement
        $expensesByPaymentMethod = (clone $query)
            ->select('payment_method', DB::raw('SUM(amount) as total'), DB::raw('COUNT(*) as count'))
            ->groupBy('payment_method')
            ->get();

        // Évolution journalière
        $dailyExpenses = (clone $query)
            ->select(DB::raw('DATE(expense_date) as date'), DB::raw('SUM(amount) as total'))
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // Top 10 des plus grosses dépenses
        $topExpenses = (clone $query)
            ->with(['category', 'user'])
            ->orderBy('amount', 'desc')
            ->limit(10)
            ->get();

        // Comparaison avec la période précédente de même durée (ex. 1–10 déc. contre 21–30 nov.)
        $start = \Carbon\Carbon::parse($startDate)->startOfDay();
        $days = $start->diffInDays(\Carbon\Carbon::parse($endDate)->startOfDay()) + 1;
        $previousEnd = $start->copy()->subDay();
        $previousStart = $previousEnd->copy()->subDays($days - 1);

        $previousQuery = Expense::approved()->forPeriod($previousStart->toDateString(), $previousEnd->toDateString());
        if ($shopId) {
            $previousQuery->where('shop_id', $shopId);
        }
        $previousTotal = $previousQuery->sum('amount');

        // Pas de pourcentage quand la période précédente est vide (division par zéro)
        $variation = $previousTotal > 0
            ? (($totalExpenses - $previousTotal) / $previousTotal) * 100
            : null;

        // Catégories avec budget
        $categoriesQuery = ExpenseCategory::where('monthly_budget', '>', 0);
        if ($shopId) {
            $categoriesQuery->where('shop_id', $shopId);
        }
        $categoriesWithBudget = $categoriesQuery->with('shop')->get()->map(function ($category) use ($shopId) {
            $spent = $category->currentMonthExpenses();
            return [
                // Sans filtre boutique, « Loyer » peut exister dans chaque boutique : on précise laquelle.
                'name' => $shopId ? $category->name : $category->name . ' — ' . ($category->shop->name ?? '?'),
                'color' => $category->color,
                'budget' => $category->monthly_budget,
                'spent' => $spent,
                'percentage' => $category->monthly_budget > 0 ? min(100, ($spent / $category->monthly_budget) * 100) : 0,
                'exceeded' => $spent > $category->monthly_budget,
            ];
        });

        return view('admin.expenses.dashboard', compact(
            'shops',
            'shopId',
            'startDate',
            'endDate',
            'totalExpenses',
            'expensesByCategory',
            'expensesByPaymentMethod',
            'dailyExpenses',
            'topExpenses',
            'previousTotal',
            'previousStart',
            'previousEnd',
            'variation',
            'categoriesWithBudget'
        ));
    }

    /**
     * Gestion des catégories (Admin)
     */
    public function categories(Request $request)
    {
        $user = Auth::user();
        
        // Dépenses du mois : approuvées seulement, comme le budget (une requête pour toutes les catégories).
        $query = ExpenseCategory::with('shop')
            ->withCount('expenses')
            ->withSum(['expenses as month_total' => fn($q) => $q->where('status', 'approved')
                ->whereMonth('expense_date', now()->month)
                ->whereYear('expense_date', now()->year)], 'amount');
        
        if ($user->shop_id) {
            $query->where('shop_id', $user->shop_id);
            $shops = collect();
        } else {
            $shops = Shop::orderBy('name')->get();
            if ($request->filled('shop_id')) {
                $query->where('shop_id', $request->shop_id);
            }
        }

        $categories = $query->orderBy('name')->get();

        return view('admin.expenses.categories', compact('categories', 'shops'));
    }

    /**
     * Approbation et budget d'une catégorie : réservés à l'admin.
     */
    public function updateCategory(Request $request, ExpenseCategory $category)
    {
        $user = Auth::user();
        if ($user->shop_id && $category->shop_id !== $user->shop_id) {
            abort(403);
        }

        $validated = $request->validate([
            'requires_approval' => 'required|boolean',
            'monthly_budget'    => 'nullable|numeric|min:0',
        ]);
        $validated['requires_approval'] = (bool) $validated['requires_approval'];
        $validated['monthly_budget'] = $validated['monthly_budget'] ?? null;

        $old = $category->only(['requires_approval', 'monthly_budget']);
        $category->update($validated);

        \App\Models\ActivityLog::log('expense_category', $category, $old, $category->only(['requires_approval', 'monthly_budget']),
            "Catégorie de dépenses « {$category->name} » : approbation et budget modifiés");

        return back()->with('success', "Catégorie « {$category->name} » mise à jour.");
    }

    /**
     * Exporter les dépenses
     */
    public function export(Request $request)
    {
        // Mêmes filtres que la liste : le fichier contient ce que l'écran affiche.
        $expenses = $this->filteredQuery($request)
            ->with(['category', 'user', 'shop'])
            ->orderBy('expense_date', 'desc')
            ->get();

        $filename = 'depenses_' . now()->format('Y-m-d_His') . '.csv';
        
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function () use ($expenses) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8
            
            // En-têtes
            Csv::put($file, [
                'Référence',
                'Date',
                'Boutique',
                'Catégorie',
                'Description',
                'Bénéficiaire',
                'Montant',
                'Mode paiement',
                'Enregistré par',
                'Statut',
            ], ';');

            foreach ($expenses as $expense) {
                Csv::put($file, [
                    $expense->reference,
                    $expense->expense_date->format('d/m/Y'),
                    $expense->shop->name ?? '-',
                    $expense->category->name ?? '-',
                    $expense->description,
                    $expense->beneficiary ?? '-',
                    round((float) $expense->amount), // nombre brut, additionnable dans Excel
                    $expense->payment_method_label,
                    $expense->user->name ?? '-',
                    $expense->status_label,
                ], ';');
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Filtres de la liste, repris tels quels par le CSV et le PDF.
     */
    private function filteredQuery(Request $request)
    {
        $user = Auth::user();
        $query = Expense::query();

        if ($user->shop_id) {
            $query->where('shop_id', $user->shop_id);
        } elseif ($request->filled('shop_id')) {
            $query->where('shop_id', $request->shop_id);
        }

        if ($request->filled('category'))       $this->filterByCategoryName($query, $request->category);
        if ($request->filled('status'))         $query->where('status', $request->status);
        if ($request->filled('payment_method')) $query->where('payment_method', $request->payment_method);
        if ($request->filled('date_from'))      $query->whereDate('expense_date', '>=', $request->date_from);
        if ($request->filled('date_to'))        $query->whereDate('expense_date', '<=', $request->date_to);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('reference', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('beneficiary', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    /**
     * Chaque boutique a ses propres catégories (« Loyer » boutique A, « Loyer » boutique B…)
     * et la liste admin n'en propose qu'une par nom : filtrer sur le nom couvre toutes les boutiques.
     */
    private function filterByCategoryName($query, $categoryId): void
    {
        $name = ExpenseCategory::withoutGlobalScopes()->whereKey((int) $categoryId)->value('name');
        $query->whereHas('category', fn($c) => $c->withoutGlobalScopes()->where('name', $name));
    }
}
