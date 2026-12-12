<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class DashboardRecentSalesTest extends TestCase
{
    private User $admin;
    private Shop $shop;
    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $this->admin->assignRole('admin');
        $this->shop = Shop::create(['name' => 'Boutique A', 'code' => 'BA', 'is_active' => true]);
        $this->reseller = Reseller::create(['company_name' => 'Revendeur Test', 'contact_name' => 'M', 'phone' => '0700000009', 'credit_limit' => 0, 'current_debt' => 0]);
    }

    private function sale(string $invoice, float $total, string $status, float $due = 0): void
    {
        Sale::withoutGlobalScopes()->create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id, 'invoice_number' => $invoice,
            'client_type' => 'reseller', 'reseller_id' => $this->reseller->id,
            'subtotal' => $total, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => $total,
            'amount_paid' => $total - $due, 'amount_given' => $total - $due, 'amount_due' => $due,
            'payment_status' => $status, 'payment_method' => 'cash',
        ]);
    }

    private function recentSalesBlock(): string
    {
        $html = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->getContent();
        $start = strpos($html, 'Dernières ventes');
        $end = strpos($html, 'Dernières réparations', $start);

        return substr($html, $start, $end - $start);
    }

    public function test_cancelled_sale_is_labelled_in_french_and_struck_through(): void
    {
        $this->sale('FAC-ANN', 12_500, 'cancelled');

        $block = $this->recentSalesBlock();

        $this->assertStringNotContainsString('>cancelled<', $block);
        $this->assertStringContainsString('Annulée', $block);
        $this->assertMatchesRegularExpression('#<del[^>]*>\s*12 500 F\s*</del>#', $block);
    }

    public function test_credit_sale_shows_what_is_still_due(): void
    {
        $this->sale('FAC-CRE', 10_000, 'credit', 4_000);

        $this->assertStringContainsString('reste 4 000 F', $this->recentSalesBlock());
    }

    public function test_each_sale_shows_its_date_and_time(): void
    {
        $this->sale('FAC-DAT', 5_000, 'paid');

        $this->assertStringContainsString(now()->format('d/m H:i'), $this->recentSalesBlock());
    }

    private function recentRepairsBlock(): string
    {
        $html = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->getContent();
        $start = strpos($html, 'Dernières réparations');
        $end = strpos($html, '</table>', $start);

        return substr($html, $start, $end - $start);
    }

    private function repair(?\App\Models\Customer $customer = null): \App\Models\Repair
    {
        return \App\Models\Repair::create([
            'shop_id' => $this->shop->id,
            'customer_id' => ($customer ?? \App\Models\Customer::factory()->create(['shop_id' => $this->shop->id]))->id,
            'created_by' => $this->admin->id,
            'device_type' => 'phone', 'device_brand' => 'Tecno', 'device_model' => 'Spark 10',
            'reported_issue' => 'Écran cassé', 'status' => \App\Models\Repair::STATUS_IN_REPAIR,
        ]);
    }

    public function test_recent_repairs_show_date_and_time(): void
    {
        $repair = $this->repair();

        $block = $this->recentRepairsBlock();

        $this->assertStringContainsString($repair->repair_number, $block);
        $this->assertStringContainsString($repair->created_at->format('d/m H:i'), $block);
    }

    public function test_recent_repairs_survive_a_deleted_customer(): void
    {
        $customer = \App\Models\Customer::factory()->create(['shop_id' => $this->shop->id]);
        $repair = $this->repair($customer);
        $customer->delete(); // suppression douce : la relation renvoie null

        $this->assertStringContainsString($repair->repair_number, $this->recentRepairsBlock());
    }

    private function doneRepairsBlock(array $query = []): string
    {
        $html = $this->actingAs($this->admin)->get(route('admin.dashboard', $query))->assertOk()->getContent();
        $start = strpos($html, 'Réparations terminées');
        $end = strpos($html, '</table>', $start);

        return substr($html, $start, $end - $start);
    }

    public function test_done_repairs_are_ordered_by_last_event_delivery_included(): void
    {
        $oldButJustDelivered = $this->repair();
        $oldButJustDelivered->forceFill([
            'status' => \App\Models\Repair::STATUS_DELIVERED,
            'repaired_at' => now()->subDays(9), 'delivered_at' => now()->subHour(),
        ])->save();
        $repairedYesterday = $this->repair();
        $repairedYesterday->forceFill([
            'status' => \App\Models\Repair::STATUS_REPAIRED, 'repaired_at' => now()->subDay(),
        ])->save();

        $block = $this->doneRepairsBlock();

        $this->assertLessThan(
            strpos($block, $repairedYesterday->repair_number),
            strpos($block, $oldButJustDelivered->repair_number),
            'Une réparation livrée il y a une heure passe avant une réparation terminée hier.'
        );
        $this->assertStringContainsString('Livrée ' . now()->subHour()->format('d/m H:i'), $block);
        $this->assertStringContainsString('Réparée ' . now()->subDay()->format('d/m H:i'), $block);
    }

    public function test_done_repairs_show_shop_when_all_shops_are_listed(): void
    {
        $repair = $this->repair();
        $repair->forceFill(['status' => \App\Models\Repair::STATUS_REPAIRED, 'repaired_at' => now()])->save();

        $this->assertStringContainsString('>BA</span>', $this->doneRepairsBlock());
        $this->assertStringNotContainsString('>BA</span>', $this->doneRepairsBlock(['shop_id' => $this->shop->id]));
    }

    private function expensesBlock(array $query = []): string
    {
        $html = $this->actingAs($this->admin)->get(route('admin.dashboard', $query))->assertOk()->getContent();
        $start = strpos($html, 'Dernières dépenses');
        $end = strpos($html, '</table>', $start);

        return substr($html, $start, $end - $start);
    }

    private function expense(string $status, float $amount = 3_000): \App\Models\Expense
    {
        $category = \App\Models\ExpenseCategory::where('shop_id', $this->shop->id)->where('name', 'Transport')->firstOrFail();

        return \App\Models\Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id, 'expense_category_id' => $category->id,
            'amount' => $amount, 'description' => 'Taxi livraison client', 'expense_date' => '2026-12-05',
            'payment_method' => 'cash', 'status' => $status,
        ]);
    }

    public function test_recent_expenses_link_to_the_expense_and_show_what_and_when(): void
    {
        $expense = $this->expense('pending');

        $block = $this->expensesBlock();

        $this->assertStringContainsString('href="' . route('admin.expenses.show', $expense) . '"', $block);
        $this->assertStringContainsString('05/12', $block);
        $this->assertStringContainsString('Taxi livraison client', $block);
        $this->assertStringContainsString('En attente', $block);
    }

    public function test_rejected_expense_amount_is_struck_through(): void
    {
        $this->expense('rejected', 7_500);

        $block = $this->expensesBlock();

        $this->assertStringContainsString('Rejetée', $block);
        $this->assertMatchesRegularExpression('#<del[^>]*>\s*7 500 F\s*</del>#', $block);
    }

    public function test_see_all_link_keeps_the_selected_shop(): void
    {
        $block = $this->expensesBlock(['shop_id' => $this->shop->id]);

        $this->assertStringContainsString('href="' . e(route('admin.expenses.index', ['shop_id' => $this->shop->id])) . '"', $block);
    }

    private int $p = 0;

    private function stockProduct(string $name, int $stock, int $threshold = 5, bool $active = true): \App\Models\Product
    {
        $category = \App\Models\Category::firstOrCreate(['name' => 'Téléphones'], ['slug' => 'telephones']);

        return \App\Models\Product::withoutGlobalScopes()->create([
            'shop_id' => $this->shop->id, 'category_id' => $category->id,
            'name' => $name, 'sku' => 'SKU-LS' . (++$this->p), 'purchase_price' => 1_000, 'normal_price' => 2_000,
            'quantity_in_stock' => $stock, 'stock_alert_threshold' => $threshold, 'is_active' => $active,
        ]);
    }

    private function lowStockBlock(array $query = []): string
    {
        $html = $this->actingAs($this->admin)->get(route('admin.dashboard', $query))->assertOk()->getContent();
        $start = strpos($html, 'Produits en stock faible');

        return $start === false ? '' : substr($html, $start, strpos($html, '</table>', $start) - $start);
    }

    public function test_low_stock_block_lists_most_critical_first_and_tells_the_total(): void
    {
        $this->stockProduct('Presque bon', 4);
        for ($i = 1; $i <= 11; $i++) {
            $this->stockProduct("Rupture $i", 0);
        }
        $this->stockProduct('Retiré de la vente', 0, 5, false);

        $block = $this->lowStockBlock();

        // 12 produits actifs en stock bas, dont 11 en rupture ; le produit inactif n'en fait pas partie
        $this->assertStringContainsString('12 produits', $block);
        $this->assertStringContainsString('11 en rupture', $block);
        $this->assertStringNotContainsString('Presque bon', $block); // hors des 10 plus critiques
        $this->assertStringNotContainsString('Retiré de la vente', $block);
        $this->assertStringContainsString('href="' . e(route('admin.suppliers.low-stock')) . '"', $block);
    }

    public function test_low_stock_see_all_link_keeps_the_selected_shop(): void
    {
        $this->stockProduct('Rupture', 0);

        $block = $this->lowStockBlock(['shop_id' => $this->shop->id]);

        $this->assertStringContainsString('href="' . e(route('admin.suppliers.low-stock', ['shop_id' => $this->shop->id])) . '"', $block);
    }
}
