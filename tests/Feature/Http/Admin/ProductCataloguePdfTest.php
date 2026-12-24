<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Repair;
use App\Models\RepairPart;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierProductPrice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Catalogue PDF des produits : mêmes filtres que l'écran, prix, stock et valeurs. */
final class ProductCataloguePdfTest extends TestCase
{
    private Shop $shop;
    private Category $category;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $this->shop     = Shop::create(['name' => 'Boutique Plateau', 'code' => 'PLT', 'is_active' => true]);
        $this->category = Category::factory()->create(['name' => 'Écrans']);
        $this->admin    = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->admin->assignRole('admin');
    }

    private function product(string $name, array $attributes = []): Product
    {
        $product = Product::factory()->create($attributes + ['shop_id' => $this->shop->id, 'category_id' => $this->category->id,
            'name' => $name, 'brand' => null, 'purchase_price' => 1_000, 'normal_price' => 2_000, 'reseller_price' => 1_800,
            'semi_wholesale_price' => 1_700, 'wholesale_price' => 1_600, 'quantity_in_stock' => 10, 'stock_alert_threshold' => 2,
            'is_active' => true]);
        $product->forceFill(['created_at' => $attributes['created_at'] ?? now()->subYear()])->saveQuietly();

        return $product;
    }

    private function sell(Product $product, int $daysAgo, string $status = 'paid'): void
    {
        $sale = Sale::create(['shop_id' => $this->shop->id, 'invoice_number' => 'FAC-' . uniqid(), 'user_id' => $this->admin->id,
            'client_type' => 'customer', 'subtotal' => 2_000, 'total_amount' => 2_000, 'amount_paid' => 2_000, 'amount_due' => 0,
            'payment_status' => $status, 'payment_method' => 'cash']);
        $sale->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        SaleItem::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 2_000,
            'total_price' => 2_000, 'purchase_cost' => 1_000]);
    }

    private function usedInRepair(Product $product, string $status): void
    {
        $repair = Repair::create(['shop_id' => $this->shop->id, 'repair_number' => 'REP-' . uniqid(),
            'customer_id' => Customer::factory()->create(['shop_id' => $this->shop->id])->id, 'created_by' => $this->admin->id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => 'A10', 'reported_issue' => 'Écran',
            'status' => $status, 'final_cost' => 5_000, 'amount_paid' => 0]);
        RepairPart::create(['repair_id' => $repair->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 1_000]);
    }

    /** @return array<string, mixed> données de la vue du PDF */
    private function pdfData(array $filters = []): array
    {
        $data = new \ArrayObject();
        View::composer('admin.products.catalogue-pdf', function ($v) use ($data) { $data->exchangeArray($v->getData()); });
        $res = $this->actingAs($this->admin)->get(route('admin.products.pdf', $filters))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));

        return $data->getArrayCopy();
    }

    /** @return array<string, array{array<string, string>, list<string>, string}> */
    public static function filters(): array
    {
        return [
            'marque'                => [['brand' => 'Tecno'], ['Tecno'], 'Marque : Tecno'],
            'inactifs'              => [['status' => 'inactive'], ['Inactif'], 'Produits inactifs'],
            'à commander'           => [['stock_status' => 'to_order'], ['Faible', 'Rupture'], 'Stock : faible ou rupture'],
            'prix minimum'          => [['price_min' => '50000'], ['Cher'], 'Prix de vente : à partir de 50 000 F'],
            'prix entre'            => [['price_min' => '40000', 'price_max' => '60000'], ['Cher'], 'Prix de vente : de 40 000 à 60 000 F'],
            'sans prix achat'       => [['price_check' => 'no_purchase'], ['Sans achat'], "Sans prix d'achat"],
            'sans prix réparateur'  => [['price_check' => 'no_reseller'], ['Sans réparateur'], 'Sans prix réparateur'],
            'sans prix de gros'     => [['price_check' => 'no_wholesale'], ['Sans gros'], 'Sans prix de gros ou demi-gros'],
            'vendu à perte'         => [['price_check' => 'loss'], ['À perte'], "Prix de vente sous le prix d'achat"],
        ];
    }

    #[DataProvider('filters')]
    public function test_each_filter_applies_to_the_pdf_and_the_screen(array $filters, array $expected, string $label): void
    {
        $this->product('Normal');
        $this->product('Tecno', ['brand' => 'Tecno']);
        $this->product('Inactif', ['is_active' => false]);
        $this->product('Faible', ['quantity_in_stock' => 1]);
        $this->product('Rupture', ['quantity_in_stock' => 0]);
        $this->product('Cher', ['normal_price' => 50_000]);
        $this->product('Sans achat', ['purchase_price' => 0]);
        $this->product('Sans réparateur', ['reseller_price' => null]);
        $this->product('Sans gros', ['wholesale_price' => null]);
        $this->product('À perte', ['purchase_price' => 3_000]);

        $data = $this->pdfData($filters);
        $this->assertSame($expected, $data['products']->pluck('name')->sort()->values()->all());
        $this->assertContains($label, $data['filterLabels']);

        $screen = $this->actingAs($this->admin)->get(route('admin.products.index', $filters))->assertOk();
        $this->assertSame(count($expected), $screen->viewData('products')->total());
        $screen->assertSee(route('admin.products.pdf', $filters)); // le bouton reprend les filtres en cours
    }

    public function test_activity_filter_counts_sales_and_repairs_but_not_cancelled_ones(): void
    {
        $this->sell($this->product('Vendu hier'), 1);
        $this->sell($this->product('Vendu il y a 100 jours'), 100);
        $this->sell($this->product('Vente annulée'), 1, 'cancelled');
        $this->usedInRepair($this->product('Pièce posée'), Repair::STATUS_DELIVERED);
        $this->usedInRepair($this->product('Réparation annulée'), Repair::STATUS_CANCELLED);
        $this->product('Jamais sorti');
        $this->product('Nouveau', ['created_at' => now()->subDays(2)]);

        $names = fn (string $activity) => $this->pdfData(['activity' => $activity])['products']->pluck('name')->sort()->values()->all();

        $this->assertSame(['Pièce posée', 'Vendu hier'], $names('active_30'));
        // Un produit créé il y a 2 jours n'est pas « dormant depuis 90 jours ».
        $this->assertSame(['Jamais sorti', 'Réparation annulée', 'Vendu il y a 100 jours', 'Vente annulée'], $names('idle_90'));
        $this->assertSame(['Jamais sorti', 'Nouveau', 'Réparation annulée', 'Vente annulée'], $names('never'));
    }

    public function test_pdf_shows_prices_stock_values_and_totals(): void
    {
        $product  = $this->product('Écran Tecno', ['brand' => 'Tecno', 'sku' => 'ECR-1']);
        $this->product('Batterie', ['quantity_in_stock' => 0]);
        $supplier = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        SupplierProductPrice::create(['supplier_id' => $supplier->id, 'product_id' => $product->id, 'unit_price' => 900]);

        $data = $this->pdfData();
        $html = preg_replace('/\s+/u', ' ', strip_tags(view('admin.products.catalogue-pdf', $data)->render()));
        $this->assertStringContainsString('Réf. Catégorie Produit Stock Fournisseur Achat Vente Réparateur Demi-gros Gros Valeur achat', $html);

        foreach (['Écran Tecno', 'ECR-1', 'Tecno', 'Écrans', 'ACME Pièces', '1 000', '2 000', '1 800', '1 700', '1 600',
            'Rupture', 'Boutique Plateau', '10 000 F', '20 000 F', '2 produit(s)'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertSame([10, 10_000.0, 20_000.0, 1, 0], [$data['totals']['pieces'], $data['totals']['purchase'],
            $data['totals']['selling'], $data['totals']['out'], $data['totals']['low']]);
    }

    public function test_sort_applies_to_the_pdf(): void
    {
        $this->product('A', ['quantity_in_stock' => 5]);
        $this->product('B', ['quantity_in_stock' => 50]);

        $this->assertSame(['A', 'B'], $this->pdfData()['products']->pluck('name')->all());
        $this->assertSame(['B', 'A'], $this->pdfData(['sort' => 'stock_desc'])['products']->pluck('name')->all());
    }

    public function test_unknown_values_are_ignored_and_an_empty_result_still_gives_a_pdf(): void
    {
        $this->product('Normal');
        $odd = ['price_min' => 'abc', 'activity' => 'x', 'price_check' => 'x', 'sort' => 'x', 'status' => 'x'];

        $data = $this->pdfData($odd);
        $this->assertCount(1, $data['products']);
        $this->assertSame(['Toutes boutiques'], $data['filterLabels']);
        $this->assertCount(0, $this->pdfData(['search' => 'introuvable'])['products']);
    }

    public function test_pdf_does_not_run_one_query_per_product(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->pdfData();

            return count(DB::getQueryLog());
        };
        $this->product('P0');
        $count(); // chauffe les caches
        $one = $count();
        foreach (range(1, 8) as $i) {
            $this->product("P$i");
        }
        $this->assertSame($one, $count());
    }

    public function test_cashier_cannot_open_the_catalogue(): void
    {
        $cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $cashier->assignRole('caissiere');

        $this->assertNotSame(200, $this->actingAs($cashier)->get(route('admin.products.pdf'))->getStatusCode());
    }
}
