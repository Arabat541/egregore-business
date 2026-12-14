<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\PurchasePriceHistory;
use App\Models\Sale;
use App\Models\StockMovement;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Évolution du stock mois par mois, reconstruite depuis les mouvements de stock :
 * stock d'un produit à une date = quantity_after de son dernier mouvement avant cette date
 * (0 avant sa création et après sa suppression), valorisé au prix d'achat en vigueur
 * (purchase_price_histories).
 *
 * shortcut: tous les mouvements des produits filtrés sont lus en tableaux simples (~10 000 fin
 * 2026, +1 500 par mois) puis parcourus par dichotomie ; à passer en requêtes agrégées si la
 * page dépasse quelques secondes.
 */
final class StockEvolutionService
{
    /** Avant cette date, les prix viennent de la reprise : valeurs marquées estimées. */
    public const LIVE_HISTORY_SINCE = '2026-12-15';

    /** Un produit qui existe depuis peu compte au moins un mois, pour ne pas gonfler son rythme de vente. */
    private const MIN_COVERED_MONTHS = 1.0;

    /** @var array<string, array> données chargées, par filtre */
    private array $cache = [];

    /** @return array<int, array{key:string,label:string,start:Carbon,end:Carbon}> */
    public function months(Carbon $from, Carbon $to): array
    {
        $now    = Carbon::now();
        $months = [];
        for ($m = $from->copy()->startOfMonth(); $m->lte($to->copy()->startOfMonth()) && $m->lte($now); $m->addMonth()) {
            $end      = $m->copy()->endOfMonth();
            $months[] = [
                'key'   => $m->format('Y-m'),
                'label' => $m->copy()->locale('fr')->translatedFormat('M Y'),
                'start' => $m->copy(),
                'end'   => $end->gt($now) ? $now->copy() : $end,
            ];
        }

        return $months;
    }

