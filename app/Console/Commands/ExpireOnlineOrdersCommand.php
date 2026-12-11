<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OnlineOrder;
use App\Services\OnlineOrderService;
use Illuminate\Console\Command;

/**
 * Annule les commandes en ligne restées « en attente » trop longtemps et remet
 * leur stock : une commande jamais confirmée ne bloque pas le stock du comptoir.
 */
class ExpireOnlineOrdersCommand extends Command
{
    protected $signature = 'app:expire-online-orders';
    protected $description = 'Annule les commandes en ligne en attente depuis plus de '
        . OnlineOrder::PENDING_EXPIRY_HOURS . ' h et remet leur stock';

    public function handle(OnlineOrderService $orders): int
    {
        $expired = OnlineOrder::withoutGlobalScopes()
            ->where('status', OnlineOrder::STATUS_PENDING)
            ->whereNull('sale_id')
            ->where('created_at', '<', now()->subHours(OnlineOrder::PENDING_EXPIRY_HOURS))
            ->get();

        foreach ($expired as $order) {
            $orders->updateStatus($order, OnlineOrder::STATUS_CANCELLED, null); // null = annulation automatique
        }

        $this->info("{$expired->count()} commande(s) expirée(s) annulée(s).");

        return self::SUCCESS;
    }
}
