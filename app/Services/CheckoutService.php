<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\OnlineOrder\OrderQuantityLimitException;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CheckoutService
{
    /**
     * Construit le résumé du panier (lignes valides, total, boutiques concernées)
     * à partir du panier stocké en session. Les lignes dont le produit n'est plus
     * actif ou n'a plus assez de stock sont filtrées silencieusement — l'écran
     * panier/checkout les affichera comme indisponibles, ce n'est pas bloquant
     * à ce stade (seul placeOrder() doit lever une exception).
     *
     * @param  array<int|string, array{quantity:int}>  $cart
     * @return array{items:array<int,array{product:Product,quantity:int,line_total:float}>,total:float,shops:Collection}
     */
    public function buildCartSummary(array $cart): array
    {
        $items   = [];
        $total   = 0.0;
        $shopIds = [];

        foreach ($cart as $productId => $item) {
            $product = Product::with('shop')->find($productId);
            if ($product && $product->is_active && $product->quantity_in_stock >= $item['quantity']) {
                $lineTotal = (float) $product->normal_price * (int) $item['quantity'];
                $items[] = [
                    'product'    => $product,
                    'quantity'   => (int) $item['quantity'],
                    'line_total' => $lineTotal,
                ];
                $total += $lineTotal;
                $shopIds[$product->shop_id] = true;
            }
        }

        return [
            'items' => $items,
            'total' => $total,
            'shops' => Shop::whereIn('id', array_keys($shopIds))->get(),
        ];
    }

    /**
     * Valide le stock (verrouillé en base), crée une commande en ligne par
     * boutique représentée dans le panier, décrémente le stock, journalise
     * les mouvements. Une commande client "multi-boutiques" au panier devient
     * plusieurs OnlineOrder, une par boutique.
     *
     * @param  array<int|string, array{quantity:int, shop_id:int}>  $cart
     * @param  array{
     *   customer_name:string, customer_phone:string, customer_email?:?string,
     *   customer_address?:?string, customer_city?:?string,
     *   payment_method:string, delivery_method:string, notes?:?string
     * }  $customerData
     * @return string[] Jetons de confirmation, un par commande créée
     *
     * @throws InsufficientStockException si un produit du panier n'est plus disponible
     */
    public function placeOrder(array $cart, array $customerData): array
    {
        $shopGroups = [];
        foreach ($cart as $productId => $item) {
            // Les paniers enregistrés avant la correction peuvent contenir du texte.
            $item['quantity'] = (int) $item['quantity'];
            $shopGroups[$item['shop_id']][$productId] = $item;
        }

        return DB::transaction(function () use ($shopGroups, $customerData): array {
            $orderTokens = [];

            foreach ($shopGroups as $shopId => $items) {
                $subtotal       = 0.0;
                $orderItems     = [];
                $lockedProducts = [];

                foreach ($items as $productId => $item) {
                    $product = Product::lockForUpdate()->find($productId);

                    if (!$product || !$product->is_active || $product->quantity_in_stock < $item['quantity']) {
                        throw InsufficientStockException::forProduct(
                            $product?->name ?? "produit #{$productId}",
                            $product?->quantity_in_stock
                        );
                    }

                    if ($item['quantity'] > OnlineOrder::MAX_QTY_PER_PRODUCT) {
                        throw OrderQuantityLimitException::forProduct($product->name);
                    }

                    $lineTotal = (float) $product->normal_price * (int) $item['quantity'];
                    $subtotal += $lineTotal;

                    $orderItems[] = [
                        'product_id'   => $product->id,
                        'product_name' => $product->name,
                        'quantity'     => $item['quantity'],
                        'unit_price'   => $product->normal_price,
                        'total_price'  => $lineTotal,
                    ];
                    $lockedProducts[] = ['model' => $product, 'quantity' => $item['quantity']];
                }

                $order = OnlineOrder::create(array_merge($customerData, [
                    'shop_id'       => $shopId,
                    'subtotal'      => $subtotal,
                    'shipping_cost' => 0,
                    'total_amount'  => $subtotal,
                ]));

                foreach ($orderItems as $itemData) {
                    $order->items()->create($itemData);
                }

                foreach ($lockedProducts as $entry) {
                    StockMovement::recordExit($entry['model'], null, $entry['quantity'], $order, 'online_sale');
                }

                $orderTokens[] = $order->confirmation_token;
            }

            return $orderTokens;
        });
    }
}
