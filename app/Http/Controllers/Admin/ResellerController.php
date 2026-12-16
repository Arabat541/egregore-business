<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Reseller;
use App\Models\ResellerLoyaltyBonus;
use App\Models\Shop;
use App\Services\ResellerLoyaltyService;
use App\Services\ResellerMergeService;
use Illuminate\Http\Request;

/**
 * Gestion des revendeurs - Admin (paramétrage) et Caissière (utilisation)
 */
class ResellerController extends Controller
{
    public function __construct(
        private readonly ResellerLoyaltyService $loyaltyService,
        private readonly ResellerMergeService   $mergeService,
    ) {}

    /** Filtres de la liste des revendeurs, partagés par l'écran et l'état des créances. */
    private function filteredQuery(Request $request, bool $isAdmin): \Illuminate\Database\Eloquent\Builder
    {
        $query  = Reseller::query();
        // Filtre boutique : réservé à l'admin (la caisse voit ses propres créances ailleurs).
        $shopId = $isAdmin && $request->filled('shop_id') ? (int) $request->shop_id : null;

        if ($request->filled('search')) {
            $query->search($request->search);
        }

        if ($request->filled('status')) {
            match ($request->status) {
                'active'    => $query->active(),
                'inactive'  => $query->where('is_active', false),
                // Avec une boutique : ceux qui doivent quelque chose dans cette boutique.
                'with_debt' => $shopId
                    ? $query->whereHas('sales', fn ($q) => $q->withoutGlobalScope('shop')->where('shop_id', $shopId)
                        ->where('amount_due', '>', 0)->where('payment_status', '!=', 'cancelled'))
                    : $query->withDebt(),
                // Même règle que l'état des créances : un plafond est fixé et la dette le dépasse.
                'over_limit' => $query->where('credit_limit', '>', 0)->whereColumn('current_debt', '>', 'credit_limit'),
                default     => null,
            };
        }

        if ($shopId) {
            $query->whereHas('sales', fn ($q) => $q->withoutGlobalScope('shop')->where('shop_id', $shopId));
        }

        return $query;
    }

    public function index(Request $request)
    {
        $isAdmin = auth()->user()->hasRole('admin');

        $resellers   = $this->filteredQuery($request, $isAdmin)->withCount('sales')->latest()->paginate(15)->withQueryString();
        $routePrefix = $isAdmin ? 'admin' : 'cashier';
        $shops       = $isAdmin ? \App\Models\Shop::active()->orderBy('name')->get() : collect();

        return view('admin.resellers.index', compact('resellers', 'routePrefix', 'shops'));
    }

    /** État des créances en PDF, avec les filtres de la liste. */
    public function debtsPdf(Request $request, \App\Services\ResellerDebtReport $report)
    {
        $shopId = $request->filled('shop_id') ? (int) $request->shop_id : null;
        $rows   = $report->rows($this->filteredQuery($request, true), $shopId);

        $filterLabels = array_values(array_filter([
            $shopId ? 'Boutique : ' . (\App\Models\Shop::find($shopId)?->name ?? '?') : 'Toutes boutiques',
            $request->filled('search') ? 'Recherche : « ' . $request->search . ' »' : null,
            match ($request->status) {
                'active'    => 'Actifs',
                'inactive'  => 'Inactifs',
                'with_debt' => 'Avec dette',
                'over_limit' => 'Au-dessus du plafond',
                default     => null,
            },
        ]));

        return \PDF::loadView('resellers.debts-pdf', compact('rows', 'filterLabels', 'shopId'))
            ->setPaper('a4', 'portrait')
            ->download('etat-des-creances-' . date('Y-m-d') . '.pdf');
    }

    public function create()
    {
        $isAdmin     = auth()->user()->hasRole('admin');
        $routePrefix = $isAdmin ? 'admin' : 'cashier';
        return view('admin.resellers.create', compact('routePrefix'));
    }

