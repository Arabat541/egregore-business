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

    public function test_work_form_saves_work_done_and_technical_notes(): void
    {
        $this->actingAs($this->technician)->put(route('technician.repairs.update', $this->repair), [
            'diagnosis'    => 'Connecteur oxydé',
            'work_done'    => 'Connecteur de charge remplacé',
            'repair_notes' => 'Surveiller la batterie',
        ])->assertSessionHas('success');

        $fresh = $this->repair->fresh();
        $this->assertSame('Connecteur oxydé', $fresh->diagnosis);
        $this->assertSame('Connecteur de charge remplacé', $fresh->work_done);
        $this->assertSame('Surveiller la batterie', $fresh->repair_notes);

        $this->actingAs($this->technician)->get(route('technician.repairs.show', $this->repair))->assertOk()
            ->assertSee('Connecteur de charge remplacé')
            ->assertSee('Surveiller la batterie')
            ->assertDontSee('name="final_cost"', false)
            ->assertDontSee('name="technician_notes"', false);
    }

    public function test_technician_cannot_set_his_own_labor_cost(): void
    {
        $this->repair->update(['labor_cost' => 5_000]);

        $this->actingAs($this->technician)->put(route('technician.repairs.update', $this->repair), [
            'diagnosis' => 'Écran', 'labor_cost' => 50_000,
        ])->assertSessionHas('success');

        $this->assertSame(5_000.0, (float) $this->repair->fresh()->labor_cost);
        $this->actingAs($this->technician)->get(route('technician.repairs.show', $this->repair))->assertOk()
            ->assertDontSee('name="labor_cost"', false);
    }

    public function test_locked_repair_page_hides_work_form_and_part_actions(): void
    {
        $this->repair->update(['status' => Repair::STATUS_DELIVERED]);

        $this->actingAs($this->technician)->get(route('technician.repairs.show', $this->repair))->assertOk()
            ->assertDontSee('action="' . route('technician.repairs.update', $this->repair) . '" method="POST">', false)
            ->assertDontSee('data-bs-target="#addPartModal"', false);
    }

    public function test_active_list_only_holds_work_still_to_do(): void
    {
        $done = $this->repair->replicate(['repair_number']);
        $done->status = Repair::STATUS_READY_FOR_PICKUP;
        $done->save();

        $this->actingAs($this->technician)->get(route('technician.repairs.index'))->assertOk()
            ->assertViewHas('repairs', fn ($p) => collect($p->items())->pluck('id')->all() === [$this->repair->id]);
        $this->actingAs($this->technician)->get(route('technician.repairs.index', ['status' => 'repaired']))->assertOk()
            ->assertViewHas('repairs', fn ($p) => collect($p->items())->pluck('id')->all() === [$done->id]);
    }

    public function test_status_buttons_block_double_submit(): void
    {
        $this->actingAs($this->technician)->get(route('technician.repairs.show', $this->repair))->assertOk()
            ->assertSee('<form action="' . route('technician.repairs.update-status', $this->repair) . '" method="POST" class="js-once">', false)
            ->assertSee('dataset.sent', false);
    }
}
