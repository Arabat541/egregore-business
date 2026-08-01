<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OnlineOrder;

final class OnlineOrderService
{
    public function updateStatus(OnlineOrder $order, string $newStatus, int $userId): void
    {
        $previousStatus = $order->status;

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

        // Idempotent : ne restaurer le stock qu'au moment de la transition VERS
        // "cancelled". Sans ce garde-fou, ré-enregistrer le même statut "cancelled"
        // (ou un aller-retour de statut) recréditerait le stock plusieurs fois.
        if ($newStatus === 'cancelled' && $previousStatus !== 'cancelled') {
            foreach ($order->items as $item) {
                if ($item->product) {
                    $item->product->increment('quantity_in_stock', $item->quantity);
                }
            }
        }

        $order->save();
    }

    public function updatePaymentStatus(OnlineOrder $order, string $paymentStatus): void
    {
        $order->update(['payment_status' => $paymentStatus]);
    }

    public function addNote(OnlineOrder $order, string $note): void
    {
        $order->update(['admin_notes' => $note]);
    }
}
