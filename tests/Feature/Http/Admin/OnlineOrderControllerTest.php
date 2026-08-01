<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\OnlineOrder;
use App\Models\OnlineOrderItem;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class OnlineOrderControllerTest extends TestCase
{
    private Shop $shop;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->shop  = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    private function makeOrderWithItem(int $productQty = 5, int $orderedQty = 2): array
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => $productQty]);
        $order = OnlineOrder::create([
            'shop_id'         => $this->shop->id,
            'customer_name'   => 'Client Test',
            'customer_phone'  => '0700000000',
            'subtotal'        => 10_000,
            'shipping_cost'   => 0,
            'total_amount'    => 10_000,
            'payment_method'  => 'cash_on_delivery',
            'delivery_method' => 'pickup',
            'status'          => 'pending',
        ]);
        OnlineOrderItem::create([
            'online_order_id' => $order->id,
            'product_id'      => $product->id,
            'product_name'    => $product->name,
            'quantity'        => $orderedQty,
            'unit_price'      => 5_000,
            'total_price'     => 5_000 * $orderedQty,
        ]);

        return [$order, $product];
    }

    public function test_guest_cannot_access_online_orders(): void
    {
        $response = $this->get(route('admin.online-orders.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_update_status_to_confirmed_sets_timestamp(): void
    {
        [$order] = $this->makeOrderWithItem();

        $response = $this->actingAs($this->admin)->patch(route('admin.online-orders.update-status', $order), [
            'status' => 'confirmed',
        ]);

        $response->assertRedirect();
        $fresh = $order->fresh();
        $this->assertSame('confirmed', $fresh->status);
        $this->assertNotNull($fresh->confirmed_at);
        $this->assertSame($this->admin->id, $fresh->processed_by);
    }

    public function test_cancelling_order_restores_stock(): void
    {
        [$order, $product] = $this->makeOrderWithItem(productQty: 5, orderedQty: 3);

        $this->actingAs($this->admin)->patch(route('admin.online-orders.update-status', $order), [
            'status' => 'cancelled',
        ]);

        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_cancelling_already_cancelled_order_does_not_restore_stock_twice(): void
    {
        [$order, $product] = $this->makeOrderWithItem(productQty: 5, orderedQty: 3);

        // Première annulation : +3
        $this->actingAs($this->admin)->patch(route('admin.online-orders.update-status', $order), [
            'status' => 'cancelled',
        ]);
        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock);

        // Deuxième soumission du même statut "cancelled" : ne doit pas recréditer le stock.
        $this->actingAs($this->admin)->patch(route('admin.online-orders.update-status', $order->fresh()), [
            'status' => 'cancelled',
        ]);
        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_update_payment_status(): void
    {
        [$order] = $this->makeOrderWithItem();

        $response = $this->actingAs($this->admin)->patch(route('admin.online-orders.update-payment', $order), [
            'payment_status' => 'paid',
        ]);

        $response->assertRedirect();
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_add_note(): void
    {
        [$order] = $this->makeOrderWithItem();

        $this->actingAs($this->admin)->patch(route('admin.online-orders.add-note', $order), [
            'admin_notes' => 'Client à rappeler',
        ]);

        $this->assertSame('Client à rappeler', $order->fresh()->admin_notes);
    }
}
