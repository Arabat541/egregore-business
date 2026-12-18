<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Technician;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Repair;
use App\Models\SavReplacedPart;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class DashboardControllerTest extends TestCase
{
    private Shop $shop;
    private User $technician;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);

        $this->shop       = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->technician = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->technician->assignRole('technicien');
        $this->customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
    }

    public function test_sav_deductions_page_opens(): void
    {
        $this->actingAs($this->technician)->get(route('technician.sav-deductions'))->assertOk();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('technician.dashboard'));

        $response->assertRedirect(route('login'));
    }

    public function test_dashboard_computes_net_ca_after_sav_deductions(): void
    {
        \App\Models\Setting::set('technician_labor_share', 50);

        $repair = Repair::create([
            'shop_id'         => $this->shop->id,
            'customer_id'     => $this->customer->id,
            'created_by'      => $this->technician->id,
            'technician_id'   => $this->technician->id,
            'device_type'     => 'phone',
            'device_brand'    => 'Samsung',
            'device_model'    => 'A10',
            'reported_issue'  => 'Écran cassé',
            'diagnosis'       => 'Écran à remplacer',
            'status'          => Repair::STATUS_DELIVERED,
            'labor_cost'      => 10_000,
            'parts_cost'      => 0,
            'repaired_at'     => today(),
            'delivered_at'    => today(),
        ]);
        $defectiveProduct = Product::factory()->create(['shop_id' => $this->shop->id]);

        SavReplacedPart::create([
            'sav_ticket_id'          => \App\Models\SavTicket::create([
                'shop_id'           => $this->shop->id,
                'ticket_number'     => 'SAV-DASH-001',
                'type'              => 'repair_warranty',
                'issue_description' => 'Pièce défectueuse',
                'priority'          => 'medium',
                'status'            => 'open',
                'created_by'        => $this->technician->id,
            ])->id,
            'repair_id'              => $repair->id,
            'defective_product_id'   => $defectiveProduct->id,
            'technician_id'          => $this->technician->id,
            'quantity'               => 1,
            'defective_part_cost'    => 1_000,
            'replacement_part_cost'  => 1_500,
            'ca_deducted'            => true,
            'deducted_at'            => today(),
            'deducted_by'            => $this->technician->id,
        ]);

        $response = $this->actingAs($this->technician)->get(route('technician.dashboard'));

        $response->assertOk();
        // CA brut = 10 000 * 50% = 5 000, net après déduction SAV de 1 000 = 4 000
        $response->assertViewHas('stats', function ($stats) {
            return (float) $stats['ca_day_brut'] === 5_000.0
                && (float) $stats['sav_deduction_day'] === 1_000.0
                && (float) $stats['ca_day'] === 4_000.0;
        });
    }

    public function test_dashboard_ca_never_goes_negative_when_deductions_exceed_labor(): void
    {
        \App\Models\Setting::set('technician_labor_share', 50);

        $repair = Repair::create([
            'shop_id'        => $this->shop->id,
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->technician->id,
            'technician_id'  => $this->technician->id,
            'device_type'    => 'phone',
            'device_brand'   => 'Samsung',
            'device_model'   => 'A10',
            'reported_issue' => 'Test',
            'diagnosis'      => 'Test',
            'status'         => Repair::STATUS_DELIVERED,
            'labor_cost'     => 1_000,
            'parts_cost'     => 0,
            'repaired_at'    => today(),
            'delivered_at'   => today(),
        ]);
        $defectiveProduct = Product::factory()->create(['shop_id' => $this->shop->id]);

        SavReplacedPart::create([
            'sav_ticket_id' => \App\Models\SavTicket::create([
                'shop_id'           => $this->shop->id,
                'ticket_number'     => 'SAV-DASH-002',
                'type'              => 'repair_warranty',
                'issue_description' => 'Pièce défectueuse',
                'priority'          => 'medium',
                'status'            => 'open',
                'created_by'        => $this->technician->id,
            ])->id,
            'repair_id'             => $repair->id,
            'defective_product_id'  => $defectiveProduct->id,
            'technician_id'         => $this->technician->id,
            'quantity'              => 1,
            'defective_part_cost'   => 5_000, // très supérieur au CA brut (500)
            'replacement_part_cost' => 1_500,
            'ca_deducted'           => true,
            'deducted_at'           => today(),
            'deducted_by'           => $this->technician->id,
        ]);

        $response = $this->actingAs($this->technician)->get(route('technician.dashboard'));

        $response->assertViewHas('stats', fn ($stats) => (float) $stats['ca_day'] === 0.0);
    }

    private function repair(array $attrs): Repair
    {
        return Repair::create(array_merge([
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'created_by' => $this->technician->id,
            'technician_id' => $this->technician->id, 'device_type' => 'phone', 'device_brand' => 'Samsung',
            'device_model' => 'A10', 'reported_issue' => 'Test', 'labor_cost' => 0, 'parts_cost' => 0,
        ], $attrs));
    }

    public function test_share_follows_delivery_date_like_the_admin_dashboard(): void
    {
        \App\Models\Setting::set('technician_labor_share', 50);
        // Réparée le mois dernier, livrée aujourd'hui : compte aujourd'hui et ce mois-ci.
        $this->repair(['status' => Repair::STATUS_DELIVERED, 'labor_cost' => 10_000,
            'repaired_at' => now()->subMonthNoOverflow()->startOfMonth(), 'delivered_at' => now()]);
        // Réparée aujourd'hui, livrée le mois dernier (impossible en pratique) : ne compte pas.
        $this->repair(['status' => Repair::STATUS_DELIVERED, 'labor_cost' => 4_000,
            'repaired_at' => now(), 'delivered_at' => now()->subMonthNoOverflow()->startOfMonth()]);

        $this->actingAs($this->technician)->get(route('technician.dashboard'))->assertOk()
            ->assertViewHas('stats', fn ($s) => (float) $s['ca_day_brut'] === 5_000.0 && (float) $s['ca_month_brut'] === 5_000.0);
    }

    public function test_in_progress_list_only_holds_work_still_to_do(): void
    {
        $working = $this->repair(['status' => Repair::STATUS_IN_REPAIR, 'repair_number' => 'REP-ENCOURS']);
        $done    = $this->repair(['status' => Repair::STATUS_REPAIRED, 'repair_number' => 'REP-FINIE', 'repaired_at' => now()]);

        $this->actingAs($this->technician)->get(route('technician.dashboard'))->assertOk()
            ->assertViewHas('myRepairs', fn ($c) => $c->pluck('id')->all() === [$working->id])
            ->assertViewHas('stats', fn ($s) => $s['assigned_count'] === 1)
            ->assertViewHas('deliveredRepairs', fn ($c) => $c->pluck('id')->contains($done->id));
    }

    public function test_share_is_shown_only_once_the_device_is_delivered(): void
    {
        \App\Models\Setting::set('technician_labor_share', 50);
        $this->repair(['status' => Repair::STATUS_REPAIRED, 'labor_cost' => 6_000, 'repaired_at' => now()]);
        $this->repair(['status' => Repair::STATUS_DELIVERED, 'labor_cost' => 8_000,
            'repaired_at' => now()->subDays(3), 'delivered_at' => now()->subDay()]);

        $this->actingAs($this->technician)->get(route('technician.dashboard'))->assertOk()
            ->assertSee('à la livraison')
            ->assertDontSee('3 000 F')
            ->assertSee('4 000 F')
            ->assertSee(now()->subDay()->format('d/m/Y'));
    }

    public function test_two_technicians_cannot_take_the_same_repair(): void
    {
        $other = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $other->assignRole('technicien');
        $repair = $this->repair(['technician_id' => null, 'status' => Repair::STATUS_PAID_PENDING_DIAGNOSIS]);
        $stale  = Repair::find($repair->id); // chargée par le second avant la prise du premier

        $this->actingAs($this->technician)->post(route('technician.repairs.take-over', $repair))->assertSessionHas('success');
        $this->actingAs($other)->post(route('technician.repairs.take-over', $repair))->assertSessionHas('error');

        // Requêtes simultanées : le second a lu la réparation encore libre, son attribution doit échouer.
        $this->assertFalse($stale->claimFor($other->id));
        $this->assertSame($this->technician->id, $repair->fresh()->technician_id);
    }

    public function test_take_over_button_blocks_double_submit(): void
    {
        $this->repair(['technician_id' => null, 'status' => Repair::STATUS_PAID_PENDING_DIAGNOSIS]);

        $this->actingAs($this->technician)->get(route('technician.dashboard'))->assertOk()
            ->assertSee('class="js-once"', false)->assertSee('dataset.sent', false);
    }
}
