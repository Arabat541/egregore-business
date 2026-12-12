<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SupplierOrdersListTest extends TestCase
{
    public function test_summary_cards_cover_every_filtered_invoice_not_only_the_current_page(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $shop  = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $acme  = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        $other = Supplier::create(['company_name' => 'Autre', 'phone' => '0700000002', 'is_active' => true]);

        $n = 0;
        $make = function (Supplier $supplier, string $status, float $total) use ($shop, $admin, &$n) {
            SupplierOrder::withoutGlobalScopes()->create([
                'shop_id' => $shop->id, 'supplier_id' => $supplier->id, 'user_id' => $admin->id,
                'reference' => sprintf('FF-%04d', ++$n), 'status' => $status,
                'order_date' => today()->subDays($n)->toDateString(), 'total_amount' => $total,
            ]);
        };
        // ACME : 25 factures réceptionnées de 1 000 (2 pages de 20) + 2 brouillons. Un autre fournisseur à côté.
        for ($i = 0; $i < 25; $i++) {
            $make($acme, 'received', 1_000);
        }
        $make($acme, 'draft', 500);
        $make($acme, 'draft', 500);
        $make($other, 'received', 99_000);

        $cards = function (array $query) use ($admin) {
            $html = $this->actingAs($admin)->get(route('admin.suppliers.orders', $query))->assertOk()->getContent();
            preg_match_all('#<h3 class="mb-0">([^<]*)</h3>#', $html, $m);

            return array_map(fn($v) => trim(html_entity_decode($v)), $m[1]);
        };

        $expected = ['2', '0', '25', number_format(25_000, 0, ',', ' ')];
        $this->assertSame($expected, $cards(['supplier_id' => $acme->id]));
        $this->assertSame($expected, $cards(['supplier_id' => $acme->id, 'page' => 2]), 'Mêmes totaux sur chaque page');
    }

    public function test_supplier_page_statistics_count_every_invoice_not_only_the_last_ten(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $acme = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        foreach (array_merge(array_fill(0, 12, 'received'), ['draft', 'sent', 'cancelled']) as $i => $status) {
            SupplierOrder::withoutGlobalScopes()->create([
                'shop_id' => $shop->id, 'supplier_id' => $acme->id, 'user_id' => $admin->id,
                'reference' => sprintf('FF-%04d', $i + 1), 'status' => $status,
                'order_date' => today()->subDays($i)->toDateString(), 'total_amount' => 1_000,
            ]);
        }

        $html = $this->actingAs($admin)->get(route('admin.suppliers.show', $acme))->assertOk()->getContent();
        preg_match_all('#<h3 class="text-\w+ mb-0">([^<]*)</h3>#', $html, $m);

        $this->assertSame(['15', '12', '2'], array_map('trim', $m[1]), 'Commandes, reçues, en cours : toutes les factures du fournisseur');
    }

    private function lowStockSetup(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $admin->assignRole('admin');
        $shopA = Shop::create(['name' => 'Boutique A', 'code' => 'BA', 'is_active' => true]);
        $shopB = Shop::create(['name' => 'Boutique B', 'code' => 'BB', 'is_active' => true]);
        $supplier = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        $cat = \App\Models\Category::withoutGlobalScopes()->create(['name' => 'Écrans', 'slug' => 'ecrans', 'is_active' => true]);
        $mk = fn(Shop $s, string $name) => \App\Models\Product::withoutGlobalScopes()->create([
            'shop_id' => $s->id, 'category_id' => $cat->id, 'name' => $name, 'sku' => 'SKU-' . $name,
            'purchase_price' => 1_000, 'normal_price' => 2_000, 'quantity_in_stock' => 0, 'stock_alert_threshold' => 2, 'is_active' => true,
        ]);

        return [$admin, $shopA, $shopB, $supplier, $mk($shopA, 'EcranA'), $mk($shopA, 'BatterieA'), $mk($shopB, 'EcranB')];
    }

    public function test_products_to_order_can_be_filtered_by_shop(): void
    {
        [$admin, $shopA] = $this->lowStockSetup();

        $this->actingAs($admin)->get(route('admin.suppliers.low-stock', ['shop_id' => $shopA->id]))->assertOk()
            ->assertSee('EcranA')->assertDontSee('EcranB')
            ->assertSee('<option value="' . $shopA->id . '" selected', false);
    }

    public function test_saved_order_belongs_to_the_shop_of_its_products(): void
    {
        [$admin, $shopA, , $supplier, $a1, $a2] = $this->lowStockSetup();

        $this->actingAs($admin)->post(route('admin.suppliers.generate-order'), [
            'supplier_id' => $supplier->id, 'save_order' => 1,
            'products' => [['id' => $a1->id, 'quantity' => 5], ['id' => $a2->id, 'quantity' => 3]],
        ])->assertOk();

        $order = SupplierOrder::withoutGlobalScopes()->latest('id')->first();
        $this->assertNotNull($order);
        $this->assertSame($shopA->id, (int) $order->shop_id, 'La commande appartient à la boutique des produits, pas à celle de l\'admin');
        $this->assertSame('draft', $order->status);
        $this->assertEquals(8_000, (float) $order->total_amount);
    }

    public function test_saving_one_order_for_products_of_two_shops_is_refused(): void
    {
        [$admin, , , $supplier, $a1, , $b1] = $this->lowStockSetup();

        $this->actingAs($admin)->from(route('admin.suppliers.low-stock'))->post(route('admin.suppliers.generate-order'), [
            'supplier_id' => $supplier->id, 'save_order' => 1,
            'products' => [['id' => $a1->id, 'quantity' => 5], ['id' => $b1->id, 'quantity' => 3]],
        ])->assertRedirect(route('admin.suppliers.low-stock'))->assertSessionHas('error');

        $this->assertSame(0, SupplierOrder::withoutGlobalScopes()->count());
    }
}
