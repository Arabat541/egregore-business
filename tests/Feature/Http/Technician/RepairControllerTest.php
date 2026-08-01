<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Technician;

use App\Models\Customer;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RepairControllerTest extends TestCase
{
    private Shop $shop;
    private User $technician;
    private Repair $repair;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);

        $this->shop       = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->technician = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->technician->assignRole('technicien');
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);

        $this->repair = Repair::create([
            'shop_id'        => $this->shop->id,
            'customer_id'    => $customer->id,
            'created_by'     => $this->technician->id,
            'technician_id'  => $this->technician->id,
            'device_type'    => 'phone',
            'device_brand'   => 'Samsung',
            'device_model'   => 'A10',
            'reported_issue' => 'Écran cassé',
            'diagnosis'      => 'Écran à remplacer',
            'status'         => Repair::STATUS_IN_REPAIR,
            'parts_cost'     => 3_000,
        ]);
    }

    public function test_mark_as_repaired_derives_labor_cost_from_final_cost_minus_parts(): void
    {
        $response = $this->actingAs($this->technician)->post(route('technician.repairs.mark-repaired', $this->repair), [
            'final_cost' => 10_000,
        ]);

        $response->assertRedirect(route('technician.repairs.show', $this->repair));
        $fresh = $this->repair->fresh();
        $this->assertSame(Repair::STATUS_REPAIRED, $fresh->status);
        $this->assertSame(10_000.0, (float) $fresh->final_cost);
        $this->assertSame(7_000.0, (float) $fresh->labor_cost);
        $this->assertNotNull($fresh->repaired_at);
    }

    public function test_mark_as_repaired_labor_cost_never_negative_when_final_below_parts(): void
    {
        $this->actingAs($this->technician)->post(route('technician.repairs.mark-repaired', $this->repair), [
            'final_cost' => 1_000, // inférieur au coût des pièces (3000)
        ]);

        $this->assertSame(0.0, (float) $this->repair->fresh()->labor_cost);
    }

    public function test_technician_cannot_mark_repair_assigned_to_another_technician(): void
    {
        $otherTechnician = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $otherTechnician->assignRole('technicien');

        $response = $this->actingAs($otherTechnician)->post(route('technician.repairs.mark-repaired', $this->repair), [
            'final_cost' => 10_000,
        ]);

        $response->assertForbidden();
        $this->assertNotSame(Repair::STATUS_REPAIRED, $this->repair->fresh()->status);
    }
}