    public function store(Request $request)
    {
        $isAdmin = auth()->user()->hasRole('admin');

        $validated = $request->validate([
            'company_name' => 'required|string|max:255',
            'contact_name' => 'required|string|max:255',
            'phone'        => ['required', 'string', \Illuminate\Validation\Rule::unique('resellers')],
            'email'        => 'nullable|email',
            'address'      => 'nullable|string',
            'tax_number'   => 'nullable|string',
            'credit_limit' => $isAdmin ? 'required|numeric|min:0' : 'exclude',
            'notes'        => 'nullable|string',
        ]);

        $validated['is_active'] = $request->has('is_active');
        // Le crédit engage l'argent de la boutique : seul l'admin l'accorde.
        // Créé par une caissière, le réparateur commence sans crédit.
        $validated += $this->creditTerms($request, $isAdmin, ['credit_limit' => 0, 'credit_allowed' => false]);

        $reseller = Reseller::create($validated);

        ActivityLog::log('create', $reseller, null, $reseller->toArray(), "Création réparateur: {$reseller->company_name}");

        $route = $isAdmin ? 'admin.resellers.index' : 'cashier.resellers.index';
        return redirect()->route($route)->with('success', 'Réparateur créé avec succès.');
    }

    public function show(Reseller $reseller)
    {
        $reseller->load([
            'sales'    => fn($q) => $q->with('shop')->latest()->take(10),
            'payments' => fn($q) => $q->with(['cancelledBy', 'user', 'shop'])->latest()->take(10),
        ]);

        $isAdmin     = auth()->user()->hasRole('admin');
        $routePrefix = $isAdmin ? 'admin' : 'cashier';
        $loyalty     = $this->loyaltyService->currentLoyalty($reseller);

        return view('admin.resellers.show', compact('reseller', 'routePrefix', 'loyalty'));
    }

    public function edit(Reseller $reseller)
    {
        $isAdmin     = auth()->user()->hasRole('admin');
        $routePrefix = $isAdmin ? 'admin' : 'cashier';
        return view('admin.resellers.edit', compact('reseller', 'routePrefix'));
    }

    public function update(Request $request, Reseller $reseller)
    {
        $isAdmin = auth()->user()->hasRole('admin');

        $validated = $request->validate([
            'company_name' => 'required|string|max:255',
            'contact_name' => 'required|string|max:255',
            'phone'        => ['required', 'string', \Illuminate\Validation\Rule::unique('resellers')->ignore($reseller->id)],
            'email'        => 'nullable|email',
            'address'      => 'nullable|string',
            'tax_number'   => 'nullable|string',
            'credit_limit' => $isAdmin ? 'required|numeric|min:0' : 'exclude',
            'notes'        => 'nullable|string',
        ]);

        $validated['is_active'] = $request->has('is_active');
        $validated += $this->creditTerms($request, $isAdmin, [
            'credit_limit'   => $reseller->credit_limit,
            'credit_allowed' => $reseller->credit_allowed,
        ]);

        $oldValues = $reseller->toArray();
        $reseller->update($validated);

        ActivityLog::log('update', $reseller, $oldValues, $reseller->toArray(), "Modification réparateur: {$reseller->company_name}");

        $route = $isAdmin ? 'admin.resellers.index' : 'cashier.resellers.index';
        return redirect()->route($route)->with('success', 'Réparateur mis à jour avec succès.');
    }

    public function destroy(Reseller $reseller)
    {
        $isAdmin = auth()->user()->hasRole('admin');

        if ($reseller->sales()->exists()) {
            return back()->with('error', 'Impossible de supprimer ce réparateur car il a des ventes enregistrées.');
        }

        ActivityLog::log('delete', $reseller, $reseller->toArray(), null, "Suppression réparateur: {$reseller->company_name}");
        $reseller->delete();

        $route = $isAdmin ? 'admin.resellers.index' : 'cashier.resellers.index';
        return redirect()->route($route)->with('success', 'Réparateur supprimé avec succès.');
    }

    /**
     * Plafond et autorisation de crédit : ceux du formulaire pour l'admin,
     * $unchanged pour une caissière (qui ne peut pas les modifier).
     */
    private function creditTerms(Request $request, bool $isAdmin, array $unchanged): array
    {
        if (! $isAdmin) {
            return $unchanged;
        }

        return [
            'credit_limit'   => $request->input('credit_limit'),
            'credit_allowed' => $request->has('credit_allowed'),
        ];
    }

