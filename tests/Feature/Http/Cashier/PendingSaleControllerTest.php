<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\CashRegister;
use App\Models\PaymentMethod;
use App\Models\PendingSale;
use App\Models\PendingSaleItem;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PendingSaleControllerTest extends TestCase
{
    private Shop $shop;
    private User $cashier;
    private Reseller $reseller;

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
            'credit_limit' => 100_000, 'current_debt' => 0, 'credit_allowed' => true,
        ]);

        CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->cashier->id,
            'date'            => today(),
            'opening_balance' => 0,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);
    }

    public function test_add_item_creates_pending_sale(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 5_000, 'semi_wholesale_price' => 5_000, 'wholesale_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.pending-sales.add-item'), [
            'reseller_id' => $this->reseller->id,
            'product_id'  => $product->id,
            'quantity'    => 2,
            'unit_price'  => 5_000,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertSame(1, PendingSaleItem::count());
    }

    public function test_add_item_ignores_the_typed_price_and_applies_the_grid(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 5_000, 'semi_wholesale_price' => 5_000, 'wholesale_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.pending-sales.add-item'), [
            'reseller_id' => $this->reseller->id,
            'product_id'  => $product->id,
            'quantity'    => 2,
            'unit_price'  => 1_000, // prix envoyé par l'écran (ou forgé) : ignoré
        ]);

        $response->assertSessionHas('success');
        $this->assertSame(5_000.0, (float) PendingSaleItem::firstOrFail()->unit_price); // prix de la grille
    }

    public function test_add_item_accepts_ids_sent_as_text_like_a_browser(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 5_000, 'semi_wholesale_price' => 5_000, 'wholesale_price' => 5_000]);

        // Un formulaire envoie toujours du texte, jamais des nombres.
        $response = $this->actingAs($this->cashier)->post(route('cashier.pending-sales.add-item'), [
            'reseller_id' => (string) $this->reseller->id,
            'product_id'  => (string) $product->id,
            'quantity'    => '2',
            'unit_price'  => '5000',
        ]);

        $response->assertSessionHas('success');
        $this->assertSame(1, PendingSaleItem::count());
    }

    public function test_add_item_rejects_insufficient_stock(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 1, 'reseller_price' => 5_000, 'semi_wholesale_price' => 5_000, 'wholesale_price' => 5_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.pending-sales.add-item'), [
            'reseller_id' => $this->reseller->id,
            'product_id'  => $product->id,
            'quantity'    => 5,
            'unit_price'  => 5_000,
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(0, PendingSaleItem::count());
    }

    public function test_validate_converts_to_real_sale(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 5_000, 'semi_wholesale_price' => 5_000, 'wholesale_price' => 5_000]);
        $this->actingAs($this->cashier)->post(route('cashier.pending-sales.add-item'), [
            'reseller_id' => $this->reseller->id,
            'product_id'  => $product->id,
            'quantity'    => 2,
            'unit_price'  => 5_000,
        ]);

        $pendingSale   = PendingSale::first();
        $paymentMethod = PaymentMethod::create(['name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.pending-sales.validate', $pendingSale), [
            'payment_method_id' => $paymentMethod->id,
            'amount_given'      => 10_000,
        ]);

        $response->assertSessionHas('success');
        $this->assertSame('validated', $pendingSale->fresh()->status);
        $this->assertSame(1, \App\Models\Sale::count());
    }

    public function test_validate_rejects_empty_pending_sale(): void
    {
        $pendingSale = PendingSale::create([
            'shop_id' => $this->shop->id, 'reseller_id' => $this->reseller->id,
            'user_id' => $this->cashier->id, 'total_amount' => 0,
            'sale_date' => today(), 'status' => 'pending',
        ]);
        $paymentMethod = PaymentMethod::create(['name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.pending-sales.validate', $pendingSale), [
            'payment_method_id' => $paymentMethod->id,
            'amount_given'      => 0,
        ]);

        $response->assertSessionHas('error');
        $this->assertSame('pending', $pendingSale->fresh()->status);
    }

    public function test_cancel_marks_pending_sale_cancelled(): void
    {
        $pendingSale = PendingSale::create([
            'shop_id' => $this->shop->id, 'reseller_id' => $this->reseller->id,
            'user_id' => $this->cashier->id, 'total_amount' => 0,
            'sale_date' => today(), 'status' => 'pending',
        ]);

        $response = $this->actingAs($this->cashier)->delete(route('cashier.pending-sales.cancel', $pendingSale));

        $response->assertRedirect(route('cashier.pending-sales.index'));
        $this->assertSame('cancelled', $pendingSale->fresh()->status);
    }

    public function test_cancel_already_cancelled_sale_is_rejected(): void
    {
        $pendingSale = PendingSale::create([
            'shop_id' => $this->shop->id, 'reseller_id' => $this->reseller->id,
            'user_id' => $this->cashier->id, 'total_amount' => 0,
            'sale_date' => today(), 'status' => 'cancelled',
        ]);

        $response = $this->actingAs($this->cashier)->delete(route('cashier.pending-sales.cancel', $pendingSale));

        $response->assertSessionHas('error');
    }
    public function test_items_of_a_validated_pending_sale_cannot_be_changed(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'reseller_price' => 5_000, 'semi_wholesale_price' => 5_000, 'wholesale_price' => 5_000]);
        $this->actingAs($this->cashier)->post(route('cashier.pending-sales.add-item'), [
            'reseller_id' => $this->reseller->id, 'product_id' => $product->id, 'quantity' => 2, 'unit_price' => 5_000,
        ]);
        $pendingSale   = PendingSale::firstOrFail();
        $paymentMethod = PaymentMethod::create(['name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true]);
        $this->actingAs($this->cashier)->post(route('cashier.pending-sales.validate', $pendingSale), [
            'payment_method_id' => $paymentMethod->id, 'amount_given' => 10_000,
        ])->assertSessionHas('success');
        $item = PendingSaleItem::firstOrFail();

        $this->actingAs($this->cashier)->put(route('cashier.pending-sales.update-item', $item), ['quantity' => 5])
            ->assertSessionHas('error');
        $this->actingAs($this->cashier)->delete(route('cashier.pending-sales.remove-item', $item))
            ->assertSessionHas('error');

        $this->assertSame(2, (int) $item->fresh()->quantity); // historique = ce qui a été vendu
    }

    // ── Écran « Ventes en attente » ─────────────────────────────────────────

    private function pendingWithItem(int $total = 10_000, ?\Carbon\Carbon $date = null): PendingSale
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'purchase_price' => 1_000]);
        $pending = PendingSale::create([
            'shop_id' => $this->shop->id, 'reseller_id' => $this->reseller->id,
            'user_id' => $this->cashier->id, 'total_amount' => $total,
            'sale_date' => $date ?? today(), 'status' => 'pending',
        ]);
        PendingSaleItem::create([
            'pending_sale_id' => $pending->id, 'product_id' => $product->id,
            'quantity' => 1, 'unit_price' => $total, 'discount' => 0, 'total_price' => $total,
        ]);

        return $pending;
    }

    /** Un reste dû n'est accepté que si « Vente à crédit » est cochée. */
    public function test_remaining_balance_requires_the_credit_box(): void
    {
        $pending = $this->pendingWithItem();
        $method  = PaymentMethod::create(['name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true]);

        $this->actingAs($this->cashier)->post(route('cashier.pending-sales.validate', $pending), [
            'payment_method_id' => $method->id, 'amount_given' => 4_000,
        ])->assertSessionHas('error', fn($m) => str_contains($m, 'Vente à crédit'));
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertSame(0, \App\Models\Sale::count());

        $this->actingAs($this->cashier)->post(route('cashier.pending-sales.validate', $pending), [
            'payment_method_id' => $method->id, 'amount_given' => 4_000, 'is_credit' => '1',
        ])->assertSessionHas('success');
        $this->assertSame('validated', $pending->fresh()->status);
        $this->assertSame(6_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    /** Sans filtre de date, la liste montre aussi les ventes en attente des jours passés. */
    public function test_index_lists_old_pending_sales_by_default(): void
    {
        $old = $this->pendingWithItem(10_000, today()->subDays(12));

        $response = $this->actingAs($this->cashier)->get(route('cashier.pending-sales.index'))->assertOk();
        $this->assertTrue($response->viewData('pendingSales')->contains('id', $old->id));
        $response->assertSee('En attente depuis 12 jours');
        $response->assertDontSee('value="' . date('Y-m-d') . '"', false);

        $filtered = $this->actingAs($this->cashier)->get(route('cashier.pending-sales.index', ['date' => today()->toDateString()]));
        $this->assertFalse($filtered->viewData('pendingSales')->contains('id', $old->id));
    }

    /** Après un refus, le montant reçu, la case crédit et les notes saisis sont conservés. */
    public function test_refused_validation_keeps_the_input(): void
    {
        $pending = $this->pendingWithItem();
        $method  = PaymentMethod::create(['name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true]);
        $this->reseller->update(['credit_limit' => 1_000]);

        $this->actingAs($this->cashier)->from(route('cashier.pending-sales.show', $pending))
            ->post(route('cashier.pending-sales.validate', $pending), [
                'payment_method_id' => $method->id, 'amount_given' => 4_321, 'is_credit' => '1', 'notes' => 'note-gardee',
            ])->assertRedirect(route('cashier.pending-sales.show', $pending));

        $html = $this->actingAs($this->cashier)->get(route('cashier.pending-sales.show', $pending))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="amount_given"[^>]*value="4321"/', $html);
        $this->assertMatchesRegularExpression('/id="isCredit"[^>]*checked/', $html);
        $this->assertStringContainsString('note-gardee', $html);
        $this->assertStringContainsString('id="validateSubmit"', $html);
    }
}
