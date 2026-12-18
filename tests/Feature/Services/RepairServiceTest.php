<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use App\Services\RepairService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RepairServiceTest extends TestCase
{
    private RepairService $service;
    private Shop $shop;
    private User $user;
    private User $technician;
    private Customer $customer;
    private PaymentMethod $paymentMethod;
    private CashRegister $cashRegister;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(RepairService::class);

        // ProductObserver queries 'admin'; NotificationService::repairCreated queries 'technicien'
        Role::firstOrCreate(['name' => 'admin',      'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);

        $this->shop       = Shop::create(['name' => 'Test Shop', 'code' => 'TST', 'is_active' => true]);
        $this->user       = User::factory()->create(['shop_id' => $this->shop->id]);
        $this->technician = User::factory()->create(['shop_id' => $this->shop->id]);
        $this->customer   = Customer::factory()->create(['shop_id' => $this->shop->id]);

        $this->paymentMethod = PaymentMethod::create([
            'name'      => 'Espèces',
            'code'      => 'cash',
            'type'      => 'cash',
            'is_active' => true,
        ]);

        $this->cashRegister = CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->user->id,
            'date'            => now()->toDateString(),
            'opening_balance' => 0,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function validatedBase(array $overrides = []): array
    {
        return array_merge([
            'customer_id'               => $this->customer->id,
            'technician_id'             => $this->technician->id,
            'device_type'               => 'smartphone',
            'device_brand'              => 'Samsung',
            'device_model'              => 'Galaxy S21',
            'reported_issue'            => 'Écran cassé',
            'diagnosis'                 => 'Remplacement écran',
            'estimated_completion_date' => now()->addDays(3)->toDateString(),
            'amount_paid'               => 0,
            'labor_cost'                => 15_000,
            'payment_method_id'         => $this->paymentMethod->id,
        ], $overrides);
    }

    private function makeRepair(array $overrides = []): Repair
    {
        return Repair::create(array_merge([
            'shop_id'                   => $this->shop->id,
            'customer_id'               => $this->customer->id,
            'created_by'                => $this->user->id,
            'technician_id'             => $this->technician->id,
            'device_type'               => 'smartphone',
            'device_brand'              => 'Samsung',
            'device_model'              => 'S21',
            'reported_issue'            => 'Test issue',
            'diagnosis'                 => 'Test diagnosis',
            'status'                    => Repair::STATUS_IN_REPAIR,
            'estimated_cost'            => 20_000,
            'final_cost'                => 20_000,
            'labor_cost'                => 15_000,
            'parts_cost'                => 5_000,
            'amount_paid'               => 0,
            'payment_method'            => 'cash',
            'estimated_completion_date' => now()->addDays(3)->toDateString(),
        ], $overrides));
    }

    // ── numérotation ─────────────────────────────────────────────────────────

    public function test_repair_numbers_stay_unique_across_shops_on_same_day(): void
    {
        $this->actingAs($this->user);
        $first = $this->makeRepair();

        // Caissière d'une autre boutique : le scope boutique lui masque la 1re réparation
        $otherShop = Shop::create(['name' => 'Autre', 'code' => 'AUT', 'is_active' => true]);
        $this->actingAs(User::factory()->create(['shop_id' => $otherShop->id]));
        $second = $this->makeRepair(['shop_id' => $otherShop->id]);

        $this->assertNotSame($first->repair_number, $second->repair_number);
    }

    // ── create() ─────────────────────────────────────────────────────────────

    public function test_create_persists_repair_with_auto_number(): void
    {
        $repair = $this->service->create(
            $this->validatedBase(),
            $this->user,
            $this->cashRegister,
        );

        $this->assertInstanceOf(Repair::class, $repair);
        $this->assertNotEmpty($repair->repair_number);
        $this->assertSame(Repair::STATUS_IN_REPAIR, $repair->status);
        $this->assertSame($this->user->id, $repair->created_by);
        $this->assertSame(15_000.0, (float) $repair->labor_cost);
    }

    public function test_create_deducts_parts_stock_and_creates_movements(): void
    {
        $part = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 10,
        ]);

        $this->service->create(
            $this->validatedBase([
                'parts' => [
                    ['product_id' => $part->id, 'quantity' => 3, 'unit_price' => 2_000.0],
                ],
            ]),
            $this->user,
            $this->cashRegister,
        );

        $this->assertSame(7, (int) $part->fresh()->quantity_in_stock);

        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $part->id,
            'type'       => 'repair_usage',
        ]);
    }

    public function test_create_prices_stock_parts_at_their_normal_price(): void
    {
        // Réparation à 30 000 avec une pièce à 15 000 saisie à 0 : la main d'œuvre
        // (base de la commission du technicien) ne doit pas passer à 30 000.
        $part = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'normal_price' => 15_000]);

        $repair = $this->service->create(
            $this->validatedBase([
                'final_cost' => 30_000, 'labor_cost' => 30_000,
                'parts'      => [['product_id' => $part->id, 'quantity' => 1, 'unit_price' => 0]],
            ]),
            $this->user,
            $this->cashRegister,
        );

        $this->assertSame(15_000.0, (float) $repair->parts_cost);
        $this->assertSame(15_000.0, (float) $repair->labor_cost);
        $this->assertSame(15_000.0, (float) $repair->parts()->firstOrFail()->unit_cost);
    }

    public function test_create_refuses_a_total_price_below_the_parts_price(): void
    {
        // Total 5 000 pour une pièce à 8 000 : le CA compterait 8 000 pour 5 000 payés.
        $part = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'normal_price' => 8_000]);

        try {
            $this->service->create(
                $this->validatedBase([
                    'final_cost' => 5_000,
                    'parts'      => [['product_id' => $part->id, 'quantity' => 1, 'unit_price' => 8_000]],
                ]),
                $this->user,
                $this->cashRegister,
            );
            $this->fail('Un prix total inférieur aux pièces aurait dû être refusé.');
        } catch (\App\Exceptions\Repair\RepairPriceBelowPartsException $e) {
            $this->assertStringContainsString('8 000', $e->getMessage());
        }

        $this->assertSame(0, Repair::count());
        $this->assertSame(5, (int) $part->fresh()->quantity_in_stock);
    }

    public function test_add_part_from_stock_uses_its_normal_price(): void
    {
        $part   = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'normal_price' => 15_000]);
        $repair = $this->makeRepair(['parts_cost' => 0]);

        $this->service->addPart($repair, ['product_id' => $part->id, 'quantity' => 1, 'unit_price' => 1], $this->user->id);

        $this->assertSame(15_000.0, (float) $repair->fresh()->parts_cost);
    }

    public function test_add_part_out_of_stock_keeps_the_typed_price(): void
    {
        $repair = $this->makeRepair(['parts_cost' => 0]);

        $this->service->addPart($repair, ['description' => 'Nappe commandée', 'quantity' => 1, 'unit_price' => 4_000], $this->user->id);

        $this->assertSame(4_000.0, (float) $repair->fresh()->parts_cost);
    }

    public function test_create_throws_when_part_stock_insufficient(): void
    {
        $part = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 1,
        ]);

        $this->expectException(InsufficientStockException::class);
        $this->service->create(
            $this->validatedBase([
                'parts' => [
                    ['product_id' => $part->id, 'quantity' => 5, 'unit_price' => 1_000.0],
                ],
            ]),
            $this->user,
            $this->cashRegister,
        );
    }

    public function test_create_records_cash_transaction_when_amount_paid(): void
    {
        $this->service->create(
            $this->validatedBase(['amount_paid' => 10_000]),
            $this->user,
            $this->cashRegister,
        );

        $tx = $this->cashRegister->transactions()
            ->where('type', 'income')
            ->where('category', 'repair')
            ->first();
        $this->assertNotNull($tx);
        $this->assertSame(10_000.0, (float) $tx->amount);
    }

    // ── recordDeposit() ──────────────────────────────────────────────────────

    public function test_record_deposit_updates_status_and_records_transaction(): void
    {
        $repair = $this->makeRepair(['status' => Repair::STATUS_PENDING_PAYMENT, 'amount_paid' => 0]);

        $this->service->recordDeposit($repair, 5_000.0, $this->paymentMethod, $this->cashRegister);

        $this->assertSame(Repair::STATUS_PAID_PENDING_DIAGNOSIS, $repair->fresh()->status);
        $this->assertSame(5_000.0, (float) $repair->fresh()->amount_paid);

        $tx = $this->cashRegister->transactions()
            ->where('category', 'repair')
            ->where('type', 'income')
            ->first();
        $this->assertNotNull($tx);
        $this->assertSame(5_000.0, (float) $tx->amount);
    }

    public function test_record_deposit_twice_is_cashed_only_once(): void
    {
        // Double clic : deux requêtes qui ont chacune vu la réparation « en attente de paiement ».
        $repair = $this->makeRepair(['status' => Repair::STATUS_PENDING_PAYMENT, 'amount_paid' => 0]);
        $stale  = Repair::findOrFail($repair->id);

        $this->service->recordDeposit($repair, 5_000.0, $this->paymentMethod, $this->cashRegister);
        try {
            $this->service->recordDeposit($stale, 5_000.0, $this->paymentMethod, $this->cashRegister);
            $this->fail('Le second acompte aurait dû être refusé.');
        } catch (\App\Exceptions\Repair\RepairAlreadyPaidException) {
        }

        $this->assertSame(1, $this->cashRegister->transactions()->where('category', 'repair')->count());
    }

    public function test_record_deposit_cannot_exceed_repair_cost(): void
    {
        $repair = $this->makeRepair(['status' => Repair::STATUS_PENDING_PAYMENT, 'amount_paid' => 0]); // coût 20 000

        try {
            $this->service->recordDeposit($repair, 200_000.0, $this->paymentMethod, $this->cashRegister);
            $this->fail('Un acompte supérieur au coût aurait dû être refusé.');
        } catch (\App\Exceptions\Repair\InvalidDeliveryPaymentException) {
        }

        $this->assertSame(Repair::STATUS_PENDING_PAYMENT, $repair->fresh()->status);
        $this->assertSame(0, $this->cashRegister->transactions()->count());
    }

    // ── deliver() ────────────────────────────────────────────────────────────

    public function test_deliver_sets_status_delivered_and_records_payment(): void
    {
        $repair = $this->makeRepair(['status' => Repair::STATUS_REPAIRED, 'amount_paid' => 0]);

        $this->service->deliver($repair, 20_000.0, $this->paymentMethod, $this->cashRegister);

        $this->assertSame(Repair::STATUS_DELIVERED, $repair->fresh()->status);
        $this->assertNotNull($repair->fresh()->delivered_at);

        $tx = $this->cashRegister->transactions()
            ->where('type', 'income')
            ->where('category', 'repair')
            ->first();
        $this->assertNotNull($tx);
        $this->assertSame(20_000.0, (float) $tx->amount);
    }

    // ── cancel() ─────────────────────────────────────────────────────────────

    public function test_cancel_sets_status_cancelled(): void
    {
        $repair = $this->makeRepair(['amount_paid' => 0]);

        $result = $this->service->cancel($repair, 'Client non satisfait', $this->user);

        $this->assertSame(Repair::STATUS_CANCELLED, $repair->fresh()->status);
        $this->assertFalse($result['refund_done']);
        $this->assertSame(0.0, $result['amount_refunded']);
    }

    public function test_cancel_returns_parts_to_stock(): void
    {
        $part = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 5,
        ]);

        $repair = $this->makeRepair(['amount_paid' => 0]);
        \App\Models\RepairPart::create([
            'repair_id'  => $repair->id,
            'product_id' => $part->id,
            'quantity'   => 2,
            'unit_cost'  => 3_000,
            'total_cost' => 6_000,
        ]);

        $result = $this->service->cancel($repair, 'Annulation test', $this->user);

        $this->assertSame(7, (int) $part->fresh()->quantity_in_stock);
        $this->assertSame(1, $result['parts_count']);
    }

    public function test_cancel_issues_refund_when_amount_was_paid(): void
    {
        $repair = $this->makeRepair(['amount_paid' => 10_000, 'payment_method' => 'cash']);

        $result = $this->service->cancel($repair, 'Remboursement requis', $this->user);

        $this->assertTrue($result['refund_done']);
        $this->assertSame(10_000.0, $result['amount_refunded']);

        $tx = $this->cashRegister->transactions()
            ->where('type', 'expense')
            ->where('category', 'repair_refund')
            ->first();
        $this->assertNotNull($tx);
    }

    public function test_cancelling_twice_restocks_and_refunds_once(): void
    {
        $part = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $repair = $this->makeRepair(['amount_paid' => 10_000, 'payment_method' => 'cash']);
        \App\Models\RepairPart::create([
            'repair_id' => $repair->id, 'product_id' => $part->id, 'quantity' => 2, 'unit_cost' => 3_000, 'total_cost' => 6_000,
        ]);
        $stale = Repair::findOrFail($repair->id); // double clic : deux requêtes ont lu « en réparation »

        $this->service->cancel($repair, 'Client parti', $this->user);
        try {
            $this->service->cancel($stale, 'Client parti', $this->user);
            $this->fail('La seconde annulation aurait dû être refusée.');
        } catch (\App\Exceptions\Repair\RepairNotCancellableException) {
        }

        $this->assertSame(7, (int) $part->fresh()->quantity_in_stock);
        $this->assertSame(1, $this->cashRegister->transactions()->where('category', 'repair_refund')->count());
    }

    public function test_cancel_with_deposit_is_refused_when_register_is_closed(): void
    {
        $part = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $repair = $this->makeRepair(['amount_paid' => 10_000, 'payment_method' => 'cash']);
        \App\Models\RepairPart::create([
            'repair_id' => $repair->id, 'product_id' => $part->id, 'quantity' => 2, 'unit_cost' => 3_000, 'total_cost' => 6_000,
        ]);
        $this->cashRegister->update(['status' => 'closed', 'closed_at' => now()]);

        try {
            $this->service->cancel($repair, 'Client parti', $this->user);
            $this->fail("Sans caisse ouverte, l'acompte ne peut pas être rendu.");
        } catch (\App\Exceptions\CashRegisterClosedException) {
        }

        $this->assertNotSame(Repair::STATUS_CANCELLED, $repair->fresh()->status);
        $this->assertSame(5, (int) $part->fresh()->quantity_in_stock);
    }

    // ── addPart() ────────────────────────────────────────────────────────────

    public function test_add_part_creates_part_sale_and_deducts_stock(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 8,
            'normal_price'      => 5_000,
        ]);
        $repair = $this->makeRepair();

        $repairPart = $this->service->addPart($repair, [
            'product_id' => $product->id,
            'quantity'   => 2,
            'unit_price' => 5_000.0,
        ], $this->user->id);

        $this->assertSame(6, (int) $product->fresh()->quantity_in_stock);
        $this->assertNotNull($repairPart->sale_id);

        $this->assertDatabaseHas('sales', [
            'repair_id'       => $repair->id,
            'is_repair_parts' => 1,
            'payment_status'  => 'credit',
            'total_amount'    => 10_000,
        ]);
    }

    public function test_add_part_throws_when_stock_insufficient(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 1,
        ]);
        $repair = $this->makeRepair();

        $this->expectException(InsufficientStockException::class);
        $this->service->addPart($repair, [
            'product_id' => $product->id,
            'quantity'   => 5,
            'unit_price' => 1_000.0,
        ], $this->user->id);
    }

    public function test_add_part_refused_when_a_sale_takes_the_last_item_meanwhile(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 1]);
        $repair  = $this->makeRepair();

        // Une vente passe juste après que le service a lu le stock (1).
        $sold = false;
        Product::retrieved(function (Product $p) use ($product, &$sold): void {
            if (! $sold && $p->id === $product->id) {
                $sold = true;
                Product::whereKey($p->id)->update(['quantity_in_stock' => 0]);
            }
        });

        try {
            $this->service->addPart($repair, ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 1_000.0], $this->user->id);
            $this->fail('La pièce déjà vendue aurait dû être refusée.');
        } catch (InsufficientStockException) {
            // attendu
        }

        // (la « vente » simulée tourne dans la même transaction : le rollback l'annule aussi)
        $this->assertSame(0, $repair->parts()->count());
    }

    public function test_added_part_is_paid_by_the_customer_at_delivery(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'normal_price' => 8_000]);
        $repair  = $this->makeRepair(['final_cost' => 20_000, 'estimated_cost' => 20_000, 'labor_cost' => 15_000]);

        $this->service->addPart($repair, ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 8_000], $this->user->id);

        $fresh = $repair->fresh();
        $this->assertSame(28_000.0, (float) $fresh->final_cost);        // le client paie la pièce
        $this->assertSame(28_000.0, (float) $fresh->estimated_cost);
        $this->assertSame(15_000.0, (float) $fresh->labor_cost);        // main d'œuvre inchangée
        $this->assertSame(28_000.0, $fresh->remaining_amount);
    }

    public function test_add_part_is_refused_if_the_repair_was_delivered_meanwhile(): void
    {
        // Le technicien a ouvert la fiche, la caissière livre, puis il ajoute la pièce.
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5]);
        $repair  = $this->makeRepair();
        Repair::whereKey($repair->id)->update(['status' => Repair::STATUS_DELIVERED]);

        try {
            $this->service->addPart($repair, ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 1_000], $this->user->id);
            $this->fail('Ajouter une pièce à une réparation livrée aurait dû être refusé.');
        } catch (\App\Exceptions\Repair\RepairPartsLockedException) {
        }

        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame(0, \App\Models\RepairPart::count());
    }

    // ── removePart() ─────────────────────────────────────────────────────────

    public function test_removed_part_is_taken_off_the_customer_price(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'normal_price' => 8_000]);
        $repair  = $this->makeRepair(['final_cost' => 20_000, 'estimated_cost' => 20_000]);
        $part    = $this->service->addPart($repair, ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 8_000], $this->user->id);

        $this->service->removePart($repair->fresh(), $part, $this->user->id);

        $this->assertSame(20_000.0, (float) $repair->fresh()->final_cost);
        $this->assertSame(20_000.0, (float) $repair->fresh()->estimated_cost);
    }

    public function test_remove_part_restores_stock(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 8,
            'normal_price'      => 3_000,
        ]);
        $repair = $this->makeRepair();

        $repairPart = $this->service->addPart($repair, [
            'product_id' => $product->id,
            'quantity'   => 3,
            'unit_price' => 3_000.0,
        ], $this->user->id);

        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);

        $this->service->removePart($repair, $repairPart, $this->user->id);

        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_remove_part_keeps_history_and_cancels_the_parts_sale(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 8]);
        $repair  = $this->makeRepair();
        $part    = $this->service->addPart($repair, ['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 3_000.0], $this->user->id);
        $saleId  = $part->sale_id;

        $this->service->removePart($repair, $part, $this->user->id);

        $sale = \App\Models\Sale::withoutGlobalScopes()->find($saleId);
        $this->assertNotNull($sale);                                  // plus supprimée
        $this->assertSame('cancelled', $sale->payment_status);
        $movements = \App\Models\StockMovement::where('product_id', $product->id)->orderBy('id')->get();
        $this->assertCount(2, $movements);                            // sortie + retour, rien d'effacé
        $this->assertSame(3, (int) $movements->last()->quantity);
        $this->assertSame(8, (int) $movements->last()->quantity_after);
    }

    public function test_remove_part_is_refused_once_the_repair_is_delivered(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 8]);
        $repair  = $this->makeRepair();
        $part    = $this->service->addPart($repair, ['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 3_000.0], $this->user->id);
        $repair->update(['status' => \App\Models\Repair::STATUS_DELIVERED]);
        \App\Models\Sale::withoutGlobalScopes()->whereKey($part->sale_id)->update(['payment_status' => 'paid', 'amount_paid' => 9_000, 'amount_due' => 0]);

        try {
            $this->service->removePart($repair, $part, $this->user->id);
            $this->fail('Retirer une pièce d\'une réparation livrée aurait dû être refusé.');
        } catch (\App\Exceptions\Repair\RepairPartsLockedException) {
        }

        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);      // la pièce est chez le client
        $this->assertSame('paid', \App\Models\Sale::withoutGlobalScopes()->find($part->sale_id)->payment_status);
        $this->assertNotNull($part->fresh());
    }
}
