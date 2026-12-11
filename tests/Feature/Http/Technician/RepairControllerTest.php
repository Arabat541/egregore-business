<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Technician;

use App\Models\Customer;
use App\Models\Product;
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

    /** @return array<string, array{string}> */
    public static function lockedStatuses(): array
    {
        return [
            'non payée' => [Repair::STATUS_PENDING_PAYMENT],
            'livrée'    => [Repair::STATUS_DELIVERED],
            'annulée'   => [Repair::STATUS_CANCELLED],
        ];
    }

    /** @dataProvider lockedStatuses */
    public function test_locked_repair_status_cannot_be_changed(string $status): void
    {
        $this->repair->update(['status' => $status]);

        $this->actingAs($this->technician)->put(route('technician.repairs.update-status', $this->repair), [
            'status' => Repair::STATUS_IN_REPAIR,
        ])->assertSessionHas('error');

        $this->assertSame($status, $this->repair->fresh()->status);
    }

    /** @dataProvider lockedStatuses */
    public function test_locked_repair_work_and_price_cannot_be_changed(string $status): void
    {
        $this->repair->update(['status' => $status, 'labor_cost' => 5_000, 'final_cost' => 8_000]);

        $this->actingAs($this->technician)->put(route('technician.repairs.update', $this->repair), [
            'labor_cost' => 50_000,
        ])->assertSessionHas('error');

        $this->actingAs($this->technician)->post(route('technician.repairs.mark-repaired', $this->repair), [
            'final_cost' => 1_000,
        ])->assertSessionHas('error');

        $fresh = $this->repair->fresh();
        $this->assertSame($status, $fresh->status);
        $this->assertSame(5_000.0, (float) $fresh->labor_cost);
        $this->assertSame(8_000.0, (float) $fresh->final_cost);
    }

    public function test_active_repair_status_can_still_be_changed(): void
    {
        $this->actingAs($this->technician)->put(route('technician.repairs.update-status', $this->repair), [
            'status' => Repair::STATUS_WAITING_PARTS,
        ])->assertSessionHas('success');

        $this->assertSame(Repair::STATUS_WAITING_PARTS, $this->repair->fresh()->status);
    }

    public function test_add_stock_part_accepts_quantity_sent_as_text_like_a_browser(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']); // l'alerte de stock cherche les admins
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'normal_price' => 2_000]);

        // Un formulaire envoie toujours du texte, jamais des nombres.
        $response = $this->actingAs($this->technician)->post(route('technician.repairs.add-part', $this->repair), [
            'product_id' => (string) $product->id,
            'quantity'   => '2',
            'unit_price' => '2000',
        ]);

        $response->assertSessionHas('success');
        $this->assertSame(3, $product->fresh()->quantity_in_stock);
        $this->assertSame(1, $this->repair->parts()->count());
    }
}
