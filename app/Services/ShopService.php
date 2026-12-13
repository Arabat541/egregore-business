<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashRegister;
use App\Models\SavTicket;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;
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

    /** Tables où une boutique laisse une trace : une boutique qui en a ne se supprime pas. */
    private const HISTORY_COLUMNS = [
        ['products', 'shop_id'], ['sales', 'shop_id'], ['repairs', 'shop_id'], ['cash_registers', 'shop_id'],
        ['sav_tickets', 'shop_id'], ['stock_movements', 'shop_id'], ['expenses', 'shop_id'], ['inventories', 'shop_id'],
        ['pending_sales', 'shop_id'], ['online_orders', 'shop_id'], ['product_returns', 'shop_id'],
        ['reseller_payments', 'shop_id'], ['supplier_orders', 'shop_id'],
        ['stock_transfers', 'from_shop_id'], ['stock_transfers', 'to_shop_id'],
    ];

    public function hasHistory(Shop $shop): bool
    {
        foreach (self::HISTORY_COLUMNS as [$table, $column]) {
            if (DB::table($table)->where($column, $shop->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Raison pour laquelle la boutique ne peut pas être désactivée, ou null.
     * Désactivée, elle disparaît des rapports et du tableau de bord : ses employés
     * ne doivent donc plus pouvoir y vendre.
     */
    public function deactivationBlocker(Shop $shop): ?string
    {
        $open = CashRegister::where('shop_id', $shop->id)->where('status', 'open')->count();
        if ($open > 0) {
            return "{$shop->name} a encore {$open} caisse(s) ouverte(s) : faites-les fermer avant de désactiver la boutique.";
        }

        $staff = $shop->users()->where('is_active', true)->count();
        if ($staff > 0) {
            return "{$shop->name} a encore {$staff} employé(s) actif(s) : déplacez-les vers une autre boutique ou désactivez leur compte avant de désactiver la boutique.";
        }

        return null;
    }

    /**
     * @return array{registers: \Illuminate\Support\Collection<int, CashRegister>, today_sales: float, today_repairs: float, today_ca: float}
     */
    public function getTodayCashSnapshot(Shop $shop): array
    {
        $openRegisters = CashRegister::where('shop_id', $shop->id)
            ->where('status', 'open')
            ->with(['user', 'transactions'])
            ->orderBy('opened_at')
            ->get();

        $todaySales   = $this->todaySalesRevenue($shop);
        $todayRepairs = $this->todayRepairsRevenue($shop);

        return [
            'registers'     => $openRegisters,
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
            'sales_today'     => $todaySales->count(),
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
