<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Exceptions\InsufficientCreditException;
use App\Exceptions\InsufficientStockException;
use App\Models\CashRegister;
use App\Models\PaymentMethod;
use App\Models\PendingSale;
use App\Models\PendingSaleItem;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Shop;
use App\Models\User;
use App\Services\PendingSaleService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PendingSaleServiceTest extends TestCase
{
    private PendingSaleService $service;
    private Shop $shop;
    private User $user;
    private Reseller $reseller;
    private CashRegister $cashRegister;
    private PaymentMethod $paymentMethod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(PendingSaleService::class);

        // ProductObserver queries 'admin' role on stock changes
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->shop = Shop::create(['name' => 'Test Shop', 'code' => 'TST', 'is_active' => true]);
        $this->user = User::factory()->create(['shop_id' => $this->shop->id]);

        $this->reseller = Reseller::create([
            'shop_id'        => $this->shop->id,
            'company_name'   => 'Distrib Test',
            'contact_name'   => 'Ali Konan',
            'phone'          => '0700000001',
            'credit_limit'   => 1_000_000,
            'current_debt'   => 0,
            'credit_allowed' => true,
        ]);

        $this->cashRegister = CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->user->id,
            'date'            => now()->toDateString(),
            'opening_balance' => 0,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);

        $this->paymentMethod = PaymentMethod::create([
            'name'      => 'Espèces',
            'code'      => 'cash',
            'type'      => 'cash',
            'is_active' => true,
        ]);
    }

    // ── addItem() ────────────────────────────────────────────────────────────

    public function test_add_item_creates_pending_sale_and_item(): void
    {
        $product = Product::factory()->create([
            'shop_id'          => $this->shop->id,
            'quantity_in_stock' => 10,
            'reseller_price'  => 5_000, 'semi_wholesale_price' => 5_000, 'wholesale_price'  => 5_000,
        ]);

        $item = $this->service->addItem([
            'reseller_id' => $this->reseller->id,
            'product_id'  => $product->id,
            'quantity'    => 3,
            'unit_price'  => 5_000.0,
        ], $this->user);

        $this->assertInstanceOf(PendingSaleItem::class, $item);
        $this->assertSame(3, (int) $item->quantity);
        $this->assertSame(5_000.0, (float) $item->unit_price);
        $this->assertSame(15_000.0, (float) $item->total_price);

        // PendingSale created
        $this->assertDatabaseHas('pending_sales', [
            'reseller_id' => $this->reseller->id,
            'shop_id'     => $this->shop->id,
            'status'      => 'pending',
        ]);
    }

    public function test_add_item_merges_quantity_for_existing_product(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 20,
            'reseller_price'   => 5_000, 'semi_wholesale_price' => 5_000, 'wholesale_price'   => 5_000,
        ]);

        $this->service->addItem([
            'reseller_id' => $this->reseller->id,
            'product_id'  => $product->id,
            'quantity'    => 4,
            'unit_price'  => 5_000.0,
        ], $this->user);

        $item = $this->service->addItem([
            'reseller_id' => $this->reseller->id,
            'product_id'  => $product->id,
            'quantity'    => 3,
            'unit_price'  => 5_000.0,
        ], $this->user);

        // Should be merged into a single item with quantity 7
        $this->assertSame(7, (int) $item->quantity);
        $this->assertCount(1, PendingSaleItem::all());
    }

    public function test_add_item_throws_when_merged_quantity_exceeds_stock(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 5,
            'reseller_price'   => 1_000, 'semi_wholesale_price' => 1_000, 'wholesale_price'   => 1_000,
        ]);

        // First add: 4 — OK
        $this->service->addItem([
            'reseller_id' => $this->reseller->id,
            'product_id'  => $product->id,
            'quantity'    => 4,
            'unit_price'  => 1_000.0,
        ], $this->user);

        // Second add: 3 more → total 7 > 5 available
        $this->expectException(InsufficientStockException::class);
        $this->service->addItem([
            'reseller_id' => $this->reseller->id,
            'product_id'  => $product->id,
            'quantity'    => 3,
            'unit_price'  => 1_000.0,
        ], $this->user);
    }

    public function test_add_item_creates_separate_items_for_different_products(): void
    {
        $p1 = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 1_000, 'semi_wholesale_price' => 1_000, 'wholesale_price' => 1_000]);
        $p2 = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 2_000, 'semi_wholesale_price' => 2_000, 'wholesale_price' => 2_000]);

        $this->service->addItem(['reseller_id' => $this->reseller->id, 'product_id' => $p1->id, 'quantity' => 2, 'unit_price' => 1_000.0], $this->user);
        $this->service->addItem(['reseller_id' => $this->reseller->id, 'product_id' => $p2->id, 'quantity' => 3, 'unit_price' => 2_000.0], $this->user);

        $this->assertCount(2, PendingSaleItem::all());
    }

    // ── validate() ───────────────────────────────────────────────────────────

    public function test_validate_rejects_global_discount_below_cost(): void
    {
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'purchase_price' => 3_000,
        ]);
        $pending = $this->makePending($product, 2, 5_000); // 10 000, coût 6 000

        try {
            $this->service->validate($pending, $this->paymentMethod, 5_000.0, null, $this->cashRegister, $this->user, 5_000.0);
            $this->fail('Une remise sous le coût aurait dû être refusée.');
        } catch (\App\Exceptions\Sale\SaleBelowCostException) {
        }

        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertSame(10, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_validate_creates_sale_and_deducts_stock(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 10,
            'normal_price'      => 5_000,
        ]);

        $pendingSale = PendingSale::create([
            'shop_id'     => $this->shop->id,
            'reseller_id' => $this->reseller->id,
            'user_id'     => $this->user->id,
            'total_amount'=> 15_000,
            'sale_date'   => today(),
            'status'      => 'pending',
        ]);
        PendingSaleItem::create([
            'pending_sale_id' => $pendingSale->id,
            'product_id'      => $product->id,
            'quantity'        => 3,
            'unit_price'      => 5_000,
            'discount'        => 0,
            'total_price'     => 15_000,
        ]);

        $sale = $this->service->validate(
            $pendingSale,
            $this->paymentMethod,
            15_000.0,
            null,
            $this->cashRegister,
            $this->user,
        );

        // Sale created
        $this->assertNotNull($sale->id);
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame(15_000.0, (float) $sale->total_amount);

        // Stock deducted
        $this->assertSame(7, (int) $product->fresh()->quantity_in_stock);

        // Pending sale marked validated
        $this->assertSame('validated', $pendingSale->fresh()->status);
        $this->assertSame($sale->id, $pendingSale->fresh()->sale_id);
    }

    public function test_validate_records_cash_transaction_when_amount_paid(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 5,
            'normal_price'      => 10_000,
        ]);
        $pendingSale = PendingSale::create([
            'shop_id'     => $this->shop->id,
            'reseller_id' => $this->reseller->id,
            'user_id'     => $this->user->id,
            'total_amount'=> 10_000,
            'sale_date'   => today(),
            'status'      => 'pending',
        ]);
        PendingSaleItem::create([
            'pending_sale_id' => $pendingSale->id,
            'product_id'      => $product->id,
            'quantity'        => 1,
            'unit_price'      => 10_000,
            'discount'        => 0,
            'total_price'     => 10_000,
        ]);

        $this->service->validate(
            $pendingSale,
            $this->paymentMethod,
            10_000.0,
            null,
            $this->cashRegister,
            $this->user,
        );

        $tx = $this->cashRegister->transactions()
            ->where('type', 'income')
            ->where('category', 'sale')
            ->first();
        $this->assertNotNull($tx);
        $this->assertSame(10_000.0, (float) $tx->amount);
    }

    public function test_validate_creates_credit_sale_when_reseller_underpays(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 10,
        ]);
        $pendingSale = PendingSale::create([
            'shop_id'     => $this->shop->id,
            'reseller_id' => $this->reseller->id,
            'user_id'     => $this->user->id,
            'total_amount'=> 50_000,
            'sale_date'   => today(),
            'status'      => 'pending',
        ]);
        PendingSaleItem::create([
            'pending_sale_id' => $pendingSale->id,
            'product_id'      => $product->id,
            'quantity'        => 5,
            'unit_price'      => 10_000,
            'discount'        => 0,
            'total_price'     => 50_000,
        ]);

        $sale = $this->service->validate(
            $pendingSale,
            $this->paymentMethod,
            20_000.0, // under-pays by 30 000
            null,
            $this->cashRegister,
            $this->user,
            isCredit: true,
        );

        $this->assertSame('credit', $sale->payment_status);
        $this->assertSame(30_000.0, (float) $sale->amount_due);
        $this->assertSame(30_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_validate_throws_when_stock_insufficient(): void
    {
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 2, // only 2 available
        ]);
        $pendingSale = PendingSale::create([
            'shop_id'     => $this->shop->id,
            'reseller_id' => $this->reseller->id,
            'user_id'     => $this->user->id,
            'total_amount'=> 30_000,
            'sale_date'   => today(),
            'status'      => 'pending',
        ]);
        PendingSaleItem::create([
            'pending_sale_id' => $pendingSale->id,
            'product_id'      => $product->id,
            'quantity'        => 3, // more than available
            'unit_price'      => 10_000,
            'discount'        => 0,
            'total_price'     => 30_000,
        ]);

        $this->expectException(InsufficientStockException::class);
        $this->service->validate(
            $pendingSale,
            $this->paymentMethod,
            30_000.0,
            null,
            $this->cashRegister,
            $this->user,
        );
    }

    public function test_validate_throws_when_reseller_credit_is_exhausted(): void
    {
        $broke = Reseller::create([
            'shop_id'        => $this->shop->id,
            'company_name'   => 'Broke Distrib',
            'contact_name'   => 'Jean Pauvre',
            'phone'          => '0700000002',
            'credit_limit'   => 10_000,
            'current_debt'   => 10_000, // limit fully used
            'credit_allowed' => true,
        ]);
        $product = Product::factory()->create([
            'shop_id'           => $this->shop->id,
            'quantity_in_stock' => 5,
        ]);
        $pendingSale = PendingSale::create([
            'shop_id'      => $this->shop->id,
            'reseller_id'  => $broke->id,
            'user_id'      => $this->user->id,
            'total_amount' => 20_000,
            'sale_date'    => today(),
            'status'       => 'pending',
        ]);
        PendingSaleItem::create([
            'pending_sale_id' => $pendingSale->id,
            'product_id'      => $product->id,
            'quantity'        => 2,
            'unit_price'      => 10_000,
            'discount'        => 0,
            'total_price'     => 20_000,
        ]);

        $this->expectException(InsufficientCreditException::class);
        $this->service->validate(
            $pendingSale,
            $this->paymentMethod,
            5_000.0, // under-pays by 15 000 but credit is maxed
            null,
            $this->cashRegister,
            $this->user,
            isCredit: true,
        );
    }

    // ── double envoi (deux requêtes qui ont lu la même vente en attente) ────

    private function makePending(Product $product, int $qty, float $price): PendingSale
    {
        $pending = PendingSale::create([
            'shop_id' => $this->shop->id, 'reseller_id' => $this->reseller->id, 'user_id' => $this->user->id,
            'total_amount' => $qty * $price, 'sale_date' => today(), 'status' => 'pending',
        ]);
        PendingSaleItem::create([
            'pending_sale_id' => $pending->id, 'product_id' => $product->id, 'quantity' => $qty,
            'unit_price' => $price, 'discount' => 0, 'total_price' => $qty * $price,
        ]);

        return $pending;
    }

    public function test_simultaneous_validations_create_only_one_sale(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10]);
        $pending = $this->makePending($product, 2, 5_000);
        $first   = PendingSale::with('items.product')->findOrFail($pending->id);
        $second  = PendingSale::with('items.product')->findOrFail($pending->id);

        $this->service->validate($first, $this->paymentMethod, 10_000.0, null, $this->cashRegister, $this->user);
        try {
            $this->service->validate($second, $this->paymentMethod, 10_000.0, null, $this->cashRegister, $this->user);
            $this->fail('La seconde validation aurait dû être refusée.');
        } catch (\App\Exceptions\Sale\PendingSaleNotEditableException) {
        }

        $this->assertSame(1, \App\Models\Sale::count());
        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_cancel_cannot_overwrite_a_validation_done_meanwhile(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10]);
        $pending = $this->makePending($product, 1, 5_000);
        $stale   = PendingSale::findOrFail($pending->id);

        $this->service->validate($pending, $this->paymentMethod, 5_000.0, null, $this->cashRegister, $this->user);
        try {
            $this->service->cancel($stale);
            $this->fail("L'annulation aurait dû être refusée.");
        } catch (\App\Exceptions\Sale\PendingSaleNotEditableException) {
        }

        $this->assertSame('validated', $pending->fresh()->status);
    }
    public function test_reseller_grid_applies_to_the_cumulated_quantity(): void
    {
        // Réparateur 6 000 (1-2), demi-gros 5 000 (3-9), gros 4 000 (10+).
        $product = Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 50,
            'reseller_price' => 6_000, 'semi_wholesale_price' => 5_000, 'wholesale_price' => 4_000,
            'qty_semi_wholesale_min' => 3, 'qty_wholesale_min' => 10,
        ]);

        // 1 pièce envoyée au prix de gros : le serveur impose le prix réparateur.
        $item = $this->service->addItem([
            'reseller_id' => $this->reseller->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 4_000.0,
        ], $this->user);
        $this->assertSame(6_000.0, (float) $item->unit_price);

        // + 2 → 3 pièces au total : palier demi-gros pour toute la ligne.
        $item = $this->service->addItem([
            'reseller_id' => $this->reseller->id, 'product_id' => $product->id, 'quantity' => 2, 'unit_price' => 6_000.0,
        ], $this->user);
        $this->assertSame(5_000.0, (float) $item->unit_price);
        $this->assertSame(15_000.0, (float) $item->total_price);

        // Quantité passée à 10 : palier gros.
        $item = $this->service->updateItem($item, ['quantity' => 10]);
        $this->assertSame(4_000.0, (float) $item->unit_price);
    }

    public function test_zero_wholesale_price_uses_the_reseller_price(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 8_000,
            'semi_wholesale_price' => 0, 'wholesale_price' => 0, 'qty_semi_wholesale_min' => 3, 'qty_wholesale_min' => 10]);

        $item = $this->service->addItem([
            'reseller_id' => $this->reseller->id, 'product_id' => $product->id, 'quantity' => 3, 'unit_price' => 0,
        ], $this->user);

        $this->assertSame(8_000.0, (float) $item->unit_price);
        $this->assertSame(24_000.0, (float) $item->total_price);
    }

    public function test_product_without_reseller_price_is_refused(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => null]);

        $this->expectException(\App\Exceptions\Sale\MissingResellerPriceException::class);
        $this->service->addItem([
            'reseller_id' => $this->reseller->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 1.0,
        ], $this->user);
    }
}
