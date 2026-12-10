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

    public function test_guessable_invoice_number_masks_customer_name(): void
    {
        $this->get(route('track.sale', $this->sale->invoice_number))
            ->assertOk()
            ->assertSee('Kouamé K.')
            ->assertDontSee('Konan');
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
}
