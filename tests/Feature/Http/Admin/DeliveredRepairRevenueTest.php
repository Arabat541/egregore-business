<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use App\Services\CashierDashboardService;
use App\Services\Reports\RepairReportService;
use Illuminate\Support\Facades\View;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Une seule règle pour le CA des réparations : la main d'œuvre des réparations LIVRÉES
 * dans la période (date de livraison), comme le rapport financier. Le nombre de fiches
 * enregistrées reste compté à la création.
 */
final class DeliveredRepairRevenueTest extends TestCase
{
    private Shop $shop;
    private User $cashier;
    private User $technician;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'caissiere', 'technicien'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $this->shop       = Shop::create(['name' => 'Boutique A', 'code' => 'SHA', 'is_active' => true]);
        $this->cashier    = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
        $this->technician = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->technician->assignRole('technicien');
    }

    private function repair(string $status, int $labor, string $createdAt, ?string $deliveredAt = null, int $parts = 0): Repair
    {
        $repair = Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => Customer::factory()->create(['shop_id' => $this->shop->id])->id,
            'created_by' => $this->cashier->id, 'technician_id' => $this->technician->id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => 'A10', 'reported_issue' => 'Écran',
            'status' => $status, 'labor_cost' => $labor, 'parts_cost' => $parts, 'delivered_at' => $deliveredAt,
        ]);
        $repair->forceFill(['created_at' => $createdAt])->save();

        return $repair;
    }

    /** Créée il y a 40 jours, livrée aujourd'hui (20 000) + créée aujourd'hui, pas encore livrée (9 000). */
    private function oldDeliveredAndNewInProgress(): void
    {
        $this->repair(Repair::STATUS_DELIVERED, 20_000, now()->subDays(40)->toDateTimeString(), now()->toDateTimeString(), 5_000);
        $this->repair(Repair::STATUS_IN_REPAIR, 9_000, now()->toDateTimeString());
    }

    public function test_repair_report_revenue_counts_repairs_delivered_in_the_period(): void
    {
        $this->oldDeliveredAndNewInProgress();
        $service = app(RepairReportService::class);
        $s = now()->subDay()->format('Y-m-d'); $e = now()->format('Y-m-d');

        $kpis = $service->getKpis($s, $e, $this->shop->id);
        $this->assertEquals(20_000, $kpis['totalRevenue']);
        $this->assertSame(1, $kpis['totalRepairs']); // fiches enregistrées dans la période
        $this->assertEquals(20_000, $service->getByDay($s, $e, $this->shop->id)->sum('total'));
        $this->assertEquals(20_000, $service->getByDevice($s, $e, $this->shop->id)->sum('total'));
        $this->assertEquals(20_000, $service->getTechnicianPerformancePdf($s, $e, $this->shop->id)->sum('total_revenue'));

        $n1 = $service->getN1(now()->addYear()->subDay()->format('Y-m-d'), now()->addYear()->format('Y-m-d'), $this->shop->id, 0);
        $this->assertEquals(20_000, $n1['n1Revenue']);
    }

    public function test_cashier_dashboard_repair_revenue_is_what_was_delivered_today(): void
    {
        $this->oldDeliveredAndNewInProgress();

        $stats = app(CashierDashboardService::class)->getStats($this->cashier);

        $this->assertSame(20_000.0, $stats['today_repairs_amount']);
        $this->assertSame(5_000.0, $stats['today_sales_amount']); // pièces de la réparation livrée → CA ventes
        $this->assertSame(25_000.0, $stats['today_total_ca']);
        $this->assertSame(1, $stats['today_repairs_delivered_count']);
        $this->assertSame(1, $stats['today_repairs_count']); // fiches enregistrées aujourd'hui
    }

    public function test_cashier_repairs_list_revenue_of_the_day_is_what_was_delivered(): void
    {
        $this->oldDeliveredAndNewInProgress();

        $stats = null;
        View::composer('cashier.repairs.index', function ($v) use (&$stats) { $stats = $v->getData()['stats']; });
        $this->actingAs($this->cashier)->get(route('cashier.repairs.index'))->assertOk();

        $this->assertEquals(20_000, $stats['revenue_today']);
    }

    /** La ligne du bénéfice s'additionne : la part du technicien y figure, à l'écran et dans le PDF. */
    public function test_financial_profit_line_shows_the_technician_share(): void
    {
        $admin = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $this->repair(Repair::STATUS_DELIVERED, 20_000, now()->toDateTimeString(), now()->toDateTimeString());
        $filters = ['start_date' => now()->format('Y-m-d'), 'end_date' => now()->format('Y-m-d'), 'shop_id' => $this->shop->id];

        $this->actingAs($admin)->get(route('admin.reports.financial', $filters))->assertOk()
            ->assertSee('Part technicien')
            ->assertSee('Revenus − Coût d\'achats − Part technicien − S.A.V − Dépenses − Bonus fidélité', false);

        $data = null;
        View::composer('admin.reports.financial-pdf', function ($v) use (&$data) { $data = $v->getData(); });
        $this->actingAs($admin)->get(route('admin.reports.financial.pdf', $filters))->assertOk();
        $pdf = view('admin.reports.financial-pdf', $data)->render();
        $this->assertStringContainsString('Part technicien', $pdf);
        $this->assertStringContainsString('Dépenses', $pdf);
    }
}
