<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CustomersReportTest extends TestCase
{
    private User $admin;
    private Shop $shopA;
    private Shop $shopB;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $this->admin->assignRole('admin');
        $this->shopA = Shop::create(['name' => 'Boutique A', 'code' => 'BA', 'is_active' => true]);
        $this->shopB = Shop::create(['name' => 'Boutique B', 'code' => 'BB', 'is_active' => true]);
    }

    private function sale(Reseller $reseller, Shop $shop, float $total, string $status, float $due = 0): void
    {
        Sale::withoutGlobalScopes()->create([
            'shop_id' => $shop->id, 'user_id' => $this->admin->id, 'invoice_number' => 'FAC-C' . (++$this->n),
            'client_type' => 'reseller', 'reseller_id' => $reseller->id,
            'subtotal' => $total, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => $total,
            'amount_paid' => $total - $due, 'amount_given' => $total - $due, 'amount_due' => $due,
            'payment_status' => $status, 'payment_method' => 'cash',
        ]);
    }

    private function reportData(array $query): array
    {
        $data = null;
        \Illuminate\Support\Facades\View::composer('admin.reports.customers', function ($v) use (&$data) { $data = $v->getData(); });
        $html = $this->actingAs($this->admin)->get(route('admin.reports.customers', $query + [
            'start_date' => now()->subDay()->format('Y-m-d'), 'end_date' => now()->format('Y-m-d'),
        ]))->assertOk()->getContent();

        return [$data, $html];
    }

    public function test_cancelled_sales_do_not_count_and_debt_follows_the_shop(): void
    {
        $bamba = Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'M', 'phone' => '0700000001', 'credit_limit' => 0, 'current_debt' => 50_000]);
        $this->sale($bamba, $this->shopA, 30_000, 'credit', 30_000);
        $this->sale($bamba, $this->shopA, 99_000, 'cancelled');
        $this->sale($bamba, $this->shopB, 20_000, 'credit', 20_000);

        [$all] = $this->reportData([]);
        $this->assertEquals(50_000, $all['topResellers']->first()->sales_sum_total_amount, 'La vente annulée ne compte pas');
        $this->assertSame(2, (int) $all['topResellers']->first()->sales_count);
        $this->assertEquals(50_000, $all['totalResellerDebt']);

        [$a, $html] = $this->reportData(['shop_id' => $this->shopA->id]);
        $this->assertEquals(30_000, $a['topResellers']->first()->sales_sum_total_amount);
        $this->assertEquals(30_000, $a['totalResellerDebt'], 'Dette de la boutique A seulement');
        $this->assertSame(1, (int) $a['resellersWithDebt']);
        $this->assertStringNotContainsString(route('cashier.reseller-payments.index'), $html, 'Pas de lien vers une page caisse interdite à l\'admin');
    }

    public function test_customer_type_filter_hides_the_other_section(): void
    {
        [, $resellersOnly] = $this->reportData(['customer_type' => 'reseller']);
        $this->assertStringContainsString('Revendeurs (B2B)', $resellersOnly);
        $this->assertStringNotContainsString('Clients Particuliers', $resellersOnly);

        [, $customersOnly] = $this->reportData(['customer_type' => 'customer']);
        $this->assertStringContainsString('Clients Particuliers', $customersOnly);
        $this->assertStringNotContainsString('Revendeurs (B2B)', $customersOnly);
    }
}
