<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Reports;

use App\Models\Customer;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use App\Services\Reports\RepairReportService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RepairReportServiceTest extends TestCase
{
    private RepairReportService $service;
    private Shop $shop;
    private Customer $customer;
    private User $technician;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->service    = app(RepairReportService::class);
        $this->shop       = Shop::create(['name' => 'Test Shop', 'code' => 'TST', 'is_active' => true]);
        $this->customer   = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $this->technician = User::factory()->create(['shop_id' => $this->shop->id]);
    }

    private function makeRepair(array $overrides = []): Repair
    {
        // created_at n'est pas mass-assignable (absent de $fillable) : Eloquent
        // l'écraserait avec "maintenant" via create(). On le fixe après coup.
        $createdAt = $overrides['created_at'] ?? null;
        unset($overrides['created_at']);

        $repair = Repair::create(array_merge([
            'shop_id'        => $this->shop->id,
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->technician->id,
            'technician_id'  => $this->technician->id,
            'device_type'    => 'phone',
            'device_brand'   => 'Samsung',
            'device_model'   => 'A10',
            'reported_issue' => 'Test',
            'diagnosis'      => 'Test',
            'status'         => 'delivered',
            'labor_cost'     => 10_000,
        ], $overrides));

        if ($createdAt) {
            $repair->forceFill(['created_at' => $createdAt])->save();
        }
        // Une réparation livrée a toujours sa date de livraison (base du CA réparations).
        if ($repair->status === 'delivered' && !$repair->delivered_at) {
            $repair->forceFill(['delivered_at' => now()])->save();
        }

        return $repair;
    }

    public function test_kpis_computes_average_repair_time_in_hours(): void
    {
        $this->makeRepair([
            'created_at'  => now()->subHours(10),
            'repaired_at' => now(),
        ]);
        $this->makeRepair([
            'created_at'  => now()->subHours(20),
            'repaired_at' => now(),
        ]);

        $start = now()->subDays(2)->format('Y-m-d');
        $end   = now()->format('Y-m-d');
        $kpis  = $this->service->getKpis($start, $end, $this->shop->id);

        $this->assertSame(2, $kpis['totalRepairs']);
        $this->assertEqualsWithDelta(15.0, $kpis['averageRepairTime'], 0.1);
    }

    public function test_kpis_average_repair_time_is_null_when_none_delivered(): void
    {
        $this->makeRepair(['status' => 'in_repair', 'repaired_at' => null]);

        $start = now()->subDays(2)->format('Y-m-d');
        $end   = now()->format('Y-m-d');
        $kpis  = $this->service->getKpis($start, $end, $this->shop->id);

        $this->assertNull($kpis['averageRepairTime']);
    }

    public function test_technician_performance_computes_average_hours_per_technician(): void
    {
        $this->makeRepair([
            'diagnosis_at' => now()->subHours(8),
            'repaired_at'  => now(),
        ]);

        $start = now()->subDays(2)->format('Y-m-d');
        $end   = now()->format('Y-m-d');
        $perf  = $this->service->getTechnicianPerformance($start, $end, $this->shop->id);

        $row = $perf->firstWhere('technician_id', $this->technician->id);
        $this->assertNotNull($row);
        $this->assertSame(1, $row->total_repairs);
        $this->assertEqualsWithDelta(8.0, $row->avg_repair_hours, 0.1);
    }

    public function test_cancelled_repairs_bring_no_revenue(): void
    {
        $this->makeRepair(['labor_cost' => 10_000, 'status' => 'delivered']);
        $this->makeRepair(['labor_cost' => 4_000, 'status' => 'cancelled']);
        $s = now()->subDay()->format('Y-m-d'); $e = now()->format('Y-m-d');

        $this->assertEquals(10_000, $this->service->getKpis($s, $e, null)['totalRevenue']);
        $this->assertSame(2, $this->service->getKpis($s, $e, null)['totalRepairs']);
        $this->assertEquals(10_000, $this->service->getByDay($s, $e, null)->sum('total'));
        $this->assertEquals(10_000, $this->service->getByDevice($s, $e, null)->sum('total'));
        $this->assertEquals(10_000, $this->service->getTechnicianPerformancePdf($s, $e, null)->sum('total_revenue'));
        $n1 = $this->service->getN1(now()->addYear()->subDay()->format('Y-m-d'), now()->addYear()->format('Y-m-d'), null, 0);
        $this->assertEquals(10_000, $n1['n1Revenue']);
    }

    public function test_status_breakdown_uses_french_labels_for_current_statuses(): void
    {
        $this->makeRepair(['status' => 'pending_payment']);
        $this->makeRepair(['status' => 'in_diagnosis']);
        $rows = $this->service->getByStatus(now()->subDay()->format('Y-m-d'), now()->format('Y-m-d'), null)->keyBy('status');

        $this->assertSame('En attente de paiement', $rows['pending_payment']->label);
        $this->assertSame('En cours de diagnostic', $rows['in_diagnosis']->label);
    }

    public function test_report_page_has_no_forbidden_link_and_csv_follows_the_shop(): void
    {
        $admin = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $other = Shop::create(['name' => 'Autre', 'code' => 'AUT', 'is_active' => true]);
        $this->makeRepair(['status' => 'pending_payment', 'repair_number' => 'REP-ICI']);
        $this->makeRepair(['status' => 'pending_payment', 'repair_number' => 'REP-AILLEURS', 'shop_id' => $other->id]);

        $page = $this->actingAs($admin)->get(route('admin.reports.repairs', ['shop_id' => $this->shop->id]))->assertOk();
        $page->assertDontSee(route('cashier.repairs.index'), false)
             ->assertSee('En attente de paiement')
             ->assertSee('<strong>1</strong> réparation(s) en cours', false);
        $this->assertStringContainsString('type=repairs', $page->getContent());
        $this->assertMatchesRegularExpression('#type=repairs[^"]*shop_id=' . $this->shop->id . '#', html_entity_decode($page->getContent()));

        $csv = $this->actingAs($admin)->get(route('admin.reports.export', [
            'type' => 'repairs', 'start_date' => now()->subDay()->format('Y-m-d'), 'end_date' => now()->format('Y-m-d'), 'shop_id' => $this->shop->id,
        ]))->assertOk()->streamedContent();
        $this->assertStringContainsString('REP-ICI', $csv);
        $this->assertStringNotContainsString('REP-AILLEURS', $csv);
        $this->assertStringContainsString('En attente de paiement', $csv);
    }

    public function test_technician_and_status_filters_apply_to_screen_pdf_and_csv(): void
    {
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);
        $admin = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->technician->assignRole('technicien');
        $other = User::factory()->create(['shop_id' => $this->shop->id, 'name' => 'Autre Tech']);
        $other->assignRole('technicien');

        $this->makeRepair(['repair_number' => 'REP-MATCH', 'status' => 'delivered', 'labor_cost' => 7_000]);
        $this->makeRepair(['repair_number' => 'REP-AUTRE-STATUT', 'status' => 'in_repair', 'labor_cost' => 11_000]);
        $this->makeRepair(['repair_number' => 'REP-AUTRE-TECH', 'status' => 'delivered', 'technician_id' => $other->id, 'labor_cost' => 13_000]);

        $filters = ['start_date' => now()->subDay()->format('Y-m-d'), 'end_date' => now()->format('Y-m-d'),
                    'technician_id' => $this->technician->id, 'status' => 'delivered'];

        $screen = null;
        \Illuminate\Support\Facades\View::composer('admin.reports.repairs', function ($v) use (&$screen) { $screen = $v->getData(); });
        $page = $this->actingAs($admin)->get(route('admin.reports.repairs', $filters))->assertOk();
        $this->assertSame(1, $screen['totalRepairs']);
        $this->assertEquals(7_000, $screen['totalRevenue']);
        $page->assertSee('Autre Tech'); // la liste des techniciens est proposée dans le filtre
        $html = html_entity_decode($page->getContent());
        $this->assertMatchesRegularExpression('#reports/repairs/pdf\?[^"]*technician_id=' . $this->technician->id . '[^"]*status=delivered#', $html);
        $this->assertMatchesRegularExpression('#type=repairs[^"]*technician_id=' . $this->technician->id . '[^"]*status=delivered#', $html);

        $pdf = null;
        \Illuminate\Support\Facades\View::composer('admin.reports.repairs-pdf', function ($v) use (&$pdf) { $pdf = $v->getData(); });
        $this->actingAs($admin)->get(route('admin.reports.repairs.pdf', $filters))->assertOk();
        $this->assertSame(1, $pdf['totalRepairs']);
        $this->assertEquals(7_000, $pdf['totalRevenue']);
        $this->assertNotEmpty($pdf['filterLabels']);

        $csv = $this->actingAs($admin)->get(route('admin.reports.export', $filters + ['type' => 'repairs']))->assertOk()->streamedContent();
        $this->assertStringContainsString('REP-MATCH', $csv);
        $this->assertStringNotContainsString('REP-AUTRE-STATUT', $csv);
        $this->assertStringNotContainsString('REP-AUTRE-TECH', $csv);
    }
}
