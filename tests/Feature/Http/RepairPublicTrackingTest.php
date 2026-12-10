<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Customer;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use App\Services\ThermalPrinterService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Suivi public : par numéro (devinable) = avancement seulement ; le nom du client
 * et l'IMEI ne s'affichent qu'avec le jeton secret du QR code.
 */
final class RepairPublicTrackingTest extends TestCase
{
    private Repair $repair;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $shop          = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
        $customer = Customer::factory()->create(['shop_id' => $shop->id, 'first_name' => 'Aminata', 'last_name' => 'Kone']);

        $this->repair = Repair::create([
            'shop_id' => $shop->id, 'customer_id' => $customer->id, 'created_by' => $this->cashier->id,
            'device_type' => 'smartphone', 'device_brand' => 'Samsung', 'device_model' => 'A54',
            'device_imei' => '356789012345678', 'reported_issue' => 'Écran', 'status' => Repair::STATUS_DELIVERED,
            'estimated_cost' => 10_000, 'amount_paid' => 0,
        ]);
    }

    public function test_tracking_by_number_shows_progress_but_not_who_owns_the_device(): void
    {
        $this->get(route('track.repair', $this->repair->repair_number))
            ->assertOk()
            ->assertSee('Samsung')
            ->assertDontSee('Aminata')
            ->assertDontSee('5678'); // pas même l'IMEI masqué
    }

    public function test_tracking_by_secret_token_shows_full_details(): void
    {
        $this->get(route('track.repair-token', $this->repair->publicToken()))
            ->assertOk()
            ->assertSee('Aminata K.');
    }

    public function test_printed_qr_codes_carry_the_secret_token_not_the_number(): void
    {
        $url = app(ThermalPrinterService::class)->getRepairTrackingUrl($this->repair);

        $this->assertStringContainsString('/track/reparation/', $url);
        $this->assertStringNotContainsString($this->repair->repair_number, $url);
        $this->assertNotNull($this->repair->fresh()->public_token);
    }

    public function test_sav_search_understands_the_new_qr_code(): void
    {
        $url = route('track.repair-token', $this->repair->publicToken());

        $this->actingAs($this->cashier)->getJson(route('sav.search-repair', ['q' => $url]))
            ->assertOk()
            ->assertJsonFragment(['repair_number' => $this->repair->repair_number]);
    }
}
