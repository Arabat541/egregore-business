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

    private function completedInventory(Product $product, int $physical): Inventory
    {
        $this->actingAs($this->admin)->post(route('admin.inventory.store'), ['shop_id' => $this->shop->id]);
        $inventory = Inventory::latest('id')->firstOrFail();
        $this->countItem($inventory, $product, $physical);
        $this->actingAs($this->admin)->post(route('admin.inventory.complete', $inventory));

        return $inventory->fresh();
    }

    /** Un écart se chiffre au prix d'achat (ce que la boutique a payé), le prix de vente reste indiqué à part. */
    public function test_differences_are_valued_at_purchase_price(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'purchase_price' => 600, 'normal_price' => 1000]);
        $inventory = $this->completedInventory($product, 7);

        $this->assertEquals(-1800, (float) $inventory->total_difference_value);
        $this->assertEquals(-1800, (float) InventoryItem::where('product_id', $product->id)->value('difference_value'));

        $this->actingAs($this->admin)->get(route('admin.inventory.report', $inventory))
            ->assertOk()->assertSee('-1 800 FCFA')->assertSee('-3 000 FCFA')->assertSee('prix de vente');
        $this->actingAs($this->admin)->get(route('admin.inventory.show', $inventory))
            ->assertOk()->assertSee('-1 800 FCFA');

        // Inventaire ancien, chiffré au prix de vente en base : la liste recalcule au prix d'achat.
        $inventory->update(['total_difference_value' => -3000]);
        $this->actingAs($this->admin)->get(route('admin.inventory.index'))
            ->assertOk()->assertSee('-1 800 FCFA')->assertDontSee('-3 000 FCFA');
    }

    /** Un inventaire ouvert dans une autre boutique ne bloque pas ; dans la même boutique, si (même terminé non validé). */
    public function test_open_inventory_only_blocks_its_own_shop(): void
    {
        $other = Shop::create(['name' => 'Autre', 'code' => 'B2', 'is_active' => true]);
        Product::factory()->create(['shop_id' => $other->id, 'quantity_in_stock' => 3]);
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 3]);

        $this->actingAs($this->admin)->post(route('admin.inventory.store'), ['shop_id' => $other->id]);
        $otherInventory = Inventory::firstOrFail();

        $this->actingAs($this->admin)->get(route('admin.inventory.create'))
            ->assertOk()->assertSee($otherInventory->reference);

        $first = $this->completedInventory($product, 3);
        $this->assertSame(Inventory::STATUS_COMPLETED, $first->status);

        $this->actingAs($this->admin)->post(route('admin.inventory.store'), ['shop_id' => $this->shop->id])
            ->assertSessionHas('error', fn ($m) => str_contains($m, $first->reference));
        $this->assertSame(2, Inventory::count());
    }

    /** Un inventaire terminé (non validé) peut être repris pour corriger un comptage, ou abandonné. */
    public function test_completed_inventory_can_be_resumed_or_abandoned(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10]);
        $inventory = $this->completedInventory($product, 7);

        $this->actingAs($this->admin)->get(route('admin.inventory.show', $inventory))
            ->assertSee(route('admin.inventory.resume', $inventory))
            ->assertSee(route('admin.inventory.cancel', $inventory));

        $this->actingAs($this->admin)->post(route('admin.inventory.resume', $inventory))->assertSessionHas('success');
        $inventory->refresh();
        $this->assertSame(Inventory::STATUS_IN_PROGRESS, $inventory->status);
        $this->assertNull($inventory->completed_at);

        $this->countItem($inventory, $product, 10); // correction du comptage
        $this->actingAs($this->admin)->post(route('admin.inventory.complete', $inventory));
        $this->assertEquals(0, (float) $inventory->fresh()->total_difference_value);

        $this->actingAs($this->admin)->post(route('admin.inventory.cancel', $inventory))->assertSessionHas('success');
        $this->assertSame(Inventory::STATUS_CANCELLED, $inventory->fresh()->status);

        // Un inventaire qui n'est pas « terminé » ne se reprend pas.
        $this->actingAs($this->admin)->post(route('admin.inventory.resume', $inventory))->assertSessionHas('error');
        $this->assertSame(Inventory::STATUS_CANCELLED, $inventory->fresh()->status);
    }

    /** La recherche trouve aussi par code (SKU), la correspondance exacte en premier. */
    public function test_search_finds_products_by_sku_exact_match_first(): void
    {
        Product::factory()->create(['shop_id' => $this->shop->id, 'name' => 'Ecran AB12 plus', 'sku' => 'ZZ9']);
        $exact = Product::factory()->create(['shop_id' => $this->shop->id, 'name' => 'Coque', 'sku' => 'AB12']);
        $this->actingAs($this->admin)->post(route('admin.inventory.store'), ['shop_id' => $this->shop->id]);
        $inventory = Inventory::firstOrFail();

        $items = $this->actingAs($this->admin)->postJson(route('admin.inventory.search', $inventory), ['search' => 'AB12'])
            ->assertOk()->json('items');
        $this->assertCount(2, $items);
        $this->assertSame($exact->id, $items[0]['product_id']);

        $items = $this->actingAs($this->admin)->postJson(route('admin.inventory.search', $inventory), ['search' => 'zz9'])
            ->assertOk()->json('items');
        $this->assertCount(1, $items);
    }

    /** Annuler un inventaire validé affiche la vraie raison, pas un message d'erreur générique. */
    public function test_cancelling_a_validated_inventory_explains_why(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10]);
        $inventory = $this->completedInventory($product, 7);
        $this->actingAs($this->admin)->post(route('admin.inventory.validate', $inventory));

        $this->actingAs($this->admin)->post(route('admin.inventory.cancel', $inventory))
            ->assertSessionHas('error', 'Impossible d\'annuler un inventaire validé.');
        $this->assertSame(Inventory::STATUS_VALIDATED, $inventory->fresh()->status);
    }
}
