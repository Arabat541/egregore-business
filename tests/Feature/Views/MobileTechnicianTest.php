<?php

declare(strict_types=1);

namespace Tests\Feature\Views;

use App\Models\Customer;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Écrans du technicien au téléphone (étape 3) : action de statut en un geste, filtres qui défilent, chiffres en grille. */
final class MobileTechnicianTest extends TestCase
{
    private Shop $shop;
    private User $technician;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);
        $this->shop       = Shop::create(['name' => 'Boutique A', 'code' => 'SHA', 'is_active' => true]);
        $this->technician = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->technician->assignRole('technicien');
    }

    private function repair(string $status): Repair
    {
        return Repair::create([
            'shop_id'        => $this->shop->id,
            'customer_id'    => Customer::factory()->create(['shop_id' => $this->shop->id])->id,
            'created_by'     => $this->technician->id,
            'technician_id'  => $this->technician->id,
            'device_type'    => 'phone',
            'device_brand'   => 'Samsung',
            'device_model'   => 'A10',
            'reported_issue' => 'Écran cassé',
            'status'         => $status,
        ]);
    }

    public function test_repairs_list_has_scrollable_status_filters_and_quick_actions(): void
    {
        $this->repair(Repair::STATUS_IN_REPAIR);
        $this->repair('in_diagnosis');

        $this->actingAs($this->technician)->get(route('technician.repairs.index'))->assertOk()
            ->assertSee('mobile-scroll-x', false)
            ->assertSee('name="status" value="repaired"', false)
            ->assertSee('name="status" value="in_repair"', false)
            // « Non réparable » reste sur la fiche : pas d'erreur irréversible d'un toucher depuis la liste.
            ->assertDontSee('value="unrepairable"', false);
    }

    public function test_repair_show_has_action_bar_with_status_buttons(): void
    {
        $repair = $this->repair('in_diagnosis');

        $html = (string) $this->actingAs($this->technician)->get(route('technician.repairs.show', $repair))->assertOk()
            ->assertSee('mobile-action-bar', false)
            ->assertSee('id="statusForm"', false)
            ->assertSee('form="statusForm"', false)
            ->getContent();
        $this->assertSame(1, substr_count($html, 'value="unrepairable"'));
    }

    public function test_repair_show_without_action_has_no_action_bar(): void
    {
        $repair = $this->repair('repaired');

        $this->actingAs($this->technician)->get(route('technician.repairs.show', $repair))->assertOk()
            ->assertDontSee('mobile-action-bar', false);
    }

    public function test_dashboard_and_sav_stats_in_two_columns(): void
    {
        $this->actingAs($this->technician)->get(route('technician.dashboard'))->assertOk()->assertSee('col-6 col-md-3', false);
        $this->actingAs($this->technician)->get(route('technician.sav-deductions'))->assertOk()->assertSee('col-6 col-md-3', false);
    }
}
