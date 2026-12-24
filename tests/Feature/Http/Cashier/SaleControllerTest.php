<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\CashRegister;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SaleControllerTest extends TestCase
{
    private Shop $shop;
    private User $cashier;
    private PaymentMethod $paymentMethod;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop    = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');

        CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->cashier->id,
            'date'            => today(),
            'opening_balance' => 0,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);

        $this->paymentMethod = PaymentMethod::create([
            'name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true,
        ]);
    }

    private function basePayload(array $itemOverrides = [], array $overrides = []): array
    {
        return array_merge([
            'client_type'        => 'walk-in',
            'items'              => [array_merge([
                'product_id'  => null,
                'quantity'    => 1,
                'unit_price'  => null,
                'discount'    => 0,
            ], $itemOverrides)],
            'payment_method_id'  => $this->paymentMethod->id,
            'paid_amount'        => null,
            'is_credit'          => '1', // les anciens tests de crédit cochent la case
        ], $overrides);
    }

    public function test_store_creates_sale_when_valid(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 2],
            ['paid_amount' => 10_000]
        ));

        $sale = Sale::first();
        $this->assertNotNull($sale);
        $this->assertSame(10_000.0, (float) $sale->total_amount);
        $response->assertRedirect(route('cashier.sales.receipt', ['sale' => $sale, 'auto' => 1]));
        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_store_rejects_discount_that_sells_below_cost(): void
    {
        // Acheté 3 000, vendu 5 000 : au plus 2 000 de remise par pièce.
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000, 'purchase_price' => 3_000,
        ]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 2, 'discount' => 1_000],
            ['discount_amount' => 4_000, 'paid_amount' => 5_000]  // total 5 000 < coût 6 000
        ));

        $response->assertSessionHas('error');
        $this->assertSame(0, Sale::count());
        $this->assertSame(10, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_store_accepts_discount_down_to_cost(): void
    {
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000, 'purchase_price' => 3_000,
        ]);

        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 2],
            ['discount_amount' => 4_000, 'paid_amount' => 6_000]  // total 6 000 = coût
        ))->assertSessionHasNoErrors();

        $this->assertSame(6_000.0, (float) Sale::firstOrFail()->total_amount);
    }

    public function test_update_rejects_discount_that_sells_below_cost(): void
    {
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000, 'purchase_price' => 3_000,
        ]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 2],
            ['paid_amount' => 10_000]
        ));
        $sale = Sale::firstOrFail();

        // Correction : remise globale de 5 000 → 5 000 < coût 6 000.
        $this->actingAs($this->cashier)->put(route('cashier.sales.update', $sale), [
            'items'           => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 5_000]],
            'discount_amount' => 5_000,
        ])->assertSessionHas('error');

        $this->assertSame(10_000.0, (float) $sale->fresh()->total_amount);
    }

    public function test_update_rejects_price_outside_the_grid(): void
    {
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000, 'purchase_price' => 500,
        ]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 2],
            ['paid_amount' => 10_000]
        ));
        $sale = Sale::firstOrFail();

        // 5 000 → 1 000 l'unité : au-dessus du coût, mais hors grille tarifaire.
        $this->actingAs($this->cashier)->put(route('cashier.sales.update', $sale), [
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 1_000]],
        ])->assertSessionHas('error');

        $this->assertSame(10_000.0, (float) $sale->fresh()->total_amount);
    }

    public function test_update_keeps_original_price_of_unchanged_line(): void
    {
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000, 'purchase_price' => 500,
        ]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 2],
            ['paid_amount' => 10_000]
        ));
        $sale = Sale::firstOrFail();
        $product->update(['normal_price' => 6_000]); // le tarif change après la vente

        $this->actingAs($this->cashier)->put(route('cashier.sales.update', $sale), [
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 5_000]],
            'notes' => 'Correction du nom du client',
        ])->assertSessionHasNoErrors();

        $this->assertSame(10_000.0, (float) $sale->fresh()->total_amount);
    }

    public function test_update_cannot_push_reseller_debt_over_credit_limit(): void
    {
        $reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 15_000, 'current_debt' => 0, 'credit_allowed' => true,
        ]);
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 20, 'purchase_price' => 500,
            'reseller_price' => 5_000, 'semi_wholesale_price' => 5_000, 'wholesale_price' => 5_000,
        ]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1],
            ['client_type' => 'reseller', 'reseller_id' => $reseller->id, 'paid_amount' => 0]
        ))->assertSessionHasNoErrors();
        $sale = Sale::firstOrFail();

        // 1 → 5 pièces : dette 25 000 > plafond 15 000.
        $this->actingAs($this->cashier)->put(route('cashier.sales.update', $sale), [
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_price' => 5_000]],
        ])->assertSessionHas('error');

        $this->assertSame(5_000.0, (float) $reseller->fresh()->current_debt);
        $this->assertSame(5_000.0, (float) $sale->fresh()->total_amount);
    }

    public function test_simultaneous_credit_sales_cannot_exceed_credit_limit(): void
    {
        $reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 15_000, 'current_debt' => 0, 'credit_allowed' => true,
        ]);
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 20, 'purchase_price' => 500,
            'reseller_price' => 10_000, 'semi_wholesale_price' => 10_000, 'wholesale_price' => 10_000,
        ]);

        // Une autre caisse vend 10 000 à crédit au même revendeur juste après notre
        // contrôle de crédit et juste avant notre écriture.
        $injected = false;
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Database\Events\TransactionBeginning::class,
            function () use (&$injected, $reseller): void {
                if (!$injected) {
                    $injected = true;
                    Reseller::whereKey($reseller->id)->increment('current_debt', 10_000);
                }
            }
        );

        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 10_000, 'quantity' => 1],
            ['client_type' => 'reseller', 'reseller_id' => $reseller->id, 'paid_amount' => 0]
        ))->assertSessionHas('error'); // 10 000 + 10 000 > plafond 15 000

        $this->assertSame(0, Sale::count());
        $this->assertSame(20, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_store_rejects_insufficient_stock(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 1, 'normal_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 5],
            ['paid_amount' => 25_000]
        ));

        $response->assertSessionHas('error');
        $this->assertSame(0, Sale::count());
        $this->assertSame(1, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_store_rejects_reseller_sale_without_reseller_price(): void
    {
        $reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 100_000, 'current_debt' => 0, 'credit_allowed' => true,
        ]);
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => null]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => $product->reseller_price ?? 0, 'quantity' => 1],
            ['client_type' => 'reseller', 'reseller_id' => $reseller->id, 'paid_amount' => 0]
        ));

        $response->assertSessionHas('error');
        $this->assertSame(0, Sale::count());
    }

    /** Panier mixte : une ligne à 0 F passait si un autre article était payant. */
    public function test_store_refuses_a_product_without_selling_price_even_in_a_paid_cart(): void
    {
        $paid = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);
        $free = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 0, 'name' => 'Écran A24']);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload([], [
            'items' => [
                ['product_id' => $paid->id, 'quantity' => 1, 'unit_price' => 5_000, 'discount' => 0],
                ['product_id' => $free->id, 'quantity' => 1, 'unit_price' => 0, 'discount' => 0],
            ],
            'paid_amount' => 5_000,
        ]));

        $response->assertSessionHas('error', fn ($message) => str_contains($message, 'Écran A24') && str_contains($message, 'prix de vente'));
        $this->assertSame(0, Sale::count());
        $this->assertSame(10, $free->fresh()->quantity_in_stock);
    }

    public function test_store_rejects_tampered_price(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 1_000, 'quantity' => 1], // prix manipulé
            ['paid_amount' => 1_000]
        ));

        $response->assertSessionHas('error');
        $this->assertSame(0, Sale::count());
    }

    public function test_store_rejects_line_discount_above_line_total(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1, 'discount' => 6_000],
            ['paid_amount' => 0]
        ));

        $response->assertSessionHas('error');
        $this->assertSame(0, Sale::count());
    }

    public function test_store_rejects_global_discount_covering_entire_subtotal(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1],
            ['discount_amount' => 5_000, 'paid_amount' => 0]
        ));

        $response->assertSessionHas('error');
        $this->assertSame(0, Sale::count());
    }

    public function test_update_rejects_discount_covering_total_without_cash_refund(): void
    {
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 10,
            'normal_price' => 5_000, 'purchase_price' => 1_000,
        ]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 2],
            ['paid_amount' => 10_000]
        ));
        $sale = Sale::firstOrFail();

        $response = $this->actingAs($this->cashier)->put(route('cashier.sales.update', $sale), [
            'items'           => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 5_000, 'discount' => 0]],
            'discount_amount' => 50_000,
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(10_000.0, (float) $sale->fresh()->total_amount);
        $this->assertSame(0, \App\Models\CashTransaction::where('type', \App\Models\CashTransaction::TYPE_EXPENSE)->count());
    }

    public function test_update_is_refused_after_a_return_so_stock_is_not_restored_twice(): void
    {
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 10,
            'normal_price' => 5_000, 'purchase_price' => 1_000,
        ]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 4],
            ['paid_amount' => 20_000]
        ));
        $sale = Sale::firstOrFail();
        // Retour SAV d'un article : déjà remis en stock et remboursé.
        $product->increment('quantity_in_stock', 1);
        $sale->update(['refund_amount' => 5_000]);

        $response = $this->actingAs($this->cashier)->put(route('cashier.sales.update', $sale), [
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 5_000, 'discount' => 0]],
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(7, (int) $product->fresh()->quantity_in_stock);   // 10 − 4 + 1, rien de plus
        $this->assertSame(20_000.0, (float) $sale->fresh()->total_amount);
    }

    public function test_update_reducing_quantity_refunds_overpaid_amount(): void
    {
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 10,
            'normal_price' => 5_000, 'purchase_price' => 1_000,
        ]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 2],
            ['paid_amount' => 10_000]
        ));
        $sale = Sale::firstOrFail();

        $response = $this->actingAs($this->cashier)->put(route('cashier.sales.update', $sale), [
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 5_000, 'discount' => 0]],
        ]);

        $response->assertSessionHas('success');
        $this->assertSame(5_000.0, (float) $sale->fresh()->total_amount);
        $this->assertSame(9, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame(5_000.0, (float) \App\Models\CashTransaction::where('type', \App\Models\CashTransaction::TYPE_EXPENSE)->sum('amount'));
    }

    public function test_store_rejects_reseller_credit_beyond_limit(): void
    {
        $reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 1_000, 'current_debt' => 0, 'credit_allowed' => true,
        ]);
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1],
            ['client_type' => 'reseller', 'reseller_id' => $reseller->id, 'paid_amount' => 0]
        ));

        $response->assertSessionHas('error');
        $this->assertSame(0, Sale::count());
    }

    public function test_store_rejects_walkin_partial_payment(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1],
            ['paid_amount' => 2_000] // paiement partiel refusé pour un particulier
        ));

        $response->assertSessionHas('error');
        $this->assertSame(0, Sale::count());
    }

    public function test_store_allows_reseller_credit_within_limit(): void
    {
        $reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 100_000, 'current_debt' => 0, 'credit_allowed' => true,
        ]);
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1],
            ['client_type' => 'reseller', 'reseller_id' => $reseller->id, 'paid_amount' => 2_000]
        ));

        $sale = Sale::first();
        $this->assertNotNull($sale);
        $response->assertRedirect(route('cashier.sales.receipt', ['sale' => $sale, 'auto' => 1]));
        $this->assertSame('credit', $sale->payment_status);
        $this->assertSame(3_000.0, (float) $reseller->fresh()->current_debt);
    }

    // ── annulation ───────────────────────────────────────────────────────────

    public function test_cancel_restores_stock_and_refunds_cash(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 2],
            ['paid_amount' => 10_000]
        ));
        $sale = Sale::firstOrFail();

        $this->actingAs($this->cashier)->post(route('cashier.sales.cancel', $sale), ['cancel_reason' => 'Erreur de saisie'])
            ->assertSessionHas('success');

        $this->assertSame('cancelled', $sale->fresh()->payment_status);
        $this->assertSame(10, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame(10_000.0, (float) \App\Models\CashTransaction::where('type', \App\Models\CashTransaction::TYPE_EXPENSE)->sum('amount'));
    }

    public function test_cancel_reseller_credit_sale_removes_debt_and_refunds_only_what_was_paid(): void
    {
        $reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 100_000, 'current_debt' => 0, 'credit_allowed' => true,
        ]);
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 5_000]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1],
            ['client_type' => 'reseller', 'reseller_id' => $reseller->id, 'paid_amount' => 2_000]
        ));
        $sale = Sale::firstOrFail();

        $this->actingAs($this->cashier)->post(route('cashier.sales.cancel', $sale), ['cancel_reason' => 'Retour'])
            ->assertSessionHas('success');

        $this->assertSame(0.0, (float) $reseller->fresh()->current_debt);
        $this->assertSame(2_000.0, (float) \App\Models\CashTransaction::where('type', \App\Models\CashTransaction::TYPE_EXPENSE)->sum('amount'));
    }

    public function test_sale_already_returned_at_sav_cannot_be_cancelled(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 2],
            ['paid_amount' => 10_000]
        ));
        $sale   = Sale::firstOrFail();
        $ticket = \App\Models\SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-X', 'sale_id' => $sale->id, 'type' => 'return',
            'issue_description' => 'Retour', 'priority' => 'medium', 'status' => 'open', 'created_by' => $this->cashier->id,
        ]);
        app(\App\Services\SavService::class)->processStockReturn($ticket, [
            'products' => [['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good']],
        ], $this->cashier->id); // 2 pièces en stock, 10 000 rendus

        $this->actingAs($this->cashier)->post(route('cashier.sales.cancel', $sale), ['cancel_reason' => 'Annulation'])
            ->assertSessionHas('error');

        $this->assertNotSame('cancelled', $sale->fresh()->payment_status);
        $this->assertSame(10, (int) $product->fresh()->quantity_in_stock); // pas 12
        $this->assertSame(10_000.0, (float) \App\Models\CashTransaction::where('type', \App\Models\CashTransaction::TYPE_EXPENSE)->sum('amount')); // pas 20 000
    }

    public function test_reseller_sale_settled_by_product_return_cannot_be_cancelled_for_cash(): void
    {
        $reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 100_000, 'current_debt' => 0, 'credit_allowed' => true,
        ]);
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 5_000]);
        $other   = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0, 'reseller_price' => 5_000]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1],
            ['client_type' => 'reseller', 'reseller_id' => $reseller->id, 'paid_amount' => 0]
        ));
        $sale = Sale::firstOrFail();

        // La dette est réglée par un retour de produits (aucun argent n'entre en caisse).
        app(\App\Services\ResellerPaymentService::class)->processPayment(
            $reseller->fresh(),
            ['returns' => [['product_id' => $other->id, 'quantity' => 1, 'unit_price' => 5_000, 'condition' => 'good']]],
            null, CashRegister::firstOrFail(), $this->cashier->id, $this->shop->id,
        );
        $this->assertSame(5_000.0, (float) $sale->fresh()->amount_paid);

        $this->actingAs($this->cashier)->post(route('cashier.sales.cancel', $sale), ['cancel_reason' => 'Annulation'])
            ->assertSessionHas('error');

        $this->assertSame(0.0, (float) \App\Models\CashTransaction::where('type', \App\Models\CashTransaction::TYPE_EXPENSE)->sum('amount'));
        $this->assertNotSame('cancelled', $sale->fresh()->payment_status);
    }

    public function test_cancelling_twice_does_not_refund_twice(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1],
            ['paid_amount' => 5_000]
        ));
        $sale = Sale::firstOrFail();

        $this->actingAs($this->cashier)->post(route('cashier.sales.cancel', $sale), ['cancel_reason' => 'Erreur']);
        $this->actingAs($this->cashier)->post(route('cashier.sales.cancel', $sale), ['cancel_reason' => 'Erreur']);

        $this->assertSame(10, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame(5_000.0, (float) \App\Models\CashTransaction::where('type', \App\Models\CashTransaction::TYPE_EXPENSE)->sum('amount'));
    }

    public function test_simultaneous_cancellations_only_apply_once(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1],
            ['paid_amount' => 5_000]
        ));
        // Deux requêtes parties en même temps : chacune a lu la vente encore « payée ».
        $first  = Sale::firstOrFail();
        $second = Sale::firstOrFail();
        $service = app(\App\Services\SaleService::class);

        $service->cancel($first, 'Erreur', $this->cashier);
        try {
            $service->cancel($second, 'Erreur', $this->cashier);
            $this->fail('La seconde annulation aurait dû être refusée.');
        } catch (\App\Exceptions\Sale\SaleAlreadyCancelledException) {
        }

        $this->assertSame(10, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame(5_000.0, (float) \App\Models\CashTransaction::where('type', \App\Models\CashTransaction::TYPE_EXPENSE)->sum('amount'));
    }

    public function test_history_search_finds_sales_by_customer_or_reseller_name(): void
    {
        $customer = \App\Models\Customer::create(['shop_id' => $this->shop->id, 'first_name' => 'Awa', 'last_name' => 'Koné', 'phone' => '0711223344']);
        $reseller = Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'Moussa', 'phone' => '0799887766', 'credit_limit' => 0, 'current_debt' => 0]);

        $make = fn(string $invoice, array $extra) => Sale::create(array_merge([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'invoice_number' => $invoice,
            'client_type' => 'customer', 'subtotal' => 1_000, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => 1_000, 'amount_paid' => 1_000, 'amount_given' => 1_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ], $extra));
        $make('FAC-AWA', ['customer_id' => $customer->id]);
        $make('FAC-BAMBA', ['reseller_id' => $reseller->id, 'client_type' => 'reseller']);
        $make('FAC-AUTRE', []);

        $see = fn(string $q) => $this->actingAs($this->cashier)->get(route('cashier.sales.index', ['search' => $q]))->assertOk();

        $see('Awa Koné')->assertSee('FAC-AWA')->assertDontSee('FAC-BAMBA')->assertDontSee('FAC-AUTRE');
        $see('0711223344')->assertSee('FAC-AWA')->assertDontSee('FAC-AUTRE');
        $see('bamba')->assertSee('FAC-BAMBA')->assertDontSee('FAC-AWA')->assertDontSee('FAC-AUTRE');
        $see('FAC-AUTRE')->assertSee('FAC-AUTRE')->assertDontSee('FAC-AWA');

        $this->actingAs($this->cashier)->get(route('cashier.sales.export-pdf', ['search' => 'Moussa']))->assertOk();
    }

    public function test_history_filters_work_and_survive_pagination(): void
    {
        $customer = \App\Models\Customer::create(['shop_id' => $this->shop->id, 'first_name' => 'Awa', 'last_name' => 'Koné', 'phone' => '0711223344']);
        $reseller = Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'Moussa', 'phone' => '0799887766', 'credit_limit' => 0, 'current_debt' => 0]);

        $make = function (string $invoice, array $extra, string $date = '2026-12-10 10:00:00') {
            $sale = Sale::create(array_merge([
                'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'invoice_number' => $invoice,
                'client_type' => 'customer', 'subtotal' => 1_000, 'discount_amount' => 0, 'tax_amount' => 0,
                'total_amount' => 1_000, 'amount_paid' => 1_000, 'amount_given' => 1_000, 'amount_due' => 0,
                'payment_status' => 'paid', 'payment_method' => 'cash',
            ], $extra));
            $sale->forceFill(['created_at' => $date])->save();
        };
        $make('FAC-COMPTOIR', []);
        $make('FAC-CLIENT', ['customer_id' => $customer->id]);
        $make('FAC-REVCREDIT', ['reseller_id' => $reseller->id, 'client_type' => 'reseller', 'payment_status' => 'credit', 'amount_paid' => 0, 'amount_due' => 1_000]);
        $make('FAC-ANNULEE', ['payment_status' => 'cancelled']);
        $make('FAC-ANCIENNE', [], '2026-11-01 10:00:00');

        $list = fn(array $f) => $this->actingAs($this->cashier)->get(route('cashier.sales.index', $f))->assertOk();
        $only = function (array $f, array $expected) use ($list) {
            $r = $list($f);
            foreach (['FAC-COMPTOIR', 'FAC-CLIENT', 'FAC-REVCREDIT', 'FAC-ANNULEE', 'FAC-ANCIENNE'] as $inv) {
                in_array($inv, $expected, true) ? $r->assertSee($inv) : $r->assertDontSee($inv);
            }
        };

        $only(['client_type' => 'walk-in'], ['FAC-COMPTOIR', 'FAC-ANNULEE', 'FAC-ANCIENNE']);
        $only(['client_type' => 'customer'], ['FAC-CLIENT']);
        $only(['client_type' => 'reseller'], ['FAC-REVCREDIT']);
        $only(['payment_status' => 'credit'], ['FAC-REVCREDIT']);
        $only(['payment_status' => 'cancelled'], ['FAC-ANNULEE']);
        $only(['payment_status' => 'paid'], ['FAC-COMPTOIR', 'FAC-CLIENT', 'FAC-ANCIENNE']);
        $only(['date_from' => '2026-12-10', 'date_to' => '2026-12-10'], ['FAC-COMPTOIR', 'FAC-CLIENT', 'FAC-REVCREDIT', 'FAC-ANNULEE']);
        $only(['date_to' => '2026-11-30'], ['FAC-ANCIENNE']);
        $only(['client_type' => 'walk-in', 'payment_status' => 'paid', 'date_from' => '2026-12-01'], ['FAC-COMPTOIR']);
        $list(['payment_status' => 'cancelled'])->assertSee('<option value="cancelled" selected', false);

        // Pagination : 25 ventes comptoir de plus, 10 par page. Les liens gardent les filtres.
        for ($i = 1; $i <= 25; $i++) {
            $make(sprintf('FAC-P%02d', $i), [], '2026-12-09 ' . sprintf('%02d', intdiv($i, 2)) . ':' . sprintf('%02d', $i) . ':00');
        }
        $filters = ['client_type' => 'walk-in', 'payment_status' => 'paid', 'date_from' => '2026-12-09', 'date_to' => '2026-12-09', 'per_page' => 10];
        $page1 = $list($filters)->assertSee('FAC-P25')->assertDontSee('FAC-P15')->assertDontSee('FAC-COMPTOIR');
        $this->assertStringContainsString('client_type=walk-in', $page1->getContent());
        $this->assertMatchesRegularExpression('/href="[^"]*date_from=2026-12-09[^"]*page=2/', html_entity_decode($page1->getContent()));
        $list($filters + ['page' => 2])->assertSee('FAC-P15')->assertSee('FAC-P06')->assertDontSee('FAC-P25')->assertDontSee('FAC-P05');
        $list($filters + ['page' => 3])->assertSee('FAC-P05')->assertSee('FAC-P01')->assertDontSee('FAC-P06')->assertDontSee('FAC-COMPTOIR');
    }

    public function test_pdf_export_totals_count_what_is_still_due_and_cover_every_filtered_sale(): void
    {
        $reseller = Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'Moussa', 'phone' => '0799887766', 'credit_limit' => 0, 'current_debt' => 0]);
        $row = fn(string $invoice, array $extra = []) => array_merge([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'invoice_number' => $invoice,
            'client_type' => 'customer', 'subtotal' => 1_000, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => 1_000, 'amount_paid' => 1_000, 'amount_given' => 1_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
            'reseller_id' => null, 'created_at' => '2026-12-10 10:00:00', 'updated_at' => '2026-12-10 10:00:00',
        ], $extra);

        // Vente à crédit de 100 000 dont 60 000 déjà payés : il reste 40 000 dû.
        $rows = [$row('FAC-CREDIT', ['client_type' => 'reseller', 'reseller_id' => $reseller->id, 'subtotal' => 100_000,
            'total_amount' => 100_000, 'amount_paid' => 60_000, 'amount_given' => 60_000, 'amount_due' => 40_000, 'payment_status' => 'credit'])];
        $rows[] = $row('FAC-ANNULEE', ['payment_status' => 'cancelled']);
        for ($i = 1; $i <= 520; $i++) {
            $rows[] = $row(sprintf('FAC-%04d', $i), ['created_at' => '2026-12-09 10:00:00']);
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            Sale::insert($chunk);
        }

        $data = null;
        \Illuminate\Support\Facades\View::composer('cashier.sales.pdf', function ($view) use (&$data) { $data = $view->getData(); });

        $this->actingAs($this->cashier)->get(route('cashier.sales.export-pdf', ['date_from' => '2026-12-01']))->assertOk();

        $this->assertNotNull($data);
        $this->assertEquals(40_000, $data['totalCredit'], 'Créances = ce qui reste dû, pas le total des ventes à crédit');
        $this->assertEquals(100_000 + 520 * 1_000, $data['totalRevenue'], 'Le CA porte sur toutes les ventes filtrées, pas seulement les 500 listées');
        $this->assertEquals(60_000 + 520 * 1_000, $data['totalPaid']);
        $this->assertSame(521, (int) $data['activeCount']);
        $this->assertSame(1, (int) $data['cancelledCount']);
        $this->assertSame(522, (int) $data['totalCount']);
        $this->assertCount(500, $data['sales']);
    }

    public function test_history_list_does_not_load_items_sale_by_sale(): void
    {
        for ($i = 1; $i <= 15; $i++) {
            Sale::create([
                'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'invoice_number' => sprintf('FAC-Q%02d', $i),
                'client_type' => 'customer', 'subtotal' => 1_000, 'discount_amount' => 0, 'tax_amount' => 0,
                'total_amount' => 1_000, 'amount_paid' => 1_000, 'amount_given' => 1_000, 'amount_due' => 0,
                'payment_status' => 'paid', 'payment_method' => 'cash',
            ]);
        }
        $itemQueries = 0;
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$itemQueries) {
            if (preg_match('/from [`"]?sale_items[`"]?/i', $q->sql) && !str_contains(strtolower($q->sql), 'count(')) {
                $itemQueries++;
            }
        });
        $this->actingAs($this->cashier)->get(route('cashier.sales.index'))->assertOk()->assertSee('0 articles');
        $this->assertSame(0, $itemQueries, 'Le nombre d\'articles doit venir d\'un comptage, pas d\'une requête par vente');
    }

    // ── écran Nouvelle vente ─────────────────────────────────────────────────

    private function creditReseller(): Reseller
    {
        return Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 100_000, 'current_debt' => 0, 'credit_allowed' => true,
        ]);
    }

    /** Un reste dû n'est accepté que si « Vente à crédit » est cochée. */
    public function test_reseller_remaining_balance_requires_the_credit_box(): void
    {
        $reseller = $this->creditReseller();
        $product  = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 5_000]);
        $payload  = $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 1],
            ['client_type' => 'reseller', 'reseller_id' => $reseller->id, 'paid_amount' => 0]
        );
        unset($payload['is_credit']);

        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $payload)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Vente à crédit'));
        $this->assertSame(0, Sale::count());

        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), $payload + ['is_credit' => '1']);
        $this->assertSame('credit', Sale::firstOrFail()->payment_status);

        // Payé en entier : la case n'est pas nécessaire.
        $this->actingAs($this->cashier)->post(route('cashier.sales.store'), array_merge($payload, ['paid_amount' => 5_000]));
        $this->assertSame(2, Sale::count());
    }

    /** Après un refus, l'écran retrouve le panier et les champs saisis ; le message ne s'affiche qu'une fois. */
    public function test_refused_sale_keeps_the_cart_and_shows_the_error_once(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'normal_price' => 5_000]);

        $this->actingAs($this->cashier)->from(route('cashier.sales.create'))->post(route('cashier.sales.store'), $this->basePayload(
            ['product_id' => $product->id, 'unit_price' => 5_000, 'quantity' => 3],
            ['paid_amount' => 1_234, 'notes' => 'note-perdue-avant']
        ))->assertRedirect(route('cashier.sales.create'));

        $html = $this->actingAs($this->cashier)->get(route('cashier.sales.create'))->assertOk()->getContent();
        $this->assertStringContainsString('"paid_amount":1234', $html);
        $this->assertStringContainsString('"quantity":3', $html);
        $this->assertStringContainsString('note-perdue-avant', $html);
        $this->assertSame(1, substr_count($html, 'Les clients particuliers doivent payer comptant'));
    }

    /** Écran : case crédit cliquable par son texte, nouveau client sans quitter la vente et sans nom obligatoire. */
    public function test_create_screen_markup(): void
    {
        $html = $this->actingAs($this->cashier)->get(route('cashier.sales.create'))->assertOk()->getContent();

        $this->assertStringContainsString('for="isCredit"', $html);
        $this->assertStringContainsString('id="newCustomerForm"', $html);
        $this->assertDoesNotMatchRegularExpression('/name="last_name"[^>]*required/', $html);
        $this->assertStringContainsString('id="dueSection"', $html);
        $this->assertStringNotContainsString('colspan="6"', $html);
    }

    /** Le formulaire « Nouveau client » (envoi en arrière-plan) reçoit le client créé, nom facultatif. */
    public function test_new_customer_from_sale_screen_returns_the_customer(): void
    {
        $this->actingAs($this->cashier)
            ->postJson(route('cashier.customers.store'), ['first_name' => 'Awa', 'phone' => '0701020304'])
            ->assertOk()->assertJsonPath('customer.first_name', 'Awa');
    }

    // ── Écran « Ventes » (historique et fiche) ───────────────────────────────

    private function historySale(array $attrs = []): \App\Models\Sale
    {
        return \App\Models\Sale::create(array_merge([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id,
            'client_type' => 'customer', 'customer_id' => null, 'subtotal' => 7_500, 'discount_amount' => 500,
            'tax_amount' => 0, 'total_amount' => 7_000, 'amount_paid' => 7_000, 'amount_given' => 7_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'mobile_money',
        ], $attrs));
    }

    private function pageText(string $url): string
    {
        $html = $this->actingAs($this->cashier)->get($url)->assertOk()->getContent();

        $html = preg_replace('#<(style|script)\b.*?</\1>#s', '', $html);

        return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html)));
    }

    /** Fiche : vrai sous-total, mode de paiement en clair, « Client comptoir » pour une vente sans fiche client. */
    public function test_sale_page_shows_subtotal_payment_mode_and_counter_client(): void
    {
        $sale = $this->historySale();
        $text = $this->pageText(route('cashier.sales.show', $sale));

        $this->assertStringContainsString('Sous-total: 7 500 FCFA', $text);
        $this->assertStringContainsString('Mode: Mobile Money', $text);
        $this->assertStringContainsString('Type: Client comptoir', $text);
    }

    /** Une vente annulée n'affiche pas de reste dû, ni de bouton d'annulation. */
    public function test_cancelled_sale_shows_no_remaining_amount(): void
    {
        $sale = $this->historySale(['payment_status' => 'cancelled', 'amount_paid' => 0, 'amount_due' => 0]);
        $text = $this->pageText(route('cashier.sales.show', $sale));

        $this->assertStringNotContainsString('Reste:', $text);
        $this->assertStringContainsString('Annulée', $text);
    }

    /** Le bouton « Annuler » n'apparaît que pour une vente du jour (la règle refuse les autres). */
    public function test_cancel_button_only_for_todays_sales(): void
    {
        $old = $this->historySale(['invoice_number' => 'VTE-ANCIENNE-1']);
        $old->forceFill(['created_at' => now()->subDays(2)])->save();
        $today = $this->historySale();

        $this->actingAs($this->cashier)->get(route('cashier.sales.show', $old))
            ->assertOk()->assertDontSee('data-bs-target="#cancelModal"', false);
        $this->actingAs($this->cashier)->get(route('cashier.sales.show', $today))
            ->assertOk()->assertSee('data-bs-target="#cancelModal"', false);
    }

    /** Sans caisse ouverte : historique, fiche et ticket consultables ; l'annulation reste bloquée. */
    public function test_history_and_ticket_without_open_register(): void
    {
        $sale = $this->historySale();
        \App\Models\CashRegister::query()->update(['status' => 'closed']);

        $this->actingAs($this->cashier)->get(route('cashier.sales.index'))->assertOk();
        $this->actingAs($this->cashier)->get(route('cashier.sales.show', $sale))->assertOk();
        $this->actingAs($this->cashier)->get(route('cashier.sales.receipt', $sale))->assertOk();

        $this->actingAs($this->cashier)->post(route('cashier.sales.cancel', $sale), ['cancel_reason' => 'test'])
            ->assertRedirect(route('cashier.cash-register.index'));
        $this->assertSame('paid', $sale->fresh()->payment_status);
    }

    /** Liste : colonne « Caissière », montant rendu annoncé dans la fenêtre d'annulation, badge « Annulée ». */
    public function test_history_list_shows_cashier_refund_and_cancelled_badge(): void
    {
        $this->historySale();
        $this->historySale(['payment_status' => 'cancelled', 'amount_paid' => 0]);
        $text = $this->pageText(route('cashier.sales.index'));

        $this->assertStringContainsString('Caissière', $text);
        $this->assertStringContainsString($this->cashier->name, $text);
        $this->assertStringContainsString('Montant rendu : 7 000 FCFA, retiré de la caisse.', $text);
        $this->assertStringContainsString('Annulée', $text);
        $this->assertStringNotContainsString('Annulé ', $text);
    }
    public function test_history_and_pdf_filter_by_payment_method(): void
    {
        foreach (['FAC-ESPECES' => 'cash', 'FAC-MOMO' => 'mobile_money', 'FAC-CARTE' => 'card'] as $invoice => $method) {
            Sale::create([
                'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'invoice_number' => $invoice,
                'client_type' => 'customer', 'subtotal' => 1_000, 'discount_amount' => 0, 'tax_amount' => 0,
                'total_amount' => 1_000, 'amount_paid' => 1_000, 'amount_given' => 1_000, 'amount_due' => 0,
                'payment_status' => 'paid', 'payment_method' => $method,
            ]);
        }

        $this->actingAs($this->cashier)->get(route('cashier.sales.index', ['payment_method' => 'mobile_money']))->assertOk()
            ->assertSee('FAC-MOMO')->assertDontSee('FAC-ESPECES')->assertDontSee('FAC-CARTE')
            ->assertSee('<option value="mobile_money" selected', false)
            ->assertSee('payment_method=mobile_money');

        // Valeur inconnue : filtre ignoré, pas d'erreur.
        $this->get(route('cashier.sales.index', ['payment_method' => 'bitcoin']))->assertOk()->assertSee('FAC-ESPECES')->assertSee('FAC-CARTE');

        $data = null;
        \Illuminate\Support\Facades\View::composer('cashier.sales.pdf', function ($view) use (&$data) { $data = $view->getData(); });
        $this->get(route('cashier.sales.export-pdf', ['payment_method' => 'card']))->assertOk();
        $this->assertSame(['FAC-CARTE'], $data['sales']->pluck('invoice_number')->all());
    }
}
