<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Expense;
use App\Models\ProductReturn;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SavTicket;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class FinancialReportService
{
    public function __construct(
        private readonly RepairProfitService $repairProfit,
    ) {}

    // ──────────────────────────────────────────────────────────────
    //  Revenus
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array{
     *   salesRevenue:float,
     *   repairsRevenue:float,
     *   totalRevenue:float,
     *   netRevenue:float,
     *   totalCashCollected:float,
     * }
     */
    public function getRevenue(
        string $start,
        string $end,
        ?int $shopId,
        float $savRefunds = 0.0,
    ): array {
        $salesQuery = Sale::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->where('is_repair_parts', false)
            ->where('payment_status', '!=', 'cancelled');
        if ($shopId) $salesQuery->where('shop_id', $shopId);

        $salesRevenue       = (float) (clone $salesQuery)->sum('total_amount');
        $totalCashCollected = (float) (clone $salesQuery)->sum('amount_paid');

        $returnsQuery = ProductReturn::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59']);
        if ($shopId) $returnsQuery->where('shop_id', $shopId);
        $productReturnsValue = (float) $returnsQuery->sum('total_value');
        $salesRevenue -= $productReturnsValue;

        // CA réparations = réparations LIVRÉES dans la période (règle du réglage
        // technician_labor_share et du tableau de bord) : une réparation en cours
        // n'est pas encore un chiffre d'affaires, et son annulation ne doit pas
        // réécrire un mois déjà passé.
        $deliveredRepairs = $this->deliveredRepairs($start, $end, $shopId);
        $repairsRevenue      = (float) (clone $deliveredRepairs)->sum('labor_cost');
        $repairsPartsRevenue = (float) (clone $deliveredRepairs)->sum('parts_cost');

        // Argent entré : acomptes compris, que la réparation soit livrée ou non.
        $repairsQuery = Repair::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->where('status', '!=', Repair::STATUS_CANCELLED);
        if ($shopId) $repairsQuery->where('shop_id', $shopId);

        $salesRevenue += $repairsPartsRevenue;

        // Encaissé réel : acomptes/paiements de réparations (amount_paid) et non
        // la main d'œuvre théorique ; net des remboursements SAV sur ventes.
        $salesRefunds        = (float) (clone $salesQuery)->sum('refund_amount');
        $repairsCashCollected = (float) (clone $repairsQuery)->sum('amount_paid');
        $totalCashCollected  = $totalCashCollected - $salesRefunds + $repairsCashCollected;

        $totalRevenue = $salesRevenue + $repairsRevenue;
        $netRevenue   = $totalRevenue - $savRefunds;

        return compact('salesRevenue', 'repairsRevenue', 'totalRevenue', 'netRevenue', 'totalCashCollected');
    }

    /** Réparations livrées dans la période : base du CA et de la commission technicien. */
    /** @return \Illuminate\Database\Eloquent\Builder<Repair> */
    private function deliveredRepairs(string $start, string $end, ?int $shopId): \Illuminate\Database\Eloquent\Builder
    {
        return Repair::withoutGlobalScope('shop')
            ->where('status', Repair::STATUS_DELIVERED)
            ->whereBetween('delivered_at', [$start, $end . ' 23:59:59'])
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId));
    }

    // ──────────────────────────────────────────────────────────────
    //  Impact S.A.V
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array{
     *   savRefunds:float,
     *   savTotalImpact:float,
     *   savStats:array<string,mixed>,
     * }
     */
    public function getSavImpact(string $start, string $end, ?int $shopId): array
    {
        $savQuery = SavTicket::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->whereIn('status', ['resolved', 'closed']);
        if ($shopId) $savQuery->where('shop_id', $shopId);

        // Seuls les remboursements sortent de l'argent : aucun flux n'enregistre de
        // différence d'échange (exchange_difference n'est jamais rempli).
        $savRefunds     = (float) (clone $savQuery)->sum('refund_amount');
        $savTotalImpact = $savRefunds;

        $baseQuery = SavTicket::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59']);
        if ($shopId) $baseQuery->where('shop_id', $shopId);

        $savStats = [
            'total_tickets'   => (clone $baseQuery)->count(),
            'refunds_count'   => (clone $savQuery)->where('type', 'refund')->count(),
            'exchanges_count' => (clone $savQuery)->where('type', 'exchange')->count(),
            'returns_count'   => (clone $savQuery)->where('type', 'return')->count(),
            'total_refunds'   => $savRefunds,
            'net_impact'      => $savTotalImpact,
        ];

        return compact('savRefunds', 'savTotalImpact', 'savStats');
    }

    // ──────────────────────────────────────────────────────────────
    //  Marge brute & bénéfice net
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array{
     *   costOfGoodsSold:float,
     *   grossProfit:float,
     *   profitMargin:float,
     *   technicianCommission:float,
     *   netProfit:float,
     *   finalNetProfit:float,
     * }
     */
    public function getMargin(
        string $start,
        string $end,
        ?int $shopId,
        float $salesRevenue,
        float $repairsRevenue,
        float $savTotalImpact,
        float $totalExpenses,
    ): array {
        $costOfGoodsSold = (float) SaleItem::whereHas('sale', function ($q) use ($start, $end, $shopId) {
            $q->withoutGlobalScope('shop')
              ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
              ->where('is_repair_parts', false)
              ->where('payment_status', '!=', 'cancelled');
            if ($shopId) $q->where('shop_id', $shopId);
        })->sum(DB::raw('sale_items.quantity * sale_items.purchase_cost')); // coût figé à la vente

        $returnedPurchaseCost = (float) ProductReturn::withoutGlobalScope('shop')
            ->whereBetween('product_returns.created_at', [$start, $end . ' 23:59:59'])
            ->when($shopId, fn($q) => $q->where('product_returns.shop_id', $shopId))
            ->sum(DB::raw('product_returns.quantity * product_returns.purchase_cost'));
        $costOfGoodsSold -= $returnedPurchaseCost;

        // Coût d'achat des pièces de réparation : leur CA (repairs.parts_cost)
        // est dans salesRevenue mais leurs ventes is_repair_parts sont exclues
        // du calcul ci-dessus — sans ceci la marge sur pièces serait de 100 %.
        $repairPartsCost = (float) \App\Models\RepairPart::whereIn(
            'repair_id', $this->deliveredRepairs($start, $end, $shopId)->select('id')
        )->sum(DB::raw('repair_parts.quantity * repair_parts.purchase_cost'));
        $costOfGoodsSold += $repairPartsCost;

        // La main d'œuvre est partagée : le technicien perçoit technician_labor_share %,
        // au taux de la boutique de chaque réparation (les pièces ne sont pas concernées).
        $technicianCommission = round($this->repairProfit->techShareOf(
            $this->deliveredRepairs($start, $end, $shopId)->get(['shop_id', 'labor_cost'])
        ), 2);

        // Bonus fidélité versés sur la période (espèces ou déduits de la dette) : une charge
        // réelle. Les revendeurs sont communs à toutes les boutiques, donc un bonus ne se
        // rattache à aucune boutique : il n'entre que dans le rapport « toutes boutiques ».
        $loyaltyBonuses = $shopId ? 0.0 : (float) \App\Models\ResellerLoyaltyBonus::where('status', 'paid')
            ->whereBetween('paid_at', [$start, $end . ' 23:59:59'])
            ->sum('bonus_amount');

        $grossProfit    = $salesRevenue - $costOfGoodsSold;
        $profitMargin   = $salesRevenue > 0 ? round(($grossProfit / $salesRevenue) * 100, 1) : 0.0;
        $netProfit      = $grossProfit + $repairsRevenue - $technicianCommission - $savTotalImpact;
        $finalNetProfit = $netProfit - $totalExpenses - $loyaltyBonuses;

        return compact('costOfGoodsSold', 'grossProfit', 'profitMargin', 'technicianCommission', 'netProfit', 'loyaltyBonuses', 'finalNetProfit');
    }

    // ──────────────────────────────────────────────────────────────
    //  Dépenses
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array{
     *   totalExpenses:float,
     *   expensesByCategory:Collection,
     *   expensesByPaymentMethod:Collection,
     * }
     */
    public function getExpenses(string $start, string $end, ?int $shopId): array
    {
        $query = Expense::whereBetween('expense_date', [$start, $end])
            ->where('status', 'approved');
        if ($shopId) $query->where('shop_id', $shopId);

        $totalExpenses = (float) (clone $query)->sum('amount');

        $expensesByCategory = (clone $query)
            ->select('expense_category_id', DB::raw('SUM(amount) as total'))
            ->groupBy('expense_category_id')
            ->with('category')
            ->get();

        $expensesByPaymentMethod = (clone $query)
            ->select('payment_method', DB::raw('SUM(amount) as total'))
            ->groupBy('payment_method')
            ->get();

        return compact('totalExpenses', 'expensesByCategory', 'expensesByPaymentMethod');
    }

    // ──────────────────────────────────────────────────────────────
    //  Créances
    // ──────────────────────────────────────────────────────────────

    /** @return array{salesCredit:float,resellerDebt:float} */
    public function getCredit(string $start, string $end, ?int $shopId): array
    {
        $creditQuery = Sale::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            // Les ventes de pièces d'une réparation en cours sont en 'credit'
            // jusqu'à la livraison : ce sont des créances internes, pas clients.
            ->where('is_repair_parts', false)
            ->where('payment_status', 'credit');
        if ($shopId) $creditQuery->where('shop_id', $shopId);

        $salesCredit = (float) $creditQuery->sum(DB::raw('total_amount - amount_paid'));

        // Dette revendeurs en cours (toutes dates) : ce qui reste dû sur leurs ventes à crédit,
        // dans la boutique choisie. La dette totale d'un revendeur (current_debt) couvre toutes
        // les boutiques et ne peut pas servir pour le rapport d'une seule boutique.
        $resellerDebt = (float) Sale::withoutGlobalScope('shop')
            ->whereNotNull('reseller_id')
            ->where('payment_status', 'credit')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->sum('amount_due');

        return compact('salesCredit', 'resellerDebt');
    }

    // ──────────────────────────────────────────────────────────────
    //  Flux de caisse
    // ──────────────────────────────────────────────────────────────

    /**
     * Sorties manuelles de caisse (« Sortie de caisse » d'une caissière) : de l'argent
     * retiré avec une simple description, sans dépense approuvée ni pièce liée. Elles
     * ne sont pas des charges (ex. dépôt en banque), donc hors bénéfice, mais l'admin
     * doit pouvoir les contrôler une à une.
     */
    public function getManualCashOuts(string $start, string $end, ?int $shopId): \Illuminate\Support\Collection
    {
        return CashTransaction::with(['user', 'cashRegister.shop'])
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->where('type', CashTransaction::TYPE_EXPENSE)
            ->where('category', CashTransaction::CATEGORY_ADJUSTMENT)
            ->whereNull('transactionable_type')
            ->when($shopId, fn($q) => $q->whereHas('cashRegister', fn($r) => $r->where('shop_id', $shopId)))
            ->orderByDesc('created_at')
            ->get();
    }

    /** @return array{cashIn:float,cashOut:float} */
    public function getCashFlow(string $start, string $end, ?int $shopId): array
    {
        $inQuery  = CashTransaction::whereBetween('created_at', [$start, $end . ' 23:59:59'])->where('type', CashTransaction::TYPE_INCOME);
        $outQuery = CashTransaction::whereBetween('created_at', [$start, $end . ' 23:59:59'])->where('type', CashTransaction::TYPE_EXPENSE);

        if ($shopId) {
            $inQuery->whereHas('cashRegister', fn($q) => $q->where('shop_id', $shopId));
            $outQuery->whereHas('cashRegister', fn($q) => $q->where('shop_id', $shopId));
        }

        return [
            'cashIn'  => (float) $inQuery->sum('amount'),
            'cashOut' => (float) $outQuery->sum('amount'),
        ];
    }

    // ──────────────────────────────────────────────────────────────
    //  Évolution journalière (ventes + réparations + SAV + dépenses)
    // ──────────────────────────────────────────────────────────────

    public function getDailyBreakdown(string $start, string $end, ?int $shopId): Collection
    {
        // Même périmètre que getRevenue() : sans les ventes annulées ni supprimées.
        $revenueByDay = DB::table('sales')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->where('is_repair_parts', false)
            ->where('payment_status', '!=', 'cancelled')
            ->whereNull('deleted_at')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->select(DB::raw('DATE(created_at) as date'), DB::raw('SUM(total_amount) as sales'))
            ->groupBy('date')->get()->keyBy('date');

        // Même règle que getRevenue() : par jour de livraison.
        $repairsPartsByDay = DB::table('repairs')
            ->whereBetween('delivered_at', [$start, $end . ' 23:59:59'])
            ->whereNull('deleted_at')
            ->where('status', Repair::STATUS_DELIVERED)
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->select(DB::raw('DATE(delivered_at) as date'), DB::raw('SUM(parts_cost) as parts'))
            ->groupBy('date')->get()->keyBy('date');

        $repairsByDay = DB::table('repairs')
            ->whereBetween('delivered_at', [$start, $end . ' 23:59:59'])
            ->whereNull('deleted_at')
            ->where('status', Repair::STATUS_DELIVERED)
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->select(DB::raw('DATE(delivered_at) as date'), DB::raw('SUM(labor_cost) as repairs'))
            ->groupBy('date')->get()->keyBy('date');

        $savByDay = DB::table('sav_tickets')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->whereIn('status', ['resolved', 'closed'])
            ->whereNull('deleted_at')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('SUM(COALESCE(refund_amount, 0)) as refunds'),
            )
            ->groupBy('date')->get()->keyBy('date');

        $expensesByDay = DB::table('expenses')
            ->whereBetween('expense_date', [$start, $end])
            ->where('status', 'approved')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->select(DB::raw('DATE(expense_date) as date'), DB::raw('SUM(amount) as expenses'))
            ->groupBy('date')->get()->keyBy('date');

        $returnsByDay = DB::table('product_returns')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->select(DB::raw('DATE(created_at) as date'), DB::raw('SUM(total_value) as returns'))
            ->groupBy('date')->get()->keyBy('date');

        $dates      = collect();
        $current    = Carbon::parse($start);
        $endCarbon  = Carbon::parse($end);

        while ($current <= $endCarbon) {
            $d      = $current->format('Y-m-d');
            $savRow = $savByDay->get($d);

            $salesTotal  = ($revenueByDay->get($d)->sales ?? 0)
                         + ($repairsPartsByDay->get($d)->parts ?? 0)
                         - ($returnsByDay->get($d)->returns ?? 0);
            $repairsTotal = $repairsByDay->get($d)->repairs ?? 0;
            $savLosses    = $savRow ? $savRow->refunds : 0;
            $expenses     = $expensesByDay->get($d)->expenses ?? 0;

            $dates->push([
                'date'       => $d,
                'sales'      => $salesTotal,
                'repairs'    => $repairsTotal,
                'sav_losses' => $savLosses,
                'expenses'   => $expenses,
                'net'        => $salesTotal + $repairsTotal - $savLosses - $expenses,
            ]);

            $current->addDay();
        }

        return $dates;
    }

    // ──────────────────────────────────────────────────────────────
    //  Répartition par mode de paiement
    // ──────────────────────────────────────────────────────────────

    public function getByPayment(string $start, string $end, ?int $shopId): Collection
    {
        return Sale::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->where('is_repair_parts', false)
            ->where('payment_status', '!=', 'cancelled')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->select('payment_method', DB::raw('SUM(total_amount) as total'))
            ->groupBy('payment_method')
            ->get();
    }

    // ──────────────────────────────────────────────────────────────
    //  Historique des caisses
    // ──────────────────────────────────────────────────────────────

    public function getCashRegisters(string $start, string $end, ?int $shopId): Collection
    {
        $query = CashRegister::withoutGlobalScope('shop')
            ->whereBetween('opened_at', [$start, $end . ' 23:59:59'])
            ->with(['user', 'transactions']);
        if ($shopId) $query->where('shop_id', $shopId);

        return $query->orderByDesc('opened_at')->get();
    }
}
