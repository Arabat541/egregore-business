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
}
