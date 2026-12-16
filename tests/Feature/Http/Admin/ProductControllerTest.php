<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Category;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierProductPrice;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ProductControllerTest extends TestCase
{
    private Shop $shop;
    private Category $category;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->shop     = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->category = Category::factory()->create();
        $this->admin    = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    private function baseProductPayload(array $overrides = []): array
    {
        return array_merge([
            'name'                  => 'Chargeur USB-C',
            'category_id'           => $this->category->id,
            'shop_id'               => $this->shop->id,
            'purchase_price'        => 2_000,
            'normal_price'          => 5_000,
            'quantity_in_stock'     => 10,
            'stock_alert_threshold' => 2,
        ], $overrides);
    }

    public function test_guest_cannot_access_admin_products(): void
    {
        $response = $this->get(route('admin.products.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_store_creates_product_and_initial_stock_movement(): void
    {
        $response = $this->actingAs($this->admin)->post(route('admin.products.store'), $this->baseProductPayload());

        $product = Product::where('name', 'Chargeur USB-C')->first();
        $this->assertNotNull($product);
        $response->assertRedirect(route('admin.products.index'));

        $movement = StockMovement::where('product_id', $product->id)->first();
        $this->assertNotNull($movement);
        $this->assertSame(StockMovement::TYPE_ENTRY, $movement->type);
        $this->assertSame(10, $movement->quantity_after);
        $this->assertSame($this->admin->id, $movement->user_id);
    }

    public function test_store_without_initial_stock_creates_no_movement(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.store'), $this->baseProductPayload(['quantity_in_stock' => 0]));

        $product = Product::where('name', 'Chargeur USB-C')->first();
        $this->assertSame(0, StockMovement::where('product_id', $product->id)->count());
    }

    public function test_store_with_image_uploads_file(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $image = UploadedFile::fake()->image('produit.jpg');

        $this->actingAs($this->admin)->post(route('admin.products.store'), $this->baseProductPayload(['image' => $image]));

        $product = Product::where('name', 'Chargeur USB-C')->first();
        $this->assertNotNull($product->image);
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists($product->image);
    }

    public function test_store_with_characteristics_persists_key_value_pairs(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.store'), $this->baseProductPayload([
            'char_keys'   => ['Couleur', 'Poids', ''],
            'char_values' => ['Noir', '150g', 'ignoré'],
        ]));

        $product = Product::where('name', 'Chargeur USB-C')->first();
        $this->assertSame(['Couleur' => 'Noir', 'Poids' => '150g'], $product->characteristics);
    }

    public function test_store_with_supplier_creates_price_and_history(): void
    {
        $supplier = Supplier::create(['company_name' => 'Fournisseur A', 'phone' => '0700000000', 'is_active' => true]);

        $this->actingAs($this->admin)->post(route('admin.products.store'), $this->baseProductPayload([
            'supplier_id'    => $supplier->id,
            'supplier_price' => 1_800,
        ]));

        $product = Product::where('name', 'Chargeur USB-C')->first();
        $price = SupplierProductPrice::where('product_id', $product->id)->first();
        $this->assertNotNull($price);
        $this->assertSame(1_800.0, (float) $price->unit_price);
    }

    public function test_update_replaces_product_fields(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $this->category->id, 'name' => 'Ancien nom']);

        $response = $this->actingAs($this->admin)->put(route('admin.products.update', $product), $this->baseProductPayload(['name' => 'Nouveau nom']));

        $response->assertRedirect(route('admin.products.index'));
        $this->assertSame('Nouveau nom', $product->fresh()->name);
    }

    public function test_update_cannot_move_product_to_another_shop(): void
    {
        $other   = Shop::create(['name' => 'Autre boutique', 'code' => 'AUT', 'is_active' => true]);
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'category_id' => $this->category->id, 'quantity_in_stock' => 10,
        ]);

        $this->actingAs($this->admin)
            ->put(route('admin.products.update', $product), $this->baseProductPayload(['shop_id' => $other->id]))
            ->assertRedirect(route('admin.products.index'));

        // Le stock reste dans sa boutique : il se déplace par un transfert, pas par une modification.
        $this->assertSame($this->shop->id, $product->fresh()->shop_id);
    }

    public function test_edit_form_shows_shop_read_only(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $this->category->id]);

        $this->actingAs($this->admin)->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertDontSee('name="shop_id"', false)
            ->assertSee('Boutique Test (TST)');
    }

    public function test_destroy_deletes_product_without_sales_or_repairs(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $this->category->id, 'quantity_in_stock' => 0]);

        $response = $this->actingAs($this->admin)->delete(route('admin.products.destroy', $product));

        $response->assertRedirect(route('admin.products.index'));
        $this->assertSoftDeleted('products', ['id' => $product->id]);
    }

    public function test_destroy_is_blocked_when_product_has_sales(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $this->category->id]);
        SaleItem::create([
            'sale_id'     => \App\Models\Sale::create([
                'shop_id'         => $this->shop->id,
                'user_id'         => $this->admin->id,
                'client_type'     => 'customer',
                'subtotal'        => 5_000,
                'discount_amount' => 0,
                'tax_amount'      => 0,
                'total_amount'    => 5_000,
                'amount_paid'     => 5_000,
                'amount_given'    => 5_000,
                'amount_due'      => 0,
                'payment_status'  => 'paid',
                'payment_method'  => 'cash',
            ])->id,
            'product_id'  => $product->id,
            'quantity'    => 1,
            'unit_price'  => 5_000,
            'total_price' => 5_000,
        ]);

        $response = $this->actingAs($this->admin)->delete(route('admin.products.destroy', $product));

        $response->assertSessionHas('error');
        $this->assertDatabaseHas('products', ['id' => $product->id, 'deleted_at' => null]);
    }

    public function test_store_stock_entry_increments_stock_and_updates_purchase_price(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'category_id'       => $this->category->id,
            'quantity_in_stock' => 5,
            'purchase_price'    => 1_000,
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.products.store-stock-entry', $product), [
            'quantity'   => 20,
            'unit_price' => 1_200,
        ]);

        $response->assertRedirect(route('admin.products.show', $product));
        $fresh = $product->fresh();
        $this->assertSame(25, $fresh->quantity_in_stock);
        $this->assertSame(1_200.0, (float) $fresh->purchase_price);
    }

    public function test_store_stock_entry_with_supplier_records_price_history(): void
    {
        $supplier = Supplier::create(['company_name' => 'Fournisseur B', 'phone' => '0700000001', 'is_active' => true]);
        $product  = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'category_id'       => $this->category->id,
            'quantity_in_stock' => 0,
        ]);

        $this->actingAs($this->admin)->post(route('admin.products.store-stock-entry', $product), [
            'quantity'    => 10,
            'unit_price'  => 900,
            'supplier_id' => $supplier->id,
        ]);

        $price = SupplierProductPrice::where('product_id', $product->id)->where('supplier_id', $supplier->id)->first();
        $this->assertNotNull($price);
        $this->assertSame(900.0, (float) $price->unit_price);
    }

    public function test_store_stock_entry_updates_existing_supplier_price_sent_as_text(): void
    {
        $supplier = Supplier::create(['company_name' => 'Fournisseur C', 'phone' => '0700000002', 'is_active' => true]);
        $product  = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'category_id'       => $this->category->id,
            'quantity_in_stock' => 0,
        ]);
        SupplierProductPrice::create(['supplier_id' => $supplier->id, 'product_id' => $product->id, 'unit_price' => 800]);

        // Un formulaire envoie toujours du texte, jamais des nombres.
        $response = $this->actingAs($this->admin)->post(route('admin.products.store-stock-entry', $product), [
            'quantity'    => '10',
            'unit_price'  => '950',
            'supplier_id' => (string) $supplier->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect();
        $price = SupplierProductPrice::where('product_id', $product->id)->where('supplier_id', $supplier->id)->first();
        $this->assertSame(950.0, (float) $price->unit_price);
        $this->assertSame(10, $product->fresh()->quantity_in_stock);
    }

    public function test_index_shows_cheapest_supplier_without_one_query_per_product(): void
    {
        $cheap     = \App\Models\Supplier::create(['company_name' => 'Fournisseur Pas Cher', 'phone' => '0700000001', 'is_active' => true]);
        $expensive = \App\Models\Supplier::create(['company_name' => 'Fournisseur Cher', 'phone' => '0700000002', 'is_active' => true]);
        Product::withoutEvents(function () use ($cheap, $expensive) {
            foreach (Product::factory()->count(20)->create(['shop_id' => $this->shop->id, 'category_id' => $this->category->id]) as $product) {
                \App\Models\SupplierProductPrice::create(['supplier_id' => $expensive->id, 'product_id' => $product->id, 'unit_price' => 2_000]);
                \App\Models\SupplierProductPrice::create(['supplier_id' => $cheap->id, 'product_id' => $product->id, 'unit_price' => 1_000]);
            }
        });

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $response = $this->actingAs($this->admin)->get(route('admin.products.index'));
        $queries  = count(\Illuminate\Support\Facades\DB::getQueryLog());

        $response->assertOk()->assertSee('Fournisseur Pas Cher');
        $this->assertLessThan(20, $queries, "Requêtes : {$queries}");
    }

    private function stockProduct(string $name, int $qty, int $threshold = 5): \App\Models\Product
    {
        return \App\Models\Product::factory()->create([
            'shop_id' => $this->shop->id, 'category_id' => $this->category->id,
            'name' => $name, 'quantity_in_stock' => $qty, 'stock_alert_threshold' => $threshold,
        ]);
    }

    public function test_low_stock_filter_excludes_products_out_of_stock(): void
    {
        $this->stockProduct('Produit-Faible', 3);
        $this->stockProduct('Produit-Rupture', 0);
        $this->stockProduct('Produit-Ok', 50);

        $this->actingAs($this->admin)->get(route('admin.products.index', ['stock_status' => 'low_stock']))->assertOk()
            ->assertSee('Produit-Faible')->assertDontSee('Produit-Rupture')->assertDontSee('Produit-Ok');

        $this->actingAs($this->admin)->get(route('admin.products.index', ['stock_status' => 'out_of_stock']))->assertOk()
            ->assertSee('Produit-Rupture')->assertDontSee('Produit-Faible');
    }

    public function test_products_list_shows_how_many_products_match(): void
    {
        foreach (range(1, 23) as $i) {
            $this->stockProduct("Produit-$i", 50);
        }

        $this->actingAs($this->admin)->get(route('admin.products.index'))->assertOk()
            ->assertSee('23 produits');
    }

    public function test_destroy_is_blocked_while_the_product_still_has_stock(): void
    {
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'category_id' => $this->category->id, 'quantity_in_stock' => 7, 'sku' => 'SKU-GARDE',
        ]);

        $this->actingAs($this->admin)->from(route('admin.products.index'))->delete(route('admin.products.destroy', $product))
            ->assertRedirect(route('admin.products.index'))
            ->assertSessionHas('error', fn ($msg) => str_contains($msg, '7 unité(s) en stock'));

        $product->refresh();
        $this->assertNull($product->deleted_at);
        $this->assertSame('SKU-GARDE', $product->sku, 'La référence n\'est pas libérée si la suppression est refusée');
        $this->assertSame(7, (int) $product->quantity_in_stock);
    }

    public function test_stock_entry_with_new_price_records_stock_entry_source(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $this->category->id, 'quantity_in_stock' => 5, 'purchase_price' => 1_000]);

        $this->actingAs($this->admin)->post(route('admin.products.store-stock-entry', $product), [
            'quantity' => 5, 'unit_price' => 1_300, 'reference' => 'BL-42',
        ])->assertRedirect(route('admin.products.show', $product));

        $last = \App\Models\PurchasePriceHistory::where('product_id', $product->id)->orderByDesc('id')->first();
        $this->assertSame(['stock_entry', 'BL-42'], [$last->source, $last->reference]);
        $this->assertEquals(1_300, $last->new_price);
        $mv = \App\Models\StockMovement::withoutGlobalScopes()->where('product_id', $product->id)->where('type', 'entry')->latest('id')->first();
        $this->assertEquals(1_300, $mv->unit_cost);
    }

    public function test_product_edit_records_product_edit_source(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $this->category->id, 'purchase_price' => 2_000]);

        $this->actingAs($this->admin)->put(route('admin.products.update', $product), $this->baseProductPayload(['purchase_price' => 900]));

        $last = \App\Models\PurchasePriceHistory::where('product_id', $product->id)->orderByDesc('id')->first();
        $this->assertSame('product_edit', $last->source);
        $this->assertEquals(2_000, $last->old_price);
        $this->assertEquals(900, $last->new_price);
        $this->assertSame($this->admin->id, $last->user_id);
    }

    public function test_unchecking_active_box_makes_product_inactive(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $this->category->id, 'is_active' => true]);

        // Case décochée : le navigateur n'envoie pas is_active.
        $this->actingAs($this->admin)->put(route('admin.products.update', $product), $this->baseProductPayload())
            ->assertRedirect(route('admin.products.index'));

        $this->assertFalse($product->fresh()->is_active);
    }

    public function test_checking_active_box_reactivates_product(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $this->category->id, 'is_active' => false]);

        $this->actingAs($this->admin)->put(route('admin.products.update', $product), $this->baseProductPayload(['is_active' => '1']));

        $this->assertTrue($product->fresh()->is_active);
    }

    public function test_product_created_with_active_box_unchecked_is_inactive(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.store'), $this->baseProductPayload(['name' => 'Créé inactif']));

        $this->assertFalse(Product::where('name', 'Créé inactif')->first()->is_active);
    }

    public function test_unchecked_active_box_stays_unchecked_after_a_validation_error(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $this->category->id, 'is_active' => true]);

        $this->actingAs($this->admin)->from(route('admin.products.edit', $product))
            ->put(route('admin.products.update', $product), $this->baseProductPayload(['name' => '']))
            ->assertSessionHasErrors('name');

        $html = $this->actingAs($this->admin)->get(route('admin.products.edit', $product))->getContent();
        $this->assertDoesNotMatchRegularExpression('#name="is_active" value="1"\s+checked#', $html);
    }

    public function test_prices_pdf_follows_every_filter_of_the_product_list(): void
    {
        $other = Category::factory()->create();
        $make = fn(string $name, int $categoryId, int $qty) => Product::withoutGlobalScopes()->create([
            'shop_id' => $this->shop->id, 'category_id' => $categoryId, 'name' => $name, 'sku' => 'SKU-' . md5($name),
            'purchase_price' => 1_000, 'normal_price' => 3_000, 'quantity_in_stock' => $qty, 'is_active' => true,
        ]);
        $make('Écran A10', $this->category->id, 10);
        $make('Écran A20', $this->category->id, 0);   // rupture
        $make('Écran A30', $other->id, 10);           // autre catégorie
        $make('Batterie A10', $this->category->id, 10); // autre recherche

        $filters = ['search' => 'Écran', 'category' => $this->category->id, 'stock_status' => 'in_stock', 'shop_id' => $this->shop->id];

        $data = null;
        \Illuminate\Support\Facades\View::composer('admin.products.prices-pdf', function ($v) use (&$data) { $data = $v->getData(); });
        $this->actingAs($this->admin)->get(route('admin.products.prices-pdf', $filters))->assertOk();

        $this->assertSame(['Écran A10'], $data['products']->pluck('name')->all());
        $this->assertNotEmpty($data['filterLabels'], 'Le PDF dit quels filtres sont appliqués');

        // Le bouton de la liste transmet les filtres en cours.
        $html = html_entity_decode($this->actingAs($this->admin)->get(route('admin.products.index', $filters))->assertOk()->getContent());
        $this->assertStringContainsString(route('admin.products.prices-pdf', $filters), $html);
    }

    public function test_reorder_list_screen_and_pdf_follow_shop_category_and_level_filters(): void
    {
        $otherShop = Shop::create(['name' => 'Boutique Cocody', 'code' => 'COC', 'is_active' => true]);
        $otherCat  = Category::factory()->create();
        $make = fn(string $name, int $shopId, int $categoryId, int $qty) => Product::withoutGlobalScopes()->create([
            'shop_id' => $shopId, 'category_id' => $categoryId, 'name' => $name, 'sku' => 'SKU-' . md5($name),
            'purchase_price' => 1_000, 'normal_price' => 3_000, 'quantity_in_stock' => $qty, 'stock_alert_threshold' => 5, 'is_active' => true,
        ]);
        $make('Écran rupture', $this->shop->id, $this->category->id, 0);
        $make('Écran faible', $this->shop->id, $this->category->id, 3);
        $make('Écran OK', $this->shop->id, $this->category->id, 20);       // pas en alerte
        $make('Écran autre boutique', $otherShop->id, $this->category->id, 0);
        $make('Écran autre catégorie', $this->shop->id, $otherCat->id, 0);

        $filters = ['shop_id' => $this->shop->id, 'category' => $this->category->id, 'level' => 'out'];

        $this->actingAs($this->admin)->get(route('admin.products.low-stock', $filters))->assertOk()
            ->assertSee('Écran rupture')
            ->assertDontSee('Écran faible')
            ->assertDontSee('Écran autre boutique')
            ->assertDontSee('Écran autre catégorie')
            ->assertSee(route('admin.products.low-stock-pdf', $filters));

        $data = null;
        \Illuminate\Support\Facades\View::composer('admin.products.low-stock-pdf', function ($v) use (&$data) { $data = $v->getData(); });
        $res = $this->actingAs($this->admin)->get(route('admin.products.low-stock-pdf', $filters))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $this->assertSame(['Écran rupture'], $data['products']->pluck('name')->all());

        // Sans filtre : toutes les alertes (rupture + faible), jamais le produit au-dessus du seuil.
        $this->actingAs($this->admin)->get(route('admin.products.low-stock-pdf'))->assertOk();
        $names = $data['products']->pluck('name')->all();
        $this->assertContains('Écran faible', $names);
        $this->assertNotContains('Écran OK', $names);
    }
}
