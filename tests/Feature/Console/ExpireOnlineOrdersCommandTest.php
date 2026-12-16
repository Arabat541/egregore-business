<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\OnlineOrder;
use App\Models\OnlineOrderItem;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ExpireOnlineOrdersCommandTest extends TestCase
{
    private function order(Shop $shop, Product $product, string $status = 'pending'): OnlineOrder
    {
        $order = OnlineOrder::create([
            'shop_id' => $shop->id, 'customer_name' => 'Client', 'customer_phone' => '0700000000',
            'subtotal' => 10_000, 'shipping_cost' => 0, 'total_amount' => 10_000,
            'payment_method' => 'cash_on_delivery', 'delivery_method' => 'pickup', 'status' => $status,
        ]);
        OnlineOrderItem::create([
            'online_order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'quantity' => 2, 'unit_price' => 5_000, 'total_price' => 10_000,
        ]);

        return $order;
    }

    public function test_expired_pending_order_gives_its_stock_back_once(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']); // une commande prévient les admins
        $shop    = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        // Stock déjà retiré au moment de la commande : 3 restants sur 5.
        $product = Product::factory()->create(['shop_id' => $shop->id, 'quantity_in_stock' => 3]);

        $this->travelTo(now()->subHours(OnlineOrder::PENDING_EXPIRY_HOURS + 1));
        $expired   = $this->order($shop, $product);
        $confirmed = $this->order($shop, $product, 'confirmed'); // confirmée : jamais annulée automatiquement
        $this->travelBack();
        $recent = $this->order($shop, $product); // trop récente

        $this->artisan('app:expire-online-orders')->assertExitCode(0);
        $this->artisan('app:expire-online-orders')->assertExitCode(0); // la tâche repasse chaque heure

        $this->assertSame(OnlineOrder::STATUS_CANCELLED, $expired->fresh()->status);
        $this->assertSame('confirmed', $confirmed->fresh()->status);
        $this->assertSame('pending', $recent->fresh()->status);
        $this->assertSame(5, $product->fresh()->quantity_in_stock, 'Les 2 pièces reviennent une seule fois');
        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('moveable_id', $expired->id)
            ->where('moveable_type', OnlineOrder::class)->count());
    }
}
