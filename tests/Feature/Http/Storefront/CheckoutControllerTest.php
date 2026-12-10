<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Storefront;

use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\Shop;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Tests HTTP du tunnel de commande boutique en ligne (public, non authentifié).
 */
final class CheckoutControllerTest extends TestCase
{
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        // ProductObserver notifie les admins sur certains changements de stock.
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->shop = Shop::create(['name' => 'Boutique Web', 'code' => 'WEB', 'is_active' => true]);
    }

    private function putInSession(Product $product, int $quantity): void
    {
        session()->put('cart', [
            $product->id => ['quantity' => $quantity, 'shop_id' => $product->shop_id],
        ]);
    }

    // ── index() ──────────────────────────────────────────────────────────────

    public function test_index_redirects_to_cart_when_empty(): void
    {
        $response = $this->get(route('storefront.checkout'));

        $response->assertRedirect(route('storefront.cart'));
        $response->assertSessionHas('error');
    }

    public function test_index_shows_checkout_page_with_cart_items(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'is_active'         => true,
            'quantity_in_stock' => 10,
            'normal_price'      => 5_000,
        ]);
        $this->putInSession($product, 2);

        $response = $this->get(route('storefront.checkout'));

        $response->assertOk();
        $response->assertViewHas('total', 10_000.0);
        $response->assertViewHas('cartItems', fn ($items) => count($items) === 1);
    }

    public function test_index_clears_cart_and_redirects_when_products_no_longer_available(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'is_active'         => false, // plus disponible
            'quantity_in_stock' => 10,
        ]);
        $this->putInSession($product, 1);

        $response = $this->get(route('storefront.checkout'));

        $response->assertRedirect(route('storefront.cart'));
        $response->assertSessionHas('error');
        $this->assertEmpty(session()->get('cart'));
    }

    // ── store() ──────────────────────────────────────────────────────────────

    private function validOrderPayload(): array
    {
        return [
            'customer_name'    => 'Aya Konan',
            'customer_phone'   => '0700000000',
            'customer_email'   => 'aya@example.com',
            'customer_address' => 'Cocody',
            'customer_city'    => 'Abidjan',
            'payment_method'   => 'cash_on_delivery',
            'delivery_method'  => 'pickup',
            'notes'            => 'Livrer le matin',
        ];
    }

    public function test_store_redirects_to_cart_when_empty(): void
    {
        $response = $this->post(route('storefront.checkout.store'), $this->validOrderPayload());

        $response->assertRedirect(route('storefront.cart'));
        $response->assertSessionHas('error');
        $this->assertSame(0, OnlineOrder::count());
    }

    public function test_store_requires_customer_name_and_phone(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 5,
        ]);
        $this->putInSession($product, 1);

        $response = $this->post(route('storefront.checkout.store'), [
            'payment_method'  => 'cash_on_delivery',
            'delivery_method' => 'pickup',
        ]);

        $response->assertSessionHasErrors(['customer_name', 'customer_phone']);
        $this->assertSame(0, OnlineOrder::count());
    }

    /** Le suivi exige au moins 8 chiffres : la commande doit donc les exiger aussi. */
    public function test_store_rejects_a_phone_too_short_to_track_the_order(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'is_active' => true]);
        $this->putInSession($product, 1);

        $response = $this->post(route('storefront.checkout.store'), [
            'customer_name'   => 'Client',
            'customer_phone'  => '07 12',
            'payment_method'  => 'cash_on_delivery',
            'delivery_method' => 'pickup',
        ]);

        $response->assertSessionHasErrors('customer_phone');
        $this->assertSame(0, OnlineOrder::count());
    }

    public function test_store_creates_order_deducts_stock_and_clears_cart(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'is_active'         => true,
            'quantity_in_stock' => 10,
            'normal_price'      => 7_500,
        ]);
        $this->putInSession($product, 3);

        $response = $this->post(route('storefront.checkout.store'), $this->validOrderPayload());

        $this->assertSame(1, OnlineOrder::count());
        $order = OnlineOrder::first();

        $response->assertRedirect(route('storefront.order.confirmation', ['token' => $order->confirmation_token]));
        $response->assertSessionHas('success');

        $this->assertSame(7, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame(22_500.0, (float) $order->total_amount);
        $this->assertSame('Aya Konan', $order->customer_name);
        $this->assertSame(1, $order->items()->count());
        $this->assertEmpty(session()->get('cart', []));
    }

    public function test_store_is_rate_limited_to_protect_the_stock(): void
    {
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'is_active' => true, 'quantity_in_stock' => 100, 'normal_price' => 1_000,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->putInSession($product, 1);
            $this->post(route('storefront.checkout.store'), $this->validOrderPayload())->assertRedirect();
        }

        $this->putInSession($product, 1);
        $this->post(route('storefront.checkout.store'), $this->validOrderPayload())->assertStatus(429);

        $this->assertSame(5, OnlineOrder::count());
        $this->assertSame(95, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_store_splits_into_one_order_per_shop(): void
    {
        $shopB = Shop::create(['name' => 'Boutique B', 'code' => 'WEB2', 'is_active' => true]);

        $productA = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'normal_price' => 1_000]);
        $productB = Product::factory()->create(['shop_id' => $shopB->id, 'quantity_in_stock' => 5, 'normal_price' => 2_000]);

        session()->put('cart', [
            $productA->id => ['quantity' => 1, 'shop_id' => $productA->shop_id],
            $productB->id => ['quantity' => 1, 'shop_id' => $productB->shop_id],
        ]);

        $this->post(route('storefront.checkout.store'), $this->validOrderPayload());

        $this->assertSame(2, OnlineOrder::count());
        $this->assertSame(1, OnlineOrder::where('shop_id', $this->shop->id)->count());
        $this->assertSame(1, OnlineOrder::where('shop_id', $shopB->id)->count());
    }

    public function test_store_fails_when_stock_insufficient_and_creates_no_order(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'is_active'         => true,
            'quantity_in_stock' => 2,
        ]);
        // Le panier réclame plus que ce qui est réellement disponible
        // (simule un stock vendu ailleurs entre l'ajout au panier et la commande).
        $this->putInSession($product, 2);
        $product->update(['quantity_in_stock' => 1]);

        $response = $this->post(route('storefront.checkout.store'), $this->validOrderPayload());

        $response->assertRedirect(route('storefront.cart'));
        $response->assertSessionHas('error');
        $this->assertSame(0, OnlineOrder::count());
        $this->assertSame(1, (int) $product->fresh()->quantity_in_stock);
    }

    // ── confirmation() ───────────────────────────────────────────────────────

    public function test_confirmation_shows_order(): void
    {
        $order = OnlineOrder::create([
            'shop_id'         => $this->shop->id,
            'customer_name'   => 'Test Client',
            'customer_phone'  => '0700000001',
            'subtotal'        => 5_000,
            'shipping_cost'   => 0,
            'total_amount'    => 5_000,
            'payment_method'  => 'cash_on_delivery',
            'delivery_method' => 'pickup',
        ]);

        $response = $this->get(route('storefront.order.confirmation', ['token' => $order->confirmation_token]));

        $response->assertOk();
        $response->assertViewHas('order', fn ($o) => $o->id === $order->id);
    }

    public function test_confirmation_404_for_unknown_token(): void
    {
        $response = $this->get(route('storefront.order.confirmation', ['token' => 'unknown-token']));

        $response->assertNotFound();
    }

    // ── trackOrder() ─────────────────────────────────────────────────────────

    public function test_track_order_finds_by_order_number(): void
    {
        $order = OnlineOrder::create([
            'shop_id'         => $this->shop->id,
            'customer_name'   => 'Test Client',
            'customer_phone'  => '0700000001',
            'subtotal'        => 5_000,
            'shipping_cost'   => 0,
            'total_amount'    => 5_000,
            'payment_method'  => 'cash_on_delivery',
            'delivery_method' => 'pickup',
        ]);

        // Le téléphone peut être tapé avec espaces ou indicatif.
        $response = $this->post(route('storefront.track.search'), [
            'order_number'   => $order->order_number,
            'customer_phone' => '+225 07 00 00 00 01',
        ]);

        $response->assertOk();
        $response->assertViewHas('order', fn ($o) => $o->id === $order->id);
    }

    /** Le numéro de commande se devine : sans le bon téléphone, rien n'est montré. */
    public function test_track_order_with_wrong_phone_shows_nothing(): void
    {
        $order = OnlineOrder::create([
            'shop_id'         => $this->shop->id,
            'customer_name'   => 'Cliente Secrète',
            'customer_phone'  => '0700000001',
            'subtotal'        => 5_000,
            'shipping_cost'   => 0,
            'total_amount'    => 5_000,
            'payment_method'  => 'cash_on_delivery',
            'delivery_method' => 'pickup',
        ]);

        foreach (['0799999999', ''] as $phone) {
            $response = $this->post(route('storefront.track.search'), [
                'order_number'   => $order->order_number,
                'customer_phone' => $phone,
            ]);
            $response->assertRedirect();
            $this->assertStringNotContainsString('Cliente Secrète', (string) $response->getContent());
        }
    }

    /** Deviner le téléphone d'UNE commande : 5 essais par minute, puis blocage. */
    public function test_track_order_limits_guesses_on_one_order(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('storefront.track.search'), ['order_number' => 'WEB-20260101-0001', 'customer_phone' => "070000000{$i}"])
                ->assertRedirect();
        }

        $this->post(route('storefront.track.search'), ['order_number' => 'WEB-20260101-0001', 'customer_phone' => '0700000009'])
            ->assertStatus(429);

        // Un autre client derrière la même adresse IP (réseau mobile partagé) n'est pas bloqué.
        $this->post(route('storefront.track.search'), ['order_number' => 'WEB-20260101-0002', 'customer_phone' => '0700000001'])
            ->assertRedirect();
    }

    /** Une adresse IP partagée par beaucoup de clients garde une marge, mais reste plafonnée. */
    public function test_track_order_is_capped_per_ip_with_room_for_shared_networks(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->post(route('storefront.track.search'), ['order_number' => sprintf('WEB-20260101-%04d', $i), 'customer_phone' => '0700000001'])
                ->assertRedirect();
        }

        $this->post(route('storefront.track.search'), ['order_number' => 'WEB-20260101-0099', 'customer_phone' => '0700000001'])
            ->assertStatus(429);
    }

    public function test_track_order_not_found_shows_error(): void
    {
        $response = $this->post(route('storefront.track.search'), ['order_number' => 'WEB-99999999-9999', 'customer_phone' => '0700000001']);

        $response->assertRedirect();
        $response->assertSessionHas('error');
    }
}
