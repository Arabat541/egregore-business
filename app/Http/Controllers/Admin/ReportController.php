<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Support\Csv;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Repair;
use App\Models\Reseller;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\User;
use App\Services\Reports\FinancialReportService;
use App\Services\Reports\RepairReportService;
use App\Services\Reports\SalesReportService;
use App\Services\Reports\SavReportService;
use App\Services\Reports\StockReportService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function __construct(
        private readonly SalesReportService $salesService,
        private readonly FinancialReportService $financialService,
        private readonly RepairReportService $repairService,
        private readonly StockReportService $stockService,
        private readonly SavReportService $savService,
        private readonly \App\Services\Reports\RepairProfitService $repairProfitService,
    ) {}

    // ─────────────────────────────────────────────────────────
    //  Dashboard
    // ─────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $shops = Shop::active()->orderBy('name')->get();
        return view('admin.reports.index', compact('shops'));
    }

    // ─────────────────────────────────────────────────────────
    //  Rapport des ventes
    // ─────────────────────────────────────────────────────────

    /**
     * Filtres du rapport des ventes, lus de la même façon par l'écran, les PDF et l'export CSV.
     * Filtre client unifié : "c_{id}" = particulier, "r_{id}" = revendeur.
     *
     * @return array{0:string,1:?int,2:?int,3:?int,4:?int} [clientFilter, customerId, resellerId, categoryId, productId]
     */
    private function salesFilters(Request $request): array
    {
        $clientFilter = (string) ($request->get('client_filter') ?? '');
        $customerId   = null;
        $resellerId   = null;
        if (str_starts_with($clientFilter, 'c_')) {
            $customerId = (int) substr($clientFilter, 2) ?: null;
        } elseif (str_starts_with($clientFilter, 'r_')) {
            $resellerId = (int) substr($clientFilter, 2) ?: null;
        } elseif ($request->get('customer_id')) {
            // Rétro-compatibilité avec les anciens liens
            $customerId   = (int) $request->get('customer_id');
            $clientFilter = 'c_' . $customerId;
        }

        return [
            $clientFilter,
            $customerId,
            $resellerId,
            $request->get('category_id') ? (int) $request->get('category_id') : null,
            $request->get('product_id') ? (int) $request->get('product_id') : null,
        ];
    }

    /** Nom du client ou du revendeur choisi dans le filtre, null si aucun. */
    private function clientName(?int $customerId, ?int $resellerId): ?string
    {
        if ($customerId) {
            return Customer::withoutGlobalScope('shop')->find($customerId)?->full_name ?? '#' . $customerId;
        }
        if ($resellerId) {
            return Reseller::withoutGlobalScope('shop')->find($resellerId)?->company_name ?? '#' . $resellerId;
        }

        return null;
    }

    public function sales(Request $request)
    {
        $startDate  = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate    = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId     = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        [$clientFilter, $customerId, $resellerId, $categoryId, $productId] = $this->salesFilters($request);

        $shops      = Shop::active()->orderBy('name')->get();
        $customers  = Customer::withoutGlobalScope('shop')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->orderBy('first_name')->orderBy('last_name')->get();
        $resellers  = Reseller::withoutGlobalScope('shop')
            ->when($shopId, fn($q) => $q->whereHas('sales', fn($s) => $s->where('shop_id', $shopId)))
            ->orderBy('company_name')->get();
        $categories = Category::where('is_active', true)->orderBy('name')->get();
        $products   = Product::withoutGlobalScope('shop')
            ->where('is_active', true)
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->orderBy('name')->get();

        [
            'totalSales'       => $totalSales,
            'totalRevenue'     => $totalRevenue,
            'salesOnlyRevenue' => $salesOnlyRevenue,
            'totalPaid'        => $totalPaid,
            'totalCredit'      => $totalCredit,
            'totalDiscount'    => $totalDiscount,
        ] = $this->salesService->getKpis($startDate, $endDate, $shopId, $customerId, $categoryId, $productId, $resellerId);

        $salesByDay        = $this->salesService->getByDay($startDate, $endDate, $shopId, $customerId, $categoryId, $productId, $resellerId);
        $salesByClientType = $this->salesService->getByClientType($startDate, $endDate, $shopId, $customerId, $categoryId, $productId, $resellerId);
        $salesByPayment    = $this->salesService->getByPayment($startDate, $endDate, $shopId, $customerId, $categoryId, $productId, $resellerId);
        $salesByUser       = $this->salesService->getByUser($startDate, $endDate, $shopId, $customerId, $categoryId, $productId, $resellerId);
        $topProducts       = $this->salesService->getTopProducts($startDate, $endDate, $shopId, $customerId, $categoryId, $productId, 10, $resellerId);
        $topCustomers      = $this->salesService->getTopCustomers($startDate, $endDate, $shopId, 10, $customerId, $categoryId, $productId, $resellerId);
        $topResellers      = $this->salesService->getTopResellers($startDate, $endDate, $shopId, 10, $customerId, $categoryId, $productId, $resellerId);
        $clientPurchases   = $this->salesService->getClientPurchases($startDate, $endDate, $shopId, $customerId, $categoryId, $productId, $resellerId);
        $clientName        = $this->clientName($customerId, $resellerId);

        [
            'previousRevenue' => $previousRevenue,
            'previousSales'   => $previousSales,
            'revenueGrowth'   => $revenueGrowth,
        ] = $this->salesService->getPreviousPeriod($startDate, $endDate, $shopId, $totalRevenue, $customerId, $categoryId, $productId, $resellerId);

        [
            'n1Revenue' => $n1Revenue,
            'n1Sales'   => $n1Sales,
            'n1Growth'  => $n1Growth,
        ] = $this->salesService->getN1($startDate, $endDate, $shopId, $totalRevenue, $customerId, $categoryId, $productId, $resellerId);

        return view('admin.reports.sales', compact(
            'startDate', 'endDate', 'shops', 'shopId',
            'customerId', 'resellerId', 'clientFilter', 'categoryId', 'productId',
            'customers', 'resellers', 'categories', 'products',
            'totalSales', 'totalRevenue', 'salesOnlyRevenue', 'totalPaid', 'totalCredit', 'totalDiscount',
            'salesByDay', 'salesByClientType', 'salesByPayment', 'salesByUser',
            'topProducts', 'topCustomers', 'topResellers',
            'previousRevenue', 'previousSales', 'revenueGrowth',
            'n1Revenue', 'n1Sales', 'n1Growth',
            'clientPurchases', 'clientName'
        ));
    }

    // ─────────────────────────────────────────────────────────
    //  Rapport des réparations
    // ─────────────────────────────────────────────────────────

    /**
     * Filtres technicien et statut du rapport des réparations (écran, PDF, CSV).
     *
     * @return array{0: ?int, 1: ?string, 2: \Illuminate\Support\Collection<int, User>, 3: array<string, string>}
     */
    private function repairFilters(Request $request): array
    {
        $statuses = collect([
            Repair::STATUS_PENDING_PAYMENT, Repair::STATUS_PAID_PENDING_DIAGNOSIS, Repair::STATUS_IN_DIAGNOSIS,
            Repair::STATUS_WAITING_PARTS, Repair::STATUS_IN_REPAIR, Repair::STATUS_REPAIRED, Repair::STATUS_UNREPAIRABLE,
            Repair::STATUS_READY_FOR_PICKUP, Repair::STATUS_DELIVERED, Repair::STATUS_CANCELLED,
        ])->mapWithKeys(fn ($s) => [$s => (new Repair(['status' => $s]))->status_label])->all();

        $status = $request->get('status');
        $status = is_string($status) && isset($statuses[$status]) ? $status : null;

        return [
            $request->integer('technician_id') ?: null,
            $status,
            User::whereHas('roles', fn ($q) => $q->where('name', 'technicien'))->orderBy('name')->get(['id', 'name']),
            $statuses,
        ];
    }

    public function repairs(Request $request)
    {
        $startDate = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate   = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId    = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $shops     = Shop::active()->orderBy('name')->get();
        [$technicianId, $status, $technicians, $statuses] = $this->repairFilters($request);
        $svc = $this->repairService->filteredBy($technicianId, $status);

        [
            'totalRepairs'      => $totalRepairs,
            'totalRevenue'      => $totalRevenue,
            'averageRepairTime' => $averageRepairTime,
            'deliveredCount'    => $deliveredCount,
            'successRate'       => $successRate,
        ] = $svc->getKpis($startDate, $endDate, $shopId);

        $repairsByStatus       = $svc->getByStatus($startDate, $endDate, $shopId);
        $repairsByDay          = $svc->getByDay($startDate, $endDate, $shopId);
        $repairsByDevice       = $svc->getByDevice($startDate, $endDate, $shopId);
        $repairsByBrand        = $svc->getByBrand($startDate, $endDate, $shopId);
        $technicianPerformance = $svc->getTechnicianPerformance($startDate, $endDate, $shopId);
        $commonIssues          = $svc->getCommonIssues($startDate, $endDate, $shopId);

        [
            'n1Repairs'   => $n1Repairs,
            'n1Revenue'   => $n1Revenue,
            'n1RepGrowth' => $n1RepGrowth,
        ] = $svc->getN1($startDate, $endDate, $shopId, $totalRevenue);

        // Même carte que le tableau de bord, sur les réparations livrées de la période.
        $repairProfit = $this->repairProfitService->forPeriod($startDate, $endDate, $shopId, $technicianId);

        return view('admin.reports.repairs', compact(
            'startDate', 'endDate', 'shops', 'shopId',
            'totalRepairs', 'totalRevenue', 'averageRepairTime',
            'repairsByStatus', 'repairsByDay', 'repairsByDevice', 'repairsByBrand',
            'technicianPerformance', 'commonIssues', 'successRate', 'deliveredCount',
            'n1Repairs', 'n1Revenue', 'n1RepGrowth',
            'technicianId', 'status', 'technicians', 'statuses', 'repairProfit'
        ));
    }

    // ─────────────────────────────────────────────────────────
    //  Rapport du stock
    // ─────────────────────────────────────────────────────────

    public function stock(Request $request)
    {
        $shopId     = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $categoryId = $request->get('category_id') ? (int) $request->get('category_id') : null;
        $shops      = Shop::active()->orderBy('name')->get();
        $categories = Category::where('is_active', true)->orderBy('name')->get();

        // Période de la rotation, des dormants et des mouvements (30 derniers jours par défaut).
        // Les valeurs de stock restent l'état d'aujourd'hui : la base ne garde pas le stock passé.
        $from = $this->dateParam($request, 'start_date') ?? Carbon::now()->subDays(30)->startOfDay();
        $to   = $this->dateParam($request, 'end_date') ?? Carbon::now()->startOfDay();
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        $startDate = $from->format('Y-m-d');
        $endDate   = $to->format('Y-m-d');

        [
            'totalStockValue'   => $totalStockValue,
            'totalSellingValue' => $totalSellingValue,
            'potentialProfit'   => $potentialProfit,
            'totalProducts'     => $totalProducts,
            'activeProducts'    => $activeProducts,
            'outOfStock'        => $outOfStock,
            'lowStock'          => $lowStock,
        ] = $this->stockService->getKpis($shopId, $categoryId);

        $stockByCategory = $this->stockService->getByCategory($shopId, $categoryId);
        $productsToOrder = $this->stockService->getProductsToOrder($shopId, $categoryId);
        $mostProfitable  = $this->stockService->getMostProfitable($shopId, $categoryId);
        $stockRotation   = $this->stockService->getStockRotation($shopId, $categoryId, $from, $to);
        $dormantProducts = $this->stockService->getDormantProducts($shopId, $categoryId, $from, $to);
        $recentMovements = $this->stockService->getRecentMovements($shopId, $from, $to);

        return view('admin.reports.stock', compact(
            'totalStockValue', 'totalSellingValue', 'potentialProfit',
            'totalProducts', 'activeProducts', 'outOfStock', 'lowStock',
            'stockByCategory', 'productsToOrder', 'mostProfitable',
            'stockRotation', 'dormantProducts', 'recentMovements',
            'shops', 'shopId', 'categories', 'categoryId', 'startDate', 'endDate'
        ));
    }

    /** Date AAAA-MM-JJ valide du formulaire, sinon null (valeur par défaut appliquée). */
    private function dateParam(Request $request, string $key): ?Carbon
    {
        $value = (string) $request->get($key, '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }
    }

    // ─────────────────────────────────────────────────────────
    //  Rapport financier
    // ─────────────────────────────────────────────────────────

    public function financial(Request $request)
    {
        $startDate = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate   = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId    = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $shops     = Shop::active()->orderBy('name')->get();

        [
            'savRefunds'        => $savRefunds,
            'savTotalImpact'    => $savTotalImpact,
            'savStats'          => $savStats,
        ] = $this->financialService->getSavImpact($startDate, $endDate, $shopId);

        [
            'salesRevenue'       => $salesRevenue,
            'repairsRevenue'     => $repairsRevenue,
            'totalRevenue'       => $totalRevenue,
            'netRevenue'         => $netRevenue,
            'totalCashCollected' => $totalCashCollected,
        ] = $this->financialService->getRevenue($startDate, $endDate, $shopId, $savRefunds);

        [
            'totalExpenses'           => $totalExpenses,
            'expensesByCategory'      => $expensesByCategory,
            'expensesByPaymentMethod' => $expensesByPaymentMethod,
        ] = $this->financialService->getExpenses($startDate, $endDate, $shopId);

        [
            'costOfGoodsSold'      => $costOfGoodsSold,
            'grossProfit'          => $grossProfit,
            'profitMargin'         => $profitMargin,
            'technicianCommission' => $technicianCommission,
            'netProfit'            => $netProfit,
            'loyaltyBonuses'       => $loyaltyBonuses,
            'finalNetProfit'       => $finalNetProfit,
        ] = $this->financialService->getMargin(
            $startDate, $endDate, $shopId,
            $salesRevenue, $repairsRevenue, $savTotalImpact, $totalExpenses
        );

        ['salesCredit' => $salesCredit, 'resellerDebt' => $resellerDebt] =
            $this->financialService->getCredit($startDate, $endDate, $shopId);

        ['cashIn' => $cashIn, 'cashOut' => $cashOut] =
            $this->financialService->getCashFlow($startDate, $endDate, $shopId);
        $manualCashOuts = $this->financialService->getManualCashOuts($startDate, $endDate, $shopId);

        $dates            = $this->financialService->getDailyBreakdown($startDate, $endDate, $shopId);
        $revenueByPayment = $this->financialService->getByPayment($startDate, $endDate, $shopId);
        $cashRegisters    = $this->financialService->getCashRegisters($startDate, $endDate, $shopId);

        return view('admin.reports.financial', compact(
            'startDate', 'endDate', 'shops', 'shopId',
            'salesRevenue', 'repairsRevenue', 'totalRevenue', 'netRevenue',
            'savStats', 'savTotalImpact',
            'salesCredit', 'resellerDebt',
            'cashIn', 'cashOut', 'manualCashOuts',
            'totalCashCollected',
            'dates', 'revenueByPayment', 'cashRegisters',
            'costOfGoodsSold', 'grossProfit', 'profitMargin', 'technicianCommission', 'netProfit',
            'totalExpenses', 'expensesByCategory', 'expensesByPaymentMethod', 'loyaltyBonuses', 'finalNetProfit'
        ));
    }

    // ─────────────────────────────────────────────────────────
    //  Rapport S.A.V
    // ─────────────────────────────────────────────────────────

    public function sav(Request $request)
    {
        $startDate    = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate      = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId       = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $savType      = $request->get('sav_type');
        $customerType = $request->get('customer_type');
        $shops        = Shop::active()->orderBy('name')->get();

        [
            'totalTickets'  => $totalTickets,
            'openTickets'   => $openTickets,
            'closedTickets' => $closedTickets,
        ] = $this->savService->getKpis($startDate, $endDate, $shopId, $savType, $customerType);

        [
            'totalRefunds'        => $totalRefunds,
        ] = $this->savService->getFinancialImpact($startDate, $endDate, $shopId, $savType, $customerType);

        $ticketsByType     = $this->savService->getByType($startDate, $endDate, $shopId, $savType, $customerType);
        $ticketsByStatus   = $this->savService->getByStatus($startDate, $endDate, $shopId, $savType, $customerType);
        $ticketsByPriority = $this->savService->getByPriority($startDate, $endDate, $shopId, $savType, $customerType);
        $ticketsByDay      = $this->savService->getByDay($startDate, $endDate, $shopId, $savType, $customerType);
        $ticketsByCreator  = $this->savService->getByCreator($startDate, $endDate, $shopId, $savType, $customerType);

        $salesWithMostSav     = $this->savService->getSalesWithMostSav($startDate, $endDate, $shopId);
        $problematicProducts  = $this->savService->getProblematicProducts($startDate, $endDate, $shopId);
        $customersWithMostSav = $this->savService->getCustomersWithMostSav($startDate, $endDate, $shopId);
        $suspiciousRefunds    = $this->savService->getSuspiciousRefunds($startDate, $endDate, $shopId);
        $savByVendor          = $this->savService->getSavByVendor($startDate, $endDate, $shopId);
        $avgResolutionTime    = $this->savService->getAvgResolutionTime($startDate, $endDate, $shopId);
        $oldOpenTickets       = $this->savService->getOldOpenTickets($shopId);
        $recentRefunds        = $this->savService->getRecentRefunds($startDate, $endDate, $shopId);

        [
            'previousTotalTickets' => $previousTotalTickets,
            'previousRefunds'      => $previousRefunds,
            'ticketGrowth'         => $ticketGrowth,
            'refundGrowth'         => $refundGrowth,
        ] = $this->savService->getPreviousPeriod($startDate, $endDate, $shopId, $totalTickets, $totalRefunds, $savType, $customerType);

        return view('admin.reports.sav', compact(
            'startDate', 'endDate', 'shops', 'shopId', 'savType', 'customerType',
            'totalTickets', 'openTickets', 'closedTickets',
            'totalRefunds',
            'ticketsByType', 'ticketsByStatus', 'ticketsByPriority', 'ticketsByDay',
            'ticketsByCreator', 'salesWithMostSav', 'problematicProducts',
            'customersWithMostSav', 'suspiciousRefunds', 'savByVendor',
            'avgResolutionTime', 'oldOpenTickets', 'recentRefunds',
            'previousTotalTickets', 'previousRefunds', 'ticketGrowth', 'refundGrowth'
        ));
    }

    // ─────────────────────────────────────────────────────────
    //  Rapport des clients (pas de service dédié)
    // ─────────────────────────────────────────────────────────

    public function customers(Request $request)
    {
        $startDate    = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate      = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId       = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $customerType = $request->get('customer_type');
        $shops        = Shop::active()->orderBy('name')->get();

        // Ventes comptées : celles de la période (et de la boutique), sans les annulées.
        $periodSales = $this->customerReportSales($startDate, $endDate, $shopId);

        $customerQuery = Customer::withoutGlobalScope('shop');
        if ($shopId) $customerQuery->where('shop_id', $shopId);

        $totalCustomers  = (clone $customerQuery)->count();
        $newCustomers    = (clone $customerQuery)->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59'])->count();
        $activeCustomers = (clone $customerQuery)->whereHas('sales', $periodSales)->count();

        $topCustomersByRevenue = Customer::withoutGlobalScope('shop')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->whereHas('sales', $periodSales)
            ->withSum(['sales' => $periodSales], 'total_amount')
            ->withCount(['sales' => $periodSales])
            ->orderByDesc('sales_sum_total_amount')
            ->limit(20)->get();

        $loyalCustomers = Customer::withoutGlobalScope('shop')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->whereHas('sales', $periodSales, '>=', 3)
            ->withCount(['sales' => $periodSales])
            ->orderByDesc('sales_count')->get();

        $periodRepairs = function ($q) use ($startDate, $endDate, $shopId) {
            $q->withoutGlobalScope('shop')->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59']);
            if ($shopId) $q->where('shop_id', $shopId);
        };
        $customersWithRepairs = Customer::withoutGlobalScope('shop')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->whereHas('repairs', $periodRepairs)
            ->withCount(['repairs' => $periodRepairs])
            ->orderByDesc('repairs_count')->limit(20)->get();

        $customersByDay = Customer::withoutGlobalScope('shop')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59'])
            ->select(DB::raw('DATE(created_at) as date'), DB::raw('COUNT(*) as count'))
            ->groupBy('date')->orderBy('date')->get();

        $resellerQuery = Reseller::query();
        if ($shopId) {
            $resellerQuery->whereHas('sales', fn($q) => $q->withoutGlobalScope('shop')->where('shop_id', $shopId));
        }

        $totalResellers = (clone $resellerQuery)->count();
        ['count' => $resellersWithDebt, 'total' => $totalResellerDebt] = $this->resellerDebtInShop($shopId);

        $topResellers = Reseller::query()
            ->whereHas('sales', $periodSales)
            ->withSum(['sales' => $periodSales], 'total_amount')
            ->withCount(['sales' => $periodSales])
            ->orderByDesc('sales_sum_total_amount')->limit(10)->get();

        return view('admin.reports.customers', compact(
            'startDate', 'endDate', 'shops', 'shopId', 'customerType',
            'totalCustomers', 'newCustomers', 'activeCustomers',
            'topCustomersByRevenue', 'loyalCustomers', 'customersWithRepairs', 'customersByDay',
            'totalResellers', 'resellersWithDebt', 'totalResellerDebt', 'topResellers'
        ));
    }

    // ─────────────────────────────────────────────────────────
    //  PDF EXPORTS
    // ─────────────────────────────────────────────────────────

    public function salesPdf(Request $request)
    {
        $startDate = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate   = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId    = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $shop      = $shopId ? Shop::find($shopId) : null;
        // Mêmes filtres que l'écran du rapport
        [, $customerId, $resellerId, $categoryId, $productId] = $this->salesFilters($request);
        $f = [$customerId, $categoryId, $productId, $resellerId];

        [
            'totalSales'    => $totalSales,
            'totalRevenue'  => $totalRevenue,
            'totalPaid'     => $totalPaid,
            'totalCredit'   => $totalCredit,
            'totalDiscount' => $totalDiscount,
        ] = $this->salesService->getKpis($startDate, $endDate, $shopId, ...$f);

        $salesByPayment    = $this->salesService->getByPayment($startDate, $endDate, $shopId, ...$f);
        $salesByClientType = $this->salesService->getByClientType($startDate, $endDate, $shopId, ...$f);
        $salesByDay        = $this->salesService->getByDay($startDate, $endDate, $shopId, ...$f);

        // Le PDF classe les produits par CA (après remise globale), pas par quantité
        $topProducts = $this->salesService->getTopProducts($startDate, $endDate, $shopId, $customerId, $categoryId, $productId, 15, $resellerId, 'total_revenue');
        $clientPurchases = $this->salesService->getClientPurchases($startDate, $endDate, $shopId, ...$f);
        $clientName      = $this->clientName($customerId, $resellerId);

        $cancelledSales = Sale::withoutGlobalScope('shop')
            ->where('payment_status', 'cancelled')
            ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59'])
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->when($customerId, fn($q) => $q->where('customer_id', $customerId))
            ->when($resellerId, fn($q) => $q->where('reseller_id', $resellerId))
            ->when($categoryId, fn($q) => $q->whereHas('items.product', fn($sq) => $sq->where('category_id', $categoryId)))
            ->when($productId, fn($q) => $q->whereHas('items', fn($sq) => $sq->where('product_id', $productId)))
            ->with(['customer', 'reseller', 'user', 'items.product'])
            ->orderByDesc('created_at')
            ->get();

        // Filtres affichés dans l'en-tête du PDF
        $filterLabels = array_values(array_filter([
            $customerId ? 'Client : ' . $clientName : null,
            $resellerId ? 'Revendeur : ' . $clientName : null,
            $categoryId ? 'Catégorie : ' . (Category::withoutGlobalScopes()->find($categoryId)?->name ?? '#' . $categoryId) : null,
            $productId ? 'Produit : ' . (Product::withoutGlobalScopes()->find($productId)?->name ?? '#' . $productId) : null,
        ]));

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.reports.sales-pdf', compact(
            'startDate', 'endDate', 'shop', 'filterLabels',
            'totalSales', 'totalRevenue', 'totalPaid', 'totalCredit', 'totalDiscount',
            'salesByPayment', 'salesByClientType', 'topProducts', 'salesByDay', 'cancelledSales',
            'clientPurchases', 'clientName'
        ))->setPaper('a4', 'portrait');

        return $pdf->download('rapport_ventes_' . $startDate . '_' . $endDate . '.pdf');
    }

    public function repairsPdf(Request $request)
    {
        $startDate = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate   = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId    = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $shop      = $shopId ? Shop::find($shopId) : null;
        [$technicianId, $status, $technicians, $statuses] = $this->repairFilters($request);
        $svc = $this->repairService->filteredBy($technicianId, $status);
        $filterLabels = array_values(array_filter([
            $technicianId ? 'Technicien : ' . ($technicians->firstWhere('id', $technicianId)?->name ?? '#' . $technicianId) : null,
            $status ? 'Statut : ' . $statuses[$status] : null,
        ]));

        [
            'totalRepairs'      => $totalRepairs,
            'totalRevenue'      => $totalRevenue,
            'deliveredCount'    => $deliveredCount,
            'successRate'       => $successRate,
            'averageRepairTime' => $avgRepairTime,
        ] = $svc->getKpis($startDate, $endDate, $shopId);

        $repairsByStatus = $svc->getByStatus($startDate, $endDate, $shopId);
        $repairsByDevice = $svc->getByDevice($startDate, $endDate, $shopId);
        $repairsByBrand  = $svc->getByBrand($startDate, $endDate, $shopId);
        $techPerformance = $svc->getTechnicianPerformancePdf($startDate, $endDate, $shopId);
        $repairsByDay    = $svc->getByDay($startDate, $endDate, $shopId);
        $repairProfit    = $this->repairProfitService->forPeriod($startDate, $endDate, $shopId, $technicianId);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.reports.repairs-pdf', compact(
            'startDate', 'endDate', 'shop',
            'totalRepairs', 'totalRevenue', 'deliveredCount', 'successRate', 'avgRepairTime',
            'repairsByStatus', 'repairsByDevice', 'repairsByBrand', 'techPerformance', 'repairsByDay',
            'filterLabels', 'repairProfit'
        ))->setPaper('a4', 'portrait');

        return $pdf->download('rapport_reparations_' . $startDate . '_' . $endDate . '.pdf');
    }

    public function stockPdf(Request $request)
    {
        $shopId     = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $categoryId = $request->get('category_id') ? (int) $request->get('category_id') : null;
        $shop       = $shopId ? Shop::find($shopId) : null;
        $category   = $categoryId ? Category::find($categoryId) : null;

        [
            'totalStockValue'   => $totalStockValue,
            'totalSellingValue' => $totalSellingValue,
            'totalProducts'     => $totalProducts,
            'outOfStock'        => $outOfStock,
            'lowStock'          => $lowStock,
        ] = $this->stockService->getKpis($shopId, $categoryId);

        $stockByCategory = $this->stockService->getByCategory($shopId, $categoryId);
        $productsToOrder = $this->stockService->getProductsToOrder($shopId, $categoryId);
        $mostProfitable  = $this->stockService->getMostProfitablePdf($shopId, $categoryId);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.reports.stock-pdf', compact(
            'shop', 'category',
            'totalStockValue', 'totalSellingValue', 'totalProducts', 'outOfStock', 'lowStock',
            'stockByCategory', 'productsToOrder', 'mostProfitable'
        ))->setPaper('a4', 'portrait');

        return $pdf->download('rapport_stock_' . date('Y-m-d') . '.pdf');
    }

    public function financialPdf(Request $request)
    {
        $startDate = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate   = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId    = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $shop      = $shopId ? Shop::find($shopId) : null;

        [
            'savRefunds'        => $savRefunds,
            'savTotalImpact'    => $savTotalImpact,
        ] = $this->financialService->getSavImpact($startDate, $endDate, $shopId);

        [
            'salesRevenue'   => $salesRevenue,
            'repairsRevenue' => $repairsRevenue,
            'netRevenue'     => $netRevenue,
        ] = $this->financialService->getRevenue($startDate, $endDate, $shopId, $savRefunds);

        ['totalExpenses' => $totalExpenses, 'expensesByCategory' => $expensesByCategory] =
            $this->financialService->getExpenses($startDate, $endDate, $shopId);

        [
            'costOfGoodsSold'      => $costOfGoodsSold,
            'grossProfit'          => $grossProfit,
            'profitMargin'         => $profitMargin,
            'technicianCommission' => $technicianCommission,
            'loyaltyBonuses'       => $loyaltyBonuses,
            'finalNetProfit'       => $finalNetProfit,
        ] = $this->financialService->getMargin(
            $startDate, $endDate, $shopId,
            $salesRevenue, $repairsRevenue, $savTotalImpact, $totalExpenses
        );

        $revenueByPayment = $this->financialService->getByPayment($startDate, $endDate, $shopId);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.reports.financial-pdf', compact(
            'startDate', 'endDate', 'shop',
            'salesRevenue', 'repairsRevenue', 'netRevenue',
            'savRefunds', 'savTotalImpact',
            'totalExpenses', 'expensesByCategory', 'revenueByPayment',
            'costOfGoodsSold', 'grossProfit', 'profitMargin', 'technicianCommission', 'loyaltyBonuses', 'finalNetProfit'
        ))->setPaper('a4', 'portrait');

        return $pdf->download('rapport_financier_' . $startDate . '_' . $endDate . '.pdf');
    }

    /** Filtre des ventes du rapport clients : période, boutique, sans les ventes annulées. */
    private function customerReportSales(string $startDate, string $endDate, ?int $shopId): \Closure
    {
        return function ($q) use ($startDate, $endDate, $shopId) {
            $q->withoutGlobalScope('shop')
              ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59'])
              ->where('payment_status', '!=', 'cancelled');
            if ($shopId) $q->where('shop_id', $shopId);
        };
    }

    /**
     * Dette revendeurs en cours dans une boutique : reste dû des ventes à crédit.
     * (current_debt couvre toutes les boutiques et ne convient pas au rapport d'une boutique.)
     *
     * @return array{count:int,total:float}
     */
    private function resellerDebtInShop(?int $shopId): array
    {
        $row = Sale::withoutGlobalScope('shop')
            ->whereNotNull('reseller_id')
            ->where('payment_status', 'credit')
            ->where('amount_due', '>', 0)
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->toBase()
            ->selectRaw('COUNT(DISTINCT reseller_id) AS n, COALESCE(SUM(amount_due), 0) AS total')
            ->first();

        return ['count' => (int) $row->n, 'total' => (float) $row->total];
    }

    public function customersPdf(Request $request)
    {
        $startDate    = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate      = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId       = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $customerType = $request->get('customer_type');
        $shop         = $shopId ? Shop::find($shopId) : null;

        $periodSales = $this->customerReportSales($startDate, $endDate, $shopId);

        $topCustomersByRevenue = Customer::withoutGlobalScope('shop')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->whereHas('sales', $periodSales)
            ->withSum(['sales' => $periodSales], 'total_amount')
            ->withCount(['sales' => $periodSales])
            ->orderByDesc('sales_sum_total_amount')->limit(20)->get();

        $topResellers = Reseller::query()
            ->whereHas('sales', $periodSales)
            ->withSum(['sales' => $periodSales], 'total_amount')
            ->withCount(['sales' => $periodSales])
            ->orderByDesc('sales_sum_total_amount')->limit(10)->get();

        $totalCustomers    = Customer::withoutGlobalScope('shop')->when($shopId, fn($q) => $q->where('shop_id', $shopId))->count();
        $totalResellers    = Reseller::when($shopId, fn($q) => $q->whereHas('sales', fn($sq) => $sq->withoutGlobalScope('shop')->where('shop_id', $shopId)))->count();
        $totalResellerDebt = $this->resellerDebtInShop($shopId)['total'];

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.reports.customers-pdf', compact(
            'startDate', 'endDate', 'shop', 'customerType',
            'totalCustomers', 'totalResellers', 'totalResellerDebt',
            'topCustomersByRevenue', 'topResellers'
        ))->setPaper('a4', 'portrait');

        return $pdf->download('rapport_clients_' . $startDate . '_' . $endDate . '.pdf');
    }

    public function savPdf(Request $request)
    {
        $startDate    = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate      = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId       = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $savType      = $request->get('sav_type');
        $customerType = $request->get('customer_type');
        $shop         = $shopId ? Shop::find($shopId) : null;

        [
            'totalTickets' => $totalTickets,
            'openTickets'  => $openTickets,
        ] = $this->savService->getKpis($startDate, $endDate, $shopId, $savType, $customerType);

        [
            'totalRefunds'        => $totalRefunds,
        ] = $this->savService->getFinancialImpact($startDate, $endDate, $shopId, $savType, $customerType);

        $ticketsByType   = $this->savService->getByType($startDate, $endDate, $shopId, $savType, $customerType);
        $ticketsByStatus = $this->savService->getByStatus($startDate, $endDate, $shopId, $savType, $customerType);
        $recentRefunds   = $this->savService->getRecentRefunds($startDate, $endDate, $shopId);
        $ticketsByCreator= $this->savService->getByCreatorPdf($startDate, $endDate, $shopId, $savType, $customerType);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.reports.sav-pdf', compact(
            'startDate', 'endDate', 'shop', 'savType', 'customerType',
            'totalTickets', 'openTickets', 'totalRefunds',
            'ticketsByType', 'ticketsByStatus', 'recentRefunds', 'ticketsByCreator'
        ))->setPaper('a4', 'portrait');

        return $pdf->download('rapport_sav_' . $startDate . '_' . $endDate . '.pdf');
    }

    // ─────────────────────────────────────────────────────────
    //  Export PDF — Ventes par produit avec marges
    // ─────────────────────────────────────────────────────────

    public function salesProductsPdf(Request $request)
    {
        $startDate  = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate    = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId     = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $shop       = $shopId ? Shop::find($shopId) : null;
        // Mêmes filtres que l'écran du rapport
        [, $customerId, $resellerId, $categoryId, $productId] = $this->salesFilters($request);

        $itemsQuery = SaleItem::query()
            ->join('products', 'sale_items.product_id', '=', 'products.id')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->whereNull('sales.deleted_at')
            ->where('sales.payment_status', '!=', 'cancelled')
            ->whereBetween('sales.created_at', [$startDate, $endDate . ' 23:59:59']);

        if ($shopId)     $itemsQuery->where('sales.shop_id', $shopId);
        if ($customerId) $itemsQuery->where('sales.customer_id', $customerId);
        if ($resellerId) $itemsQuery->where('sales.reseller_id', $resellerId);
        if ($categoryId) $itemsQuery->where('products.category_id', $categoryId);
        if ($productId)  $itemsQuery->where('sale_items.product_id', $productId);

        $rows = $itemsQuery
            ->select(
                'products.id as product_id',
                'products.name as product_name',
                'products.sku',
                DB::raw('SUM(sale_items.quantity) as total_qty'),
                DB::raw('SUM(sale_items.total_price) as total_revenue'),
                DB::raw('SUM(sale_items.total_price * COALESCE(sales.discount_amount, 0) / NULLIF(sales.subtotal, 0)) as total_discount'),
                DB::raw('SUM(sale_items.quantity * sale_items.purchase_cost) as total_cost') // coût figé à la vente
            )
            ->groupBy('products.id', 'products.name', 'products.sku')
            ->orderByDesc('total_revenue')
            ->get()
            ->map(function ($row) {
                $row->net_revenue = (float) $row->total_revenue - (float) ($row->total_discount ?? 0);
                $row->margin      = $row->net_revenue - (float) $row->total_cost;
                $row->margin_pct  = $row->net_revenue > 0
                    ? round($row->margin / $row->net_revenue * 100, 1)
                    : 0;
                return $row;
            });

        $totals = [
            'qty'         => $rows->sum('total_qty'),
            'revenue'     => $rows->sum('total_revenue'),
            'discount'    => $rows->sum('total_discount'),
            'net_revenue' => $rows->sum('net_revenue'),
            'cost'        => $rows->sum('total_cost'),
            'margin'      => $rows->sum('margin'),
            'margin_pct'  => $rows->sum('net_revenue') > 0
                ? round($rows->sum('margin') / $rows->sum('net_revenue') * 100, 1)
                : 0,
        ];

        $cancelledSales = Sale::withoutGlobalScope('shop')
            ->where('payment_status', 'cancelled')
            ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59'])
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->with(['items.product', 'user'])
            ->orderByDesc('created_at')
            ->get();

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.reports.sales-products-pdf', compact(
            'rows', 'totals', 'startDate', 'endDate', 'shop', 'cancelledSales'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('ventes_produits_' . $startDate . '_' . $endDate . '.pdf');
    }

    // ─────────────────────────────────────────────────────────
    //  Export CSV
    // ─────────────────────────────────────────────────────────

    public function export(Request $request)
    {
        $type      = $request->get('type', 'sales');
        $startDate = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate   = $request->get('end_date', Carbon::now()->format('Y-m-d'));

        return match ($type) {
            'sales'   => $this->exportSales($request, $startDate, $endDate),
            'repairs' => $this->exportRepairs($startDate, $endDate, $request->integer('shop_id') ?: null, ...array_slice($this->repairFilters($request), 0, 2)),
            'stock'   => $this->exportStock($request->integer('shop_id') ?: null, $request->integer('category_id') ?: null),
            'sav'     => $this->exportSav($startDate, $endDate),
            default   => back()->with('error', 'Type d\'export invalide.'),
        };
    }

    protected function exportSales(Request $request, string $startDate, string $endDate)
    {
        // Mêmes ventes et mêmes filtres que l'écran du rapport : sans les ventes annulées.
        [, $customerId, $resellerId, $categoryId, $productId] = $this->salesFilters($request);
        $query = $this->salesService->baseQuery(
            $startDate, $endDate, $request->integer('shop_id') ?: null,
            $customerId, $categoryId, $productId, $resellerId,
        );

        $filename = 'ventes_' . $startDate . '_' . $endDate . '.csv';
        $headers  = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function () use ($query) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF));

            Csv::put($file, ['N° Facture', 'Date', 'Boutique', 'Client', 'Type', 'Produits', 'Montant', 'Payé', 'Mode', 'Caissier']);

            $query->with(['shop', 'customer', 'reseller', 'user', 'items.product'])
                ->lazyById()
                ->each(function ($sale) use ($file) {
                    $client   = $sale->client_type === 'customer'
                        ? ($sale->customer ? $sale->customer->full_name : 'Client')
                        : ($sale->reseller ? $sale->reseller->company_name : 'Revendeur');
                    $products = $sale->items->map(fn($i) => ($i->product->name ?? '?') . ' x' . $i->quantity)->join(', ');

                    Csv::put($file, [
                        $sale->invoice_number,
                        $sale->created_at->format('d/m/Y H:i'),
                        $sale->shop->name ?? '',
                        $client,
                        $sale->client_type === 'customer' ? 'Particulier' : 'Revendeur',
                        $products,
                        $sale->total_amount,
                        $sale->amount_paid,
                        $sale->payment_method,
                        $sale->user->name ?? '',
                    ]);
                });

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    protected function exportRepairs(string $startDate, string $endDate, ?int $shopId = null, ?int $technicianId = null, ?string $status = null)
    {
        $filename = 'reparations_' . $startDate . '_' . $endDate . '.csv';
        $headers  = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function () use ($startDate, $endDate, $shopId, $technicianId, $status) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF));

            Csv::put($file, ['N° Ticket', 'Date', 'Client', 'Appareil', 'Problème', 'Statut', 'Technicien', 'Coût', 'Payé']);

            Repair::withoutGlobalScope('shop')
                ->with(['customer' => fn($q) => $q->withoutGlobalScope('shop'), 'technician', 'creator'])
                ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59'])
                ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
                ->when($technicianId, fn($q) => $q->where('technician_id', $technicianId))
                ->when($status, fn($q) => $q->where('status', $status))
                ->lazyById()
                ->each(function ($repair) use ($file) {
                    Csv::put($file, [
                        $repair->repair_number,
                        $repair->created_at->format('d/m/Y H:i'),
                        $repair->customer->full_name ?? '',
                        $repair->device_brand . ' ' . $repair->device_model,
                        $repair->reported_issue,
                        $repair->status_label,
                        $repair->technician->name ?? '',
                        $repair->final_cost ?? $repair->estimated_cost,
                        $repair->amount_paid > 0 ? 'Oui' : 'Non',
                    ]);
                });

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    protected function exportStock(?int $shopId = null, ?int $categoryId = null)
    {
        $filename = 'stock_' . date('Y-m-d') . '.csv';
        $headers  = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function () use ($shopId, $categoryId) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF));

            Csv::put($file, ['SKU', 'Produit', 'Boutique', 'Catégorie', 'Stock', 'Prix Achat', 'Prix Normal', 'Valeur Stock']);

            // Mêmes filtres que l'écran du rapport
            Product::withoutGlobalScope('shop')
                ->with(['category' => fn($q) => $q->withoutGlobalScopes(), 'shop'])
                ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
                ->when($categoryId, fn($q) => $q->where('category_id', $categoryId))
                ->lazyById()->each(function ($product) use ($file) {
                Csv::put($file, [
                    $product->sku,
                    $product->name,
                    $product->shop->name ?? '',
                    $product->category->name ?? '',
                    $product->quantity_in_stock,
                    $product->purchase_price,
                    $product->normal_price,
                    $product->quantity_in_stock * $product->purchase_price,
                ]);
            });

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    protected function exportSav(string $startDate, string $endDate)
    {
        $filename = 'sav_audit_' . $startDate . '_' . $endDate . '.csv';
        $headers  = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function () use ($startDate, $endDate) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF));

            Csv::put($file, [
                'N° Ticket', 'Date Création', 'Date Résolution', 'Type', 'Statut', 'Priorité',
                'Client', 'Téléphone Client', 'Produit', 'N° Vente Liée', 'Date Vente',
                'Vendeur Vente', 'Créé Par', 'Assigné À', 'Problème Signalé', 'Résolution',
                'Montant Remboursé', 'Délai Résolution (h)', 'Même Employé Vente/SAV',
            ]);

            SavTicket::with(['customer', 'sale.user', 'product', 'creator', 'assignedUser'])
                ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59'])
                ->lazyById()
                ->each(function ($ticket) use ($file) {
                    $sameEmployee    = $ticket->sale && $ticket->sale->user_id === $ticket->created_by ? 'OUI' : 'NON';
                    $resolutionDelay = $ticket->resolved_at
                        ? $ticket->created_at->diffInHours($ticket->resolved_at)
                        : '';

                    Csv::put($file, [
                        $ticket->ticket_number,
                        $ticket->created_at->format('d/m/Y H:i'),
                        $ticket->resolved_at ? $ticket->resolved_at->format('d/m/Y H:i') : '',
                        $ticket->type_name,
                        $ticket->status_name,
                        $ticket->priority_name,
                        $ticket->customer->full_name ?? 'N/A',
                        $ticket->customer->phone ?? '',
                        $ticket->product->name ?? $ticket->product_name ?? 'N/A',
                        $ticket->sale->invoice_number ?? '',
                        $ticket->sale ? $ticket->sale->created_at->format('d/m/Y H:i') : '',
                        $ticket->sale->user->name ?? '',
                        $ticket->creator->name ?? '',
                        $ticket->assignedUser->name ?? '',
                        $ticket->issue_description,
                        $ticket->resolution_notes ?? '',
                        $ticket->refund_amount ?? 0,
                        $resolutionDelay,
                        $sameEmployee,
                    ]);
                });

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    // ─────────────────────────────────────────────────────────
    //  Relevé de créance revendeur
    // ─────────────────────────────────────────────────────────

    public function resellerStatement(Request $request, Reseller $reseller)
    {
        $startDate = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate   = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId    = $request->get('shop_id') ? (int) $request->get('shop_id') : null;
        $shops     = Shop::active()->orderBy('name')->get();

        $salesQuery = Sale::withoutGlobalScope('shop')
            ->with(['items.product', 'shop', 'user'])
            ->where('reseller_id', $reseller->id)
            ->whereIn('payment_status', ['credit', 'partial'])
            ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59']);
        if ($shopId) $salesQuery->where('shop_id', $shopId);

        $sales = $salesQuery->orderBy('created_at')->get();

        $payments = ResellerPayment::where('reseller_id', $reseller->id)
            ->with(['user', 'sale'])
            ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59'])
            ->orderBy('created_at')->get();

        $totalAmount         = $sales->sum('total_amount');
        $totalDiscount       = $sales->sum('discount_amount');
        $totalPaid           = $sales->sum('amount_paid');
        $totalOutstanding    = $sales->sum('amount_due');
        $totalPaymentsAmount = $payments->whereNull('cancelled_at')->sum('amount'); // paiements annulés hors total

        return view('admin.customers.statement', compact(
            'reseller', 'sales', 'payments',
            'startDate', 'endDate', 'shops', 'shopId',
            'totalAmount', 'totalPaid', 'totalOutstanding', 'totalDiscount',
            'totalPaymentsAmount'
        ));
    }

    public function resellerStatementPdf(Request $request, Reseller $reseller)
    {
        $startDate = $request->get('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate   = $request->get('end_date', Carbon::now()->format('Y-m-d'));
        $shopId    = $request->get('shop_id') ? (int) $request->get('shop_id') : null;

        $salesQuery = Sale::withoutGlobalScope('shop')
            ->with(['items.product', 'shop', 'user'])
            ->where('reseller_id', $reseller->id)
            ->whereIn('payment_status', ['credit', 'partial'])
            ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59']);
        if ($shopId) $salesQuery->where('shop_id', $shopId);

        $sales = $salesQuery->orderBy('created_at')->get();

        $payments = ResellerPayment::where('reseller_id', $reseller->id)
            ->with(['user'])
            ->whereBetween('created_at', [$startDate, $endDate . ' 23:59:59'])
            ->orderBy('created_at')->get();

        $totalAmount         = $sales->sum('total_amount');
        $totalDiscount       = $sales->sum('discount_amount');
        $totalPaid           = $sales->sum('amount_paid');
        $totalOutstanding    = $sales->sum('amount_due');
        $totalPaymentsAmount = $payments->whereNull('cancelled_at')->sum('amount'); // paiements annulés hors total

        $companyName    = \App\Models\Setting::get('company_name', 'EGREGORE BUSINESS');
        $companyAddress = \App\Models\Setting::get('company_address', '');
        $companyPhone   = \App\Models\Setting::get('company_phone', '');

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.customers.statement-pdf', compact(
            'reseller', 'sales', 'payments',
            'startDate', 'endDate', 'shopId',
            'totalAmount', 'totalPaid', 'totalOutstanding', 'totalDiscount',
            'totalPaymentsAmount',
            'companyName', 'companyAddress', 'companyPhone'
        ))->setPaper('a4', 'portrait');

        $filename = 'releve-creance-' . strtolower(str_replace(' ', '-', $reseller->company_name)) . '-' . $endDate . '.pdf';
        return $pdf->download($filename);
    }
}
