<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\Shop;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Rappel quotidien du stock, par boutique : une seule notification qui résume
 * les produits épuisés et en stock bas. L'alerte produit par produit est envoyée
 * en temps réel par ProductObserver, au moment où le stock passe sous le seuil.
 */
class CheckLowStockCommand extends Command
{
    protected $signature = 'app:check-low-stock {--force : Renvoyer le résumé même s\'il a déjà été envoyé aujourd\'hui}';
    protected $description = 'Envoie aux admins un résumé quotidien du stock bas (une notification par boutique)';

    public function handle(NotificationService $notifications): int
    {
        $force         = (bool) $this->option('force');
        $totalCritical = 0;
        $totalLow      = 0;

        Shop::where('is_active', true)->each(function (Shop $shop) use ($notifications, $force, &$totalCritical, &$totalLow) {
            $products = Product::where('shop_id', $shop->id)->where('is_active', true);

            $critical = (clone $products)->where('quantity_in_stock', '<=', 0)->count();
            // Seuil propre à chaque produit (fiche produit), comme ProductObserver.
            $low = (clone $products)->where('quantity_in_stock', '>', 0)->lowStock()->count();

            $totalCritical += $critical;
            $totalLow      += $low;

            if ($critical === 0 && $low === 0) {
                return;
            }

            // Une fois par jour et par boutique, même si la commande est relancée.
            $sentToday = ! Cache::add("notif_stock_summary_{$shop->id}_" . now()->toDateString(), true, now()->endOfDay());
            if ($sentToday && ! $force) {
                return;
            }

            $notifications->stockSummary($shop, $critical, $low);
        });

        $this->info("Stock bas: {$totalLow} produit(s) | Épuisés: {$totalCritical} produit(s)");

        return Command::SUCCESS;
    }
}
