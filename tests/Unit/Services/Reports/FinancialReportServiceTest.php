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

    public function test_changing_a_purchase_price_does_not_rewrite_past_margins(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $shop    = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $user    = \App\Models\User::factory()->create(['shop_id' => $shop->id]);
        $product = \App\Models\Product::factory()->create(['shop_id' => $shop->id, 'purchase_price' => 5_000]);

        $sale = \App\Models\Sale::create([
            'shop_id' => $shop->id, 'user_id' => $user->id, 'client_type' => 'customer',
            'subtotal' => 16_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 16_000,
            'amount_paid' => 16_000, 'amount_given' => 16_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
        $item = \App\Models\SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => 2,
            'unit_price' => 8_000, 'discount' => 0, 'total_price' => 16_000,
        ]);
        $this->assertSame(5_000.0, (float) $item->fresh()->purchase_cost);

        // Le fournisseur augmente : nouveau prix d'achat pour les PROCHAINES ventes.
        $product->update(['purchase_price' => 6_000]);

        $today  = today()->toDateString();
        $margin = app(FinancialReportService::class)->getMargin($today, $today, $shop->id, 16_000, 0, 0, 0);

        $this->assertSame(10_000.0, $margin['costOfGoodsSold']); // 2 × 5 000, pas 2 × 6 000
        $this->assertSame(6_000.0, $margin['grossProfit']);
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
    public function test_repair_revenue_and_commission_count_only_repairs_delivered_in_the_period(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $shop     = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $user     = \App\Models\User::factory()->create(['shop_id' => $shop->id]);
        $customer = \App\Models\Customer::factory()->create(['shop_id' => $shop->id]);
        $repair   = fn(array $attrs) => \App\Models\Repair::create($attrs + [
            'shop_id' => $shop->id, 'customer_id' => $customer->id, 'created_by' => $user->id,
            'device_type' => 'smartphone', 'device_brand' => 'Samsung', 'device_model' => 'A10',
            'reported_issue' => 'Écran', 'parts_cost' => 0, 'amount_paid' => 0,
        ]);

        // Créée en mars, encore en cours : pas un CA de mars.
        $inProgress = $repair(['status' => \App\Models\Repair::STATUS_IN_REPAIR, 'labor_cost' => 50_000]);
        $inProgress->forceFill(['created_at' => '2026-03-10 10:00:00'])->save();
        // Créée en février, livrée en mars : CA de mars.
        $delivered = $repair(['status' => \App\Models\Repair::STATUS_DELIVERED, 'labor_cost' => 20_000, 'delivered_at' => '2026-03-05 10:00:00']);
        $delivered->forceFill(['created_at' => '2026-02-25 10:00:00'])->save();

        $service = app(FinancialReportService::class);
        $revenue = $service->getRevenue('2026-03-01', '2026-03-31', null);
        $margin  = $service->getMargin('2026-03-01', '2026-03-31', null, 0, $revenue['repairsRevenue'], 0, 0);

        $this->assertSame(20_000.0, $revenue['repairsRevenue']);
        $this->assertSame(10_000.0, $margin['technicianCommission']); // 50 % de la main d'œuvre livrée
        $this->assertSame(0.0, $service->getRevenue('2026-02-01', '2026-02-28', null)['repairsRevenue']);
    }

    public function test_daily_breakdown_ignores_cancelled_sales_and_matches_the_revenue(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $user = \App\Models\User::factory()->create(['shop_id' => $shop->id]);
        foreach (['paid' => 10_000, 'cancelled' => 4_000] as $status => $amount) {
            \App\Models\Sale::withoutGlobalScopes()->create([
                'shop_id' => $shop->id, 'user_id' => $user->id, 'client_type' => 'customer',
                'subtotal' => $amount, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => $amount,
                'amount_paid' => $amount, 'amount_given' => $amount, 'amount_due' => 0,
                'payment_status' => $status, 'payment_method' => 'cash',
            ]);
        }
        $today   = today()->toDateString();
        $service = app(FinancialReportService::class);

        $daily = $service->getDailyBreakdown($today, $today, $shop->id);
        $this->assertEquals(10_000, $daily->sum('sales'), 'Une vente annulée n\'est pas un chiffre d\'affaires du jour');
        $this->assertEquals($service->getRevenue($today, $today, $shop->id)['salesRevenue'], $daily->sum('sales'));
    }

    public function test_reseller_debt_of_a_shop_is_what_is_still_due_in_that_shop(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $shopA = Shop::create(['name' => 'A', 'code' => 'A1', 'is_active' => true]);
        $shopB = Shop::create(['name' => 'B', 'code' => 'B1', 'is_active' => true]);
        $user  = \App\Models\User::factory()->create(['shop_id' => $shopA->id]);
        $reseller = Reseller::create(['company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000', 'credit_limit' => 0, 'current_debt' => 50_000]);
        foreach ([[$shopA, 30_000], [$shopB, 20_000]] as [$shop, $due]) {
            \App\Models\Sale::withoutGlobalScopes()->create([
                'shop_id' => $shop->id, 'user_id' => $user->id, 'client_type' => 'reseller', 'reseller_id' => $reseller->id,
                'subtotal' => $due, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => $due,
                'amount_paid' => 0, 'amount_given' => 0, 'amount_due' => $due,
                'payment_status' => 'credit', 'payment_method' => 'cash',
            ]);
        }
        $today   = today()->toDateString();
        $service = app(FinancialReportService::class);

        $this->assertEquals(50_000, $service->getCredit($today, $today, null)['resellerDebt']);
        $this->assertEquals(30_000, $service->getCredit($today, $today, $shopA->id)['resellerDebt'], 'Seulement la dette contractée dans la boutique A');
    }
}
