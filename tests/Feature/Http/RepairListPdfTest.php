<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Customer;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\View;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RepairListPdfTest extends TestCase
{
    private Shop $shop;
    private Shop $otherShop;
    private User $cashier;
    private User $tech;
    private User $otherTech;
    private Customer $customer;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);

        $this->shop      = Shop::create(['name' => 'Boutique Plateau', 'code' => 'PLT', 'is_active' => true]);
        $this->otherShop = Shop::create(['name' => 'Boutique Cocody', 'code' => 'COC', 'is_active' => true]);
        $this->cashier   = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
        $this->tech      = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true, 'name' => 'Koné Tech']);
        $this->tech->assignRole('technicien');
        $this->otherTech = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->otherTech->assignRole('technicien');
        $this->customer  = Customer::factory()->create(['shop_id' => $this->shop->id]);
    }

    private function repair(array $attrs, string $date = '2026-12-10 09:00:00'): Repair
    {
        $r = Repair::withoutGlobalScopes()->create(array_merge([
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'created_by' => $this->cashier->id,
            'technician_id' => $this->tech->id, 'device_type' => 'phone', 'device_brand' => 'Samsung',
            'device_model' => 'A' . (++$this->n), 'reported_issue' => 'Écran cassé ' . $this->n,
            'status' => Repair::STATUS_IN_REPAIR, 'estimated_cost' => 15_000, 'amount_paid' => 5_000,
            'labor_cost' => 0, 'parts_cost' => 0,
        ], $attrs));
        $r->forceFill(['created_at' => $date])->save();

        return $r;
    }

    private function capture(): \ArrayObject
    {
        $data = new \ArrayObject();
        View::composer('repairs.list-pdf', function ($v) use ($data) { $data->exchangeArray($v->getData()); });

        return $data;
    }

    public function test_cashier_pdf_follows_every_filter_of_the_list(): void
    {
        $match = $this->repair([]);
        $this->repair(['status' => Repair::STATUS_DELIVERED]);                    // autre statut
        $this->repair(['technician_id' => $this->otherTech->id]);                 // autre technicien
        $this->repair([], '2026-11-01 09:00:00');                                 // hors période
        $this->repair(['shop_id' => $this->otherShop->id]);                       // autre boutique

        $filters = ['status' => Repair::STATUS_IN_REPAIR, 'technician' => $this->tech->id, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31'];

        $data = $this->capture();
        $res = $this->actingAs($this->cashier)->get(route('cashier.repairs.pdf', $filters))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $this->assertSame([$match->id], collect($data['repairs'])->pluck('id')->all());
        $this->assertTrue($data['showMoney']);
        $this->assertEquals(10_000, $data['totalRemaining']);

        $html = view('repairs.list-pdf', $data->getArrayCopy())->render();
        $this->assertStringContainsString($match->repair_number, $html);
        $this->assertStringContainsString('Écran cassé 1', $html);
        $this->assertStringContainsString('Koné Tech', $html);

        // La liste propose le bouton avec les filtres en cours, et affiche enfin la panne déclarée.
        $this->actingAs($this->cashier)->get(route('cashier.repairs.index', $filters))->assertOk()
            ->assertSee(route('cashier.repairs.pdf', $filters))
            ->assertSee('Écran cassé 1');
    }

    public function test_cashier_pdf_ready_filter_groups_repaired_and_ready_for_pickup(): void
    {
        $a = $this->repair(['status' => Repair::STATUS_REPAIRED]);
        $b = $this->repair(['status' => Repair::STATUS_READY_FOR_PICKUP]);
        $this->repair([]);

        $data = $this->capture();
        $this->actingAs($this->cashier)->get(route('cashier.repairs.pdf', ['status' => 'ready']))->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], collect($data['repairs'])->pluck('id')->all());
    }

    public function test_technician_pdf_lists_only_own_active_work_without_amounts(): void
    {
        $mine     = $this->repair([]);
        $waiting  = $this->repair(['status' => Repair::STATUS_WAITING_PARTS]);
        $this->repair(['status' => Repair::STATUS_DELIVERED]);                    // plus actif
        $this->repair(['technician_id' => $this->otherTech->id]);                 // pas le sien

        $data = $this->capture();
        $res = $this->actingAs($this->tech)->get(route('technician.repairs.pdf'))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $this->assertEqualsCanonicalizing([$mine->id, $waiting->id], collect($data['repairs'])->pluck('id')->all());
        $this->assertFalse($data['showMoney']);
        $this->assertStringNotContainsString('15 000', view('repairs.list-pdf', $data->getArrayCopy())->render());

        // Filtres statut et recherche, comme à l'écran.
        $this->actingAs($this->tech)->get(route('technician.repairs.pdf', ['status' => Repair::STATUS_WAITING_PARTS, 'q' => $waiting->device_model]))->assertOk();
        $this->assertSame([$waiting->id], collect($data['repairs'])->pluck('id')->all());

        $this->actingAs($this->tech)->get(route('technician.repairs.index', ['status' => Repair::STATUS_WAITING_PARTS]))->assertOk()
            ->assertSee(route('technician.repairs.pdf', ['status' => Repair::STATUS_WAITING_PARTS]));
    }
}
