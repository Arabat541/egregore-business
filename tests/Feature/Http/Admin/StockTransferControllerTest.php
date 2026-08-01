<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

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
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->shopA = Shop::create(['name' => 'Boutique A', 'code' => 'SHA', 'is_active' => true]);
        $this->shopB = Shop::create(['name' => 'Boutique B', 'code' => 'SHB', 'is_active' => true]);
        $this->admin = User::factory()->create(['shop_id' => $this->shopA->id, 'is_active' => true]);
        $this->admin->assignRole('admin');
    }

    public function test_store_creates_pending_transfer_without_touching_stock(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 10]);

        $response = $this->actingAs($this->admin)->post(route('admin.stock-transfers.store'), [
            'from_shop_id' => $this->shopA->id,
            'to_shop_id'   => $this->shopB->id,
            'items'        => [['product_id' => $product->id, 'quantity' => 4]],
        ]);

        $transfer = StockTransfer::first();
        $response->assertRedirect(route('admin.stock-transfers.show', $transfer));
        $this->assertSame(StockTransfer::STATUS_PENDING, $transfer->status);
        $this->assertSame(10, $product->fresh()->quantity_in_stock);
        $this->assertSame(1, StockTransferItem::where('stock_transfer_id', $transfer->id)->count());
    }

    public function test_store_rejects_product_not_belonging_to_source_shop(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shopB->id, 'quantity_in_stock' => 10]);

        $response = $this->actingAs($this->admin)->post(route('admin.stock-transfers.store'), [
            'from_shop_id' => $this->shopA->id,
            'to_shop_id'   => $this->shopB->id,
            'items'        => [['product_id' => $product->id, 'quantity' => 1]],
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(0, StockTransfer::count());
    }

    public function test_store_rejects_insufficient_stock(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 2]);

        $response = $this->actingAs($this->admin)->post(route('admin.stock-transfers.store'), [
            'from_shop_id' => $this->shopA->id,
            'to_shop_id'   => $this->shopB->id,
            'items'        => [['product_id' => $product->id, 'quantity' => 5]],
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(0, StockTransfer::count());
    }

    public function test_validate_ships_transfer_and_deducts_source_stock(): void
    {
        $product  = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 10]);
        $transfer = StockTransfer::create([
            'reference' => 'TRF-TEST1', 'from_shop_id' => $this->shopA->id, 'to_shop_id' => $this->shopB->id,
            'user_id' => $this->admin->id, 'status' => StockTransfer::STATUS_PENDING,
        ]);
        StockTransferItem::create(['stock_transfer_id' => $transfer->id, 'product_id' => $product->id, 'quantity' => 4]);

        $response = $this->actingAs($this->admin)->post(route('admin.stock-transfers.validate', $transfer));

        $response->assertRedirect(route('admin.stock-transfers.show', $transfer));
        $this->assertSame(StockTransfer::STATUS_IN_TRANSIT, $transfer->fresh()->status);
        $this->assertSame(6, $product->fresh()->quantity_in_stock);
    }

    public function test_confirm_reception_marks_received_and_credits_destination_stock(): void
    {
        $product  = Product::factory()->create([
            'shop_id' => $this->shopA->id, 'quantity_in_stock' => 6,
        ]);
        $transfer = StockTransfer::create([
            'reference' => 'TRF-TEST2', 'from_shop_id' => $this->shopA->id, 'to_shop_id' => $this->shopB->id,
            'user_id' => $this->admin->id, 'status' => StockTransfer::STATUS_IN_TRANSIT,
        ]);
        $item = StockTransferItem::create(['stock_transfer_id' => $transfer->id, 'product_id' => $product->id, 'quantity' => 4]);

        $response = $this->actingAs($this->admin)->post(route('admin.stock-transfers.receive', $transfer), [
            'items' => [['item_id' => $item->id, 'quantity_received' => 4]],
        ]);

        $response->assertRedirect(route('admin.stock-transfers.show', $transfer));
        $this->assertSame(StockTransfer::STATUS_RECEIVED, $transfer->fresh()->status);

        $destProduct = Product::withoutGlobalScope('shop')->where('shop_id', $this->shopB->id)->where('name', $product->name)->first();
        $this->assertNotNull($destProduct);
        $this->assertSame(4, $destProduct->quantity_in_stock);
    }

    public function test_cancel_pending_transfer_succeeds(): void
    {
        $transfer = StockTransfer::create([
            'reference' => 'TRF-TEST3', 'from_shop_id' => $this->shopA->id, 'to_shop_id' => $this->shopB->id,
            'user_id' => $this->admin->id, 'status' => StockTransfer::STATUS_PENDING,
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.stock-transfers.cancel', $transfer), [
            'cancel_reason' => 'Erreur de saisie',
        ]);

        $response->assertRedirect(route('admin.stock-transfers.index'));
        $this->assertSame(StockTransfer::STATUS_CANCELLED, $transfer->fresh()->status);
    }

    public function test_cancel_non_pending_transfer_is_rejected(): void
    {
        $transfer = StockTransfer::create([
            'reference' => 'TRF-TEST4', 'from_shop_id' => $this->shopA->id, 'to_shop_id' => $this->shopB->id,
            'user_id' => $this->admin->id, 'status' => StockTransfer::STATUS_IN_TRANSIT,
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.stock-transfers.cancel', $transfer), [
            'cancel_reason' => 'Trop tard',
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(StockTransfer::STATUS_IN_TRANSIT, $transfer->fresh()->status);
    }
}
