<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierPriceHistory;
use App\Models\SupplierProductPrice;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SupplierIndexTest extends TestCase
{
    private User $admin;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $this->admin->assignRole('admin');
        $this->shop = Shop::create(['name' => 'Boutique Alpha', 'code' => 'BA', 'is_active' => true]);
    }

    private function supplier(string $name, array $extra = []): Supplier
    {
        return Supplier::create(array_merge(['company_name' => $name, 'phone' => '0700000001', 'is_active' => true], $extra));
    }

    private function invoice(Supplier $supplier, string $status, float $total): void
    {
        static $n = 0;
        SupplierOrder::withoutGlobalScopes()->create([
            'shop_id' => $this->shop->id, 'supplier_id' => $supplier->id, 'user_id' => $this->admin->id,
            'reference' => 'FF-' . (++$n), 'status' => $status, 'order_date' => today()->toDateString(), 'total_amount' => $total,
        ]);
    }

    private function product(): Product
    {
        $category = Category::firstOrCreate(['slug' => 'ecrans'], ['name' => 'Écrans', 'is_active' => true]);

        return Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $category->id]);
    }

    private function list(array $query = []): string
    {
        return $this->actingAs($this->admin)->get(route('admin.suppliers.index', $query))->assertOk()->getContent();
    }

    public function test_supplier_with_prices_cannot_be_deleted_and_keeps_its_prices(): void
    {
        $supplier = $this->supplier('ACME Prix');
        $product  = $this->product();
        SupplierProductPrice::create(['supplier_id' => $supplier->id, 'product_id' => $product->id, 'unit_price' => 1000]);
        SupplierPriceHistory::create(['supplier_id' => $supplier->id, 'product_id' => $product->id, 'unit_price' => 1000, 'recorded_at' => now()]);

        $this->actingAs($this->admin)->from(route('admin.suppliers.index'))
            ->delete(route('admin.suppliers.destroy', $supplier))
            ->assertRedirect(route('admin.suppliers.index'))
            ->assertSessionHas('error', fn($m) => str_contains($m, '1 prix enregistré') && str_contains($m, 'Désactivez-le'));

        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id]);
        $this->assertSame(1, SupplierProductPrice::where('supplier_id', $supplier->id)->count());
        $this->assertSame(1, SupplierPriceHistory::where('supplier_id', $supplier->id)->count());
    }

    public function test_supplier_with_only_price_history_cannot_be_deleted(): void
    {
        $supplier = $this->supplier('ACME Historique');
        SupplierPriceHistory::create(['supplier_id' => $supplier->id, 'product_id' => $this->product()->id, 'unit_price' => 1000, 'recorded_at' => now()]);

        $this->actingAs($this->admin)->delete(route('admin.suppliers.destroy', $supplier))->assertSessionHas('error');
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id]);
    }

    public function test_supplier_with_invoices_refusal_speaks_of_invoices(): void
    {
        $supplier = $this->supplier('ACME Factures');
        $this->invoice($supplier, 'received', 5000);

        $this->actingAs($this->admin)->delete(route('admin.suppliers.destroy', $supplier))
            ->assertSessionHas('error', fn($m) => str_contains($m, '1 facture') && !str_contains($m, 'commande'));
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id]);
    }

    public function test_supplier_without_invoices_nor_prices_can_still_be_deleted(): void
    {
        $supplier = $this->supplier('ACME Vide');

        $this->actingAs($this->admin)->delete(route('admin.suppliers.destroy', $supplier))
            ->assertRedirect(route('admin.suppliers.index'))->assertSessionHas('success');
        $this->assertDatabaseMissing('suppliers', ['id' => $supplier->id]);
    }

    public function test_delete_button_only_shown_when_deletion_is_possible(): void
    {
        $empty = $this->supplier('ACME Vide');
        $used  = $this->supplier('ACME Utilisé');
        $this->invoice($used, 'received', 5000);

        $html = $this->list();

        $this->assertStringContainsString('action="' . route('admin.suppliers.destroy', $empty) . '"', $html);
        $this->assertStringNotContainsString('action="' . route('admin.suppliers.destroy', $used) . '"', $html);
    }

    public function test_empty_filtered_result_says_no_match_and_offers_reset(): void
    {
        $this->supplier('ACME');

        $html = $this->list(['search' => 'introuvable']);

        $this->assertStringContainsString('Aucun fournisseur ne correspond', $html);
        $this->assertStringNotContainsString('Aucun fournisseur enregistré', $html);
        $this->assertStringContainsString('href="' . route('admin.suppliers.index') . '"', $html);
    }

    public function test_list_shows_invoices_total_bought_shop_and_links_the_name(): void
    {
        $common = $this->supplier('ACME Commun');
        $local  = $this->supplier('ACME Local', ['shop_id' => $this->shop->id]);
        $this->invoice($common, 'received', 100000);
        $this->invoice($common, 'received', 23500);
        $this->invoice($common, 'cancelled', 900000);

        $html = $this->list();

        $this->assertStringContainsString('<th class="text-center">Factures</th>', $html);
        $this->assertStringContainsString('123 500 F', $html, 'Total des factures réceptionnées seulement');
        $this->assertStringContainsString('href="' . route('admin.suppliers.show', $common) . '" class="fw-bold', $html);
        $this->assertStringContainsString('Toutes boutiques', $html);
        $this->assertMatchesRegularExpression('#ACME Local.*?Boutique Alpha#s', $html);
    }

    public function test_search_also_matches_city_and_placeholder_says_what_is_searched(): void
    {
        $this->supplier('ACME Est', ['city' => 'Abengourou']);
        $this->supplier('ACME Sud', ['city' => 'Abidjan']);

        $html = $this->list(['search' => 'abengou']);

        $this->assertStringContainsString('ACME Est', $html);
        $this->assertStringNotContainsString('ACME Sud', $html);
        $this->assertStringContainsString('placeholder="Nom, contact, téléphone, e-mail ou ville"', $html);
    }
}
