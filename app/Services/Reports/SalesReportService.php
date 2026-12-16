<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\Repair;
use App\Models\Sale;
use App\Models\SaleItem;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class SalesReportService
{
    // ──────────────────────────────────────────────────────────────
    //  Query builder partagé
    // ──────────────────────────────────────────────────────────────

    /** Ventes comptées dans le rapport (et son export CSV) : annulées et ventes « pièces » exclues. */
    public function baseQuery(
        string $start,
        string $end,
        ?int $shopId,
        ?int $customerId  = null,
        ?int $categoryId  = null,
        ?int $productId   = null,
        ?int $resellerId  = null,
    ): Builder {
        // Les ventes is_repair_parts sont exclues partout : le CA « pièces »
        // vient de repairs.parts_cost (sinon double comptage).
        $q = Sale::withoutGlobalScope('shop')
            ->where('payment_status', '!=', 'cancelled')
            ->where('is_repair_parts', false)
            ->whereBetween('created_at', [$start, $end . ' 23:59:59']);

        if ($shopId)    $q->where('shop_id', $shopId);
        if ($customerId) $q->where('customer_id', $customerId);
        if ($resellerId) $q->where('reseller_id', $resellerId);
        if ($categoryId) $q->whereHas('items.product', fn($sq) => $sq->where('category_id', $categoryId));
        if ($productId)  $q->whereHas('items', fn($sq) => $sq->where('product_id', $productId));

        return $q;
    }

    /**
     * Achats du client ou du revendeur choisi, du plus récent au plus ancien.
     * Vide quand aucun client n'est choisi.
     *
     * @return \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model> des Sale
     */
    public function getClientPurchases(
        string $start,
        string $end,
        ?int $shopId,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        ?int $resellerId = null,
    ): \Illuminate\Support\Collection {
        if (!$customerId && !$resellerId) {
            return collect();
        }

        return $this->baseQuery($start, $end, $shopId, $customerId, $categoryId, $productId, $resellerId)
            ->with(['shop:id,name', 'items.product:id,name'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get();
    }

    /**
     * Les pièces des réparations ne sont rattachées ni à un revendeur, ni à une catégorie,
     * ni à un produit : on ne les ajoute que quand aucun de ces filtres n'est actif.
     */
    private function includesRepairParts(?int $customerId, ?int $categoryId, ?int $productId, ?int $resellerId): bool
    {
        return !$customerId && !$categoryId && !$productId && !$resellerId;
    }

    // ──────────────────────────────────────────────────────────────
    //  KPIs
    // ──────────────────────────────────────────────────────────────

    /** @return array{totalSales:int,totalRevenue:float,salesOnlyRevenue:float,totalPaid:float,totalCredit:float,totalDiscount:float} */
    public function getKpis(
        string $start,
        string $end,
        ?int $shopId,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        ?int $resellerId = null,
    ): array {
        $q = $this->baseQuery($start, $end, $shopId, $customerId, $categoryId, $productId, $resellerId);

        $salesOnlyRevenue = (float) (clone $q)->sum('total_amount');
        $totalPaid        = (clone $q)->sum('amount_paid');

        $withParts = $this->includesRepairParts($customerId, $categoryId, $productId, $resellerId);

        // Ajouter les pièces réparations au CA (workflow caissier)
        $repairParts  = $withParts ? $this->repairPartsRevenue($start, $end, $shopId) : 0.0;
        $totalRevenue = $salesOnlyRevenue + $repairParts;

        // Encaissé réel sur les pièces : amount_paid des ventes is_repair_parts
        // (soldées à la livraison), pas le parts_cost théorique.
        $partsSalesPaid = $withParts ? (float) Sale::withoutGlobalScope('shop')
            ->where('payment_status', '!=', 'cancelled')
            ->where('is_repair_parts', true)
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->when($shopId, fn($sq) => $sq->where('shop_id', $shopId))
            ->sum('amount_paid') : 0.0;
        $totalPaid = (float) $totalPaid + $partsSalesPaid;

        // Créances en cours (toutes dates) : ce qui reste dû sur les ventes à crédit,
        // dans la boutique choisie et pour le client choisi.
        $totalCredit = (float) Sale::withoutGlobalScope('shop')
            ->where('payment_status', 'credit')
            ->when($shopId, fn($sq) => $sq->where('shop_id', $shopId))
            ->when($customerId, fn($sq) => $sq->where('customer_id', $customerId))
            ->when($resellerId, fn($sq) => $sq->where('reseller_id', $resellerId))
            ->sum('amount_due');

        $globalDiscount = (float) (clone $q)->sum('discount_amount');
        $itemDiscount   = (float) SaleItem::whereIn('sale_id', (clone $q)->select('id'))->sum('discount');

        return [
            'totalSales'       => (clone $q)->count(),
            'totalRevenue'     => $totalRevenue,
            'salesOnlyRevenue' => $salesOnlyRevenue,
            'totalPaid'        => $totalPaid,
            'totalCredit'      => $totalCredit,
            'totalDiscount'    => $globalDiscount + $itemDiscount,
        ];
    }

    // ──────────────────────────────────────────────────────────────
    //  Évolution par jour (+ pièces réparation)
    // ──────────────────────────────────────────────────────────────

    public function getByDay(
        string $start,
        string $end,
        ?int $shopId,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        ?int $resellerId = null,
    ): Collection {
        $q = $this->baseQuery($start, $end, $shopId, $customerId, $categoryId, $productId, $resellerId);

        $salesByDay = (clone $q)
            ->select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('COUNT(*) as count'),
                DB::raw('SUM(total_amount) as total'),
            )
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        if (!$this->includesRepairParts($customerId, $categoryId, $productId, $resellerId)) {
            return $salesByDay;
        }

        // Ajouter pièces réparation (par jour)
        $repairPartsBase = Repair::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->where('parts_cost', '>', 0)
            ->where('status', '!=', Repair::STATUS_CANCELLED);
        if ($shopId) $repairPartsBase->where('shop_id', $shopId);

        $repairsByDay = (clone $repairPartsBase)
            ->select(DB::raw('DATE(created_at) as date'), DB::raw('COUNT(*) as count'), DB::raw('SUM(parts_cost) as total'))
            ->groupBy('date')->orderBy('date')->get();

        foreach ($repairsByDay as $rbd) {
            $found = $salesByDay->first(fn($d) => $d->date === $rbd->date);
            if ($found) {
                $found->total += $rbd->total;
                $found->count += $rbd->count;
            } else {
                $salesByDay->push($rbd);
            }
        }

        return $salesByDay->sortBy('date')->values();
    }

    // ──────────────────────────────────────────────────────────────
    //  Répartitions
    // ──────────────────────────────────────────────────────────────

    public function getByPayment(
        string $start,
        string $end,
        ?int $shopId,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        ?int $resellerId = null,
    ): Collection {
        $q = $this->baseQuery($start, $end, $shopId, $customerId, $categoryId, $productId, $resellerId);

        $byPayment = (clone $q)
            ->select('payment_method', DB::raw('COUNT(*) as count'), DB::raw('SUM(total_amount) as total'))
            ->groupBy('payment_method')
            ->get();

        if (!$this->includesRepairParts($customerId, $categoryId, $productId, $resellerId)) {
            return $byPayment;
        }

        // Ajouter pièces réparation aux modes de paiement
        $repairsBase = Repair::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->where('parts_cost', '>', 0)
            ->where('status', '!=', Repair::STATUS_CANCELLED);
        if ($shopId) $repairsBase->where('shop_id', $shopId);

        $repairsByPayment = (clone $repairsBase)
            ->select('payment_method', DB::raw('SUM(parts_cost) as total'), DB::raw('COUNT(*) as count'))
            ->groupBy('payment_method')->get();

        foreach ($repairsByPayment as $rbp) {
            $found = $byPayment->first(fn($p) => $p->payment_method === $rbp->payment_method);
            if ($found) {
                $found->total += $rbp->total;
                $found->count += $rbp->count;
            } else {
                $byPayment->push((object) ['payment_method' => $rbp->payment_method, 'count' => $rbp->count, 'total' => $rbp->total]);
            }
        }

        return $byPayment;
    }

    public function getByClientType(
        string $start,
        string $end,
        ?int $shopId,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        ?int $resellerId = null,
    ): Collection {
        $q = $this->baseQuery($start, $end, $shopId, $customerId, $categoryId, $productId, $resellerId);

        $byType = (clone $q)
            ->select('client_type', DB::raw('COUNT(*) as count'), DB::raw('SUM(total_amount) as total'))
            ->groupBy('client_type')
            ->get();

        if (!$this->includesRepairParts($customerId, $categoryId, $productId, $resellerId)) {
            return $byType;
        }

        // Les pièces réparation appartiennent toujours au type 'customer'
        $repairsBase = Repair::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->where('parts_cost', '>', 0)
            ->where('status', '!=', Repair::STATUS_CANCELLED);
        if ($shopId) $repairsBase->where('shop_id', $shopId);

        $partsTotal = (clone $repairsBase)->sum('parts_cost');
        $partsCount = (clone $repairsBase)->count();

        $customerRow = $byType->first(fn($r) => $r->client_type === 'customer');
        if ($customerRow) {
            $customerRow->total += $partsTotal;
            $customerRow->count += $partsCount;
        } elseif ($partsTotal > 0) {
            $byType->push((object) ['client_type' => 'customer', 'count' => $partsCount, 'total' => $partsTotal]);
        }

        return $byType;
    }

    public function getByUser(
        string $start,
        string $end,
        ?int $shopId,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        ?int $resellerId = null,
    ): Collection {
        $q = $this->baseQuery($start, $end, $shopId, $customerId, $categoryId, $productId, $resellerId);

        $byUser = $q->with('user')
            ->select('user_id', DB::raw('COUNT(*) as count'), DB::raw('SUM(total_amount) as total'))
            ->groupBy('user_id')
            ->get();

        if (!$this->includesRepairParts($customerId, $categoryId, $productId, $resellerId)) {
            return $byUser;
        }

        // Ajouter pièces réparation par créateur
        $repairsBase = Repair::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->where('parts_cost', '>', 0)
            ->where('status', '!=', Repair::STATUS_CANCELLED);
        if ($shopId) $repairsBase->where('shop_id', $shopId);

        $repairsByCreator = (clone $repairsBase)->with('creator')
            ->select('created_by', DB::raw('SUM(parts_cost) as total'), DB::raw('COUNT(*) as count'))
            ->groupBy('created_by')->get();

        foreach ($repairsByCreator as $rbc) {
            $found = $byUser->first(fn($u) => $u->user_id === $rbc->created_by);
            if ($found) {
                $found->total += $rbc->total;
                $found->count += $rbc->count;
            } else {
                $byUser->push((object) ['user_id' => $rbc->created_by, 'user' => $rbc->creator, 'count' => $rbc->count, 'total' => $rbc->total]);
            }
        }

        return $byUser;
    }

    // ──────────────────────────────────────────────────────────────
    //  Top produits / clients / revendeurs
    // ──────────────────────────────────────────────────────────────

    public function getTopProducts(
        string $start,
        string $end,
        ?int $shopId,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        int $limit = 10,
        ?int $resellerId = null,
        string $orderBy = 'total_qty', // ou 'total_revenue'
    ): Collection {
        // JOIN avec sales pour pondérer le CA par article selon la remise globale :
        // total_revenue = SUM(item.total_price × sale.total_amount / NULLIF(sale.subtotal, 0))
        return SaleItem::join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sales.payment_status', '!=', 'cancelled')
            ->whereBetween('sales.created_at', [$start, $end . ' 23:59:59'])
            ->when($shopId,     fn($q) => $q->where('sales.shop_id', $shopId))
            ->when($customerId, fn($q) => $q->where('sales.customer_id', $customerId))
            ->when($resellerId, fn($q) => $q->where('sales.reseller_id', $resellerId))
            ->when($categoryId, fn($q) => $q->whereHas('product', fn($sq) => $sq->where('category_id', $categoryId)))
            ->when($productId,  fn($q) => $q->where('sale_items.product_id', $productId))
            ->with('product')
            ->select(
                'sale_items.product_id',
                DB::raw('SUM(sale_items.quantity) as total_qty'),
                DB::raw('SUM(sale_items.total_price * sales.total_amount / NULLIF(sales.subtotal, 0)) as total_revenue'),
            )
            ->groupBy('sale_items.product_id')
            ->orderByDesc($orderBy === 'total_revenue' ? 'total_revenue' : 'total_qty')
            ->limit($limit)
            ->get();
    }

    public function getTopCustomers(
        string $start,
        string $end,
        ?int $shopId,
        int $limit = 10,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        ?int $resellerId = null,
    ): Collection {
        $q = $this->baseQuery($start, $end, $shopId, $customerId, $categoryId, $productId, $resellerId);

        return $q->whereNotNull('customer_id')
            ->with(['customer' => fn($cq) => $cq->withoutGlobalScope('shop')])
            ->select('customer_id', DB::raw('COUNT(*) as count'), DB::raw('SUM(total_amount) as total'))
            ->groupBy('customer_id')
            ->orderByDesc('total')
            ->limit($limit)
            ->get();
    }

    public function getTopResellers(
        string $start,
        string $end,
        ?int $shopId,
        int $limit = 10,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        ?int $resellerId = null,
    ): Collection {
        $q = $this->baseQuery($start, $end, $shopId, $customerId, $categoryId, $productId, $resellerId);

        return $q->whereNotNull('reseller_id')
            ->with('reseller')
            ->select('reseller_id', DB::raw('COUNT(*) as count'), DB::raw('SUM(total_amount) as total'))
            ->groupBy('reseller_id')
            ->orderByDesc('total')
            ->limit($limit)
            ->get();
    }

    // ──────────────────────────────────────────────────────────────
    //  Comparaisons temporelles
    // ──────────────────────────────────────────────────────────────

    /** @return array{previousRevenue:float,previousSales:int,revenueGrowth:float} */
    public function getPreviousPeriod(
        string $start,
        string $end,
        ?int $shopId,
        float $totalRevenue,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        ?int $resellerId = null,
    ): array {
        $daysDiff      = Carbon::parse($start)->diffInDays(Carbon::parse($end)) + 1;
        $previousStart = Carbon::parse($start)->subDays($daysDiff)->format('Y-m-d');
        $previousEnd   = Carbon::parse($start)->subDay()->format('Y-m-d');

        // Même périmètre que totalRevenue : mêmes filtres, pièces seulement sans filtre
        $q = $this->baseQuery($previousStart, $previousEnd, $shopId, $customerId, $categoryId, $productId, $resellerId);

        $previousRevenue = (float) (clone $q)->sum('total_amount')
            + ($this->includesRepairParts($customerId, $categoryId, $productId, $resellerId)
                ? $this->repairPartsRevenue($previousStart, $previousEnd, $shopId) : 0.0);
        $previousSales   = (clone $q)->count();
        $revenueGrowth   = $previousRevenue > 0
            ? round((($totalRevenue - $previousRevenue) / $previousRevenue) * 100, 1)
            : 0;

        return compact('previousRevenue', 'previousSales', 'revenueGrowth');
    }

    /** @return array{n1Revenue:float,n1Sales:int,n1Growth:float|null} */
    public function getN1(
        string $start,
        string $end,
        ?int $shopId,
        float $totalRevenue,
        ?int $customerId = null,
        ?int $categoryId = null,
        ?int $productId  = null,
        ?int $resellerId = null,
    ): array {
        $n1Start = Carbon::parse($start)->subYear()->format('Y-m-d');
        $n1End   = Carbon::parse($end)->subYear()->format('Y-m-d');

        // Même périmètre que totalRevenue : mêmes filtres, pièces seulement sans filtre
        $q = $this->baseQuery($n1Start, $n1End, $shopId, $customerId, $categoryId, $productId, $resellerId);

        $n1Revenue = (float) (clone $q)->sum('total_amount')
            + ($this->includesRepairParts($customerId, $categoryId, $productId, $resellerId)
                ? $this->repairPartsRevenue($n1Start, $n1End, $shopId) : 0.0);
        $n1Sales   = (clone $q)->count();
        $n1Growth  = $n1Revenue > 0
            ? round((($totalRevenue - $n1Revenue) / $n1Revenue) * 100, 1)
            : null;

        return compact('n1Revenue', 'n1Sales', 'n1Growth');
    }

    private function repairPartsRevenue(string $start, string $end, ?int $shopId): float
    {
        return (float) Repair::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->where('status', '!=', Repair::STATUS_CANCELLED)
            ->when($shopId, fn($r) => $r->where('shop_id', $shopId))
            ->sum('parts_cost');
    }
}
