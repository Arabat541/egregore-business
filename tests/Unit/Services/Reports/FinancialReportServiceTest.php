<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Reports;

use App\Models\Reseller;
use App\Models\ResellerLoyaltyBonus;
use App\Models\Shop;
use App\Services\Reports\FinancialReportService;
use Tests\TestCase;

final class FinancialReportServiceTest extends TestCase
{
    private function bonus(Reseller $reseller, string $status, ?string $paidAt, int $year): void
    {
        ResellerLoyaltyBonus::create([
            'reseller_id' => $reseller->id, 'year' => $year, 'yearly_purchases' => 1_000_000,
            'tier' => 'gold', 'bonus_rate' => 5, 'bonus_amount' => 50_000,
            'status' => $status, 'payment_method' => 'cash', 'paid_at' => $paidAt,
        ]);
    }

    public function test_paid_loyalty_bonuses_reduce_the_net_profit(): void
    {
        $reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 0, 'credit_allowed' => false,
        ]);
        $this->bonus($reseller, 'paid', '2026-03-10 10:00:00', 2025);     // dans la période : compte
        $this->bonus($reseller, 'approved', null, 2024);                   // pas encore versé
        $this->bonus($reseller, 'paid', '2025-12-31 10:00:00', 2023);     // hors période

        $service = app(FinancialReportService::class);
        $all = $service->getMargin('2026-03-01', '2026-03-31', null, 0, 0, 0, 0);

        $this->assertSame(50_000.0, $all['loyaltyBonuses']);
        $this->assertSame(-50_000.0, $all['finalNetProfit']);

        // Rapport d'une seule boutique : les revendeurs sont communs, le bonus n'y est pas réparti.
        $shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $one  = $service->getMargin('2026-03-01', '2026-03-31', $shop->id, 0, 0, 0, 0);
        $this->assertSame(0.0, $one['loyaltyBonuses']);
        $this->assertSame(0.0, $one['finalNetProfit']);
    }

    public function test_financial_report_page_and_pdf_show_the_bonus(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $admin = \App\Models\User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');
        $reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 0, 'credit_allowed' => false,
        ]);
        $this->bonus($reseller, 'paid', now()->toDateTimeString(), 2025);

        $period = ['start_date' => today()->startOfMonth()->toDateString(), 'end_date' => today()->toDateString()];

        $this->actingAs($admin)->get(route('admin.reports.financial', $period))
            ->assertOk()
            ->assertSee('Bonus fidélité')
            ->assertSee('50 000 F', false);

        $this->actingAs($admin)->get(route('admin.reports.financial.pdf', $period))->assertOk();
    }
}
