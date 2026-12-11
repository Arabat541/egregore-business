<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Storefront;

use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\Shop;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CartControllerTest extends TestCase
{
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $shop = Shop::create(['name' => 'Boutique Web', 'code' => 'WEB', 'is_active' => true]);
        $this->product = Product::factory()->create([
            'shop_id' => $shop->id, 'is_active' => true, 'quantity_in_stock' => 10, 'normal_price' => 5_000,
        ]);
    }

    private function order()
    {
        return $this->post(route('storefront.checkout.store'), [
            'customer_name' => 'Aya Konan', 'customer_phone' => '0701020304',
            'payment_method' => 'cash_on_delivery', 'delivery_method' => 'pickup',
        ]);
    }

    public function test_order_goes_through_after_changing_the_quantity_in_the_cart(): void
    {
        // Parcours réel : ajouter, cliquer sur « + » (le formulaire envoie du texte), commander.
        $this->post(route('storefront.cart.add'), ['product_id' => (string) $this->product->id, 'quantity' => '1']);
        $this->patch(route('storefront.cart.update'), ['product_id' => (string) $this->product->id, 'quantity' => '2']);

        $this->order()->assertSessionHasNoErrors();

        $this->assertSame(1, OnlineOrder::count());
        $this->assertSame(8, (int) $this->product->fresh()->quantity_in_stock);
    }

    public function test_updating_a_product_that_is_not_in_the_cart_adds_nothing(): void
    {
        $this->patch(route('storefront.cart.update'), ['product_id' => (string) $this->product->id, 'quantity' => '2']);

        $this->assertSame([], session('cart', []));
    }

    public function test_cart_saved_with_text_quantity_before_the_fix_still_orders(): void
    {
        // Panier d'un client ouvert avant la correction : quantité restée en texte.
        session()->put('cart', [$this->product->id => ['quantity' => '2', 'shop_id' => $this->product->shop_id]]);

        $this->order()->assertSessionHasNoErrors();

        $this->assertSame(1, OnlineOrder::count());
        $this->assertSame(8, (int) $this->product->fresh()->quantity_in_stock);
    }

    public function test_cart_refuses_more_than_the_maximum_per_product(): void
    {
        $this->post(route('storefront.cart.add'), ['product_id' => $this->product->id, 'quantity' => 6])
            ->assertSessionHas('error');
        $this->assertSame([], session('cart', []));

        $this->post(route('storefront.cart.add'), ['product_id' => $this->product->id, 'quantity' => 5]);
        $this->patch(route('storefront.cart.update'), ['product_id' => $this->product->id, 'quantity' => '9'])
            ->assertSessionHas('error');
        $this->assertSame(5, session('cart')[$this->product->id]['quantity']);
    }

    public function test_order_above_the_maximum_per_product_is_refused_and_stock_kept(): void
    {
        // Panier fabriqué à la main (ou ouvert avant la limite) : la commande vérifie aussi.
        session()->put('cart', [$this->product->id => ['quantity' => 10, 'shop_id' => $this->product->shop_id]]);

        $this->order()->assertSessionHas('error');

        $this->assertSame(0, OnlineOrder::count());
        $this->assertSame(10, (int) $this->product->fresh()->quantity_in_stock);
    }

    public function test_pending_orders_older_than_48_hours_are_cancelled_and_stock_returned(): void
    {
        $this->post(route('storefront.cart.add'), ['product_id' => $this->product->id, 'quantity' => 3]);
        $this->order();
        $old = OnlineOrder::firstOrFail();

        $this->travel(47)->hours();
        $this->post(route('storefront.cart.add'), ['product_id' => $this->product->id, 'quantity' => 2]);
        $this->order();
        $recent = OnlineOrder::latest('id')->firstOrFail();
        $this->assertSame(5, (int) $this->product->fresh()->quantity_in_stock);

        $this->travel(2)->hours(); // la première a 49 h, la seconde 2 h
        $this->artisan('app:expire-online-orders')->assertSuccessful();

        $this->assertSame(OnlineOrder::STATUS_CANCELLED, $old->fresh()->status);
        $this->assertSame(OnlineOrder::STATUS_PENDING, $recent->fresh()->status);
        $this->assertSame(8, (int) $this->product->fresh()->quantity_in_stock);
    }
}
