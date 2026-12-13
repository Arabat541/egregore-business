<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CashRegisterClosedException;
use App\Exceptions\OnlineOrder\OnlineOrderStatusLockedException;
use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class OnlineOrderService
{
    public function updateStatus(OnlineOrder $order, string $newStatus, ?int $userId): void
    {
        DB::transaction(function () use ($order, $newStatus, $userId): void {
            // Verrou + relecture : deux clics simultanés ne remettent pas le stock deux fois.
            OnlineOrder::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->first();
            $order->refresh();

            $this->applyStatus($order, $newStatus, $userId);
        });
    }

    private function applyStatus(OnlineOrder $order, string $newStatus, ?int $userId): void
    {
        $previousStatus = $order->status;

        if ($previousStatus === OnlineOrder::STATUS_CANCELLED) {
            if ($newStatus === OnlineOrder::STATUS_CANCELLED) {
                return; // déjà annulée : rien à faire
            }
            // Rouvrir une commande annulée ne retirait pas le stock, puis la réannuler
            // le rajoutait encore : chaque aller-retour créait du stock fantôme.
            throw OnlineOrderStatusLockedException::cancelled();
        }

        // Livrée = définitif : repasser « en attente » puis annuler remettrait en stock
        // des articles qui sont chez le client.
        if ($previousStatus === OnlineOrder::STATUS_DELIVERED) {
            if ($newStatus === OnlineOrder::STATUS_DELIVERED) {
                return;
            }
            throw OnlineOrderStatusLockedException::delivered();
        }

        // Commande payée = vente en caisse. Le remboursement passe par l'annulation de
        // cette vente (argent sorti de la caisse + stock remis) ; ensuite seulement
        // la commande peut être annulée, sans remettre le stock une seconde fois.
        $restock = true;
        if ($newStatus === OnlineOrder::STATUS_CANCELLED && $order->sale_id) {
            if ($order->sale?->payment_status !== 'cancelled') {
                throw OnlineOrderStatusLockedException::paid($order->sale?->invoice_number);
            }
            $restock = false;
        }

        $order->status = $newStatus;
        $order->processed_by = $userId;

        if ($newStatus === 'confirmed' && !$order->confirmed_at) {
            $order->confirmed_at = now();
        }
        if ($newStatus === 'shipped' && !$order->shipped_at) {
            $order->shipped_at = now();
        }
        if ($newStatus === 'delivered' && !$order->delivered_at) {
            $order->delivered_at = now();
        }

        // Retour en stock tracé, une seule fois (une commande annulée ne change plus de statut).
        if ($newStatus === OnlineOrder::STATUS_CANCELLED && $restock) {
            foreach ($order->items as $item) {
                $product = Product::withoutGlobalScopes()->find($item->product_id);
                if (!$product) {
                    continue;
                }
                $product->incrementStock((int) $item->quantity);
                $after = (int) $product->quantity_in_stock;

                StockMovement::create([
                    'shop_id'         => $order->shop_id,
                    'product_id'      => $product->id,
                    'user_id'         => $userId,
                    'type'            => StockMovement::TYPE_SALE_CANCEL,
                    'quantity'        => (int) $item->quantity,
                    'quantity_before' => $after - (int) $item->quantity,
                    'quantity_after'  => $after,
                    'moveable_type'   => OnlineOrder::class,
                    'moveable_id'     => $order->id,
                    'reason'          => "Annulation commande en ligne #{$order->order_number}",
                ]);
            }
        }

        $order->save();
    }

    /**
     * Passer une commande en « payée » crée la vente correspondante et fait entrer
     * l'argent dans la caisse ouverte choisie (caissière de la boutique de la commande).
     * Avant, rien n'était enregistré : l'argent des livraisons n'apparaissait nulle part.
     */
    public function updatePaymentStatus(OnlineOrder $order, string $paymentStatus, ?int $cashRegisterId, User $user): void
    {
        DB::transaction(function () use ($order, $paymentStatus, $cashRegisterId, $user): void {
            OnlineOrder::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->first();
            $order->refresh();

            if ($order->payment_status === $paymentStatus) {
                return;
            }

            if ($order->payment_status === 'paid') {
                throw OnlineOrderStatusLockedException::paid($order->sale?->invoice_number);
            }

            if ($paymentStatus !== 'paid') {
                $order->update(['payment_status' => $paymentStatus]); // aucun argent en jeu
                return;
            }

            if ($order->status === OnlineOrder::STATUS_CANCELLED) {
                throw OnlineOrderStatusLockedException::cancelled();
            }

            $register = CashRegister::withoutGlobalScopes()
                ->whereKey($cashRegisterId)
                ->where('shop_id', $order->shop_id)
                ->where('status', 'open')
                ->first();
            if (!$register) {
                throw new CashRegisterClosedException(
                    "Choisissez une caisse ouverte de la boutique {$order->shop?->name} : l'argent de la commande doit y entrer."
                );
            }

            $method = match ($order->payment_method) {
                'mobile_money'  => 'mobile_money',
                'bank_transfer' => 'bank_transfer',
                default         => 'cash',
            };
            $total = (float) $order->total_amount;

            // Pas de sortie de stock ici : elle a été faite au moment de la commande.
            $sale = Sale::create([
                'shop_id'         => $order->shop_id,
                'user_id'         => $register->user_id,
                'client_type'     => 'customer',
                'subtotal'        => $total,
                'discount_amount' => 0,
                'tax_amount'      => 0,
                'total_amount'    => $total,
                'amount_paid'     => $total,
                'amount_given'    => $total,
                'amount_due'      => 0,
                'payment_status'  => 'paid',
                'payment_method'  => $method,
                'notes'           => "Commande en ligne #{$order->order_number} — {$order->customer_name} ({$order->customer_phone})"
                    . ((float) $order->shipping_cost > 0 ? ' — dont livraison ' . number_format((float) $order->shipping_cost, 0, ',', ' ') . ' F' : '')
                    . " — encaissée par {$user->name}",
                'completed_at'    => now(),
            ]);

            foreach ($order->items as $item) {
                SaleItem::create([
                    'sale_id'     => $sale->id,
                    'product_id'  => $item->product_id,
                    'quantity'    => (int) $item->quantity,
                    'unit_price'  => (float) $item->unit_price,
                    'discount'    => 0,
                    'total_price' => (float) $item->total_price,
                ]);
            }

            $register->addTransaction(
                CashTransaction::TYPE_INCOME,
                CashTransaction::CATEGORY_SALE,
                $total,
                $method,
                $sale,
                "Commande en ligne #{$order->order_number}",
                $user->id
            );

            $order->update(['payment_status' => 'paid', 'sale_id' => $sale->id]);
        });
    }

    public function addNote(OnlineOrder $order, string $note): void
    {
        $order->update(['admin_notes' => $note]);
    }
}
