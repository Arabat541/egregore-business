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

    public function test_transfer_list_paginates_and_filters_outgoing_and_shows_cancelled_incoming(): void
    {
        $make = function (string $ref, int $from, int $to, string $status, string $date) {
            $t = StockTransfer::create(['reference' => $ref, 'from_shop_id' => $from, 'to_shop_id' => $to, 'user_id' => $this->adminNoShop->id, 'status' => $status]);
            $t->forceFill(['created_at' => $date])->save();
        };
        // 60 transferts sortants de A : plus que l'ancienne limite de 50.
        for ($i = 1; $i <= 60; $i++) {
            $make(sprintf('TRF-OUT%02d', $i), $this->shopA->id, $this->shopB->id, StockTransfer::STATUS_RECEIVED, '2026-11-' . sprintf('%02d', min(28, $i % 28 + 1)) . ' 10:00:00');
        }
        $make('TRF-OUT-DEC', $this->shopA->id, $this->shopB->id, StockTransfer::STATUS_RECEIVED, '2026-12-05 10:00:00');
        $make('TRF-IN-ANNULE', $this->shopB->id, $this->shopA->id, StockTransfer::STATUS_CANCELLED, '2026-12-05 11:00:00');

        // Toutes les demandes sortantes sont atteignables par pages.
        $seen = [];
        for ($page = 1; $page <= 5; $page++) {
            $html = $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.index', ['sortants' => $page]))->assertOk()->getContent();
            preg_match_all('#TRF-OUT(\d{2}|-DEC)#', $html, $m);
            $seen = array_merge($seen, $m[0]);
        }
        $this->assertCount(61, array_unique($seen));

        // Les dates filtrent aussi les sortants.
        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.index', ['date_from' => '2026-12-01']))
            ->assertOk()->assertSee('TRF-OUT-DEC')->assertDontSee('TRF-OUT01');

        // Un transfert entrant annulé se retrouve avec le filtre « Annulés ».
        $html = $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.index', ['status' => 'cancelled']))
            ->assertOk()->assertSee('TRF-IN-ANNULE')->getContent();
        $this->assertMatchesRegularExpression('#<option value="cancelled"\s+selected#', $html);
    }

    public function test_cashier_cannot_send_a_transfer_to_her_own_shop(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 10]);

        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.store'), [
            'to_shop_id' => $this->shopA->id,
            'items'      => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertSessionHasErrors('to_shop_id');

        $this->assertSame(0, StockTransfer::count());
    }

    public function test_store_adds_up_the_same_product_listed_twice_before_checking_stock(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 5]);

        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.store'), [
            'to_shop_id' => $this->shopB->id,
            'items'      => [['product_id' => $product->id, 'quantity' => 3], ['product_id' => $product->id, 'quantity' => 3]],
        ])->assertSessionHas('error');

        $this->assertSame(0, StockTransfer::count(), '3 + 3 = 6 pour un stock de 5 : refusé');
    }

    public function test_store_error_keeps_the_destination_and_the_notes(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 1]);

        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.store'), [
            'to_shop_id' => $this->shopB->id, 'notes' => 'Pour la vitrine',
            'items'      => [['product_id' => $product->id, 'quantity' => 9]],
        ])->assertSessionHas('error')
          ->assertSessionHasInput('to_shop_id', (string) $this->shopB->id)
          ->assertSessionHasInput('notes', 'Pour la vitrine');
    }

    public function test_create_page_escapes_product_names(): void
    {
        $html = $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.create'))->assertOk()->getContent();

        $this->assertStringContainsString('function escapeHtml', $html);
        $this->assertStringNotContainsString('<div class="fw-semibold">${p.name}</div>', $html);
        $this->assertStringNotContainsString('<div class="fw-semibold">${item.name}</div>', $html);
    }
}
