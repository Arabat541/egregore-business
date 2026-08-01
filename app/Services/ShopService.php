<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashRegister;
use App\Models\SavTicket;
use App\Models\Shop;
use Illuminate\Support\Str;

final class ShopService
{
    public function generateCode(string $name): string
    {
        $base    = strtoupper(Str::substr(Str::slug($name, ''), 0, 3));
        $counter = 1;
        $code    = $base . $counter;

        while (Shop::where('code', $code)->exists()) {
            $counter++;
            $code = $base . $counter;
        }

        return $code;
    }

    /**
     * @return array{register: ?CashRegister, today_sales: float, today_repairs: float, today_ca: float}
     */
    public function getTodayCashSnapshot(Shop $shop): array
    {
        $openRegister = CashRegister::where('shop_id', $shop->id)
            ->where('status', 'open')
            ->with(['user', 'transactions'])
            ->first();

        $todaySales   = $this->todaySalesRevenue($shop);
        $todayRepairs = $this->todayRepairsRevenue($shop);

        return [
            'register'      => $openRegister,
            'today_sales'   => $todaySales,
            'today_repairs' => $todayRepairs,
            'today_ca'      => $todaySales + $todayRepairs,
        ];
    }

    /**
     * Bénéfice du jour = CA (ventes + réparations) - (coût d'achat + dépenses + SAV produit).
     * Même définition que index()->today_ca pour la partie CA — un seul endroit
     * calcule désormais "CA ventes du jour" et "CA réparations du jour".
     *
     * @return array{revenue: float, profit: float, pending_repairs: int}
     */
    public function getTodayProfitBreakdown(Shop $shop): array
    {
        $salesRevenue   = $this->todaySalesRevenue($shop);
        $repairsRevenue = $this->todayRepairsRevenue($shop);

        $todaySales = $shop->sales()
            ->whereDate('created_at', today())
            ->where('payment_status', '!=', 'cancelled')
            ->with('items.product')
            ->get();

        $purchaseCost = $todaySales->sum(fn($sale) => $sale->items->sum(
            fn($item) => ($item->product->purchase_price ?? 0) * $item->quantity
        ));

        $todayExpenses = $shop->expenses()
            ->whereDate('expense_date', today())
            ->where('status', 'approved')
            ->sum('amount');

        $todaySavCost = SavTicket::where('shop_id', $shop->id)
            ->whereDate('created_at', today())
            ->where('type', '!=', 'repair_warranty')
            ->whereIn('status', ['resolved', 'closed'])
            ->sum('refund_amount');

        $pendingRepairs = $shop->repairs()
            ->whereNotIn('status', ['delivered', 'cancelled'])
            ->count();

        return [
            'revenue'         => $salesRevenue + $repairsRevenue,
            'profit'          => ($salesRevenue - ($purchaseCost + $todayExpenses + $todaySavCost)) + $repairsRevenue,
            'pending_repairs' => $pendingRepairs,
        ];
    }

    private function todaySalesRevenue(Shop $shop): float
    {
        return (float) $shop->sales()
            ->whereDate('created_at', today())
            ->where('payment_status', '!=', 'cancelled')
            ->sum('total_amount');
    }

    private function todayRepairsRevenue(Shop $shop): float
    {
        return (float) ($shop->repairs()
            ->whereDate('created_at', today())
            ->selectRaw('COALESCE(SUM(labor_cost), 0) + COALESCE(SUM(parts_cost), 0) as total')
            ->value('total') ?? 0);
    }
}
