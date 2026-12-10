<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\CashRegister;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ResellerPaymentControllerTest extends TestCase
{
    private Shop $shop;
    private User $cashier;
    private Reseller $reseller;
    private PaymentMethod $paymentMethod;
    private Sale $sale;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop    = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');

        $this->reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 100_000, 'current_debt' => 20_000, 'credit_allowed' => true,
        ]);

        $this->sale = Sale::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->cashier->id,
            'reseller_id'     => $this->reseller->id,
            'client_type'     => 'reseller',
            'subtotal'        => 20_000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'total_amount'    => 20_000,
            'amount_paid'     => 0,
            'amount_given'    => 0,
            'amount_due'      => 20_000,
            'payment_status'  => 'credit',
            'payment_method'  => 'cash',
        ]);

        CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->cashier->id,
            'date'            => today(),
            'opening_balance' => 0,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);

        $this->paymentMethod = PaymentMethod::create(['name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true]);
    }

    public function test_store_payment_reduces_debt(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'cash_amount'       => 10_000,
            'payment_method_id' => $this->paymentMethod->id,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertSame(10_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_store_payment_rejects_amount_exceeding_shop_debt(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'cash_amount'       => 50_000, // dépasse la dette de 20 000
            'payment_method_id' => $this->paymentMethod->id,
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(20_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_store_payment_requires_payment_method_when_cash_given(): void
    {
        // La règle Laravel 'required_if:cash_amount,>,0' ne fait pas de comparaison
        // numérique (limitation du validateur) : c'est le garde-fou métier
        // (MissingPaymentMethodException) qui rattrape réellement ce cas.
        $response = $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'cash_amount' => 5_000,
            // payment_method_id manquant
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(20_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_store_payment_rejects_empty_payment(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), []);

        $response->assertSessionHas('error');
        $this->assertSame(20_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_store_payment_rejects_return_quantity_exceeding_purchased(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id]);
        $saleItem = SaleItem::create([
            'sale_id' => $this->sale->id, 'product_id' => $product->id,
            'quantity' => 2, 'unit_price' => 10_000, 'total_price' => 20_000,
        ]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'returns' => [[
                'product_id'   => $product->id,
                'quantity'     => 5, // dépasse les 2 achetées
                'unit_price'   => 10_000,
                'condition'    => 'good',
                'sale_id'      => $this->sale->id,
                'sale_item_id' => $saleItem->id,
            ]],
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(20_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_store_payment_ignores_inflated_return_price(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0]);
        $saleItem = SaleItem::create([
            'sale_id' => $this->sale->id, 'product_id' => $product->id,
            'quantity' => 2, 'unit_price' => 10_000, 'total_price' => 20_000,
        ]);

        $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'returns' => [[
                'product_id'   => $product->id,
                'quantity'     => 1,
                'unit_price'   => 1_000_000, // prix gonflé envoyé par le formulaire
                'condition'    => 'good',
                'sale_id'      => $this->sale->id,
                'sale_item_id' => $saleItem->id,
            ]],
        ]);

        // Seul le prix réellement facturé (10 000) est déduit
        $this->assertSame(10_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_store_payment_accepts_product_return_within_purchased_quantity(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0]);
        $saleItem = SaleItem::create([
            'sale_id' => $this->sale->id, 'product_id' => $product->id,
            'quantity' => 2, 'unit_price' => 10_000, 'total_price' => 20_000,
        ]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'returns' => [[
                'product_id'   => $product->id,
                'quantity'     => 2,
                'unit_price'   => 10_000,
                'condition'    => 'good',
                'sale_id'      => $this->sale->id,
                'sale_item_id' => $saleItem->id,
            ]],
        ]);

        $response->assertSessionHas('success');
        $this->assertSame(0.0, (float) $this->reseller->fresh()->current_debt);
    }
}
