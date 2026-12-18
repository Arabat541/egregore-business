<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\Notification;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Une caissière demande des pièces à une autre boutique ; la caissière de cette boutique expédie. */
final class StockTransferRequestTest extends TestCase
{
    private Shop $shopA;
    private Shop $shopB;
    private User $cashierA;
    private User $admin;
    private User $cashierB;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $this->shopA    = Shop::create(['name' => 'Boutique A', 'code' => 'SHA', 'is_active' => true]);
        $this->shopB    = Shop::create(['name' => 'Boutique B', 'code' => 'SHB', 'is_active' => true]);
        $this->cashierA = User::factory()->create(['shop_id' => $this->shopA->id, 'is_active' => true]);
        $this->cashierA->assignRole('caissiere');
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->cashierB = User::factory()->create(['shop_id' => $this->shopB->id, 'is_active' => true]);
        $this->cashierB->assignRole('caissiere');
    }

    private function productIn(Shop $shop, int $stock, array $attrs = []): Product
    {
        return Product::factory()->create(array_merge(['shop_id' => $shop->id, 'quantity_in_stock' => $stock, 'is_active' => true], $attrs));
    }

    public function test_request_page_offers_other_active_shops_as_source(): void
    {
        Shop::create(['name' => 'Boutique Fermée', 'code' => 'SHC', 'is_active' => false]);

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.request'))->assertOk()
            ->assertSee('Demander des pièces')
            ->assertSee('name="from_shop_id"', false)
            ->assertSee('Boutique B')
            ->assertDontSee('Boutique Fermée')
            ->assertDontSee('<option value="' . $this->shopA->id . '"', false);
    }

    public function test_source_shop_products_show_stock_without_purchase_price(): void
    {
        $this->productIn($this->shopB, 5, ['name' => 'Écran B', 'purchase_price' => 4_321]);
        $this->productIn($this->shopB, 0, ['name' => 'Épuisé B']);
        $this->productIn($this->shopB, 3, ['name' => 'Inactif B', 'is_active' => false]);

        $json = $this->actingAs($this->cashierA)->getJson(route('cashier.stock-transfers.shop-products', $this->shopB))->assertOk();
        $this->assertSame(['Écran B'], collect($json->json())->pluck('name')->all());
        $this->assertSame(5, $json->json('0.quantity'));
        $this->assertStringNotContainsString('4321', $json->getContent());

        $this->getJson(route('cashier.stock-transfers.shop-products', $this->shopA))->assertNotFound();
        $closed = Shop::create(['name' => 'Fermée', 'code' => 'SHD', 'is_active' => false]);
        $this->getJson(route('cashier.stock-transfers.shop-products', $closed))->assertNotFound();
    }

    public function test_request_creates_pending_transfer_and_notifies_the_cashiers_holding_the_parts(): void
    {
        $product = $this->productIn($this->shopB, 8);

        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.request.store'), [
            'from_shop_id' => $this->shopB->id,
            'items'        => [['product_id' => $product->id, 'quantity' => 3]],
            'notes'        => 'Client en attente',
        ])->assertRedirect(route('cashier.stock-transfers.index'))->assertSessionHas('success');

        $t = StockTransfer::first();
        $this->assertSame([$this->shopB->id, $this->shopA->id, StockTransfer::STATUS_PENDING, $this->cashierA->id],
            [$t->from_shop_id, $t->to_shop_id, $t->status, $t->user_id]);
        $this->assertSame(3, $t->items->first()->quantity);
        $this->assertSame(8, $product->fresh()->quantity_in_stock, 'Rien ne bouge avant l\'expédition');
        $this->assertSame(1, Notification::where('user_id', $this->cashierB->id)->where('type', Notification::TYPE_STOCK_TRANSFER_REQUESTED)->count());
        $this->assertSame(0, Notification::where('user_id', $this->admin->id)->count());
    }

    public function test_request_refuses_product_of_another_shop_and_quantity_above_stock(): void
    {
        $mine  = $this->productIn($this->shopA, 10);
        $there = $this->productIn($this->shopB, 2);

        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.request.store'), [
            'from_shop_id' => $this->shopB->id, 'items' => [['product_id' => $mine->id, 'quantity' => 1]],
        ])->assertSessionHas('error');
        $this->post(route('cashier.stock-transfers.request.store'), [
            'from_shop_id' => $this->shopB->id, 'items' => [['product_id' => $there->id, 'quantity' => 3]],
        ])->assertSessionHas('error');
        $this->post(route('cashier.stock-transfers.request.store'), [
            'from_shop_id' => $this->shopA->id, 'items' => [['product_id' => $mine->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('from_shop_id');

        $this->assertSame(0, StockTransfer::count());
    }

    public function test_request_is_listed_then_received_once_shipped(): void
    {
        $product = $this->productIn($this->shopB, 8, ['name' => 'Batterie demandée']);
        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.request.store'), [
            'from_shop_id' => $this->shopB->id, 'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ]);
        $t = StockTransfer::first();

        $this->get(route('cashier.stock-transfers.index'))->assertOk()
            ->assertSeeInOrder(['Mes demandes de pièces', $t->reference, 'Boutique B']);

        $this->actingAs($this->cashierB)->post(route('cashier.stock-transfers.ship', $t))->assertSessionHas('success');
        $item = $t->items()->first();
        $this->actingAs($this->cashierA)->post(route('cashier.stock-transfers.receive', $t), [
            'items' => [['item_id' => $item->id, 'quantity_received' => 3]],
        ]);

        $this->assertSame(StockTransfer::STATUS_RECEIVED, $t->fresh()->status);
        $this->assertSame(5, $product->fresh()->quantity_in_stock);
        $this->assertSame(3, Product::withoutGlobalScope('shop')->where('shop_id', $this->shopA->id)->where('name', 'Batterie demandée')->value('quantity_in_stock'));
    }

    public function test_menu_and_buttons_offer_sending_and_requesting(): void
    {
        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.index'))->assertOk()
            ->assertSee('Envoyer des pièces')
            ->assertSee('Demander des pièces')
            ->assertSee(route('cashier.stock-transfers.request'), false)
            ->assertDontSee('Transferts entrants');
    }

    public function test_request_form_blocks_double_submit(): void
    {
        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.request'))->assertOk()
            ->assertSee('transferForm.dataset.sent', false);
    }
}
