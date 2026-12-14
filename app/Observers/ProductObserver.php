<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Notification;
use App\Models\Product;
use App\Models\PurchasePriceHistory;
use App\Services\NotificationService;

class ProductObserver
{
    protected NotificationService $notificationService;

    public function __construct(NotificationService $notificationService)
    {
        $this->notificationService = $notificationService;
    }

    /**
     * Handle the Product "created" event.
     */
    public function created(Product $product): void
    {
        $this->recordPurchasePrice($product, null, PurchasePriceHistory::SOURCE_CREATION);
    }

    /**
     * Handle the Product "updated" event.
     * Vérifier le stock et envoyer des notifications si nécessaire
     */
    public function updated(Product $product): void
    {
        // Vérifier si le stock a changé
        if ($product->isDirty('quantity_in_stock') || $product->wasChanged('quantity_in_stock')) {
            $this->checkStockLevel($product);
        }

        if ($product->wasChanged('purchase_price')) {
            $old = $product->getOriginal('purchase_price');
            if ($old === null || (float) $old !== (float) $product->purchase_price) {
                $this->recordPurchasePrice($product, $old, PurchasePriceHistory::SOURCE_PRODUCT_EDIT);
            }
        }
    }

    /** Garde le prix d'achat qui vient d'être fixé, avec l'origine posée par l'appelant. */
    protected function recordPurchasePrice(Product $product, mixed $oldPrice, string $defaultSource): void
    {
        PurchasePriceHistory::create([
            'product_id' => $product->id,
            'shop_id'    => $product->shop_id,
            'old_price'  => $oldPrice,
            'new_price'  => (float) $product->purchase_price,
            'source'     => $product->priceChangeSource ?? $defaultSource,
            'reference'  => $product->priceChangeReference,
            'user_id'    => auth()->id(),
            'changed_at' => now(),
        ]);

        $product->priceChangeSource    = null;
        $product->priceChangeReference = null;
    }

    /**
     * Vérifier le niveau de stock et notifier si nécessaire
     */
    protected function checkStockLevel(Product $product): void
    {
        $threshold = $product->stock_alert_threshold ?? 5;
        $stock = $product->quantity_in_stock;

        // Stock critique (0 ou négatif)
        if ($stock <= 0) {
            $this->notificationService->stockCritical($product);
        }
        // Stock bas (en dessous du seuil)
        elseif ($stock <= $threshold && $stock > 0) {
            // Éviter les notifications en double : vérifier si une notification récente existe
            $recentNotification = Notification::where('notifiable_type', Product::class)
                ->where('notifiable_id', $product->id)
                ->where('type', Notification::TYPE_STOCK_LOW)
                ->where('created_at', '>=', now()->subHours(24))
                ->exists();

            if (!$recentNotification) {
                $this->notificationService->stockLow($product);
            }
        }
    }

    /**
     * Handle the Product "deleted" event.
     */
    public function deleted(Product $product): void
    {
        //
    }

    /**
     * Handle the Product "restored" event.
     */
    public function restored(Product $product): void
    {
        //
    }

    /**
     * Handle the Product "force deleted" event.
     */
    public function forceDeleted(Product $product): void
    {
        //
    }
}
