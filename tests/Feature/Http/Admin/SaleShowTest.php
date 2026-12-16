<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductReturn;
use App\Models\Reseller;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SaleShowTest extends TestCase
{
    private Shop $shop;
    private User $admin;
    private User $cashier;
    private Reseller $reseller;
    private Product $product;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop    = Shop::create(['name' => 'Boutique Plateau', 'code' => 'PLT', 'is_active' => true]);
        $this->admin   = User::factory()->create(['shop_id' => $this->shop->id]);
        $this->admin->assignRole('admin');
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'name' => 'Awa Caissière']);
        $this->cashier->assignRole('caissiere');
        $this->reseller = Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'M', 'phone' => '0700000001', 'credit_limit' => 100_000, 'current_debt' => 0]);
        $cat = Category::withoutGlobalScopes()->create(['name' => 'Écrans', 'slug' => 'ecrans', 'is_active' => true, 'shop_id' => $this->shop->id]);
        $this->product = Product::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'category_id' => $cat->id, 'name' => 'Écran iPhone 11', 'sku' => 'ECR-IP11', 'purchase_price' => 22_000, 'normal_price' => 38_000, 'quantity_in_stock' => 5, 'is_active' => true]);
    }

    private function sale(array $extra = []): Sale
    {
        $sale = Sale::withoutGlobalScopes()->create(array_merge([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'invoice_number' => 'FAC-SHOW-' . (++$this->n),
            'client_type' => 'reseller', 'reseller_id' => $this->reseller->id,
            'subtotal' => 76_000, 'discount_amount' => 1_000, 'tax_amount' => 0, 'total_amount' => 75_000,
            'amount_paid' => 75_000, 'amount_given' => 75_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ], $extra));
        SaleItem::create(['sale_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 38_000, 'total_price' => 76_000, 'purchase_cost' => 22_000, 'discount' => 0]);

        return $sale;
    }

    public function test_admin_sees_lines_costs_and_margin_of_a_sale(): void
    {
        $sale = $this->sale();

        $this->actingAs($this->admin)->get(route('admin.sales.show', $sale))->assertOk()
            ->assertSee('FAC-SHOW-1')
            ->assertSee('Boutique Plateau')
            ->assertSee('Awa Caissière')
            ->assertSee('Écran iPhone 11')
            ->assertSee('44 000 F', false)          // coût d'achat : 2 × 22 000
            ->assertSee('31 000 F', false)          // marge : 75 000 − 44 000 (remise globale déduite)
            ->assertSee('Ets Bamba')
            ->assertSee(route('admin.resellers.show', $this->reseller), false);
    }

    public function test_customer_sale_links_to_all_purchases_of_that_customer(): void
    {
        $customer = \App\Models\Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Koffi', 'last_name' => 'Yao']);
        $sale = $this->sale(['client_type' => 'customer', 'reseller_id' => null, 'customer_id' => $customer->id]);

        $this->actingAs($this->admin)->get(route('admin.sales.show', $sale))->assertOk()
            ->assertSee('Koffi Yao')
            ->assertSee(route('admin.reports.sales', ['client_filter' => 'c_' . $customer->id]), false);
    }

    public function test_walk_in_sale_page_opens(): void
    {
        $sale = $this->sale(['client_type' => 'customer', 'reseller_id' => null, 'customer_id' => null]);

        $this->actingAs($this->admin)->get(route('admin.sales.show', $sale))->assertOk()->assertSee('Client comptoir');
    }

    public function test_cashier_cannot_open_the_admin_sale_page(): void
    {
        $sale = $this->sale();

        $this->actingAs($this->cashier)->get(route('admin.sales.show', $sale))->assertForbidden();
    }

    public function test_page_lists_the_reseller_payments_and_returns_of_this_sale_only(): void
    {
        $sale  = $this->sale(['amount_paid' => 25_000, 'amount_due' => 50_000, 'payment_status' => 'credit']);
        $other = $this->sale(['payment_status' => 'credit']);
        $base  = ['reseller_id' => $this->reseller->id, 'user_id' => $this->cashier->id, 'shop_id' => $this->shop->id,
                  'debt_before' => 50_000, 'debt_after' => 40_000, 'payment_method' => 'cash'];

        ResellerPayment::create($base + ['amount' => 10_000, 'cash_amount' => 10_000, 'sale_id' => $sale->id]);
        ResellerPayment::create($base + ['amount' => 9_000, 'cash_amount' => 9_000, 'allocations' => [$sale->id => 6_000, $other->id => 3_000]]);
        ResellerPayment::create($base + ['amount' => 4_321, 'cash_amount' => 4_321, 'sale_id' => $other->id]);
        ProductReturn::create(['reseller_id' => $this->reseller->id, 'sale_id' => $sale->id, 'product_id' => $this->product->id,
            'user_id' => $this->cashier->id, 'shop_id' => $this->shop->id, 'quantity' => 1, 'unit_price' => 38_000,
            'total_value' => 38_000, 'condition' => 'good', 'restock' => true, 'reason' => 'Écran défectueux']);

        $this->actingAs($this->admin)->get(route('admin.sales.show', $sale))->assertOk()
            ->assertSee('10 000 F', false)
            ->assertSee('6 000 F', false)           // part de ce paiement global affectée à cette facture
            ->assertDontSee('4 321 F', false)       // paiement d'une autre facture
            ->assertSee('Écran défectueux')
            ->assertSee('50 000 F', false);         // reste dû
    }

    public function test_cancelled_sale_shows_its_status_and_reason(): void
    {
        $sale = $this->sale(['payment_status' => 'cancelled', 'notes' => "Vente annulée le 16/12/2026 par Awa Caissière — Motif : Erreur de produit"]);

        $this->actingAs($this->admin)->get(route('admin.sales.show', $sale))->assertOk()
            ->assertSee('Annulée')
            ->assertSee('Motif : Erreur de produit');
    }

    public function test_report_and_reseller_screens_link_to_the_sale_page(): void
    {
        $sale = $this->sale(['created_at' => now()]);
        $url  = route('admin.sales.show', $sale);

        $this->actingAs($this->admin)->get(route('admin.reports.sales', ['client_filter' => 'r_' . $this->reseller->id]))
            ->assertOk()->assertSee($url, false);
        $this->actingAs($this->admin)->get(route('admin.resellers.show', $this->reseller))
            ->assertOk()->assertSee($url, false);
    }
}
