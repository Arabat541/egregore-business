<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class InventoryControllerTest extends TestCase
{
    private User $admin;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
    }

    private function sell(Product $product, int $qty): void
    {
        Product::whereKey($product->id)->decrement('quantity_in_stock', $qty);
    }

    private function countItem(Inventory $inventory, Product $product, int $physical): void
    {
        $item = InventoryItem::where('inventory_id', $inventory->id)->where('product_id', $product->id)->firstOrFail();
        $this->actingAs($this->admin)
            ->putJson(route('admin.inventory.update-item', [$inventory, $item]), ['physical_quantity' => $physical])
            ->assertOk();
    }

    public function test_partial_inventory_keeps_uncounted_stock_and_sales_made_meanwhile(): void
    {
        $counted   = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'is_active' => true]);
        $uncounted = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 25, 'is_active' => true]);

        $this->actingAs($this->admin)->post(route('admin.inventory.store'), ['shop_id' => $this->shop->id]);
        $inventory = Inventory::firstOrFail();

        $this->sell($counted, 3);            // vente avant comptage : stock 7
        $this->countItem($inventory, $counted, 6); // 1 pièce manquante
        $this->sell($counted, 2);            // vente après comptage : stock 5

        $this->actingAs($this->admin)->post(route('admin.inventory.complete', $inventory));
        $this->actingAs($this->admin)->post(route('admin.inventory.validate', $inventory))->assertSessionHas('success');

        $this->assertSame(25, (int) $uncounted->fresh()->quantity_in_stock); // non compté : intact
        $this->assertSame(4, (int) $counted->fresh()->quantity_in_stock);    // 5 − 1 manquante (pas 6 : la vente d'après comptage reste déduite)
        $movement = StockMovement::where('product_id', $counted->id)->where('type', StockMovement::TYPE_INVENTORY)->firstOrFail();
        $this->assertSame(-1, (int) $movement->quantity);
    }

    /** Une ligne ne se modifie que via SON inventaire : un inventaire terminé reste figé. */
    public function test_item_of_a_completed_inventory_cannot_be_edited_through_another_inventory(): void
    {
        $otherShop = Shop::create(['name' => 'Boutique 2', 'code' => 'B2', 'is_active' => true]);
        $product   = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'is_active' => true]);
        Product::factory()->create(['shop_id' => $otherShop->id, 'quantity_in_stock' => 5, 'is_active' => true]);

        $this->actingAs($this->admin)->post(route('admin.inventory.store'), ['shop_id' => $this->shop->id]);
        $completed = Inventory::where('shop_id', $this->shop->id)->firstOrFail();
        $this->countItem($completed, $product, 10);
        $this->actingAs($this->admin)->post(route('admin.inventory.complete', $completed));

        $this->actingAs($this->admin)->post(route('admin.inventory.store'), ['shop_id' => $otherShop->id]);
        $inProgress = Inventory::where('shop_id', $otherShop->id)->firstOrFail();

        $item = InventoryItem::where('inventory_id', $completed->id)->firstOrFail();
        $this->actingAs($this->admin)
            ->putJson(route('admin.inventory.update-item', [$inProgress, $item]), ['physical_quantity' => 0])
            ->assertNotFound();
        $this->actingAs($this->admin)
            ->getJson(route('admin.inventory.get-item', [$inProgress, $item]))
            ->assertNotFound();

        $this->assertSame(10, (int) $item->fresh()->physical_quantity);
    }

    public function test_validating_twice_corrects_stock_once(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'is_active' => true]);
        $this->actingAs($this->admin)->post(route('admin.inventory.store'), ['shop_id' => $this->shop->id]);
        $inventory = Inventory::firstOrFail();
        $this->countItem($inventory, $product, 8);
        $this->actingAs($this->admin)->post(route('admin.inventory.complete', $inventory));

        $inventory = Inventory::findOrFail($inventory->id); // deux requêtes qui ont lu « terminé »
        $stale     = Inventory::findOrFail($inventory->id);
        $inventory->validate($this->admin->id);
        try {
            $stale->validate($this->admin->id);
            $this->fail('La seconde validation aurait dû être refusée.');
        } catch (\App\Exceptions\Inventory\InventoryNotValidatableException) {
        }

        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame(1, StockMovement::where('product_id', $product->id)->where('type', StockMovement::TYPE_INVENTORY)->count());
    }

    public function test_print_list_generates_the_counting_pdf(): void
    {
        Product::factory()->count(3)->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'is_active' => true]);
        $this->actingAs($this->admin)->post(route('admin.inventory.store'), ['shop_id' => $this->shop->id]);
        $inventory = Inventory::firstOrFail();

        $response = $this->actingAs($this->admin)->get(route('admin.inventory.print-list', $inventory));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }
}
