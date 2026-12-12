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
}
