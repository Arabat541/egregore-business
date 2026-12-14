<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\Product;
use App\Models\PurchasePriceHistory;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderItem;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Reprise du passé : réceptions de commandes fournisseurs + prix de départ des autres produits. */
final class BackfillPurchasePriceHistoryTest extends TestCase
{
    private Shop $shop;
    private User $user;
    private Supplier $supplier;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->shop     = Shop::create(['name' => 'Boutique', 'code' => 'BQ', 'is_active' => true]);
        $this->user     = User::factory()->create(['shop_id' => $this->shop->id]);
        $this->supplier = Supplier::create(['company_name' => 'Fournisseur', 'phone' => '0700000001', 'is_active' => true]);
    }

    /** Produit « d'avant » : aucune ligne d'historique, comme en production avant la mise en ligne. */
    private function oldProduct(float $price): Product
    {
        $p = Product::factory()->create(['shop_id' => $this->shop->id, 'purchase_price' => $price, 'quantity_in_stock' => 0]);
        PurchasePriceHistory::where('product_id', $p->id)->delete();

        return $p;
    }

    /** Commande reçue d'avant : mouvement d'achat sans unit_cost. */
    private function receivedOrder(Product $p, float $paid, string $at, string $status = 'received'): SupplierOrder
    {
        $order = SupplierOrder::create([
            'shop_id' => $this->shop->id, 'supplier_id' => $this->supplier->id, 'user_id' => $this->user->id,
            'reference' => 'CMD-' . (++$this->n), 'status' => $status, 'order_date' => substr($at, 0, 10),
            'received_date' => $status === 'received' ? substr($at, 0, 10) : null, 'total_amount' => 5 * $paid,
        ]);
        SupplierOrderItem::create([
            'supplier_order_id' => $order->id, 'product_id' => $p->id, 'product_name' => $p->name,
            'quantity_ordered' => 5, 'quantity_received' => $status === 'received' ? 5 : 0, 'unit_price' => $paid, 'total_price' => 5 * $paid,
        ]);
        if ($status === 'received') {
            $mv = StockMovement::withoutGlobalScopes()->create([
                'shop_id' => $this->shop->id, 'product_id' => $p->id, 'user_id' => $this->user->id, 'type' => 'purchase',
                'quantity' => 5, 'quantity_before' => 0, 'quantity_after' => 5, 'reference' => $order->reference,
                'moveable_type' => SupplierOrder::class, 'moveable_id' => $order->id,
            ]);
            StockMovement::withoutGlobalScopes()->whereKey($mv->id)->update(['unit_cost' => null, 'created_at' => $at]);
        }

        return $order;
    }

    public function test_backfill_creates_one_line_per_received_item_and_a_start_line_for_others(): void
    {
        $bought = $this->oldProduct(1_150);
        $o1 = $this->receivedOrder($bought, 1_000, '2026-05-03 10:15:00');
        $o2 = $this->receivedOrder($bought, 1_300, '2026-09-20 16:40:00');
        $never = $this->oldProduct(800);

        $this->artisan('stock:backfill-price-history')->assertSuccessful();

        $lines = PurchasePriceHistory::where('product_id', $bought->id)->whereNotNull('reference')->orderBy('changed_at')->get();
        $this->assertCount(2, $lines);
        $this->assertSame(['backfill', 'backfill'], $lines->pluck('source')->all());
        $this->assertEquals([1_000, 1_300], $lines->pluck('new_price')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([$o1->reference, $o2->reference], $lines->pluck('reference')->all());
        $this->assertSame('2026-05-03 10:15:00', $lines[0]->changed_at->format('Y-m-d H:i:s'));

        $start = PurchasePriceHistory::where('product_id', $never->id)->get();
        $this->assertCount(1, $start);
        $this->assertSame('backfill', $start[0]->source);
        $this->assertEquals(800, $start[0]->new_price);
        $this->assertSame($never->created_at->format('Y-m-d H:i:s'), $start[0]->changed_at->format('Y-m-d H:i:s'));
    }

    public function test_backfill_fills_purchase_movement_unit_cost_from_order_item(): void
    {
        $p = $this->oldProduct(1_150);
        $this->receivedOrder($p, 1_000, '2026-05-03 10:15:00');

        $this->artisan('stock:backfill-price-history')->assertSuccessful();

        $this->assertEquals(1_000, StockMovement::withoutGlobalScopes()->where('product_id', $p->id)->where('type', 'purchase')->value('unit_cost'));
    }

    public function test_backfill_run_twice_creates_nothing_more(): void
    {
        $p = $this->oldProduct(1_150);
        $this->receivedOrder($p, 1_000, '2026-05-03 10:15:00');
        $this->oldProduct(800);

        $this->artisan('stock:backfill-price-history')->assertSuccessful();
        $count = PurchasePriceHistory::count();
        $this->artisan('stock:backfill-price-history')->assertSuccessful();

        $this->assertSame($count, PurchasePriceHistory::count());
    }

    public function test_backfill_ignores_unreceived_orders(): void
    {
        $p = $this->oldProduct(1_150);
        $this->receivedOrder($p, 1_000, '2026-05-03 10:15:00', 'sent');

        $this->artisan('stock:backfill-price-history')->assertSuccessful();

        $lines = PurchasePriceHistory::where('product_id', $p->id)->get();
        $this->assertCount(1, $lines, 'Seulement le prix de départ');
        $this->assertEquals(1_150, $lines[0]->new_price);
        $this->assertNull($lines[0]->reference);
    }

    public function test_backfill_skips_reception_already_recorded_live(): void
    {
        $p = $this->oldProduct(1_150);
        $order = $this->receivedOrder($p, 1_000, '2026-12-15 09:00:00');
        PurchasePriceHistory::create([
            'product_id' => $p->id, 'shop_id' => $this->shop->id, 'old_price' => 1_200, 'new_price' => 1_150,
            'source' => 'supplier_order', 'reference' => $order->reference, 'changed_at' => '2026-12-15 09:00:00',
        ]);

        $this->artisan('stock:backfill-price-history')->assertSuccessful();

        $this->assertSame(['supplier_order'], PurchasePriceHistory::where('product_id', $p->id)->pluck('source')->all());
    }

    public function test_backfill_ends_with_the_current_price_when_it_differs_from_last_paid_price(): void
    {
        $p = $this->oldProduct(1_150);
        $this->receivedOrder($p, 1_000, '2026-05-03 10:15:00');
        $this->receivedOrder($p, 1_300, '2026-09-20 16:40:00');

        $this->artisan('stock:backfill-price-history')->assertSuccessful();

        $last = PurchasePriceHistory::where('product_id', $p->id)->orderByDesc('changed_at')->orderByDesc('id')->first();
        $this->assertSame('backfill', $last->source);
        $this->assertNull($last->reference);
        $this->assertEquals(1_300, $last->old_price);
        $this->assertEquals(1_150, $last->new_price);
        $this->assertTrue($last->changed_at->isToday());
    }

    public function test_backfill_adds_no_current_price_line_when_last_paid_price_is_current(): void
    {
        $p = $this->oldProduct(1_300);
        $this->receivedOrder($p, 1_300, '2026-09-20 16:40:00');

        $this->artisan('stock:backfill-price-history')->assertSuccessful();

        $this->assertSame(1, PurchasePriceHistory::where('product_id', $p->id)->count());
    }

    public function test_backfill_skips_received_line_without_price(): void
    {
        $p = $this->oldProduct(1_150);
        $order = $this->receivedOrder($p, 1_000, '2026-05-03 10:15:00');
        SupplierOrderItem::where('supplier_order_id', $order->id)->update(['unit_price' => null]);

        $this->artisan('stock:backfill-price-history')->assertSuccessful();

        $lines = PurchasePriceHistory::where('product_id', $p->id)->get();
        $this->assertCount(1, $lines, 'Seulement le prix de départ');
        $this->assertEquals(1_150, $lines[0]->new_price);
    }
}
