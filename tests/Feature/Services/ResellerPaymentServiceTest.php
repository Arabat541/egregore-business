<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\CashRegister;
use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Services\ResellerPaymentService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ResellerPaymentServiceTest extends TestCase
{
    private ResellerPaymentService $service;
    private Shop $shop;
    private User $user;
    private CashRegister $cashRegister;
    private PaymentMethod $paymentMethod;
    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(ResellerPaymentService::class);

        // ProductObserver may query users by 'admin' role when stock changes.
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->shop = Shop::create(['name' => 'Test Shop', 'code' => 'TST', 'is_active' => true]);
        $this->user = User::factory()->create(['shop_id' => $this->shop->id]);

        $this->cashRegister = CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->user->id,
            'date'            => now()->toDateString(),
            'opening_balance' => 100000,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);

        $this->paymentMethod = PaymentMethod::create([
            'name'      => 'Espèces',
            'code'      => 'cash',
            'type'      => 'cash',
            'is_active' => true,
        ]);

        $this->reseller = Reseller::create([
            'shop_id'      => $this->shop->id,
            'company_name' => 'ACME Distrib',
            'contact_name' => 'Konan Yves',
            'phone'        => '0700000000',
            'credit_limit' => 500_000,
            'current_debt' => 200_000,
        ]);

        // current_debt doit toujours refléter une vraie créance : sans vente
        // à crédit correspondante, getShopDebt() (source de vérité utilisée pour
        // ResellerPayment::debt_after) renverrait 0 au lieu de 200 000.
        Sale::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->user->id,
            'reseller_id'     => $this->reseller->id,
            'client_type'     => 'reseller',
            'subtotal'        => 200_000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'total_amount'    => 200_000,
            'amount_paid'     => 0,
            'amount_given'    => 0,
            'amount_due'      => 200_000,
            'payment_status'  => 'credit',
            'payment_method'  => 'cash',
        ]);
    }

    // ── processPayment() ─────────────────────────────────────────────────────

    public function test_process_payment_reduces_reseller_debt(): void
    {
        $payment = $this->service->processPayment(
            $this->reseller,
            ['cash_amount' => 50_000],
            $this->paymentMethod,
            $this->cashRegister,
            $this->user->id,
            $this->shop->id,
        );

        $this->assertInstanceOf(ResellerPayment::class, $payment);
        $this->assertSame(150_000.0, (float) $this->reseller->fresh()->current_debt);
        $this->assertSame(200_000.0, (float) $payment->debt_before);
        $this->assertSame(150_000.0, (float) $payment->debt_after);
    }

    public function test_process_payment_records_cash_transaction(): void
    {
        $this->service->processPayment(
            $this->reseller,
            ['cash_amount' => 30_000],
            $this->paymentMethod,
            $this->cashRegister,
            $this->user->id,
            $this->shop->id,
        );

        $tx = $this->cashRegister->transactions()
            ->where('type', 'income')
            ->where('category', 'debt_payment')
            ->first();

        $this->assertNotNull($tx);
        $this->assertSame(30_000.0, (float) $tx->amount);
    }

    public function test_process_payment_cash_amount_zero_skips_cash_transaction(): void
    {
        // cash_amount = 0 with a valid payment method → ResellerPayment created but no cash tx
        $this->service->processPayment(
            $this->reseller,
            ['cash_amount' => 0],
            $this->paymentMethod,
            $this->cashRegister,
            $this->user->id,
            $this->shop->id,
        );

        $tx = $this->cashRegister->transactions()
            ->where('type', 'income')
            ->where('category', 'debt_payment')
            ->first();

        $this->assertNull($tx);
    }

    // ── processInvoicePartialPayment() ────────────────────────────────────────

    public function test_invoice_partial_payment_updates_sale_and_debt(): void
    {
        $sale = Sale::create([
            'shop_id'        => $this->shop->id,
            'user_id'        => $this->user->id,
            'reseller_id'    => $this->reseller->id,
            'client_type'    => 'reseller',
            'subtotal'       => 80_000,
            'discount_amount'=> 0,
            'tax_amount'     => 0,
            'total_amount'   => 80_000,
            'amount_paid'    => 30_000,
            'amount_given'   => 30_000,
            'amount_due'     => 50_000,
            'payment_status' => 'credit',
            'payment_method' => 'cash',
        ]);

        $payment = $this->service->processInvoicePartialPayment(
            $this->reseller,
            $sale,
            20_000.0,
            $this->paymentMethod,
            $this->cashRegister,
            $this->user->id,
        );

        $this->assertInstanceOf(ResellerPayment::class, $payment);

        $freshSale = $sale->fresh();
        $this->assertSame(50_000.0,  (float) $freshSale->amount_paid);
        $this->assertSame(30_000.0,  (float) $freshSale->amount_due);
        $this->assertSame('credit',  $freshSale->payment_status); // not fully paid

        $this->assertSame(180_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_invoice_of_another_reseller_cannot_be_paid_on_this_account(): void
    {
        $other = Reseller::create([
            'company_name' => 'Autre', 'contact_name' => 'B', 'phone' => '0711111111',
            'credit_limit' => 500_000, 'current_debt' => 40_000,
        ]);
        $otherInvoice = Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->user->id, 'reseller_id' => $other->id,
            'client_type' => 'reseller', 'subtotal' => 40_000, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => 40_000, 'amount_paid' => 0, 'amount_given' => 0, 'amount_due' => 40_000,
            'payment_status' => 'credit', 'payment_method' => 'cash',
        ]);

        try {
            $this->service->processInvoicePartialPayment(
                $this->reseller, $otherInvoice, 40_000.0, $this->paymentMethod, $this->cashRegister, $this->user->id, $this->shop->id,
            );
            $this->fail("La facture d'un autre revendeur aurait dû être refusée.");
        } catch (\App\Exceptions\Reseller\InvoiceNotPayableException) {
        }

        $this->assertSame(200_000.0, (float) $this->reseller->fresh()->current_debt);
        $this->assertSame(40_000.0, (float) $otherInvoice->fresh()->amount_due);
        $this->assertSame(0, ResellerPayment::count());
    }

    public function test_invoice_partial_payment_marks_paid_when_fully_settled(): void
    {
        $sale = Sale::create([
            'shop_id'        => $this->shop->id,
            'user_id'        => $this->user->id,
            'reseller_id'    => $this->reseller->id,
            'client_type'    => 'reseller',
            'subtotal'       => 50_000,
            'discount_amount'=> 0,
            'tax_amount'     => 0,
            'total_amount'   => 50_000,
            'amount_paid'    => 0,
            'amount_given'   => 0,
            'amount_due'     => 50_000,
            'payment_status' => 'credit',
            'payment_method' => 'cash',
        ]);

        $this->service->processInvoicePartialPayment(
            $this->reseller,
            $sale,
            50_000.0,
            $this->paymentMethod,
            $this->cashRegister,
            $this->user->id,
        );

        $this->assertSame('paid', $sale->fresh()->payment_status);
    }

    // ── double envoi ─────────────────────────────────────────────────────────

    private function pay(float $amount): ResellerPayment
    {
        return $this->service->processPayment(
            $this->reseller, ['cash_amount' => $amount], $this->paymentMethod,
            $this->cashRegister, $this->user->id, $this->shop->id,
        );
    }

    public function test_double_click_records_payment_only_once(): void
    {
        $this->pay(50_000);

        try {
            $this->pay(50_000); // même formulaire renvoyé
            $this->fail('Le second envoi aurait dû être refusé.');
        } catch (\App\Exceptions\Reseller\DuplicatePaymentException) {
            // attendu
        }

        $this->assertSame(1, ResellerPayment::count());
        $this->assertSame(150_000.0, (float) $this->reseller->fresh()->current_debt);
        $this->assertSame(1, \App\Models\CashTransaction::count());
    }

    public function test_double_click_on_invoice_payment_records_it_only_once(): void
    {
        $sale = Sale::where('reseller_id', $this->reseller->id)->firstOrFail();
        $payInvoice = fn () => $this->service->processInvoicePartialPayment(
            $this->reseller, $sale, 30_000, $this->paymentMethod, $this->cashRegister, $this->user->id, $this->shop->id,
        );

        $payInvoice();
        $this->expectException(\App\Exceptions\Reseller\DuplicatePaymentException::class);
        $payInvoice();
    }

    public function test_another_payment_of_a_different_amount_goes_through(): void
    {
        $this->pay(50_000);
        $this->pay(20_000);

        $this->assertSame(130_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_cancel_payment_with_restocked_return_takes_stock_back_out(): void
    {
        $product = \App\Models\Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'reseller_price' => 10_000,
        ]);
        $payment = $this->service->processPayment(
            $this->reseller,
            ['returns' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 10_000, 'condition' => 'good']]],
            null, $this->cashRegister, $this->user->id, $this->shop->id,
        );
        $this->assertSame(7, (int) $product->fresh()->quantity_in_stock); // retour remis en stock

        $this->service->cancelPayment($payment, 'Erreur', $this->user->id);

        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
        $movement = \App\Models\StockMovement::where('product_id', $product->id)->latest('id')->firstOrFail();
        $this->assertSame(-2, (int) $movement->quantity);
        $this->assertSame(7, (int) $movement->quantity_before);
        $this->assertSame(5, (int) $movement->quantity_after);
    }

    /** Facture de 2 pièces à 10 000 pour CE revendeur : renvoie la ligne. */
    private function invoiceLine(\App\Models\Product $product, ?Reseller $reseller = null): \App\Models\SaleItem
    {
        $sale = Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->user->id, 'reseller_id' => ($reseller ?? $this->reseller)->id,
            'client_type' => 'reseller', 'subtotal' => 20_000, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => 20_000, 'amount_paid' => 0, 'amount_given' => 0, 'amount_due' => 20_000,
            'payment_status' => 'credit', 'payment_method' => 'cash',
        ]);

        return \App\Models\SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => 2,
            'unit_price' => 10_000, 'discount' => 0, 'total_price' => 20_000,
        ]);
    }

    private function returnLine(\App\Models\SaleItem $line, int $qty): ResellerPayment
    {
        return $this->service->processPayment(
            $this->reseller,
            ['returns' => [[
                'product_id' => $line->product_id, 'quantity' => $qty, 'unit_price' => 10_000,
                'condition' => 'good', 'sale_id' => $line->sale_id, 'sale_item_id' => $line->id,
            ]]],
            null, $this->cashRegister, $this->user->id, $this->shop->id,
        );
    }

    public function test_same_invoice_line_cannot_be_returned_twice(): void
    {
        $product = \App\Models\Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0]);
        $line    = $this->invoiceLine($product);

        $this->returnLine($line, 2);
        $debtAfterFirst = (float) $this->reseller->fresh()->current_debt;
        $this->travel(11)->seconds(); // un autre jour / un autre passage, pas un double clic

        try {
            $this->returnLine($line, 2);
            $this->fail('Les 2 pièces étaient déjà revenues.');
        } catch (\App\Exceptions\Reseller\ReturnExceedsPurchasedQuantityException) {
        }

        $this->assertSame(2, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame($debtAfterFirst, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_a_cancelled_return_can_be_made_again(): void
    {
        $product = \App\Models\Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0]);
        $line    = $this->invoiceLine($product);

        $this->service->cancelPayment($this->returnLine($line, 2), 'Erreur de saisie', $this->user->id);
        $this->travel(11)->seconds();
        $this->returnLine($line, 2); // les pièces n'étaient plus comptées comme revenues

        $this->assertSame(2, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_invoice_line_of_another_reseller_cannot_be_returned(): void
    {
        $other   = Reseller::create(['company_name' => 'Autre', 'contact_name' => 'B', 'phone' => '0722222222', 'credit_limit' => 100_000]);
        $product = \App\Models\Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0]);
        $line    = $this->invoiceLine($product, $other);

        $this->expectException(\App\Exceptions\Reseller\ReturnExceedsPurchasedQuantityException::class);
        $this->returnLine($line, 1);
    }

    public function test_same_amount_paid_again_later_goes_through(): void
    {
        $this->pay(50_000);
        $this->travel(11)->seconds();
        $this->pay(50_000);

        $this->assertSame(100_000.0, (float) $this->reseller->fresh()->current_debt);
    }
}
