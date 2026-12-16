<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Reports;

use App\Models\Customer;
use App\Models\Repair;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Services\Reports\SalesReportService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SalesReportServiceTest extends TestCase
{
    private SalesReportService $service;
    private Shop $shop;
    private Shop $otherShop;
    private User $cashier;
    private User $otherCashier;
    private Reseller $reseller;
    private Reseller $otherReseller;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->service       = app(SalesReportService::class);
        $this->shop          = Shop::create(['name' => 'Boutique A', 'code' => 'BTA', 'is_active' => true]);
        $this->otherShop     = Shop::create(['name' => 'Boutique B', 'code' => 'BTB', 'is_active' => true]);
        $this->cashier       = User::factory()->create(['shop_id' => $this->shop->id]);
        $this->otherCashier  = User::factory()->create(['shop_id' => $this->shop->id]);
        $this->reseller      = Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'M', 'phone' => '0700000001', 'credit_limit' => 0, 'current_debt' => 0]);
        $this->otherReseller = Reseller::create(['company_name' => 'Ets Koffi', 'contact_name' => 'K', 'phone' => '0700000002', 'credit_limit' => 0, 'current_debt' => 0]);
    }

    private function sale(array $extra, string $date = '2026-11-10 10:00:00'): Sale
    {
        $total = $extra['total_amount'] ?? 10_000;
        $sale = Sale::withoutGlobalScopes()->create(array_merge([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'invoice_number' => 'FAC-T' . (++$this->n),
            'client_type' => 'reseller', 'reseller_id' => $this->reseller->id,
            'subtotal' => $total, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => $total,
            'amount_paid' => $total, 'amount_given' => $total, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ], $extra));
        $sale->forceFill(['created_at' => $date])->save();

        return $sale;
    }

    private function repairWithParts(float $parts, string $date = '2026-11-12 10:00:00'): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $repair = Repair::withoutGlobalScopes()->create([
            'shop_id' => $this->shop->id, 'customer_id' => $customer->id, 'created_by' => $this->otherCashier->id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => 'A10',
            'reported_issue' => 'Écran', 'diagnosis' => 'Écran', 'status' => 'delivered',
            'labor_cost' => 5_000, 'parts_cost' => $parts, 'payment_method' => 'cash',
        ]);
        $repair->forceFill(['created_at' => $date])->save();
    }

    public function test_client_filter_does_not_add_the_parts_of_every_repair(): void
    {
        $this->sale(['total_amount' => 30_000]);
        $this->sale(['total_amount' => 50_000, 'reseller_id' => $this->otherReseller->id]);
        $this->repairWithParts(7_000);

        $s = '2026-11-01'; $e = '2026-11-30'; $r = $this->reseller->id;

        // Sans filtre : ventes + pièces des réparations.
        $this->assertEquals(87_000, $this->service->getKpis($s, $e, null)['totalRevenue']);

        // Filtré sur un revendeur : seulement ses ventes, partout.
        $kpis = $this->service->getKpis($s, $e, null, null, null, null, $r);
        $this->assertEquals(30_000, $kpis['totalRevenue']);
        $this->assertEquals(30_000, $kpis['totalPaid']);
        $this->assertEquals(30_000, $this->service->getByDay($s, $e, null, null, null, null, $r)->sum('total'));
        $this->assertEquals(30_000, $this->service->getByPayment($s, $e, null, null, null, null, $r)->sum('total'));
        $this->assertEquals(30_000, $this->service->getByClientType($s, $e, null, null, null, null, $r)->sum('total'));

        $byUser = $this->service->getByUser($s, $e, null, null, null, null, $r);
        $this->assertEquals(30_000, $byUser->sum('total'), 'Par vendeur : seulement les ventes filtrées');
        $this->assertCount(1, $byUser);

        $this->assertEquals([$r], $this->service->getTopResellers($s, $e, null, 10, null, null, null, $r)->pluck('reseller_id')->all());
    }

    public function test_credit_counts_what_is_still_due_in_the_chosen_shop_and_for_the_chosen_client(): void
    {
        $this->sale(['total_amount' => 40_000, 'amount_paid' => 10_000, 'amount_given' => 10_000, 'amount_due' => 30_000, 'payment_status' => 'credit']);
        $this->sale(['shop_id' => $this->otherShop->id, 'total_amount' => 20_000, 'amount_paid' => 0, 'amount_given' => 0, 'amount_due' => 20_000, 'payment_status' => 'credit']);
        $this->sale(['reseller_id' => $this->otherReseller->id, 'total_amount' => 5_000, 'amount_paid' => 0, 'amount_given' => 0, 'amount_due' => 5_000, 'payment_status' => 'credit']);
        $this->reseller->update(['current_debt' => 50_000]);
        $this->otherReseller->update(['current_debt' => 5_000]);

        $s = '2026-11-01'; $e = '2026-11-30';
        $this->assertEquals(55_000, $this->service->getKpis($s, $e, null)['totalCredit']);
        $this->assertEquals(35_000, $this->service->getKpis($s, $e, $this->shop->id)['totalCredit'], 'Dette dans cette boutique seulement');
        $this->assertEquals(30_000, $this->service->getKpis($s, $e, $this->shop->id, null, null, null, $this->reseller->id)['totalCredit']);
    }

    public function test_growth_compares_the_same_filtered_sales(): void
    {
        $this->sale(['total_amount' => 20_000], '2026-10-15 10:00:00');
        $this->sale(['total_amount' => 80_000, 'reseller_id' => $this->otherReseller->id], '2026-10-15 10:00:00');
        $this->sale(['total_amount' => 30_000], '2026-11-10 10:00:00');
        $this->repairWithParts(9_000, '2026-10-20 10:00:00');

        $prev = $this->service->getPreviousPeriod('2026-11-01', '2026-11-30', null, 30_000, null, null, null, $this->reseller->id);
        $this->assertEquals(20_000, $prev['previousRevenue']);
        $this->assertSame(1, $prev['previousSales']);
        $this->assertEquals(50.0, $prev['revenueGrowth']);

        $n1 = $this->service->getN1('2027-10-01', '2027-10-31', null, 30_000, null, null, null, $this->reseller->id);
        $this->assertEquals(20_000, $n1['n1Revenue'], 'N-1 : seulement les ventes du revendeur filtré, sans les pièces');
    }

    public function test_client_purchases_list_only_that_clients_sales_of_the_period_newest_first(): void
    {
        $old    = $this->sale(['total_amount' => 1_000], '2026-11-05 09:00:00');
        $recent = $this->sale(['total_amount' => 2_000], '2026-11-20 09:00:00');
        $this->sale(['total_amount' => 4_000], '2026-10-30 09:00:00');                               // hors période
        $this->sale(['total_amount' => 8_000, 'payment_status' => 'cancelled'], '2026-11-10 09:00:00'); // annulée
        $this->sale(['total_amount' => 16_000, 'reseller_id' => $this->otherReseller->id]);           // autre revendeur
        $this->sale(['total_amount' => 32_000, 'shop_id' => $this->otherShop->id], '2026-11-15 09:00:00'); // autre boutique

        $s = '2026-11-01'; $e = '2026-11-30';

        $all = $this->service->getClientPurchases($s, $e, null, null, null, null, $this->reseller->id);
        $this->assertSame([2_000.0, 32_000.0, 1_000.0], $all->pluck('total_amount')->map(fn($v) => (float) $v)->all());

        $inShop = $this->service->getClientPurchases($s, $e, $this->shop->id, null, null, null, $this->reseller->id);
        $this->assertSame([$recent->id, $old->id], $inShop->pluck('id')->all());

        // Particulier : même principe avec customer_id.
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $mine = $this->sale(['client_type' => 'customer', 'reseller_id' => null, 'customer_id' => $customer->id]);
        $this->assertSame([$mine->id], $this->service->getClientPurchases($s, $e, null, $customer->id)->pluck('id')->all());

        // Sans client choisi : pas de liste (le rapport global n'en a pas besoin).
        $this->assertCount(0, $this->service->getClientPurchases($s, $e, null));
    }

    public function test_report_screen_and_pdf_list_the_chosen_clients_purchases(): void
    {
        $admin = User::factory()->create(['shop_id' => $this->shop->id]);
        $admin->assignRole('admin');
        $today = now()->format('Y-m-d H:i:s');
        $mine  = $this->sale(['total_amount' => 3_000, 'invoice_number' => 'FAC-BAMBA-1'], $today);
        $this->sale(['total_amount' => 5_000, 'invoice_number' => 'FAC-KOFFI-1', 'reseller_id' => $this->otherReseller->id], $today);
        $filters = ['start_date' => now()->format('Y-m-d'), 'end_date' => now()->format('Y-m-d'), 'client_filter' => 'r_' . $this->reseller->id];

        $this->actingAs($admin)->get(route('admin.reports.sales', $filters))->assertOk()
            ->assertSee('Achats de Ets Bamba')
            ->assertSee('FAC-BAMBA-1')
            ->assertDontSee('FAC-KOFFI-1');

        // Rapport global : pas de tableau d'achats.
        $this->actingAs($admin)->get(route('admin.reports.sales', array_merge($filters, ['client_filter' => ''])))->assertOk()
            ->assertDontSee('Achats de');

        $data = null;
        \Illuminate\Support\Facades\View::composer('admin.reports.sales-pdf', function ($v) use (&$data) { $data = $v->getData(); });
        $this->actingAs($admin)->get(route('admin.reports.sales.pdf', $filters))->assertOk();
        $this->assertSame([$mine->id], $data['clientPurchases']->pluck('id')->all());
        $this->assertSame('Ets Bamba', $data['clientName']);
        $html = view('admin.reports.sales-pdf', $data)->render();
        $this->assertStringContainsString('Achats de Ets Bamba', $html);
        $this->assertStringContainsString('FAC-BAMBA-1', $html);
    }

    public function test_products_pdf_follows_the_reseller_filter(): void
    {
        $admin = User::factory()->create(['shop_id' => $this->shop->id]);
        $admin->assignRole('admin');
        $cat = \App\Models\Category::withoutGlobalScopes()->create(['name' => 'Pièces', 'slug' => 'pieces', 'is_active' => true, 'shop_id' => $this->shop->id]);
        $p1 = \App\Models\Product::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'category_id' => $cat->id, 'name' => 'Écran A10', 'sku' => 'ECR-A10', 'purchase_price' => 1_000, 'normal_price' => 3_000, 'quantity_in_stock' => 10, 'is_active' => true]);
        $p2 = \App\Models\Product::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'category_id' => $cat->id, 'name' => 'Batterie', 'sku' => 'BAT-01', 'purchase_price' => 1_000, 'normal_price' => 3_000, 'quantity_in_stock' => 10, 'is_active' => true]);
        foreach ([[$this->reseller, $p1], [$this->otherReseller, $p2]] as [$res, $prod]) {
            $sale = $this->sale(['reseller_id' => $res->id, 'total_amount' => 3_000], now()->format('Y-m-d H:i:s'));
            \App\Models\SaleItem::create(['sale_id' => $sale->id, 'product_id' => $prod->id, 'quantity' => 1, 'unit_price' => 3_000, 'total_price' => 3_000, 'purchase_cost' => 1_000, 'discount' => 0]);
        }

        $data = null;
        \Illuminate\Support\Facades\View::composer('admin.reports.sales-products-pdf', function ($v) use (&$data) { $data = $v->getData(); });

        $this->actingAs($admin)->get(route('admin.reports.sales.products-pdf', [
            'start_date' => now()->format('Y-m-d'), 'end_date' => now()->format('Y-m-d'), 'client_filter' => 'r_' . $this->reseller->id,
        ]))->assertOk();

        $this->assertNotNull($data);
        $this->assertEquals(['Écran A10'], $data['rows']->pluck('product_name')->all());

        // Le lien du rapport transmet le filtre revendeur au PDF produits.
        $this->actingAs($admin)->get(route('admin.reports.sales', ['client_filter' => 'r_' . $this->reseller->id]))
            ->assertOk()->assertSee('client_filter=r_' . $this->reseller->id, false);
    }

    public function test_summary_pdf_follows_the_report_filters(): void
    {
        $admin = User::factory()->create(['shop_id' => $this->shop->id]);
        $admin->assignRole('admin');
        $cat = \App\Models\Category::withoutGlobalScopes()->create(['name' => 'Pièces', 'slug' => 'pieces-2', 'is_active' => true, 'shop_id' => $this->shop->id]);
        $p1 = \App\Models\Product::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'category_id' => $cat->id, 'name' => 'Écran A10', 'sku' => 'ECR-X1', 'purchase_price' => 1_000, 'normal_price' => 3_000, 'quantity_in_stock' => 10, 'is_active' => true]);
        $p2 = \App\Models\Product::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'category_id' => $cat->id, 'name' => 'Batterie', 'sku' => 'BAT-X2', 'purchase_price' => 1_000, 'normal_price' => 3_000, 'quantity_in_stock' => 10, 'is_active' => true]);
        $today = now()->format('Y-m-d H:i:s');
        foreach ([[$this->reseller, $p1, 'paid'], [$this->otherReseller, $p2, 'paid'], [$this->otherReseller, $p2, 'cancelled']] as [$res, $prod, $status]) {
            $sale = $this->sale(['reseller_id' => $res->id, 'total_amount' => 3_000, 'payment_status' => $status], $today);
            \App\Models\SaleItem::create(['sale_id' => $sale->id, 'product_id' => $prod->id, 'quantity' => 1, 'unit_price' => 3_000, 'total_price' => 3_000, 'purchase_cost' => 1_000, 'discount' => 0]);
        }
        $this->repairWithParts(7_000, $today);

        $data = null;
        \Illuminate\Support\Facades\View::composer('admin.reports.sales-pdf', function ($v) use (&$data) { $data = $v->getData(); });
        $filters = ['start_date' => now()->format('Y-m-d'), 'end_date' => now()->format('Y-m-d'), 'client_filter' => 'r_' . $this->reseller->id];

        $this->actingAs($admin)->get(route('admin.reports.sales.pdf', $filters))->assertOk();

        $this->assertNotNull($data);
        $this->assertEquals(3_000, $data['totalRevenue'], 'Seulement les ventes du revendeur, sans les pièces');
        $this->assertSame(1, (int) $data['totalSales']);
        $this->assertEquals(['Écran A10'], $data['topProducts']->map(fn($r) => $r->product->name)->all());
        $this->assertCount(0, $data['cancelledSales'], 'La vente annulée appartient à un autre revendeur');
        $this->assertContains('Revendeur : Ets Bamba', $data['filterLabels']);

        // Le lien de l'écran transmet les filtres au PDF résumé.
        $html = $this->actingAs($admin)->get(route('admin.reports.sales', ['client_filter' => 'r_' . $this->reseller->id, 'category_id' => $cat->id]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#reports/sales/pdf\?[^"]*client_filter=r_' . $this->reseller->id . '[^"]*category_id=' . $cat->id . '#', html_entity_decode($html));
    }
}
