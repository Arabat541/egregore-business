<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\Notification;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StockTransferControllerTest extends TestCase
{
    private Shop $shopA;
    private Shop $shopB;
    private User $cashierA;
    private User $adminNoShop;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shopA = Shop::create(['name' => 'Boutique A', 'code' => 'SHA', 'is_active' => true]);
        $this->shopB = Shop::create(['name' => 'Boutique B', 'code' => 'SHB', 'is_active' => true]);

        $this->cashierA = User::factory()->create(['shop_id' => $this->shopA->id, 'is_active' => true]);
        $this->cashierA->assignRole('caissiere');

        $this->adminNoShop = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->adminNoShop->assignRole('admin');
    }

    public function test_store_creates_outgoing_transfer_and_notifies_admins(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 10]);

        $response = $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.store'), [
            'to_shop_id' => $this->shopB->id,
            'items'      => [['product_id' => $product->id, 'quantity' => 3]],
        ]);

        $transfer = StockTransfer::first();
        $response->assertRedirect(route('cashier.stock-transfers.index'));
        $this->assertSame($this->shopA->id, $transfer->from_shop_id);
        $this->assertSame($this->shopB->id, $transfer->to_shop_id);
        $this->assertSame(StockTransfer::STATUS_PENDING, $transfer->status);

        $this->assertSame(
            1,
            Notification::where('user_id', $this->adminNoShop->id)
                ->where('type', Notification::TYPE_STOCK_TRANSFER_REQUESTED)
                ->count()
        );
    }

    public function test_store_rejects_insufficient_stock(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 1]);

        $response = $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.store'), [
            'to_shop_id' => $this->shopB->id,
            'items'      => [['product_id' => $product->id, 'quantity' => 5]],
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(0, StockTransfer::count());
    }

    public function test_show_aborts_when_transfer_is_not_for_own_shop(): void
    {
        $transfer = StockTransfer::create([
            'reference' => 'TRF-OTH1', 'from_shop_id' => $this->shopB->id, 'to_shop_id' => $this->shopA->id,
            'user_id' => $this->adminNoShop->id, 'status' => StockTransfer::STATUS_IN_TRANSIT,
        ]);
        // Transfert destiné à une autre boutique que celle du caissier connecté.
        $foreignCashier = User::factory()->create(['shop_id' => $this->shopB->id, 'is_active' => true]);
        $foreignCashier->assignRole('caissiere');

        $response = $this->actingAs($foreignCashier)->get(route('cashier.stock-transfers.show', $transfer));

        $response->assertForbidden();
    }

    public function test_confirm_reception_credits_stock_for_own_shop_transfer(): void
    {
        $product  = Product::factory()->create(['shop_id' => $this->shopB->id, 'quantity_in_stock' => 6]);
        $transfer = StockTransfer::create([
            'reference' => 'TRF-IN1', 'from_shop_id' => $this->shopB->id, 'to_shop_id' => $this->shopA->id,
            'user_id' => $this->adminNoShop->id, 'status' => StockTransfer::STATUS_IN_TRANSIT,
        ]);
        $item = StockTransferItem::create(['stock_transfer_id' => $transfer->id, 'product_id' => $product->id, 'quantity' => 4]);

        $response = $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.receive', $transfer), [
            'items' => [['item_id' => $item->id, 'quantity_received' => 4]],
        ]);

        $response->assertRedirect(route('cashier.stock-transfers.show', $transfer));
        $this->assertSame(StockTransfer::STATUS_RECEIVED, $transfer->fresh()->status);

        $destProduct = Product::withoutGlobalScope('shop')->where('shop_id', $this->shopA->id)->where('name', $product->name)->first();
        $this->assertNotNull($destProduct);
        $this->assertSame(4, $destProduct->quantity_in_stock);
    }
}
