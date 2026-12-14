<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Reports;

use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\User;
use App\Services\Reports\StockReportService;
use Carbon\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StockReportServiceTest extends TestCase
{
    private StockReportService $service;
    private Shop $shop;
    private Shop $otherShop;
    private User $cashier;
    private Category $category;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->service   = app(StockReportService::class);
        $this->shop      = Shop::create(['name' => 'Boutique A', 'code' => 'BTA', 'is_active' => true]);
        $this->otherShop = Shop::create(['name' => 'Boutique B', 'code' => 'BTB', 'is_active' => true]);
        $this->cashier   = User::factory()->create(['shop_id' => $this->shop->id]);
        $this->category  = Category::withoutGlobalScopes()->create(['name' => 'Écrans', 'slug' => 'ecrans', 'is_active' => true, 'shop_id' => $this->shop->id]);
    }

    private function product(string $name, ?Shop $shop = null, ?int $categoryId = null): Product
    {
        return Product::withoutGlobalScopes()->create([
            'shop_id' => ($shop ?? $this->shop)->id, 'category_id' => $categoryId ?? $this->category->id,
            'name' => $name, 'sku' => 'SKU-' . (++$this->n), 'purchase_price' => 1_000, 'normal_price' => 2_000,
            'quantity_in_stock' => 10, 'stock_alert_threshold' => 2, 'is_active' => true,
        ]);
    }

    private function sell(Product $product, int $qty, string $status = 'paid'): void
    {
        $sale = Sale::withoutGlobalScopes()->create([
            'shop_id' => $product->shop_id, 'user_id' => $this->cashier->id, 'invoice_number' => 'FAC-S' . (++$this->n),
            'client_type' => 'customer', 'subtotal' => 2_000 * $qty, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => 2_000 * $qty, 'amount_paid' => 2_000 * $qty, 'amount_given' => 2_000 * $qty, 'amount_due' => 0,
            'payment_status' => $status, 'payment_method' => 'cash',
        ]);
        SaleItem::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => $qty, 'unit_price' => 2_000,
            'total_price' => 2_000 * $qty, 'purchase_cost' => 1_000, 'discount' => 0]);
    }

    public function test_rotation_follows_the_shop_and_ignores_cancelled_sales(): void
    {
        $here      = $this->product('Écran ici');
        $elsewhere = $this->product('Écran ailleurs', $this->otherShop);
        $this->sell($here, 3);
        $this->sell($here, 5, 'cancelled');
        $this->sell($elsewhere, 7);

        $rotation = $this->service->getStockRotation($this->shop->id, null)->keyBy('product_id');

        $this->assertEquals([$here->id], $rotation->keys()->all(), 'Seulement les produits vendus dans la boutique choisie');
        $this->assertEquals(3, $rotation[$here->id]->sold_qty, 'Les ventes annulées ne comptent pas');
    }

    public function test_product_whose_only_sale_was_cancelled_is_dormant(): void
    {
        $cancelledOnly = $this->product('Vendu puis annulé');
        $sold          = $this->product('Vraiment vendu');
        $this->sell($cancelledOnly, 1, 'cancelled');
        $this->sell($sold, 1);

        $dormant = $this->service->getDormantProducts($this->shop->id, null)->pluck('name')->all();

        $this->assertContains('Vendu puis annulé', $dormant);
        $this->assertNotContains('Vraiment vendu', $dormant);
    }

    public function test_csv_export_follows_shop_and_category_filters(): void
    {
        $admin = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $other = Category::withoutGlobalScopes()->create(['name' => 'Batteries', 'slug' => 'batteries', 'is_active' => true, 'shop_id' => $this->shop->id]);
        $this->product('Écran ici');
        $this->product('Batterie ici', null, $other->id);
        $this->product('Écran ailleurs', $this->otherShop);

        $csv = $this->actingAs($admin)->get(route('admin.reports.export', [
            'type' => 'stock', 'shop_id' => $this->shop->id, 'category_id' => $this->category->id,
        ]))->assertOk()->streamedContent();

        $this->assertStringContainsString('Écran ici', $csv);
        $this->assertStringNotContainsString('Batterie ici', $csv);
        $this->assertStringNotContainsString('Écran ailleurs', $csv);
        $this->assertStringContainsString('Boutique A', $csv);

        $page = $this->actingAs($admin)->get(route('admin.reports.stock', ['shop_id' => $this->shop->id, 'category_id' => $this->category->id]))->assertOk();
        $this->assertMatchesRegularExpression('#type=stock[^"]*shop_id=' . $this->shop->id . '[^"]*category_id=' . $this->category->id . '#', html_entity_decode($page->getContent()));
    }

    private function sellOn(Product $product, int $qty, string $date): void
    {
        $this->sell($product, $qty);
        $sale = Sale::withoutGlobalScopes()->latest('id')->first();
        Sale::withoutGlobalScopes()->whereKey($sale->id)->update(['created_at' => $date]);
        SaleItem::where('sale_id', $sale->id)->update(['created_at' => $date]);
    }

    private function movementOn(Product $product, string $type, int $qty, string $date): void
    {
        $m = \App\Models\StockMovement::withoutGlobalScopes()->create([
            'shop_id' => $product->shop_id, 'product_id' => $product->id, 'user_id' => $this->cashier->id,
            'type' => $type, 'quantity' => $qty, 'quantity_before' => 10, 'quantity_after' => 10 + $qty,
            'reason' => 'Mouvement ' . $date,
        ]);
        \App\Models\StockMovement::withoutGlobalScopes()->whereKey($m->id)->update(['created_at' => $date]);
    }

    public function test_rotation_counts_only_sales_inside_the_chosen_period(): void
    {
        $p = $this->product('Écran période');
        $this->sellOn($p, 2, '2026-03-05 10:00:00');
        $this->sellOn($p, 3, '2026-03-20 18:00:00');   // dernier jour de la période, en soirée
        $this->sellOn($p, 7, '2026-04-02 09:00:00');   // après la période

        $rotation = $this->service->getStockRotation($this->shop->id, null, Carbon::parse('2026-03-01'), Carbon::parse('2026-03-20'))->keyBy('product_id');

        $this->assertEquals(5, $rotation[$p->id]->sold_qty);
    }

    public function test_dormant_products_are_those_without_sale_inside_the_chosen_period(): void
    {
        $soldBefore = $this->product('Vendu avant');
        $soldInside = $this->product('Vendu pendant');
        $this->sellOn($soldBefore, 1, '2026-02-10 10:00:00');
        $this->sellOn($soldInside, 1, '2026-03-10 10:00:00');

        $dormant = $this->service->getDormantProducts($this->shop->id, null, Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31'))->pluck('name')->all();

        $this->assertContains('Vendu avant', $dormant);
        $this->assertNotContains('Vendu pendant', $dormant);
    }

    public function test_movements_are_those_of_the_chosen_period(): void
    {
        $p = $this->product('Écran mouvements');
        $this->movementOn($p, 'entry', 4, '2026-02-28 23:00:00');
        $this->movementOn($p, 'sale', -1, '2026-03-15 12:00:00');
        $this->movementOn($p, 'entry', 6, '2026-03-31 20:00:00');
        $this->movementOn($p, 'entry', 9, '2026-04-01 08:00:00');

        $reasons = $this->service->getRecentMovements($this->shop->id, Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31'))->pluck('reason')->all();

        $this->assertEquals(['Mouvement 2026-03-31 20:00:00', 'Mouvement 2026-03-15 12:00:00'], $reasons);
    }

    public function test_stock_report_page_filters_by_date_and_names_movement_types(): void
    {
        $admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');
        $p = $this->product('Écran page');
        $this->sellOn($p, 2, '2026-03-10 10:00:00');
        $this->movementOn($p, 'sale', -2, '2026-03-10 10:00:00');
        $this->movementOn($p, 'purchase', 5, '2026-01-10 10:00:00');   // hors période

        $html = $this->actingAs($admin)->get(route('admin.reports.stock', [
            'shop_id' => $this->shop->id, 'start_date' => '2026-03-01', 'end_date' => '2026-03-31',
        ]))->assertOk()
            ->assertSee('name="start_date"', false)->assertSee('value="2026-03-01"', false)
            ->assertSee('name="end_date"', false)->assertSee('value="2026-03-31"', false)
            ->assertSee('Rotation du stock du 01/03/2026 au 31/03/2026')
            ->assertSee('Sans vente du 01/03/2026 au 31/03/2026')
            ->assertSee('Mouvements de stock du 01/03/2026 au 31/03/2026')
            ->assertSee('Mouvement 2026-03-10 10:00:00')
            ->assertDontSee('Mouvement 2026-01-10 10:00:00')
            ->getContent();

        // Le type réel du mouvement est affiché, et non « Ajustement » pour tout.
        $this->assertMatchesRegularExpression('#badge bg-danger">\s*Vente\s*</span>#', $html);
    }

    public function test_stock_report_defaults_to_the_last_30_days(): void
    {
        $admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get(route('admin.reports.stock'))->assertOk()
            ->assertSee('value="' . now()->subDays(30)->format('Y-m-d') . '"', false)
            ->assertSee('value="' . now()->format('Y-m-d') . '"', false);
    }
}
