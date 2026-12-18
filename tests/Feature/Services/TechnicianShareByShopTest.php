<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Customer;
use App\Models\Repair;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\Reports\FinancialReportService;
use App\Services\Reports\RepairProfitService;
use App\Services\TechnicianDashboardService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Chaque boutique a son taux de part technicien : les totaux « toutes boutiques »
 * appliquent à chaque réparation le taux de SA boutique (avant : un seul taux pour tout).
 */
final class TechnicianShareByShopTest extends TestCase
{
    private Shop $free;     // 0 %
    private Shop $shared;   // 40 %
    private User $technician;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->free   = Shop::create(['name' => 'Sans part', 'code' => 'SP', 'is_active' => true]);
        $this->shared = Shop::create(['name' => 'Avec part', 'code' => 'AP', 'is_active' => true]);
        foreach ([[$this->free, 0], [$this->shared, 40]] as [$shop, $percent]) {
            Setting::create(['key' => 'technician_labor_share', 'shop_id' => $shop->id, 'value' => (string) $percent,
                'type' => 'integer', 'group' => 'repairs', 'is_global' => false]);
        }
        $this->technician = User::factory()->create(['shop_id' => $this->shared->id]);

        // 10 000 F de main d'œuvre livrée dans chaque boutique.
        foreach ([$this->free, $this->shared] as $shop) {
            Repair::create([
                'shop_id' => $shop->id, 'customer_id' => Customer::factory()->create(['shop_id' => $shop->id])->id,
                'created_by' => $this->technician->id, 'technician_id' => $this->technician->id,
                'device_type' => 'smartphone', 'device_brand' => 'Samsung', 'device_model' => 'A10',
                'reported_issue' => 'Écran', 'status' => Repair::STATUS_DELIVERED,
                'labor_cost' => 10_000, 'parts_cost' => 0, 'delivered_at' => now(),
            ]);
        }
    }

    public function test_profit_card_for_all_shops_uses_each_shop_rate(): void
    {
        $p = app(RepairProfitService::class)->forPeriod(now()->startOfMonth()->toDateString(), now()->toDateString(), null);

        $this->assertSame(4_000.0, $p['tech_payout']);          // 0 % × 10 000 + 40 % × 10 000
        $this->assertSame(20, $p['tech_share_percent']);         // taux moyen réel
    }

    public function test_financial_report_commission_for_all_shops_uses_each_shop_rate(): void
    {
        $m = app(FinancialReportService::class)->getMargin(now()->startOfMonth()->toDateString(), now()->toDateString(), null, 0, 20_000, 0, 0);

        $this->assertSame(4_000.0, (float) $m['technicianCommission']);
    }

    public function test_dashboard_admin_share_for_all_shops_uses_each_shop_rate(): void
    {
        $s = app(DashboardService::class)->getRepairStats(null);

        $this->assertSame(16_000.0, (float) $s['month_repair_admin_share']);
    }

    public function test_technician_dashboard_uses_the_rate_of_each_repair_shop(): void
    {
        $s = app(TechnicianDashboardService::class)->getStats($this->technician);

        $this->assertSame(4_000.0, (float) $s['ca_month']);
        $this->assertSame(4_000.0, (float) $s['ca_day']);
    }
}
