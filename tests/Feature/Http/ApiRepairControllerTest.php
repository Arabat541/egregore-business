<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Customer;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ApiRepairControllerTest extends TestCase
{
    private Shop $shop;
    private User $technician;
    private User $otherTechnician;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']); // notifiée quand la réparation est prête

        $this->shop            = Shop::create(['name' => 'Boutique', 'code' => 'TST', 'is_active' => true]);
        $this->technician      = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->otherTechnician = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->technician->assignRole('technicien');
        $this->otherTechnician->assignRole('technicien');
    }

    private function makeRepair(string $status): Repair
    {
        return Repair::create([
            'shop_id'        => $this->shop->id,
            'customer_id'    => Customer::factory()->create(['shop_id' => $this->shop->id])->id,
            'created_by'     => $this->technician->id,
            'technician_id'  => $this->technician->id,
            'device_type'    => 'smartphone',
            'device_brand'   => 'Samsung',
            'device_model'   => 'S21',
            'reported_issue' => 'Écran cassé',
            'status'         => $status,
        ]);
    }

    public function test_technician_cannot_read_or_change_a_repair_not_assigned_to_them(): void
    {
        $repair = $this->makeRepair(Repair::STATUS_IN_REPAIR);
        Sanctum::actingAs($this->otherTechnician);

        $this->getJson(route('api.repairs.show', $repair))->assertForbidden();
        $this->patchJson(route('api.repairs.update-status', $repair), ['status' => 'ready_for_pickup'])->assertForbidden();

        $this->assertSame(Repair::STATUS_IN_REPAIR, $repair->fresh()->status);
    }

    public function test_assigned_technician_can_change_status(): void
    {
        $repair = $this->makeRepair(Repair::STATUS_IN_REPAIR);
        Sanctum::actingAs($this->technician);

        $this->patchJson(route('api.repairs.update-status', $repair), ['status' => 'repaired'])->assertOk();

        $this->assertSame(Repair::STATUS_REPAIRED, $repair->fresh()->status);
    }

    public function test_unpaid_or_delivered_repair_cannot_be_moved(): void
    {
        Sanctum::actingAs($this->technician);

        foreach ([Repair::STATUS_PENDING_PAYMENT, Repair::STATUS_DELIVERED] as $locked) {
            $repair = $this->makeRepair($locked);

            $this->patchJson(route('api.repairs.update-status', $repair), ['status' => 'in_repair'])->assertStatus(422);

            $this->assertSame($locked, $repair->fresh()->status);
        }
    }
}
