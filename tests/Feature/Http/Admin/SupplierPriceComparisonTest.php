<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Product;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierProductPrice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SupplierPriceComparisonTest extends TestCase
{
    public function test_page_query_count_does_not_grow_with_the_number_of_products(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $shop      = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $cheap     = Supplier::create(['company_name' => 'Fournisseur Pas Cher', 'phone' => '0700000001', 'is_active' => true]);
        $expensive = Supplier::create(['company_name' => 'Fournisseur Cher', 'phone' => '0700000002', 'is_active' => true]);

        Product::withoutEvents(function () use ($shop, $cheap, $expensive) {
            foreach (Product::factory()->count(30)->create(['shop_id' => $shop->id, 'quantity_in_stock' => 0, 'is_active' => true]) as $product) {
                SupplierProductPrice::create(['supplier_id' => $cheap->id, 'product_id' => $product->id, 'unit_price' => 1_000]);
                SupplierProductPrice::create(['supplier_id' => $expensive->id, 'product_id' => $product->id, 'unit_price' => 2_000]);
            }
        });

        DB::enableQueryLog();
        $response = $this->actingAs($admin)->get(route('admin.suppliers.price-comparison'));
        $queries = count(DB::getQueryLog());

        $response->assertOk();
        $response->assertSee('Fournisseur Pas Cher');
        // 30 produits : quelques requêtes fixes, pas plusieurs par produit.
        $this->assertLessThan(30, $queries, "{$queries} requêtes pour 30 produits");
    }
}
