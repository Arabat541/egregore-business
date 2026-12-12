<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierProductPrice;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SupplierShowTest extends TestCase
{
    private User $admin;
    private Shop $shopA;
    private Shop $shopB;
    private Category $category;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $this->admin->assignRole('admin');
        $this->shopA    = Shop::create(['name' => 'Boutique Alpha', 'code' => 'BA', 'is_active' => true]);
        $this->shopB    = Shop::create(['name' => 'Boutique Beta', 'code' => 'BB', 'is_active' => true]);
        $this->category = Category::create(['name' => 'Écrans', 'slug' => 'ecrans', 'is_active' => true]);
        $this->supplier = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
    }

    private function product(string $name, Shop $shop, array $extra = []): Product
    {
        return Product::factory()->create(array_merge([
            'shop_id' => $shop->id, 'category_id' => $this->category->id, 'name' => $name,
        ], $extra));
    }

    private function price(Product $product): void
    {
        SupplierProductPrice::create(['supplier_id' => $this->supplier->id, 'product_id' => $product->id, 'unit_price' => 1000]);
    }

    private function invoice(string $ref, string $status, float $total, string $date, ?Shop $shop = null): SupplierOrder
    {
        return SupplierOrder::withoutGlobalScopes()->create([
            'shop_id' => ($shop ?? $this->shopA)->id, 'supplier_id' => $this->supplier->id, 'user_id' => $this->admin->id,
            'reference' => $ref, 'status' => $status, 'order_date' => $date, 'total_amount' => $total,
        ]);
    }

    private function page(): string
    {
        return $this->actingAs($this->admin)->get(route('admin.suppliers.show', $this->supplier))->assertOk()->getContent();
    }

    public function test_supplied_products_count_ignores_deleted_products(): void
    {
        $this->price($this->product('Écran visible 1', $this->shopA));
        $this->price($this->product('Écran visible 2', $this->shopA));
        $gone = $this->product('Écran supprimé', $this->shopA);
        $this->price($gone);
        $gone->delete();

        $html = $this->page();

        $this->assertMatchesRegularExpression('#Produits fournis\s*<span class="badge bg-primary ms-2">2</span>#', $html);
        $this->assertStringNotContainsString('Écran supprimé', $html);
    }

    public function test_associate_modal_shows_each_product_shop_and_has_a_search(): void
    {
        $this->product('Batterie X', $this->shopA, ['sku' => 'BAT-A']);
        $this->product('Batterie X', $this->shopB, ['sku' => 'BAT-B']);
        $associatedDeleted = $this->product('Ancien associé', $this->shopA);
        $this->price($associatedDeleted);
        $associatedDeleted->delete();

        $html = $this->page();

        $this->assertMatchesRegularExpression('#Batterie X\s*\(BAT-A\).*?— Boutique Alpha#s', $html);
        $this->assertMatchesRegularExpression('#Batterie X\s*\(BAT-B\).*?— Boutique Beta#s', $html);
        $this->assertStringContainsString('id="productFilter"', $html, 'Recherche dans la liste des produits');
    }

    public function test_recent_invoices_link_to_their_page_with_amount_and_shop_sorted_by_invoice_date(): void
    {
        $older = $this->invoice('FF-ANCIENNE', 'received', 15000, today()->subDays(10)->toDateString());
        $newer = $this->invoice('FF-RECENTE', 'received', 250000, today()->toDateString(), $this->shopB);
        // Enregistrée après mais datée avant : doit venir après FF-RECENTE
        $older->forceFill(['created_at' => now()->addMinute()])->save();

        $html = $this->page();

        $this->assertStringContainsString('href="' . route('admin.suppliers.orders.show', $newer) . '"', $html);
        $this->assertStringContainsString('250 000', $html);
        $this->assertStringContainsString('Boutique Beta', $html);
        $this->assertLessThan(strpos($html, 'FF-ANCIENNE'), strpos($html, 'FF-RECENTE'), 'Triées par date de facture, la plus récente d\'abord');
    }

    public function test_statistics_show_total_bought_and_last_invoice_date(): void
    {
        $this->invoice('FF-1', 'received', 100000, '2026-11-02');
        $this->invoice('FF-2', 'received', 50000, '2026-12-05');
        $this->invoice('FF-3', 'cancelled', 999000, '2026-12-08');
        $this->invoice('FF-4', 'draft', 7000, '2026-12-01');

        $html = $this->page();

        $this->assertStringContainsString('Total acheté', $html);
        $this->assertMatchesRegularExpression('#id="totalBought"[^>]*>\s*150 000 F#', $html, 'Seules les factures réceptionnées comptent');
        $this->assertMatchesRegularExpression('#id="lastInvoiceDate"[^>]*>\s*08/12/2026#', $html);
    }

    public function test_new_invoice_button_preselects_this_supplier(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('href="' . route('admin.suppliers.orders.create', ['supplier_id' => $this->supplier->id]) . '"', $html);
        $this->assertStringContainsString('href="' . route('admin.suppliers.low-stock') . '"', $html, 'Lien vers les produits à commander conservé');
    }

    public function test_notes_keep_line_breaks_and_country_shows_without_city(): void
    {
        $this->supplier->update(['notes' => "Ligne 1\nLigne 2", 'city' => null, 'country' => 'Ghana']);

        $html = $this->page();

        $this->assertMatchesRegularExpression('#white-space:\s*pre-line[^>]*>\s*Ligne 1\nLigne 2#', $html);
        $this->assertStringContainsString('Ghana', $html);
    }
}
