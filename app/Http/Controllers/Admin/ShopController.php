<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\User;
use App\Services\ShopService;
use Illuminate\Http\Request;

/**
 * Contrôleur pour la gestion des boutiques (multi-tenant)
 * Le middleware est géré dans les routes (routes/web.php)
 */
class ShopController extends Controller
{
    public function __construct(
        private readonly ShopService $shopService,
    ) {}

    /**
     * Liste des boutiques
     */
    public function index()
    {
        $shops = Shop::withCount(['users', 'products', 'sales', 'repairs'])
            ->orderBy('name')
            ->paginate(15);

        // Caisse temps réel par boutique
        $shopCashData = [];
        foreach ($shops as $shop) {
            $shopCashData[$shop->id] = $this->shopService->getTodayCashSnapshot($shop);
        }

        return view('admin.shops.index', compact('shops', 'shopCashData'));
    }

    /**
     * Formulaire de création
     */
    public function create()
    {
        return view('admin.shops.create');
    }

    /**
     * Enregistrer une nouvelle boutique
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'activity' => 'nullable|string|max:255',
            'code'     => 'nullable|string|max:10|unique:shops,code',
            'address'  => 'nullable|string|max:500',
            'phone'    => 'nullable|string|max:20',
            'email'    => 'nullable|email|max:255',
            'description' => 'nullable|string|max:1000',
        ]);

        // Générer un code automatique si non fourni
        if (empty($validated['code'])) {
            $validated['code'] = $this->shopService->generateCode($validated['name']);
        }

        $shop = Shop::create($validated);

        return redirect()
            ->route('admin.shops.show', $shop)
            ->with('success', "Boutique '{$shop->name}' créée avec succès.");
    }

    /**
     * Afficher une boutique
     */
    public function show(Shop $shop)
    {
        $shop->load(['users.roles']);
        $stats = $shop->getStats();

        // Caissières et techniciens des autres boutiques (pour les déplacer ici)
        $availableUsers = User::whereHas('roles', fn($q) => $q->whereIn('name', ['caissiere', 'technicien']))
            ->with(['roles', 'shop'])
            ->where(fn($q) => $q->whereNull('shop_id')->orWhere('shop_id', '!=', $shop->id))
            ->orderBy('name')
            ->get();
        $canDelete = $shop->users->isEmpty() && !$this->shopService->hasHistory($shop);

        return view('admin.shops.show', compact('shop', 'stats', 'availableUsers', 'canDelete'));
    }

    /**
     * Formulaire de modification
     */
    public function edit(Shop $shop)
    {
        return view('admin.shops.edit', compact('shop'));
    }

    /**
     * Mettre à jour une boutique
     */
    public function update(Request $request, Shop $shop)
    {
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'activity' => 'nullable|string|max:255',
            'code'     => 'nullable|string|max:10|unique:shops,code,' . $shop->id,
            'address'  => 'nullable|string|max:500',
            'phone'    => 'nullable|string|max:20',
            'email'    => 'nullable|email|max:255',
            'description' => 'nullable|string|max:1000',
            'is_active' => 'boolean',
        ]);

        // Case décochée = absente de la requête : la boutique est désactivée
        $validated['is_active'] = $request->boolean('is_active');
        if ($shop->is_active && !$validated['is_active'] && ($blocker = $this->shopService->deactivationBlocker($shop))) {
            return back()->withInput()->with('error', $blocker);
        }

        $shop->update($validated);

        return redirect()
            ->route('admin.shops.show', $shop)
            ->with('success', 'Boutique mise à jour avec succès.');
    }

    /**
     * Supprimer une boutique
     */
    public function destroy(Shop $shop)
    {
        // Vérifier qu'il n'y a plus d'utilisateurs
        if ($shop->users()->count() > 0) {
            return back()->with('error', 'Impossible de supprimer une boutique avec des utilisateurs assignés.');
        }

        // Ses produits, ventes, caisses… resteraient rattachés à une boutique introuvable
        if ($this->shopService->hasHistory($shop)) {
            return back()->with('error', "{$shop->name} a déjà un historique (produits, ventes, caisses…) : elle ne peut pas être supprimée. Désactivez-la plutôt.");
        }

        $shop->delete();

        return redirect()
            ->route('admin.shops.index')
            ->with('success', 'Boutique supprimée avec succès.');
    }

    /**
     * Assigner un utilisateur à une boutique
     */
    public function assignUser(Request $request, Shop $shop)
    {
        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
        ]);

        $user = User::findOrFail($validated['user_id']);
        
        // Les admins ne peuvent pas être assignés à une boutique
        if ($user->hasRole('admin')) {
            return back()->with('error', 'Les administrateurs ne peuvent pas être assignés à une boutique.');
        }

        // Sa caisse ouverte appartient à l'ancienne boutique
        if (\App\Models\CashRegister::where('user_id', $user->id)->where('status', 'open')->exists()) {
            return back()->with('error', "{$user->name} a une caisse ouverte : elle doit être fermée avant de changer de boutique.");
        }

        $user->update(['shop_id' => $shop->id]);

        return back()->with('success', "'{$user->name}' assigné à '{$shop->name}' avec succès.");
    }

    /**
     * Activer/désactiver une boutique
     */
    public function toggleStatus(Shop $shop)
    {
        if ($shop->is_active && ($blocker = $this->shopService->deactivationBlocker($shop))) {
            return back()->with('error', $blocker);
        }

        $shop->update(['is_active' => !$shop->is_active]);

        $status = $shop->is_active ? 'activée' : 'désactivée';
        return back()->with('success', "Boutique {$status}.");
    }

    /**
     * Tableau de bord multi-boutiques
     */
    public function dashboard()
    {
        $shops = Shop::active()
            ->withCount(['sales', 'repairs'])
            ->get()
            ->map(function ($shop) {
                $breakdown = $this->shopService->getTodayProfitBreakdown($shop);
                $shop->today_revenue   = $breakdown['revenue'];
                $shop->today_profit    = $breakdown['profit'];
                $shop->pending_repairs = $breakdown['pending_repairs'];
                $shop->sales_today     = $breakdown['sales_today'];
                return $shop;
            });

        $totals = [
            'revenue_today' => $shops->sum('today_revenue'),
            'profit_today' => $shops->sum('today_profit'),
            'sales_today' => $shops->sum('sales_today'),
            'pending_repairs' => $shops->sum('pending_repairs'),
            'shops_count' => $shops->count(),
        ];

        return view('admin.shops.dashboard', compact('shops', 'totals'));
    }
}
