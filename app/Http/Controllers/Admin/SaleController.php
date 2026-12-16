<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductReturn;
use App\Models\ResellerPayment;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use App\Models\SavTicket;

/** Détail d'une vente pour l'admin, en lecture seule. */
class SaleController extends Controller
{
    public function show(Sale $sale)
    {
        $sale->load(['shop', 'user', 'customer', 'reseller', 'repair', 'items.product']);

        // Coût d'achat figé à la vente, même calcul que le tableau de bord
        $purchaseCost = (float) $sale->items()->sum(DB::raw('quantity * purchase_cost'));
        $margin       = (float) $sale->total_amount - $purchaseCost;

        // Paiements revendeur : rattachés à la facture, ou paiement global dont une part
        // (allocations) est allée à cette facture.
        // shortcut: filtre en PHP sur les paiements du revendeur (quelques centaines au plus) ;
        // les anciens paiements sans facture ni allocations ne peuvent pas être rattachés.
        $payments = collect();
        if ($sale->reseller_id) {
            $payments = ResellerPayment::query()
                ->where('reseller_id', $sale->reseller_id)
                ->where(fn($q) => $q->where('sale_id', $sale->id)->orWhereNotNull('allocations'))
                ->with('user')
                ->orderBy('created_at')
                ->get()
                ->map(fn(ResellerPayment $p) => [
                    'payment' => $p,
                    'amount'  => (int) $p->sale_id === $sale->id
                        ? (float) $p->amount
                        : (float) ($p->allocations[$sale->id] ?? 0),
                ])
                ->filter(fn(array $row) => $row['amount'] > 0)
                ->values();
        }

        $returns = ProductReturn::query()
            ->where('sale_id', $sale->id)->with(['product', 'user'])->orderBy('created_at')->get();

        $savTickets = SavTicket::query()
            ->where('sale_id', $sale->id)->orderBy('created_at')->get();

        return view('admin.sales.show', compact('sale', 'purchaseCost', 'margin', 'payments', 'returns', 'savTickets'));
    }
}