    /** @return array<int, array<string, mixed>> */
    public function monthly(?int $shopId, ?int $categoryId, Carbon $from, Carbon $to): array
    {
        $months = $this->months($from, $to);
        if ($months === []) {
            return [];
        }
        $data = $this->load($shopId, $categoryId, $months[0]['start']);
        $live = Carbon::parse(self::LIVE_HISTORY_SINCE)->getTimestamp();

        $rows = [];
        foreach ($months as $month) {
            $start = $month['start']->getTimestamp();
            $end   = $month['end']->getTimestamp();
            $row   = ['key' => $month['key'], 'label' => $month['label'], 'stock_qty' => 0, 'stock_value' => 0.0, 'estimated' => $end < $live]
                + $this->emptyFlows();

            foreach ($data['products'] as $product) {
                $id    = $product->id;
                $stock = $this->stockAt($product, $data['movements'][$id] ?? null, $end);
                if ($stock !== 0) {
                    [$price, $known] = $this->priceAt($product, $data['history'][$id] ?? null, $end);
                    $row['stock_qty']   += $stock;
                    $row['stock_value'] += $stock * $price;
                    $row['estimated']    = $row['estimated'] || ! $known;
                }
                $this->addFlows($row, $product, $data['movements'][$id] ?? null, $data['history'][$id] ?? null, $start, $end);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return Collection<int, object> */
    public function products(?int $shopId, ?int $categoryId, Carbon $from, Carbon $to): Collection
    {
        $months = $this->months($from, $to);
        if ($months === []) {
            return collect();
        }
        $start = $months[0]['start']->getTimestamp();
        $end   = end($months)['end']->getTimestamp();
        $data  = $this->load($shopId, $categoryId, $months[0]['start']);
        $live  = Carbon::parse(self::LIVE_HISTORY_SINCE)->getTimestamp();

        return $data['products']->map(function (Product $product) use ($data, $start, $end, $months, $live) {
            $mv    = $data['movements'][$product->id] ?? null;
            $hist  = $data['history'][$product->id] ?? null;
            $flows = $this->emptyFlows();
            $this->addFlows($flows, $product, $mv, $hist, $start, $end);

            $covered = max(self::MIN_COVERED_MONTHS, $this->coveredMonths($product, $months));
            $avg     = $flows['sales_qty'] > 0 ? $flows['sales_qty'] / $covered : 0.0;
            $current = (int) $product->quantity_in_stock;
            [$priceStart, $knownStart] = $this->priceAt($product, $hist, $start);
            [$priceEnd]                = $this->priceAt($product, $hist, $end);

            return (object) [
                'id'                => $product->id,
                'name'              => $product->name,
                'sku'               => $product->sku,
                'category'          => $product->category?->name,
                'is_active'         => (bool) $product->is_active && $product->deleted_at === null,
                'stock_start'       => $this->stockAt($product, $mv, $start - 1),
                'stock_end'         => $this->stockAt($product, $mv, $end),
                'current_stock'     => $current,
                'avg_monthly_sales' => round($avg, 2),
                'coverage_months'   => $avg > 0 ? round($current / $avg, 1) : null,
                'last_paid_price'   => $this->lastPaidPrice($mv, $end),
                'price_change_pct'  => $priceStart > 0 ? round(($priceEnd - $priceStart) / $priceStart * 100, 1) : null,
                'price_estimated'   => $start < $live || ! $knownStart,
            ];
        })
            ->sortBy(fn ($r) => [$r->is_active ? 0 : 1, $r->coverage_months === null ? 1 : 0, $r->coverage_months ?? 0, $r->name])
            ->values();
    }

    /** @return array{product: Product, months: array<int, array<string, mixed>>, history: Collection<int, PurchasePriceHistory>} */
    public function product(int $productId, Carbon $from, Carbon $to): array
    {
        $product = Product::withoutGlobalScopes()->withTrashed()->with('category')->findOrFail($productId);
        $mv      = $this->movementsOf([$productId])[$productId] ?? null;
        $hist    = $this->historyOf([$productId])[$productId] ?? null;
        $live    = Carbon::parse(self::LIVE_HISTORY_SINCE)->getTimestamp();

        $months = [];
        foreach ($this->months($from, $to) as $month) {
            $start = $month['start']->getTimestamp();
            $end   = $month['end']->getTimestamp();
            $flows = $this->emptyFlows();
            $this->addFlows($flows, $product, $mv, $hist, $start, $end);
            [$price, $known] = $this->priceAt($product, $hist, $end);

            $paidQty = 0;
            $paidSum = 0.0;
            foreach ($this->range($mv, $start, $end) as $i) {
                if ($this->family($mv['type'][$i], $mv['moveable'][$i]) === 'purchases' && $mv['unit_cost'][$i] !== null) {
                    $paidQty += $mv['qty'][$i];
                    $paidSum += $mv['qty'][$i] * $mv['unit_cost'][$i];
                }
            }

            $months[] = [
                'key'           => $month['key'],
                'label'         => $month['label'],
                'stock_qty'     => $this->stockAt($product, $mv, $end),
                'sales_qty'     => $flows['sales_qty'],
                'purchases_qty' => $flows['purchases_qty'],
                'paid_price'    => $paidQty > 0 ? round($paidSum / $paidQty, 2) : null,
                'price'         => $price,
                'estimated'     => $end < $live || ! $known,
            ];
        }

        $history = PurchasePriceHistory::with('user')->where('product_id', $productId)
            ->orderByDesc('changed_at')->orderByDesc('id')->get();

        return ['product' => $product, 'months' => $months, 'history' => $history];
    }

    // ──────────────────────────────────────────────────────────────

    /** @return array{products: Collection<int, Product>, movements: array, history: array} */
    private function load(?int $shopId, ?int $categoryId, Carbon $periodStart): array
    {
        $key = implode('|', [$shopId, $categoryId, $periodStart->getTimestamp()]);
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $products = Product::withoutGlobalScopes()->withTrashed()->with('category')
            ->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            // Un produit supprimé avant la période n'y a plus de stock.
            ->where(fn ($q) => $q->whereNull('deleted_at')->orWhere('deleted_at', '>=', $periodStart))
            ->orderBy('name')
            ->get();
        $ids = $products->pluck('id')->all();

        return $this->cache[$key] = [
            'products'  => $products,
            'movements' => $this->movementsOf($ids),
            'history'   => $this->historyOf($ids),
        ];
    }

    /** @return array<int, array<string, array>> mouvements par produit, en colonnes, dans l'ordre */
    private function movementsOf(array $productIds): array
    {
        $out = [];
        foreach (array_chunk($productIds, 500) as $chunk) {
            $rows = DB::table('stock_movements')->whereIn('product_id', $chunk)
                ->orderBy('product_id')->orderBy('created_at')->orderBy('id')
                ->get(['product_id', 'type', 'quantity', 'quantity_before', 'quantity_after', 'unit_cost', 'moveable_type', 'created_at']);
            foreach ($rows as $r) {
                $m = &$out[$r->product_id];
                $m['ts'][]        = Carbon::parse($r->created_at)->getTimestamp();
                $m['qty'][]       = (int) $r->quantity;
                $m['before'][]    = (int) $r->quantity_before;
                $m['after'][]     = (int) $r->quantity_after;
                $m['unit_cost'][] = $r->unit_cost !== null ? (float) $r->unit_cost : null;
                $m['type'][]      = $r->type;
                $m['moveable'][]  = $r->moveable_type;
                unset($m);
            }
        }

        return $out;
    }

    /** @return array<int, array{ts: int[], price: float[]}> */
    private function historyOf(array $productIds): array
    {
        $out = [];
        foreach (array_chunk($productIds, 500) as $chunk) {
            $rows = DB::table('purchase_price_histories')->whereIn('product_id', $chunk)
                ->orderBy('product_id')->orderBy('changed_at')->orderBy('id')
                ->get(['product_id', 'new_price', 'changed_at']);
            foreach ($rows as $r) {
                $out[$r->product_id]['ts'][]    = Carbon::parse($r->changed_at)->getTimestamp();
                $out[$r->product_id]['price'][] = (float) $r->new_price;
            }
        }

        return $out;
    }

    /** Index du dernier élément de $ts (trié) ≤ $t, ou -1. */
    private function lastAtOrBefore(array $ts, int $t): int
    {
        $lo = 0;
        $hi = count($ts) - 1;
        $found = -1;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($ts[$mid] <= $t) {
                $found = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }

        return $found;
    }

    /** @return int[] index des mouvements entre $start et $end inclus */
    private function range(?array $mv, int $start, int $end): array
    {
        if (! $mv) {
            return [];
        }
        $first = $this->lastAtOrBefore($mv['ts'], $start - 1) + 1;
        $last  = $this->lastAtOrBefore($mv['ts'], $end);

        return $last >= $first ? range($first, $last) : [];
    }

    private function stockAt(Product $product, ?array $mv, int $at): int
    {
        if ($product->created_at && $product->created_at->getTimestamp() > $at) {
            return 0;
        }
        if ($product->deleted_at && $product->deleted_at->getTimestamp() <= $at) {
            return 0;
        }
        if (! $mv) {
            return (int) $product->quantity_in_stock;
        }
        $i = $this->lastAtOrBefore($mv['ts'], $at);

        return $i >= 0 ? $mv['after'][$i] : $mv['before'][0];
    }

    /** @return array{0: float, 1: bool} prix en vigueur, et s'il est connu à cette date */
    private function priceAt(Product $product, ?array $hist, int $at): array
    {
        if (! $hist) {
            return [(float) ($product->purchase_price ?? 0), false];
        }
        $i = $this->lastAtOrBefore($hist['ts'], $at);

        return $i >= 0 ? [$hist['price'][$i], true] : [$hist['price'][0], false];
    }

    private function lastPaidPrice(?array $mv, int $end): ?float
    {
        if (! $mv) {
            return null;
        }
        for ($i = $this->lastAtOrBefore($mv['ts'], $end); $i >= 0; $i--) {
            if ($this->family($mv['type'][$i], $mv['moveable'][$i]) === 'purchases' && $mv['unit_cost'][$i] !== null) {
                return $mv['unit_cost'][$i];
            }
        }

        return null;
    }

    /** Mois (fractions comprises) pendant lesquels le produit existait dans la période, jusqu'à maintenant. */
    private function coveredMonths(Product $product, array $months): float
    {
        $from = $product->created_at?->getTimestamp() ?? 0;
        $to   = $product->deleted_at?->getTimestamp() ?? PHP_INT_MAX;
        $sum  = 0.0;
        foreach ($months as $m) {
            $mStart = $m['start']->getTimestamp();
            $mFull  = $m['start']->copy()->endOfMonth()->getTimestamp() - $mStart + 1;
            $a      = max($mStart, $from);
            $b      = min($m['end']->getTimestamp() + 1, $to);
            if ($b > $a) {
                $sum += ($b - $a) / $mFull;
            }
        }

        return $sum;
    }

    private function family(string $type, ?string $moveable): string
    {
        return match ($type) {
            StockMovement::TYPE_PURCHASE, StockMovement::TYPE_ENTRY => 'purchases',
            StockMovement::TYPE_SALE, StockMovement::TYPE_SALE_CANCEL, StockMovement::TYPE_RETURN => 'sales',
            StockMovement::TYPE_EXIT => in_array($moveable, [Sale::class, OnlineOrder::class], true) ? 'sales' : 'losses',
            StockMovement::TYPE_REPAIR_USAGE, StockMovement::TYPE_REPAIR_CANCEL => 'repairs',
            StockMovement::TYPE_TRANSFER_IN, StockMovement::TYPE_TRANSFER_OUT => 'transfers',
            default => 'losses',
        };
    }

    /** @return array{purchases_qty:int,purchases_amount:float,sales_qty:int,repairs_qty:int,transfers_qty:int,losses_qty:int} */
    private function emptyFlows(): array
    {
        return ['purchases_qty' => 0, 'purchases_amount' => 0.0, 'sales_qty' => 0, 'repairs_qty' => 0, 'transfers_qty' => 0, 'losses_qty' => 0];
    }

    /** Ajoute à $f les flux du produit entre $start et $end ; un achat sans prix est valorisé au prix en vigueur. */
    private function addFlows(array &$f, Product $product, ?array $mv, ?array $hist, int $start, int $end): void
    {
        foreach ($this->range($mv, $start, $end) as $i) {
            $q = $mv['qty'][$i];
            switch ($this->family($mv['type'][$i], $mv['moveable'][$i])) {
                case 'purchases':
                    $f['purchases_qty']    += $q;
                    $f['purchases_amount'] += $q * ($mv['unit_cost'][$i] ?? $this->priceAt($product, $hist, $mv['ts'][$i])[0]);
                    break;
                case 'sales':     $f['sales_qty'] -= $q; break;
                case 'repairs':   $f['repairs_qty'] -= $q; break;
                case 'transfers': $f['transfers_qty'] += $q; break;
                default:          $f['losses_qty'] += $q;
            }
        }
    }
}