    public function updateCreditLimit(Request $request, Reseller $reseller)
    {
        $validated = $request->validate([
            'credit_limit'   => 'required|numeric|min:0',
            'credit_allowed' => 'boolean',
        ]);

        $oldValues = [
            'credit_limit'   => $reseller->credit_limit,
            'credit_allowed' => $reseller->credit_allowed,
        ];

        $reseller->update($validated);
        ActivityLog::log('update', $reseller, $oldValues, $validated, "Modification plafond crédit: {$reseller->company_name}");

        return back()->with('success', 'Plafond de crédit mis à jour.');
    }

    /**
     * Remplace le lien secret de l'espace revendeur (lien perdu ou partagé).
     */
    public function regeneratePortalLink(Reseller $reseller)
    {
        $reseller->regeneratePortalToken();
        ActivityLog::log('update', $reseller, null, ['portal_link' => 'regenerated'], "Nouveau lien espace revendeur: {$reseller->company_name}");

        return back()->with('success', 'Nouveau lien généré. L\'ancien ne fonctionne plus.');
    }

    // ─────────────────────────────────────────────────────────
    //  Relevé de compte
    // ─────────────────────────────────────────────────────────

    public function accountStatement(Request $request, Reseller $reseller)
    {
        $startDate = $request->filled('start_date')
            ? $request->start_date
            : now()->startOfYear()->format('Y-m-d');
        $endDate = $request->filled('end_date')
            ? $request->end_date
            : now()->format('Y-m-d');
        $shopId = $request->filled('shop_id') ? (int) $request->shop_id : null;

        [
            'openingBalance' => $openingBalance,
            'movements'      => $movements,
            'sales'          => $sales,
            'payments'       => $payments,
            'summary'        => $summary,
        ] = $this->loyaltyService->buildStatement($reseller, $startDate, $endDate, $shopId);

        $shops   = Shop::active()->orderBy('name')->get();
        $loyalty = $this->loyaltyService->currentLoyalty($reseller);

        return view('admin.resellers.statement', compact(
            'reseller', 'sales', 'movements', 'payments', 'startDate', 'endDate', 'openingBalance', 'summary', 'shops', 'shopId', 'loyalty'
        ));
    }

