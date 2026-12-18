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

        // Une boutique ne reçoit des transferts que si une caissière active peut les réceptionner.
        $this->cashierFor($this->shopB);
    }

    public function test_store_ships_at_once_and_notifies_the_destination_cashiers_not_the_admin(): void
    {
        $product  = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 10]);
        $cashierB = User::role('caissiere')->where('shop_id', $this->shopB->id)->first();

        $response = $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.store'), [
            'to_shop_id' => $this->shopB->id,
            'items'      => [['product_id' => $product->id, 'quantity' => 3]],
        ]);

        $transfer = StockTransfer::first();
        $response->assertRedirect(route('cashier.stock-transfers.index'));
        $this->assertSame($this->shopA->id, $transfer->from_shop_id);
        $this->assertSame($this->shopB->id, $transfer->to_shop_id);
        $this->assertSame(StockTransfer::STATUS_IN_TRANSIT, $transfer->status);
        $this->assertSame($this->cashierA->id, $transfer->sent_by);
        $this->assertSame(7, $product->fresh()->quantity_in_stock, 'Le stock part tout de suite, sans validation admin');

        $this->assertSame(1, Notification::where('user_id', $cashierB->id)->count());
        $this->assertSame(0, Notification::where('user_id', $this->adminNoShop->id)->count());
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
        // Caissière d'une boutique qui n'est ni l'origine ni la destination du transfert.
        // (La boutique d'origine peut désormais consulter sa demande, en lecture seule.)
        $shopC = Shop::create(['name' => 'Boutique C', 'code' => 'SHC', 'is_active' => true]);
        $foreignCashier = User::factory()->create(['shop_id' => $shopC->id, 'is_active' => true]);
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

    private function outgoing(string $status, array $extra = []): StockTransfer
    {
        $product  = Product::factory()->create(['shop_id' => $this->shopA->id, 'name' => 'Écran A10']);
        $transfer = StockTransfer::create(array_merge([
            'reference' => 'TRF-SORTANT', 'from_shop_id' => $this->shopA->id, 'to_shop_id' => $this->shopB->id,
            'user_id' => $this->cashierA->id, 'status' => $status,
        ], $extra));
        \App\Models\StockTransferItem::create(['stock_transfer_id' => $transfer->id, 'product_id' => $product->id, 'quantity' => 3, 'purchase_price' => 1_000]);

        return $transfer;
    }

    public function test_cashier_asked_for_parts_sees_ship_and_refuse_buttons(): void
    {
        $transfer = $this->outgoing(StockTransfer::STATUS_PENDING);

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.show', $transfer))->assertOk()
            ->assertSee('Écran A10')
            ->assertSee(route('cashier.stock-transfers.ship', $transfer), false)
            ->assertSee(route('cashier.stock-transfers.refuse', $transfer), false)
            ->assertDontSee("l'administrateur", false)
            ->assertDontSee(route('cashier.stock-transfers.receive', $transfer), false);

        $this->get(route('cashier.stock-transfers.index'))->assertOk()->assertSee('1 à traiter');
    }

    public function test_cashier_ships_a_request_and_the_requesting_shop_is_notified(): void
    {
        $transfer  = $this->outgoing(StockTransfer::STATUS_PENDING);
        $product   = $transfer->items()->first()->product;
        $product->update(['quantity_in_stock' => 10]);
        $requester = User::role('caissiere')->where('shop_id', $this->shopB->id)->first();

        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.ship', $transfer))
            ->assertRedirect(route('cashier.stock-transfers.show', $transfer))->assertSessionHas('success');

        $this->assertSame(StockTransfer::STATUS_IN_TRANSIT, $transfer->fresh()->status);
        $this->assertSame(7, $product->fresh()->quantity_in_stock);
        $this->assertSame(1, Notification::where('user_id', $requester->id)->count());

        // Double clic : la seconde expédition est refusée, le stock ne sort pas deux fois.
        $this->post(route('cashier.stock-transfers.ship', $transfer))->assertSessionHas('error');
        $this->assertSame(7, $product->fresh()->quantity_in_stock);
    }

    public function test_cashier_refuses_a_request_with_a_reason(): void
    {
        $transfer = $this->outgoing(StockTransfer::STATUS_PENDING);

        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.refuse', $transfer), ['reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->post(route('cashier.stock-transfers.refuse', $transfer), ['reason' => 'Plus en stock'])
            ->assertRedirect(route('cashier.stock-transfers.show', $transfer));

        $this->assertSame(StockTransfer::STATUS_CANCELLED, $transfer->fresh()->status);
        $this->assertStringContainsString('Plus en stock', $transfer->fresh()->notes);
    }

    public function test_only_the_shop_holding_the_parts_can_ship_or_refuse(): void
    {
        $transfer  = $this->outgoing(StockTransfer::STATUS_PENDING);
        $requester = User::role('caissiere')->where('shop_id', $this->shopB->id)->first();

        $this->actingAs($requester)->post(route('cashier.stock-transfers.ship', $transfer))->assertForbidden();
        $this->post(route('cashier.stock-transfers.refuse', $transfer), ['reason' => 'x'])->assertForbidden();

        // Un transfert déjà parti ne se refuse plus côté caissière : seul l'admin peut l'annuler.
        $inTransit = $this->outgoing(StockTransfer::STATUS_IN_TRANSIT, ['reference' => 'TRF-PARTI', 'in_transit_at' => now()]);
        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.refuse', $inTransit), ['reason' => 'x'])->assertSessionHas('error');

        $this->assertSame(StockTransfer::STATUS_PENDING, $transfer->fresh()->status);
        $this->assertSame(StockTransfer::STATUS_IN_TRANSIT, $inTransit->fresh()->status);
    }

    public function test_cashier_sees_her_outgoing_transfer_in_transit_without_the_receive_form(): void
    {
        $transfer = $this->outgoing(StockTransfer::STATUS_IN_TRANSIT, ['in_transit_at' => now()]);

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.show', $transfer))->assertOk()
            ->assertSee('En attente de réception par Boutique B')
            ->assertDontSee('id="receiveModal"', false)
            ->assertDontSee(route('cashier.stock-transfers.receive', $transfer), false);

        // La réception reste réservée à la boutique destination.
        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.receive', $transfer), [
            'items' => [['item_id' => $transfer->items()->first()->id, 'quantity_received' => 3]],
        ])->assertForbidden();
        $this->assertSame(StockTransfer::STATUS_IN_TRANSIT, $transfer->fresh()->status);
    }

    public function test_cashier_sees_why_her_outgoing_request_was_cancelled(): void
    {
        $transfer = $this->outgoing(StockTransfer::STATUS_CANCELLED, ['notes' => "Pour la vitrine\n\n[ANNULÉ] Stock déjà envoyé hier"]);

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.show', $transfer))->assertOk()
            ->assertSee('Transfert annulé')
            ->assertSee('[ANNULÉ] Stock déjà envoyé hier');
    }

    public function test_a_cashier_of_another_shop_still_cannot_open_the_transfer(): void
    {
        $transfer = $this->outgoing(StockTransfer::STATUS_PENDING);
        $shopC    = Shop::create(['name' => 'Boutique C', 'code' => 'SHC', 'is_active' => true]);
        $cashierC = User::factory()->create(['shop_id' => $shopC->id, 'is_active' => true]);
        $cashierC->assignRole('caissiere');

        $this->actingAs($cashierC)->get(route('cashier.stock-transfers.show', $transfer))->assertForbidden();
    }

    public function test_outgoing_requests_list_links_to_their_page(): void
    {
        $transfer = $this->outgoing(StockTransfer::STATUS_PENDING);

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.index'))->assertOk()
            ->assertSee(route('cashier.stock-transfers.show', $transfer), false);
    }

    private function incomingInTransit(): StockTransfer
    {
        $product  = Product::factory()->create(['shop_id' => $this->shopB->id, 'name' => 'Batterie J5']);
        $transfer = StockTransfer::create([
            'reference' => 'TRF-ENTRANT', 'from_shop_id' => $this->shopB->id, 'to_shop_id' => $this->shopA->id,
            'user_id' => $this->adminNoShop->id, 'status' => StockTransfer::STATUS_IN_TRANSIT, 'in_transit_at' => now(),
        ]);
        StockTransferItem::create(['stock_transfer_id' => $transfer->id, 'product_id' => $product->id, 'quantity' => 4, 'purchase_price' => 1_000]);

        return $transfer;
    }

    public function test_incoming_transfer_page_names_a_product_deleted_since(): void
    {
        $transfer = $this->incomingInTransit();
        $transfer->items()->first()->product->delete();

        $html = $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.show', $transfer))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'Batterie J5'), 'Nom dans la liste des articles et dans la fenêtre de réception');
        $this->assertStringContainsString('Produit supprimé', $html);
    }

    public function test_receive_window_does_not_accept_more_than_shipped(): void
    {
        $transfer = $this->incomingInTransit();

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.show', $transfer))->assertOk()
            ->assertSee('max="4"', false);
    }

    public function test_unexpected_receive_error_does_not_show_technical_details(): void
    {
        $transfer = $this->incomingInTransit();
        // Panne de base de données simulée : l'enregistrement du mouvement de stock échoue (erreur SQLSTATE).
        \Illuminate\Support\Facades\Schema::drop('stock_movements');

        $this->actingAs($this->cashierA)->from(route('cashier.stock-transfers.show', $transfer))
            ->post(route('cashier.stock-transfers.receive', $transfer), [
                'items' => [['item_id' => $transfer->items()->first()->id, 'quantity_received' => 4]],
            ])->assertSessionHas('error', fn ($msg) => !str_contains($msg, 'SQLSTATE'));
    }

    private function cashierFor(Shop $shop): User
    {
        $u = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $u->assignRole('caissiere');

        return $u;
    }

    public function test_create_form_blocks_double_submit(): void
    {
        $this->cashierFor($this->shopB);
        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.create'))->assertOk()
            ->assertSee('id="transferForm"', false)
            ->assertSee('transferForm.dataset.sent', false);
    }

    public function test_create_form_restores_selected_products_after_a_refusal(): void
    {
        $this->cashierFor($this->shopB);
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 1]);

        $this->actingAs($this->cashierA)->from(route('cashier.stock-transfers.create'))
            ->post(route('cashier.stock-transfers.store'), [
                'to_shop_id' => $this->shopB->id,
                'items'      => [['product_id' => $product->id, 'quantity' => 5]],
            ])->assertRedirect(route('cashier.stock-transfers.create'));

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.create'))->assertOk()
            ->assertSee('const oldItems = [{"product_id":' . $product->id . ',"quantity":5}]', false);
    }

    public function test_cashier_never_sees_purchase_prices(): void
    {
        $this->cashierFor($this->shopB);
        Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 3, 'purchase_price' => 4_321]);
        $this->actingAs($this->cashierA)->getJson(route('cashier.stock-transfers.my-products'))->assertOk()
            ->assertJsonMissingPath('0.purchase_price');

        $transfer = $this->incomingInTransit();
        $transfer->items()->update(['purchase_price' => 4_321]);
        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.show', $transfer))->assertOk()
            ->assertDontSee('Prix unitaire')->assertDontSee('17 284');
        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.index'))->assertOk()
            ->assertDontSee('Valeur')->assertDontSee('17 284');
    }

    public function test_only_shops_with_an_active_cashier_are_offered_as_destination(): void
    {
        $shopC = Shop::create(['name' => 'Boutique Vide', 'code' => 'SHC', 'is_active' => true]);
        $this->cashierFor($this->shopB);
        $product = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 10]);

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.create'))->assertOk()
            ->assertSee('Boutique B')->assertDontSee('Boutique Vide');

        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.store'), [
            'to_shop_id' => $shopC->id,
            'items'      => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('to_shop_id');
        $this->assertSame(0, StockTransfer::count());
    }

    public function test_receive_window_reopens_with_typed_quantities_after_a_refusal(): void
    {
        $transfer = $this->incomingInTransit();
        $itemId   = $transfer->items()->first()->id;

        $this->actingAs($this->cashierA)->from(route('cashier.stock-transfers.show', $transfer))
            ->post(route('cashier.stock-transfers.receive', $transfer), [
                'items' => [['item_id' => $itemId, 'quantity_received' => 9]],
                'reception_notes' => 'Carton ouvert',
            ])->assertSessionHas('error');

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.show', $transfer))->assertOk()
            ->assertSee('value="9"', false)
            ->assertSee('Carton ouvert')
            ->assertSee("new bootstrap.Modal(document.getElementById('receiveModal')).show()", false);
    }
}
