<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Customer;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Tests\TestCase;

final class PublicTrackingControllerTest extends TestCase
{
    private Sale $sale;

    protected function setUp(): void
    {
        parent::setUp();

        $shop     = Shop::create(['name' => 'Boutique', 'code' => 'TST', 'is_active' => true]);
        $user     = User::factory()->create(['shop_id' => $shop->id]);
        $customer = Customer::factory()->create([
            'shop_id' => $shop->id, 'first_name' => 'Kouamé', 'last_name' => 'Konan', 'phone' => '0712345678',
        ]);

        $this->sale = Sale::create([
            'shop_id' => $shop->id, 'user_id' => $user->id, 'customer_id' => $customer->id,
            'client_type' => 'customer', 'subtotal' => 10_000, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => 10_000, 'amount_paid' => 10_000, 'amount_given' => 10_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
    }

    public function test_secret_link_shows_full_customer_name(): void
    {
        $this->get(route('track.receipt', $this->sale->publicToken()))
            ->assertOk()
            ->assertSee('Kouamé Konan');
    }

    public function test_guessable_invoice_number_shows_only_proof_of_purchase(): void
    {
        $product = \App\Models\Product::factory()->create(['shop_id' => $this->sale->shop_id, 'name' => 'Ecran Samsung A10']);
        \App\Models\SaleItem::create([
            'sale_id' => $this->sale->id, 'product_id' => $product->id,
            'quantity' => 2, 'unit_price' => 5_000, 'total_price' => 10_000,
        ]);

        // Le numéro se devine (date + compteur) : ni client, ni articles, ni prix.
        $this->get(route('track.sale', $this->sale->invoice_number))
            ->assertOk()
            ->assertSee($this->sale->invoice_number)
            ->assertSee('10 000')
            ->assertDontSee('Kouamé')
            ->assertDontSee('Ecran Samsung A10');

        // Le QR code secret du reçu garde le détail complet.
        $this->get(route('track.receipt', $this->sale->publicToken()))
            ->assertOk()
            ->assertSee('Ecran Samsung A10');
    }

    public function test_wrong_token_is_not_found(): void
    {
        $this->sale->publicToken();

        $this->get(route('track.receipt', str_repeat('x', 40)))->assertNotFound();
    }

    public function test_public_pages_are_rate_limited(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->get(route('track.sale', 'VTE-00000000-' . $i));
        }

        $this->get(route('track.sale', $this->sale->invoice_number))->assertStatus(429);
    }

    public function test_printing_a_ticket_creates_the_secret_token(): void
    {
        $this->assertNull($this->sale->fresh()->public_token);

        app(\App\Services\ThermalPrinterService::class)->getSaleTicketData($this->sale->fresh());

        $this->assertNotNull($this->sale->fresh()->public_token);
    }

    public function test_staff_of_another_shop_can_open_public_tracking_pages(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $otherShop = Shop::create(['name' => 'Autre boutique', 'code' => 'AUT', 'is_active' => true]);
        $cashier   = User::factory()->create(['shop_id' => $otherShop->id, 'is_active' => true]);
        $cashier->assignRole('caissiere');

        $repair = \App\Models\Repair::create([
            'shop_id' => $this->sale->shop_id, 'customer_id' => $this->sale->customer_id, 'created_by' => $this->sale->user_id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => 'A10',
            'reported_issue' => 'Écran cassé', 'status' => \App\Models\Repair::STATUS_IN_REPAIR,
        ]);

        // Pages publiques (QR code) : le filtre « ma boutique » des employés ne s'y applique pas.
        $this->actingAs($cashier);
        $this->get(route('track.receipt', $this->sale->publicToken()))->assertOk()->assertSee('Kouamé Konan');
        $this->get(route('track.sale', $this->sale->invoice_number))->assertOk()->assertSee($this->sale->invoice_number);
        $this->get(route('track.repair', $repair->repair_number))->assertOk();
        $this->get(route('track.repair-token', $repair->publicToken()))->assertOk()->assertSee('Kouamé K.');
    }
}