    public function exportAccountStatement(Request $request, Reseller $reseller)
    {
        $startDate = $request->filled('start_date')
            ? $request->start_date
            : now()->startOfYear()->format('Y-m-d');
        $endDate = $request->filled('end_date')
            ? $request->end_date
            : now()->format('Y-m-d');
        $shopId = $request->filled('shop_id') ? (int) $request->shop_id : null;

        [
            'openingBalance' => $openingBalance,
            'movements'      => $movements,
            'sales'          => $sales,
            'payments'       => $payments,
            'summary'        => $summary,
        ] = $this->loyaltyService->buildStatement($reseller, $startDate, $endDate, $shopId);

        if ($shopId) {
            $shop        = Shop::find($shopId);
            $shopName    = $shop?->name ?? 'EGREGORE BUSINESS';
            $shopAddress = $shop?->address ?? '';
            $shopPhone   = $shop?->phone ?? '';
        } else {
            $shopName    = 'Toutes boutiques';
            $shopAddress = '';
            $shopPhone   = '';
        }

        $loyalty = $this->loyaltyService->currentLoyalty($reseller);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.resellers.statement-pdf', compact(
            'reseller', 'movements', 'payments', 'sales', 'startDate', 'endDate',
            'openingBalance', 'summary', 'loyalty',
            'shopName', 'shopAddress', 'shopPhone', 'shopId'
        ))->setPaper('A4', 'portrait');

        $filename = 'Releve_' . str_replace(' ', '_', $reseller->company_name) . '_' . now()->format('Y-m-d') . '.pdf';
        return $pdf->download($filename);
    }

    // ─────────────────────────────────────────────────────────
    //  Rapport de fidélité
    // ─────────────────────────────────────────────────────────

    /**
     * Données du rapport de fidélité (page et PDF) : année et boutique choisies.
     *
     * @return array<string, mixed>
     */
    private function loyaltyData(Request $request): array
    {
        $year = $request->filled('year') ? (int) $request->year : now()->year;

        $query = Reseller::active();

        if ($request->filled('shop_id')) {
            $shopIdFilter = (int) $request->shop_id;
            $query->whereHas('sales', fn($q) => $q->withoutGlobalScope('shop')->where('shop_id', $shopIdFilter));
        }

        $resellers    = $query->get();
        $resellerData = $this->loyaltyService->getLoyaltyDataForMany($resellers, $year);

        $stats = [
            'active_resellers'   => $resellers->count(),
            'total_revenue'      => collect($resellerData)->sum('total_purchases'),
            'total_paid_revenue' => collect($resellerData)->sum('total_paid'),
            'total_bonus'        => collect($resellerData)->sum('bonus'),
            'paid_bonus'         => ResellerLoyaltyBonus::where('year', $year)->where('status', 'paid')->sum('bonus_amount'),
        ];

        $bonusHistory = ResellerLoyaltyBonus::with(['reseller', 'paidBy'])
            ->where('year', $year)
            ->where('status', 'paid')
            ->orderByDesc('paid_at')
            ->get();

        $shops = Shop::active()->orderBy('name')->get();

        return compact('resellers', 'resellerData', 'year', 'stats', 'bonusHistory', 'shops');
    }

    public function loyaltyReport(Request $request)
    {
        return view('admin.resellers.loyalty', $this->loyaltyData($request));
    }

    /** Rapport de fidélité imprimable : mêmes chiffres que la page, du plus gros CA payé au plus petit. */
    public function loyaltyPdf(Request $request)
    {
        $data  = $this->loyaltyData($request);
        $tiers = ['bronze' => 'Bronze', 'silver' => 'Argent', 'gold' => 'Or', 'platinum' => 'Platine', 'diamond' => 'Diamant'];

        $rows = $data['resellers']->map(function (Reseller $r) use ($data, $tiers) {
            $d = $data['resellerData'][$r->id] ?? ['total_purchases' => 0, 'total_paid' => 0, 'tier' => 'bronze', 'rate' => 0, 'bonus' => 0, 'is_paid' => false];

            return [
                'company_name'    => $r->company_name,
                'contact_name'    => $r->contact_name,
                'total_purchases' => (float) $d['total_purchases'],
                'total_paid'      => (float) $d['total_paid'],
                'tier_label'      => $tiers[$d['tier']] ?? 'Bronze',
                'rate'            => $d['rate'],
                'bonus'           => (float) $d['bonus'],
                'is_paid'         => (bool) $d['is_paid'],
            ];
        })->sortByDesc('total_paid')->values();

        $shop         = $request->filled('shop_id') ? Shop::find((int) $request->shop_id) : null;
        $filterLabels = ['Année ' . $data['year'], $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques'];

        return \PDF::loadView('admin.resellers.loyalty-pdf', [
            'rows'         => $rows,
            'stats'        => $data['stats'],
            'bonusHistory' => $data['bonusHistory'],
            'year'         => $data['year'],
            'shopFiltered' => $shop !== null,
            'filterLabels' => $filterLabels,
        ])->setPaper('a4', 'portrait')->download('fidelite-' . $data['year'] . '.pdf');
    }

    // ─────────────────────────────────────────────────────────
    //  Gestion des bonus
    // ─────────────────────────────────────────────────────────

    public function payBonus(Request $request)
    {
        $validated = $request->validate([
            'reseller_id'    => 'required|exists:resellers,id',
            'year'           => 'required|integer',
            'payment_method' => 'required|in:cash,mobile_money,bank_transfer,credit',
            'notes'          => 'nullable|string',
        ]);

        $reseller = Reseller::findOrFail($validated['reseller_id']);

        $bonus = $this->loyaltyService->payBonus(
            $reseller,
            (int) $validated['year'],
            $validated['payment_method'],
            $validated['notes'] ?? null,
            auth()->user()
        );

        $amount = number_format((float) $bonus->bonus_amount, 0, ',', ' ');
        ActivityLog::log('create', $bonus, null, $bonus->toArray(),
            "Versement bonus fidélité: {$reseller->company_name} - {$amount} F ({$bonus->year})");

        return back()->with('success', "Bonus de {$amount} F versé à {$reseller->company_name}.");
    }

    /**
     * Verse en une fois tous les bonus dus de l'année (mêmes règles qu'un versement unitaire).
     * Un bonus refusé (déjà versé, plus grand que la dette en « crédit sur compte »…) est
     * signalé sans bloquer les autres.
     */
    public function payAllBonuses(Request $request)
    {
        $validated = $request->validate([
            'year'           => 'required|integer',
            'payment_method' => 'required|in:cash,mobile_money,bank_transfer,credit',
            'notes'          => 'nullable|string',
        ]);
        $year = (int) $validated['year'];

        $paid    = [];
        $skipped = [];
        foreach (Reseller::active()->orderBy('company_name')->get() as $reseller) {
            $data = $this->loyaltyService->getLoyaltyData($reseller, $year);
            if ($data['is_paid'] || $data['bonus'] <= 0) {
                continue;
            }

            try {
                $bonus = $this->loyaltyService->payBonus(
                    $reseller, $year, $validated['payment_method'], $validated['notes'] ?? null, auth()->user()
                );
            } catch (\App\Exceptions\InvalidStateException $e) {
                $skipped[] = "{$reseller->company_name} : {$e->getMessage()}";
                continue;
            }

            $amount = number_format((float) $bonus->bonus_amount, 0, ',', ' ');
            ActivityLog::log('create', $bonus, null, $bonus->toArray(),
                "Versement bonus fidélité: {$reseller->company_name} - {$amount} F ({$bonus->year})");
            $paid[] = (float) $bonus->bonus_amount;
        }

        $response = back();
        if ($paid) {
            $response->with('success', count($paid) . ' bonus versé(s) pour un total de '
                . number_format(array_sum($paid), 0, ',', ' ') . " F ({$year}).");
        } elseif (! $skipped) {
            $response->with('info', "Aucun bonus à verser pour {$year}.");
        }
        if ($skipped) {
            $response->with('warning', 'Non versé(s) : ' . implode(' — ', $skipped));
        }

        return $response;
    }

    // ──────────────────────────────────────────────────────────────
    //  Fusion de doublons
    // ──────────────────────────────────────────────────────────────

    public function mergePage(Request $request)
    {
        $resellers           = Reseller::orderBy('company_name')->get();
        $suggestedDuplicates = $this->mergeService->suggestedDuplicates();
        $selected            = $request->filled('ids')
            ? Reseller::whereIn('id', explode(',', $request->get('ids')))->get()
            : collect();

        $resellersData = $resellers->map(fn($r) => [
            'id'    => $r->id,
            'name'  => $r->company_name,
            'phone' => $r->phone ?? '',
            'debt'  => (float) $r->current_debt,
        ])->values();

        return view('admin.resellers.merge', compact('resellers', 'suggestedDuplicates', 'selected', 'resellersData'));
    }

    public function merge(Request $request)
    {
        $request->validate([
            'primary_id'    => 'required|exists:resellers,id',
            'duplicate_ids' => 'required|array|min:1',
            'duplicate_ids.*' => 'exists:resellers,id',
        ]);

        $primaryId    = (int) $request->primary_id;
        $duplicateIds = array_map('intval', $request->duplicate_ids);

        if (in_array($primaryId, $duplicateIds)) {
            return back()->withErrors(['duplicate_ids' => 'Le revendeur primaire ne peut pas être dans la liste des doublons.']);
        }

        $primary = $this->mergeService->merge($primaryId, $duplicateIds);

        $names = Reseller::withTrashed()->whereIn('id', $duplicateIds)->pluck('company_name')->join(', ');
        ActivityLog::log('update', $primary, null, null,
            "Fusion revendeurs : {$primary->company_name} ← {$names}");

        return redirect()->route('admin.resellers.show', $primary)
            ->with('success', count($duplicateIds) . ' doublon(s) fusionné(s) dans ' . $primary->company_name . '.');
    }
}
