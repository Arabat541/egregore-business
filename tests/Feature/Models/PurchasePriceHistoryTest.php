<?php

declare(strict_types=1);

namespace Tests\Feature\Models;

use App\Models\Product;
use App\Models\PurchasePriceHistory;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Tests\TestCase;

/** Chaque changement du prix d'achat est gardé ; chaque mouvement garde le prix du moment. */
final class PurchasePriceHistoryTest extends TestCase
{
    private Shop $shop;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Boutique', 'code' => 'BQ', 'is_active' => true]);
        $this->user = User::factory()->create(['shop_id' => $this->shop->id]);
        $this->actingAs($this->user);
    }

    private function product(float $price = 1_000): Product
    {
        return Product::factory()->create(['shop_id' => $this->shop->id, 'purchase_price' => $price, 'quantity_in_stock' => 10]);
    }

    /** @return \Illuminate\Support\Collection<int, PurchasePriceHistory> */
    private function history(Product $p)
    {
        return PurchasePriceHistory::where('product_id', $p->id)->orderBy('id')->get();
    }

    private function movement(Product $p, array $extra = []): StockMovement
    {
        return StockMovement::withoutGlobalScopes()->create(array_merge([
            'shop_id' => $this->shop->id, 'product_id' => $p->id, 'user_id' => $this->user->id,
            'type' => StockMovement::TYPE_ADJUSTMENT, 'quantity' => 1, 'quantity_before' => 10, 'quantity_after' => 11,
        ], $extra));
    }

    public function test_creating_a_product_records_its_initial_purchase_price(): void
    {
        $p = $this->product(1_000);

        $h = $this->history($p);
        $this->assertCount(1, $h);
        $this->assertNull($h[0]->old_price);
        $this->assertEquals(1_000, $h[0]->new_price);
        $this->assertSame(PurchasePriceHistory::SOURCE_CREATION, $h[0]->source);
        $this->assertSame($this->user->id, $h[0]->user_id);
        $this->assertSame($this->shop->id, $h[0]->shop_id);
        $this->assertNotNull($h[0]->changed_at);
    }

    public function test_changing_purchase_price_records_old_and_new_price(): void
    {
        $p = $this->product(1_000);
        $p->update(['purchase_price' => 1_200]);

        $last = $this->history($p)->last();
        $this->assertCount(2, $this->history($p));
        $this->assertEquals(1_000, $last->old_price);
        $this->assertEquals(1_200, $last->new_price);
        $this->assertSame(PurchasePriceHistory::SOURCE_PRODUCT_EDIT, $last->source);
    }

    public function test_same_price_written_again_records_nothing(): void
    {
        $p = $this->product(1_000);
        $p->update(['purchase_price' => '1000.00']);
        $p->fresh()->update(['purchase_price' => 1000]);

        $this->assertCount(1, $this->history($p));
    }

    public function test_other_field_changes_record_nothing(): void
    {
        $p = $this->product(1_000);
        $p->update(['normal_price' => 5_000]);

        $this->assertCount(1, $this->history($p));
    }

    public function test_source_and_reference_set_by_the_caller_are_used_then_reset(): void
    {
        $p = $this->product(1_000);
        $p->priceChangeSource    = PurchasePriceHistory::SOURCE_STOCK_ENTRY;
        $p->priceChangeReference = 'BL-7';
        $p->update(['purchase_price' => 1_100]);
        $p->update(['purchase_price' => 1_300]);

        [$creation, $entry, $edit] = $this->history($p)->all();
        $this->assertSame([PurchasePriceHistory::SOURCE_STOCK_ENTRY, 'BL-7'], [$entry->source, $entry->reference]);
        $this->assertSame([PurchasePriceHistory::SOURCE_PRODUCT_EDIT, null], [$edit->source, $edit->reference]);
    }

    public function test_movement_without_unit_cost_gets_current_purchase_price(): void
    {
        $p = $this->product(1_000);

        $this->assertEquals(1_000, $this->movement($p)->fresh()->unit_cost);
    }

    public function test_movement_with_explicit_unit_cost_keeps_it(): void
    {
        $p = $this->product(1_000);

        $this->assertEquals(750, $this->movement($p, ['unit_cost' => 750])->fresh()->unit_cost);
    }

    public function test_movement_of_soft_deleted_product_gets_purchase_price(): void
    {
        $p = $this->product(1_000);
        $p->delete();

        $this->assertEquals(1_000, $this->movement($p)->fresh()->unit_cost);
    }
}
