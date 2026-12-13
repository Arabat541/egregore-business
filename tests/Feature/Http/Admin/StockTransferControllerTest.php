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


    private function listTransfer(string $ref, string $status, array $extra = [], int $qty = 2, float $price = 1_000): StockTransfer
    {
        $t = StockTransfer::create(array_merge([
            'reference' => $ref, 'from_shop_id' => $this->shopA->id, 'to_shop_id' => $this->shopB->id,
            'user_id' => $this->admin->id, 'status' => $status,
        ], $extra));
        $product = Product::factory()->create(['shop_id' => $this->shopA->id]);
        StockTransferItem::create(['stock_transfer_id' => $t->id, 'product_id' => $product->id, 'quantity' => $qty, 'purchase_price' => $price]);

        return $t;
    }

    private function listRow(string $html, string $ref): string
    {
        $this->assertSame(1, preg_match('#<tr>\s*<td><strong>' . preg_quote($ref, '#') . '</strong>.*?</tr>#s', $html, $m), "Ligne $ref introuvable");

        return $m[0];
    }

    public function test_list_flags_reception_discrepancies(): void
    {
        $this->listTransfer('TRF-ECART', StockTransfer::STATUS_RECEIVED, ['reception_status' => 'discrepancy', 'received_at' => now()]);
        $this->listTransfer('TRF-OK', StockTransfer::STATUS_RECEIVED, ['reception_status' => 'ok', 'received_at' => now()]);

        $html = $this->actingAs($this->admin)->get(route('admin.stock-transfers.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Écart', $this->listRow($html, 'TRF-ECART'));
        $this->assertStringNotContainsString('Écart', $this->listRow($html, 'TRF-OK'));
    }

    public function test_list_shows_how_long_a_transfer_has_been_in_transit(): void
    {
        $this->listTransfer('TRF-BLOQUE', StockTransfer::STATUS_IN_TRANSIT, ['in_transit_at' => now()->subDays(12)]);
        $this->listTransfer('TRF-JOUR', StockTransfer::STATUS_IN_TRANSIT, ['in_transit_at' => now()]); // maintenant : « aujourd'hui » à toute heure

        $html = $this->actingAs($this->admin)->get(route('admin.stock-transfers.index'))->assertOk()->getContent();
        $this->assertStringContainsString('depuis 12 jours', $this->listRow($html, 'TRF-BLOQUE'));
        $this->assertStringContainsString("depuis aujourd'hui", html_entity_decode($this->listRow($html, 'TRF-JOUR'), ENT_QUOTES));
    }

    public function test_list_strikes_the_value_of_cancelled_transfers(): void
    {
        $this->listTransfer('TRF-ANNULE', StockTransfer::STATUS_CANCELLED, [], 3, 1_000);

        $html = $this->actingAs($this->admin)->get(route('admin.stock-transfers.index'))->assertOk()->getContent();
        $this->assertStringContainsString('<del>' . number_format(3_000, 0, ',', ' ') . ' FCFA</del>', $this->listRow($html, 'TRF-ANNULE'));
    }

    /** Transfert expédié : 4 unités ont quitté le stock source (10 → 6). */
    private function shippedTransfer(): array
    {
        $product  = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 10]);
        $transfer = StockTransfer::create([
            'reference' => 'TRF-TRANSIT', 'from_shop_id' => $this->shopA->id, 'to_shop_id' => $this->shopB->id,
            'user_id' => $this->admin->id, 'status' => StockTransfer::STATUS_PENDING,
        ]);
        StockTransferItem::create(['stock_transfer_id' => $transfer->id, 'product_id' => $product->id, 'quantity' => 4, 'purchase_price' => 1_000]);
        $this->actingAs($this->admin)->post(route('admin.stock-transfers.validate', $transfer));
        $this->assertSame(6, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame(StockTransfer::STATUS_IN_TRANSIT, $transfer->fresh()->status);

        return [$transfer, $product];
    }

    public function test_admin_can_cancel_a_transfer_in_transit_and_the_stock_goes_back_to_the_source(): void
    {
        [$transfer, $product] = $this->shippedTransfer();

        $this->actingAs($this->admin)->post(route('admin.stock-transfers.cancel', $transfer), ['cancel_reason' => 'Boutique fermée'])
            ->assertRedirect(route('admin.stock-transfers.index'))->assertSessionHas('success');

        $transfer->refresh();
        $this->assertSame(StockTransfer::STATUS_CANCELLED, $transfer->status);
        $this->assertStringContainsString('Boutique fermée', (string) $transfer->notes);
        $this->assertSame(10, (int) $product->fresh()->quantity_in_stock, 'Les 4 unités reviennent dans la boutique d\'origine');

        $movement = \App\Models\StockMovement::withoutGlobalScopes()->where('reference', 'TRF-TRANSIT')->latest('id')->first();
        $this->assertSame($this->shopA->id, (int) $movement->shop_id);
        $this->assertSame(4, (int) $movement->quantity);
        $this->assertSame(6, (int) $movement->quantity_before);
        $this->assertSame(10, (int) $movement->quantity_after);
    }

    public function test_cancelling_twice_does_not_return_the_stock_twice(): void
    {
        [$transfer, $product] = $this->shippedTransfer();

        $this->actingAs($this->admin)->post(route('admin.stock-transfers.cancel', $transfer), ['cancel_reason' => 'Erreur']);
        $this->actingAs($this->admin)->post(route('admin.stock-transfers.cancel', $transfer), ['cancel_reason' => 'Erreur'])
            ->assertSessionHas('error');

        $this->assertSame(10, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_a_received_transfer_cannot_be_cancelled(): void
    {
        $transfer = $this->listTransfer('TRF-RECU', StockTransfer::STATUS_RECEIVED, ['received_at' => now()]);

        $this->actingAs($this->admin)->post(route('admin.stock-transfers.cancel', $transfer), ['cancel_reason' => 'Test'])
            ->assertSessionHas('error');
        $this->assertSame(StockTransfer::STATUS_RECEIVED, $transfer->fresh()->status);
    }

    public function test_cancelling_a_transfer_in_transit_requires_a_reason(): void
    {
        [$transfer, $product] = $this->shippedTransfer();

        $this->actingAs($this->admin)->post(route('admin.stock-transfers.cancel', $transfer), ['cancel_reason' => ''])
            ->assertSessionHasErrors('cancel_reason');
        $this->assertSame(StockTransfer::STATUS_IN_TRANSIT, $transfer->fresh()->status);
        $this->assertSame(6, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_transfer_in_transit_page_offers_the_cancellation(): void
    {
        [$transfer] = $this->shippedTransfer();

        $this->actingAs($this->admin)->get(route('admin.stock-transfers.show', $transfer))->assertOk()
            ->assertSee('id="cancelModal"', false)
            ->assertSee(route('admin.stock-transfers.cancel', $transfer), false);
    }

    public function test_transfer_page_names_a_product_deleted_since(): void
    {
        $transfer = $this->listTransfer('TRF-SUPPR', StockTransfer::STATUS_RECEIVED, ['received_at' => now()]);
        $product  = $transfer->items()->first()->product;
        $product->update(['name' => 'Écran Galaxy A10']);
        $product->delete();

        $this->actingAs($this->admin)->get(route('admin.stock-transfers.show', $transfer))->assertOk()
            ->assertSee('Écran Galaxy A10')->assertSee('Produit supprimé');
    }

    public function test_transfer_page_keeps_the_line_breaks_of_the_notes(): void
    {
        $transfer = $this->listTransfer('TRF-NOTES', StockTransfer::STATUS_CANCELLED, ['notes' => "Pour la vitrine\n\n[ANNULÉ] Boutique fermée"]);

        $html = $this->actingAs($this->admin)->get(route('admin.stock-transfers.show', $transfer))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<td[^>]*white-space: pre-line[^>]*>Pour la vitrine#', $html);
    }

    public function test_receive_window_does_not_accept_more_than_shipped(): void
    {
        [$transfer] = $this->shippedTransfer(); // 4 unités expédiées

        $this->actingAs($this->admin)->get(route('admin.stock-transfers.show', $transfer))->assertOk()
            ->assertSee('max="4"', false);
    }

    public function test_store_adds_up_the_same_product_listed_twice_before_checking_stock(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 5]);

        $this->actingAs($this->admin)->from(route('admin.stock-transfers.create'))->post(route('admin.stock-transfers.store'), [
            'from_shop_id' => $this->shopA->id, 'to_shop_id' => $this->shopB->id,
            'items' => [['product_id' => $product->id, 'quantity' => 3], ['product_id' => $product->id, 'quantity' => 3]],
        ])->assertRedirect(route('admin.stock-transfers.create'))->assertSessionHas('error');

        $this->assertSame(0, StockTransfer::count(), '3 + 3 = 6 pour un stock de 5 : refusé');
    }

    public function test_store_error_keeps_the_chosen_shops(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 1]);

        $this->actingAs($this->admin)->from(route('admin.stock-transfers.create'))->post(route('admin.stock-transfers.store'), [
            'from_shop_id' => $this->shopA->id, 'to_shop_id' => $this->shopB->id, 'notes' => 'Pour la vitrine',
            'items' => [['product_id' => $product->id, 'quantity' => 9]],
        ])->assertSessionHas('error')->assertSessionHasInput('to_shop_id', (string) $this->shopB->id)
          ->assertSessionHasInput('notes', 'Pour la vitrine');
    }

    public function test_create_page_escapes_product_names_and_searches_by_reference(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.stock-transfers.create'))->assertOk()->getContent();

        $this->assertStringContainsString('function escapeHtml', $html);
        $this->assertStringNotContainsString('<strong>${product.name}</strong>', $html, 'Nom de produit inséré sans échappement');
        $this->assertStringContainsString('(p.sku || \'\').toLowerCase().includes(filter)', $html);
    }
}
