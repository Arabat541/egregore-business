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
}
