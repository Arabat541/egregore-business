<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Expense;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\User;

final class CashierDashboardService
{
    /**
     * Retourne les KPIs du jour pour la caissière connectée.
     *
     * @return array<string,mixed>
     */
    public function getStats(User $user): array
    {
        // Hors ventes de pièces de réparation : leur CA vient de repairs.parts_cost
        $todaySales = Sale::where('user_id', $user->id)->today()
            ->where('payment_status', '!=', 'cancelled')
            ->where('is_repair_parts', false)
            ->get();

        $stats = [
            'today_sales_count'          => $todaySales->count(),
            'today_sales_amount'         => (float) $todaySales->sum('total_amount'),
            // Par moyen de paiement : l'argent réellement reçu (amount_paid), pas le total
            // facturé — une vente à crédit de 50 000 réglée 10 000 en espèces ne met que
            // 10 000 dans le tiroir. La tuile « Crédit » montre ce qui reste dû.
            'today_cash_sales'           => (float) $todaySales->where('payment_method', 'cash')->sum('amount_paid'),
            'today_mobile_money_sales'   => (float) $todaySales->where('payment_method', 'mobile_money')->sum('amount_paid'),
            'today_card_sales'           => (float) $todaySales->where('payment_method', 'card')->sum('amount_paid'),
            'today_credit_sales'         => (float) $todaySales->where('payment_status', 'credit')->sum('amount_due'),
        ];

        $expenseQuery = Expense::where('shop_id', $user->shop_id)->today();
        $stats['today_expenses_count']   = (clone $expenseQuery)->approved()->count();
        $stats['today_expenses_amount']  = (float) (clone $expenseQuery)->approved()->sum('amount');
        $stats['today_pending_expenses'] = (clone $expenseQuery)->pending()->count();

        // Fiches enregistrées aujourd'hui par la caissière : un nombre, pas un chiffre d'affaires.
        $stats['today_repairs_count'] = Repair::where('created_by', $user->id)->today()
            ->where('status', '!=', Repair::STATUS_CANCELLED)->count();

        // CA réparations = réparations LIVRÉES aujourd'hui dans la boutique (même règle que les
        // rapports). Aucune colonne ne dit qui a livré : on compte toute la boutique.
        $delivered = Repair::withoutGlobalScope('shop')->where('shop_id', $user->shop_id)
            ->where('status', Repair::STATUS_DELIVERED)->whereDate('delivered_at', today())->get(['labor_cost', 'parts_cost']);
        $stats['today_repairs_delivered_count'] = $delivered->count();
        $stats['today_repairs_labor']           = (float) $delivered->sum('labor_cost');
        $stats['today_repairs_parts']           = (float) $delivered->sum('parts_cost');
        $stats['today_repairs_with_parts']      = $delivered->where('parts_cost', '>', 0)->count();

        // Pièces → CA ventes ; main d'œuvre → CA réparations
        $stats['today_repairs_amount'] = $stats['today_repairs_labor'];
        $stats['today_sales_amount']  += $stats['today_repairs_parts'];
        $stats['today_total_ca']       = $stats['today_sales_amount'] + $stats['today_repairs_amount'];

        return $stats;
    }
}
