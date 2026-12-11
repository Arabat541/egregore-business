<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Exceptions\Sav\NoStockReturnToCancelException;
use App\Exceptions\Sav\StockReturnAlreadyProcessedException;
use App\Models\CashRegister;
use App\Models\Product;
use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\User;
use App\Services\SavService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SavServiceTest extends TestCase
{
    private SavService $service;
    private Shop $shop;
    private User $user;
    private CashRegister $cashRegister;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(SavService::class);

        // ProductObserver and NotificationService both query roles
        Role::firstOrCreate(['name' => 'admin',    'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop = Shop::create(['name' => 'Test Shop', 'code' => 'TST', 'is_active' => true]);
        $this->user = User::factory()->create(['shop_id' => $this->shop->id]);

        $this->cashRegister = CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->user->id,
            'date'            => now()->toDateString(),
            'opening_balance' => 0,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);
    }

    // ── createTicket() ───────────────────────────────────────────────────────

    public function test_create_ticket_persists_ticket_with_generated_number(): void
    {
        $ticket = $this->service->createTicket([
            'shop_id'           => $this->shop->id,
            'type'              => 'return',
            'issue_description' => 'Screen broken',
            'priority'          => 'medium',
        ], $this->user->id);

        $this->assertInstanceOf(SavTicket::class, $ticket);
        $this->assertNotEmpty($ticket->ticket_number);
        $this->assertSame('open',   $ticket->status);
        $this->assertSame('medium', $ticket->priority);
        $this->assertSame($this->user->id, $ticket->created_by);

        $this->assertDatabaseHas('sav_tickets', [
            'shop_id' => $this->shop->id,
            'type'    => 'return',
            'status'  => 'open',
        ]);
    }

    public function test_create_ticket_generates_unique_ticket_numbers(): void
    {
        $t1 = $this->service->createTicket([
            'shop_id'           => $this->shop->id,
            'type'              => 'return',
            'issue_description' => 'Issue 1',
            'priority'          => 'low',
        ], $this->user->id);

        $t2 = $this->service->createTicket([
            'shop_id'           => $this->shop->id,
            'type'              => 'warranty',
            'issue_description' => 'Issue 2',
            'priority'          => 'low',
        ], $this->user->id);

        $this->assertNotSame($t1->ticket_number, $t2->ticket_number);
    }

    // ── processStockReturn() ─────────────────────────────────────────────────

    public function test_process_stock_return_increments_stock_for_good_condition(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 5,
        ]);

        $ticket = $this->paidSaleTicket($product, 'SAV-TEST-001');

        $result = $this->service->processStockReturn($ticket, [
            'products' => [
                ['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good'],
            ],
        ], $this->user->id);

        $this->assertSame(2, $result['total_returned']);
        $this->assertSame(7, (int) $product->fresh()->quantity_in_stock);
        $this->assertTrue((bool) $ticket->fresh()->stock_returned);
        $this->assertSame(2, (int) $ticket->fresh()->quantity_returned);
    }

    public function test_process_stock_return_skips_stock_for_damaged_condition(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 5,
        ]);

        $ticket = $this->paidSaleTicket($product, 'SAV-TEST-002');

        $result = $this->service->processStockReturn($ticket, [
            'products'       => [
                ['product_id' => $product->id, 'quantity' => 2, 'condition' => 'damaged'],
            ],
            'refund_damaged' => false,
        ], $this->user->id);

        // Stock unchanged — damaged items not re-shelved
        $this->assertSame(0, $result['total_returned']);
        $this->assertSame(0.0, $result['total_refund']);
        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_process_stock_return_creates_cash_transaction_when_refund_positive(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 10,
            'normal_price'      => 5_000,
        ]);

        // Link a sale so calculateRefundAmount can price the item
        $sale = \App\Models\Sale::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->user->id,
            'client_type'     => 'customer',
            'subtotal'        => 10_000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'total_amount'    => 10_000,
            'amount_paid'     => 10_000,
            'amount_given'    => 10_000,
            'amount_due'      => 0,
            'payment_status'  => 'paid',
            'payment_method'  => 'cash',
        ]);
        \App\Models\SaleItem::create([
            'sale_id'     => $sale->id,
            'product_id'  => $product->id,
            'quantity'    => 2,
            'unit_price'  => 5_000,
            'discount'    => 0,
            'total_price' => 10_000,
        ]);

        $ticket = SavTicket::create([
            'shop_id'           => $this->shop->id,
            'ticket_number'     => 'SAV-TEST-003',
            'sale_id'           => $sale->id,
            'type'              => 'return',
            'issue_description' => 'Return with refund',
            'priority'          => 'medium',
            'status'            => 'open',
            'created_by'        => $this->user->id,
        ]);

        $result = $this->service->processStockReturn($ticket, [
            'products' => [
                ['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good'],
            ],
        ], $this->user->id);

        $this->assertSame(10_000.0, $result['total_refund']);

        $tx = $this->cashRegister->transactions()
            ->where('type', 'expense')
            ->where('category', 'sav_refund')
            ->first();
        $this->assertNotNull($tx);
        $this->assertSame(10_000.0, (float) $tx->amount);
    }

    public function test_process_stock_return_throws_when_already_returned(): void
    {
        $ticket = SavTicket::create([
            'shop_id'           => $this->shop->id,
            'ticket_number'     => 'SAV-TEST-004',
            'type'              => 'return',
            'issue_description' => 'Already returned',
            'priority'          => 'medium',
            'status'            => 'open',
            'created_by'        => $this->user->id,
            'stock_returned'    => true,
        ]);

        $this->expectException(StockReturnAlreadyProcessedException::class);
        $this->service->processStockReturn($ticket, [
            'products' => [],
        ], $this->user->id);
    }

    // ── cancelStockReturn() ──────────────────────────────────────────────────

    public function test_cancel_stock_return_reverses_stock_increment(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 5,
        ]);

        $ticket = $this->paidSaleTicket($product, 'SAV-TEST-005');

        // First: perform a stock return
        $this->service->processStockReturn($ticket, [
            'products' => [
                ['product_id' => $product->id, 'quantity' => 2, 'condition' => 'new'],
            ],
        ], $this->user->id);

        $this->assertSame(7, (int) $product->fresh()->quantity_in_stock);

        // Then: cancel it
        $this->service->cancelStockReturn($ticket->fresh(), $this->user->id);

        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
        $this->assertFalse((bool) $ticket->fresh()->stock_returned);
    }

    public function test_cancel_stock_return_throws_when_not_returned(): void
    {
        $ticket = SavTicket::create([
            'shop_id'           => $this->shop->id,
            'ticket_number'     => 'SAV-TEST-006',
            'type'              => 'return',
            'issue_description' => 'Nothing to cancel',
            'priority'          => 'medium',
            'status'            => 'open',
            'created_by'        => $this->user->id,
            'stock_returned'    => false,
        ]);

        $this->expectException(NoStockReturnToCancelException::class);
        $this->service->cancelStockReturn($ticket, $this->user->id);
    }

    // ── remboursement et caisse ─────────────────────────────────────────────

    /** Ticket lié à une vente payée 10 000 (2 × 5 000) : un retour « good » rembourse 10 000. */
    private function paidSaleTicket(Product $product, string $number): SavTicket
    {
        $sale = \App\Models\Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->user->id, 'client_type' => 'customer',
            'subtotal' => 10_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 10_000,
            'amount_paid' => 10_000, 'amount_given' => 10_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
        \App\Models\SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => 2,
            'unit_price' => 5_000, 'discount' => 0, 'total_price' => 10_000,
        ]);

        return SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => $number, 'sale_id' => $sale->id,
            'type' => 'return', 'issue_description' => 'Retour', 'priority' => 'medium',
            'status' => 'open', 'created_by' => $this->user->id,
        ]);
    }

    public function test_return_on_unpaid_credit_sale_is_refused_and_sent_to_reseller_payment(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $ticket  = $this->paidSaleTicket($product, 'SAV-CREDIT');
        // Vente revendeur à crédit : 4 000 payés, 6 000 encore dus.
        $ticket->sale->update(['client_type' => 'reseller', 'amount_paid' => 4_000, 'amount_due' => 6_000, 'payment_status' => 'credit']);

        try {
            $this->service->processStockReturn($ticket->fresh(), [
                'products' => [['product_id' => $product->id, 'quantity' => 1, 'condition' => 'good']],
            ], $this->user->id);
            $this->fail('Le retour sur une vente à crédit aurait dû être refusé.');
        } catch (\App\Exceptions\Sav\ReturnOnCreditSaleException $e) {
            $this->assertStringContainsString('paiement du revendeur', $e->getMessage());
        }

        // Rien n'a bougé : ni stock, ni ticket, ni caisse.
        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
        $this->assertFalse((bool) $ticket->fresh()->stock_returned);
        $this->assertSame(0, \App\Models\CashTransaction::count());
    }

    public function test_refund_without_open_register_is_refused(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $ticket  = $this->paidSaleTicket($product, 'SAV-NOREG');
        $this->cashRegister->update(['status' => 'closed', 'closed_at' => now()]);

        try {
            $this->service->processStockReturn($ticket, [
                'products' => [['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good']],
            ], $this->user->id);
            $this->fail('Le remboursement sans caisse ouverte aurait dû être refusé.');
        } catch (\App\Exceptions\CashRegisterClosedException) {
        }

        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
        $this->assertFalse((bool) $ticket->fresh()->stock_returned);
        $this->assertSame(0.0, (float) $ticket->sale->fresh()->refund_amount);
    }

    public function test_cancelling_a_refund_after_closing_does_not_touch_the_closed_register(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $ticket  = $this->paidSaleTicket($product, 'SAV-CLOSED');
        $this->service->processStockReturn($ticket, [
            'products' => [['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good']],
        ], $this->user->id);

        $this->cashRegister->update(['status' => 'closed', 'closed_at' => now()]);
        $closedBalance = $this->cashRegister->fresh()->calculated_balance;
        $current = CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->user->id, 'date' => today()->addDay(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);

        $this->service->cancelStockReturn($ticket->fresh(), $this->user->id);

        $this->assertSame($closedBalance, $this->cashRegister->fresh()->calculated_balance); // intacte
        $this->assertSame(10_000.0, $current->fresh()->calculated_balance);                 // argent rendu ici
        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_cancelling_a_refund_the_same_day_removes_the_refund(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $ticket  = $this->paidSaleTicket($product, 'SAV-SAMEDAY');
        $this->service->processStockReturn($ticket, [
            'products' => [['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good']],
        ], $this->user->id);

        $this->service->cancelStockReturn($ticket->fresh(), $this->user->id);

        $this->assertSame(0.0, $this->cashRegister->fresh()->calculated_balance);
        $this->assertSame(0, $this->cashRegister->transactions()->count());
    }

    // ── on ne retourne que ce qui a été vendu / posé, et une seule fois ─────

    public function test_product_not_on_the_invoice_cannot_be_returned(): void
    {
        $sold   = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $iphone = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 1, 'normal_price' => 500_000]);
        $ticket = $this->paidSaleTicket($sold, 'SAV-OTHER');

        try {
            $this->service->processStockReturn($ticket, [
                'products' => [['product_id' => $iphone->id, 'quantity' => 1, 'condition' => 'good']],
            ], $this->user->id);
            $this->fail('Un produit absent de la facture aurait dû être refusé.');
        } catch (\App\Exceptions\Sav\ReturnQuantityExceedsPurchasedException) {
        }

        $this->assertSame(1, (int) $iphone->fresh()->quantity_in_stock);
        $this->assertSame(0, $this->cashRegister->transactions()->count());
    }

    public function test_second_ticket_on_same_sale_cannot_return_or_refund_more_than_sold(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $first   = $this->paidSaleTicket($product, 'SAV-FIRST'); // vente : 2 pièces, 10 000 payés
        $this->service->processStockReturn($first, [
            'products' => [['product_id' => $product->id, 'quantity' => 1, 'condition' => 'good']],
        ], $this->user->id);
        $first->update(['status' => 'closed']);

        $second = SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-SECOND', 'sale_id' => $first->sale_id,
            'type' => 'return', 'issue_description' => 'Encore', 'priority' => 'medium',
            'status' => 'open', 'created_by' => $this->user->id,
        ]);

        try {
            $this->service->processStockReturn($second, [
                'products' => [['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good']],
            ], $this->user->id);
            $this->fail('Il ne restait qu\'une pièce à retourner.');
        } catch (\App\Exceptions\Sav\ReturnQuantityExceedsPurchasedException) {
        }

        // La pièce restante peut revenir : total remboursé = 10 000, jamais plus.
        $this->service->processStockReturn($second, [
            'products' => [['product_id' => $product->id, 'quantity' => 1, 'condition' => 'good']],
        ], $this->user->id);

        $this->assertSame(7, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame(10_000.0, (float) $first->sale->fresh()->refund_amount);
        $this->assertSame(10_000.0, (float) $this->cashRegister->transactions()->where('category', 'sav_refund')->sum('amount'));
    }

    public function test_repair_ticket_only_returns_its_parts_and_refunds_at_most_what_was_paid(): void
    {
        $part   = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0, 'purchase_price' => 8_000]);
        $iphone = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0, 'purchase_price' => 300_000]);
        $repair = \App\Models\Repair::create([
            'shop_id' => $this->shop->id,
            'customer_id' => \App\Models\Customer::factory()->create(['shop_id' => $this->shop->id])->id,
            'created_by' => $this->user->id, 'device_type' => 'smartphone', 'device_brand' => 'Samsung',
            'device_model' => 'S21', 'reported_issue' => 'Écran', 'status' => \App\Models\Repair::STATUS_DELIVERED,
            'amount_paid' => 5_000,
        ]);
        \App\Models\RepairPart::create([
            'repair_id' => $repair->id, 'product_id' => $part->id, 'quantity' => 1, 'unit_cost' => 8_000, 'total_cost' => 8_000,
        ]);
        $ticket = SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-REPAIR', 'type' => 'repair_warranty',
            'repair_id' => $repair->id, 'issue_description' => 'Écran', 'priority' => 'medium',
            'status' => 'open', 'created_by' => $this->user->id,
        ]);

        try {
            $this->service->processStockReturn($ticket, [
                'products' => [['product_id' => $iphone->id, 'quantity' => 10, 'condition' => 'good']],
            ], $this->user->id);
            $this->fail('Seules les pièces posées peuvent revenir.');
        } catch (\App\Exceptions\Sav\ReturnQuantityExceedsPurchasedException) {
        }

        $this->service->processStockReturn($ticket, [
            'products' => [['product_id' => $part->id, 'quantity' => 1, 'condition' => 'good']],
        ], $this->user->id);

        $this->assertSame(0, (int) $iphone->fresh()->quantity_in_stock);
        // Pièce valant 8 000 mais le client n'a payé que 5 000 : on ne rend pas plus.
        $this->assertSame(5_000.0, (float) $this->cashRegister->transactions()->where('category', 'sav_refund')->sum('amount'));
    }

    public function test_cancelling_a_return_is_refused_when_the_item_was_sold_since(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0]);
        $ticket  = $this->paidSaleTicket($product, 'SAV-RESOLD');
        $this->service->processStockReturn($ticket, [
            'products' => [['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good']],
        ], $this->user->id);
        Product::whereKey($product->id)->update(['quantity_in_stock' => 1]); // une pièce revendue depuis

        try {
            $this->service->cancelStockReturn($ticket->fresh(), $this->user->id);
            $this->fail("L'annulation aurait dû être refusée : une pièce a été revendue.");
        } catch (\App\Exceptions\InsufficientStockException) {
        }

        $this->assertSame(1, (int) $product->fresh()->quantity_in_stock); // jamais négatif
        $this->assertTrue((bool) $ticket->fresh()->stock_returned);       // rien n'a été annulé
    }

    public function test_return_cancelled_then_redone_is_taken_back_only_once(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $ticket  = $this->paidSaleTicket($product, 'SAV-REDO');
        $data    = ['products' => [['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good']]];

        $this->service->processStockReturn($ticket, $data, $this->user->id);   // 7
        $this->service->cancelStockReturn($ticket->fresh(), $this->user->id);  // 5
        $this->service->processStockReturn($ticket->fresh(), $data, $this->user->id); // 7
        $this->service->cancelStockReturn($ticket->fresh(), $this->user->id);  // 5, pas 3

        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
    }

    // ── double envoi (deux requêtes qui ont lu le même ticket) ──────────────

    public function test_simultaneous_stock_returns_only_apply_once(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $ticket  = $this->paidSaleTicket($product, 'SAV-TEST-DBL');
        $first  = SavTicket::findOrFail($ticket->id);
        $second = SavTicket::findOrFail($ticket->id);
        $data   = ['products' => [['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good']]];

        $this->service->processStockReturn($first, $data, $this->user->id);
        try {
            $this->service->processStockReturn($second, $data, $this->user->id);
            $this->fail('Le second retour aurait dû être refusé.');
        } catch (StockReturnAlreadyProcessedException) {
        }

        $this->assertSame(7, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_simultaneous_return_cancellations_only_apply_once(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $ticket  = $this->paidSaleTicket($product, 'SAV-TEST-DBL2');
        $this->service->processStockReturn($ticket, [
            'products' => [['product_id' => $product->id, 'quantity' => 2, 'condition' => 'good']],
        ], $this->user->id);
        $first  = SavTicket::findOrFail($ticket->id);
        $second = SavTicket::findOrFail($ticket->id);

        $this->service->cancelStockReturn($first, $this->user->id);
        try {
            $this->service->cancelStockReturn($second, $this->user->id);
            $this->fail('La seconde annulation aurait dû être refusée.');
        } catch (NoStockReturnToCancelException) {
        }

        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
    }

    // ── processReplacePart() ─────────────────────────────────────────────────

    public function test_replace_part_takes_replacement_out_of_stock_as_an_exit(): void
    {
        $defective   = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0]);
        $replacement = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 3]);

        $repair = \App\Models\Repair::create([
            'shop_id' => $this->shop->id,
            'customer_id' => \App\Models\Customer::factory()->create(['shop_id' => $this->shop->id])->id,
            'created_by' => $this->user->id, 'technician_id' => $this->user->id,
            'device_type' => 'smartphone', 'device_brand' => 'Samsung', 'device_model' => 'S21',
            'reported_issue' => 'Écran', 'status' => \App\Models\Repair::STATUS_DELIVERED,
        ]);
        $part = \App\Models\RepairPart::create([
            'repair_id' => $repair->id, 'product_id' => $defective->id,
            'quantity' => 1, 'unit_cost' => 8_000, 'total_cost' => 8_000,
        ]);
        $ticket = SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-TEST-REP', 'type' => 'repair_warranty',
            'repair_id' => $repair->id, 'issue_description' => 'Écran défectueux',
            'priority' => 'medium', 'status' => 'open', 'created_by' => $this->user->id,
        ]);

        $this->service->processReplacePart($ticket, [
            'original_repair_part_id' => $part->id, 'replacement_product_id' => $replacement->id, 'quantity' => 1,
        ], $this->user->id);

        $this->assertSame(2, (int) $replacement->fresh()->quantity_in_stock);
        $movement = \App\Models\StockMovement::where('product_id', $replacement->id)->latest('id')->firstOrFail();
        $this->assertSame(-1, (int) $movement->quantity); // sortie : comptée en « sorties » dans les rapports
        $this->assertSame(3, (int) $movement->quantity_before);
    }
}
