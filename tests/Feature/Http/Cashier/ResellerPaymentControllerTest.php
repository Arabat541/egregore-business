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

    // ── annulation ───────────────────────────────────────────────────────────

    private function payCash(int $amount): \App\Models\ResellerPayment
    {
        $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'cash_amount' => $amount, 'payment_method_id' => $this->paymentMethod->id,
        ]);

        return \App\Models\ResellerPayment::latest('id')->firstOrFail();
    }

    private function cancelAs(User $user, Reseller $reseller, \App\Models\ResellerPayment $payment)
    {
        return $this->actingAs($user)->post(
            route('cashier.reseller-payments.cancel', [$reseller, $payment]),
            ['cancellation_reason' => 'Erreur de saisie']
        );
    }

    public function test_cashier_of_another_shop_cannot_cancel_the_payment(): void
    {
        $payment   = $this->payCash(10_000);
        $otherShop = Shop::create(['name' => 'Autre', 'code' => 'AUT', 'is_active' => true]);
        $other     = User::factory()->create(['shop_id' => $otherShop->id, 'is_active' => true]);
        $other->assignRole('caissiere');

        $this->cancelAs($other, $this->reseller, $payment)->assertForbidden();

        $this->assertFalse($payment->fresh()->is_cancelled);
        $this->assertSame(10_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_payment_cannot_be_reached_through_another_reseller(): void
    {
        $payment = $this->payCash(10_000);
        $intruder = Reseller::create([
            'company_name' => 'Autre', 'contact_name' => 'X', 'phone' => '0711111111',
            'credit_limit' => 0, 'credit_allowed' => false,
        ]);

        $this->cancelAs($this->cashier, $intruder, $payment)->assertNotFound();
        $this->assertFalse($payment->fresh()->is_cancelled);
    }

    public function test_cancelling_after_closing_takes_cash_from_current_register_not_the_closed_one(): void
    {
        $payment = $this->payCash(10_000);
        $closed  = CashRegister::where('user_id', $this->cashier->id)->firstOrFail();
        $closed->update(['status' => 'closed', 'closed_at' => now()]);
        $closedBalance = $closed->fresh()->calculated_balance;

        $current = CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today()->addDay(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);

        $this->cancelAs($this->cashier, $this->reseller, $payment)->assertSessionHas('success');

        $this->assertTrue($payment->fresh()->is_cancelled);
        $this->assertSame($closedBalance, $closed->fresh()->calculated_balance);   // caisse clôturée intacte
        $this->assertSame(-10_000.0, $current->fresh()->calculated_balance);         // la sortie est ici
    }

    public function test_cancelling_after_closing_without_open_register_is_refused(): void
    {
        $payment = $this->payCash(10_000);
        CashRegister::where('user_id', $this->cashier->id)->update(['status' => 'closed', 'closed_at' => now()]);

        $this->cancelAs($this->cashier, $this->reseller, $payment)->assertSessionHas('error');

        $this->assertFalse($payment->fresh()->is_cancelled);
        $this->assertSame(10_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    public function test_payment_screen_shows_return_price_after_line_discount(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id]);
        // 2 x 7 000 F avec 1 000 F de remise sur la ligne : facturé 6 500 F l'unité.
        SaleItem::create([
            'sale_id' => $this->sale->id, 'product_id' => $product->id,
            'quantity' => 2, 'unit_price' => 7_000, 'discount' => 1_000, 'total_price' => 13_000,
        ]);

        $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.create', $this->reseller))
            ->assertOk()
            ->assertSee('data-unit-price="6500"', false)
            ->assertDontSee('data-unit-price="7000', false);
    }

    public function test_payment_screen_counts_returns_without_one_query_per_line(): void
    {
        $items = [];
        for ($i = 0; $i < 30; $i++) {
            $product = Product::factory()->create(['shop_id' => $this->shop->id]);
            $items[] = SaleItem::create([
                'sale_id' => $this->sale->id, 'product_id' => $product->id,
                'quantity' => 3, 'unit_price' => 1_000, 'total_price' => 3_000,
            ]);
        }
        // Un article déjà rendu sur la première ligne : il reste 2 à rendre.
        \App\Models\ProductReturn::create([
            'reseller_id' => $this->reseller->id, 'sale_id' => $this->sale->id,
            'sale_item_id' => $items[0]->id, 'product_id' => $items[0]->product_id,
            'user_id' => $this->cashier->id, 'shop_id' => $this->shop->id,
            'quantity' => 1, 'unit_price' => 1_000, 'total_value' => 1_000,
            'condition' => 'good', 'restock' => true,
        ]);

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $response = $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.create', $this->reseller));
        $queries = count(\Illuminate\Support\Facades\DB::getQueryLog());

        $response->assertOk();
        $response->assertSee('data-sale-item-id="' . $items[0]->id . '"', false);
        $this->assertMatchesRegularExpression(
            '/data-max-qty="2"\s+data-sale-id="\d+"\s+data-sale-item-id="' . $items[0]->id . '"/',
            $response->getContent()
        );
        $this->assertLessThan(30, $queries, "Requêtes : {$queries}");
    }

    public function test_reseller_page_lists_payments_of_all_shops_but_actions_only_for_own_shop(): void
    {
        $other = Shop::create(['name' => 'Boutique Cocody', 'code' => 'COC', 'is_active' => true]);
        $own   = $this->payCash(5_000);
        $elsewhere = \App\Models\ResellerPayment::create([
            'reseller_id' => $this->reseller->id, 'user_id' => $this->cashier->id, 'shop_id' => $other->id,
            'amount' => 3_000, 'cash_amount' => 3_000, 'return_amount' => 0, 'has_product_return' => false,
            'debt_before' => 15_000, 'debt_after' => 12_000, 'payment_method' => 'cash',
        ]);

        $response = $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.show', $this->reseller));

        $response->assertOk()
            ->assertSee('PAY-' . str_pad((string) $elsewhere->id, 5, '0', STR_PAD_LEFT))
            ->assertSee('Boutique Cocody')
            ->assertSee(route('cashier.reseller-payments.cancel-form', [$this->reseller, $own]), false)
            ->assertDontSee(route('cashier.reseller-payments.cancel-form', [$this->reseller, $elsewhere]), false)
            ->assertDontSee(route('cashier.reseller-payments.receipt', [$this->reseller, $elsewhere]), false);
    }

    public function test_return_is_credited_at_price_paid_after_invoice_discount(): void
    {
        // Produit à 6 000 F, remise de 500 F sur la facture : le revendeur a payé 5 500 F.
        $this->sale->update(['subtotal' => 6_000, 'discount_amount' => 500, 'total_amount' => 5_500, 'amount_due' => 5_500]);
        $this->reseller->update(['current_debt' => 5_500]);
        $product  = Product::factory()->create(['shop_id' => $this->shop->id]);
        $saleItem = SaleItem::create([
            'sale_id' => $this->sale->id, 'product_id' => $product->id,
            'quantity' => 1, 'unit_price' => 6_000, 'total_price' => 6_000,
        ]);

        $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.create', $this->reseller))
            ->assertOk()
            ->assertSee('data-unit-price="5500"', false);

        $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'returns' => [[
                'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 6_000,
                'condition' => 'good', 'sale_id' => $this->sale->id, 'sale_item_id' => $saleItem->id,
            ]],
        ])->assertSessionHas('success');

        $this->assertSame(0.0, (float) $this->reseller->fresh()->current_debt);
        $this->assertSame(5_500.0, (float) \App\Models\ProductReturn::first()->total_value);
    }

    public function test_debt_list_counts_all_resellers_today_cash_only_and_searches_phone(): void
    {
        // 25 revendeurs endettés (plus que la page de 20), en plus de celui du setUp.
        for ($i = 1; $i <= 25; $i++) {
            $r = Reseller::create(['company_name' => "Ets Dette $i", 'contact_name' => 'C', 'phone' => '0712' . sprintf('%06d', $i), 'credit_limit' => 100_000, 'current_debt' => 1_000, 'credit_allowed' => true]);
            Sale::create([
                'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'reseller_id' => $r->id, 'client_type' => 'reseller',
                'subtotal' => 1_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 1_000,
                'amount_paid' => 0, 'amount_given' => 0, 'amount_due' => 1_000, 'payment_status' => 'credit', 'payment_method' => 'cash',
            ]);
        }
        $pay = fn(float $amount, float $cash, float $returns, bool $cancelled) => \App\Models\ResellerPayment::create([
            'reseller_id' => $this->reseller->id, 'user_id' => $this->cashier->id, 'shop_id' => $this->shop->id,
            'amount' => $amount, 'cash_amount' => $cash, 'return_amount' => $returns, 'has_product_return' => $returns > 0,
            'debt_before' => 0, 'debt_after' => 0, 'payment_method' => 'cash', 'cancelled_at' => $cancelled ? now() : null,
        ]);
        $pay(5_000, 5_000, 0, false);
        $pay(3_000, 3_000, 0, true);      // annulé : ne compte pas
        $pay(4_000, 1_000, 3_000, false); // seul 1 000 d'argent reçu

        $html = $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<h4 class="mb-0">26</h4>\s*<small>Réparateurs avec créances#', $html);
        $this->assertMatchesRegularExpression('#<h4 class="mb-0">6 000 FCFA</h4>\s*<small>Paiements du jour#u', $html);

        $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.index', ['search' => '0712000007']))
            ->assertOk()->assertSee('Ets Dette 7')->assertDontSee('Ets Dette 8');
    }

    public function test_paying_a_chosen_invoice_from_debt_page_settles_that_invoice_and_cancel_restores_it(): void
    {
        // Le setUp a déjà une facture de 20 000 (la plus ancienne). On en ajoute une plus récente.
        $recent = Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'reseller_id' => $this->reseller->id, 'client_type' => 'reseller',
            'subtotal' => 8_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 8_000,
            'amount_paid' => 0, 'amount_given' => 0, 'amount_due' => 8_000, 'payment_status' => 'credit', 'payment_method' => 'cash',
        ]);
        $this->reseller->update(['current_debt' => 28_000]);
        $this->sale->forceFill(['created_at' => now()->subDays(5)])->save();

        // Bouton « Payer » de la facture récente, comme la fenêtre de l'écran Créances l'envoie.
        $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'sale_id' => $recent->id, 'cash_amount' => 8_000, 'payment_method_id' => $this->paymentMethod->id,
        ])->assertSessionHas('success');

        $this->assertSame(0.0, (float) $recent->fresh()->amount_due, 'La facture choisie doit être soldée.');
        $this->assertSame(20_000.0, (float) $this->sale->fresh()->amount_due, 'La plus ancienne ne doit pas bouger.');
        $this->assertSame(20_000.0, (float) $this->reseller->fresh()->current_debt);

        $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.show', $this->reseller))
            ->assertOk()->assertDontSee('data-sale-id="' . $recent->id . '"', false);

        // Annuler ce paiement remet la dette sur la même facture.
        $payment = \App\Models\ResellerPayment::latest('id')->first();
        $this->cancelAs($this->cashier, $this->reseller, $payment);
        $this->assertSame(8_000.0, (float) $recent->fresh()->amount_due);
        $this->assertSame(20_000.0, (float) $this->sale->fresh()->amount_due);
    }

    public function test_general_payment_never_keeps_an_invoice_it_did_not_pay(): void
    {
        // Paiement général (avec retour) : réparti sur les plus anciennes factures, donc sans facture attachée,
        // sinon son annulation remettrait la dette sur la mauvaise facture.
        $product  = Product::factory()->create(['shop_id' => $this->shop->id]);
        $saleItem = SaleItem::create(['sale_id' => $this->sale->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 2_000, 'total_price' => 2_000]);

        $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'sale_id' => $this->sale->id, 'cash_amount' => 1_000, 'payment_method_id' => $this->paymentMethod->id,
            'returns' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 2_000, 'condition' => 'good', 'sale_id' => $this->sale->id, 'sale_item_id' => $saleItem->id]],
        ])->assertSessionHas('success');

        $this->assertNull(\App\Models\ResellerPayment::latest('id')->first()->sale_id);
    }

    public function test_payment_that_cleared_all_debt_can_still_be_found_and_cancelled(): void
    {
        // Paiement par erreur qui solde toute la dette : le revendeur ne doit plus rien.
        $this->actingAs($this->cashier)->post(route('cashier.reseller-payments.store', $this->reseller), [
            'cash_amount' => 20_000, 'payment_method_id' => $this->paymentMethod->id,
        ])->assertSessionHas('success');
        $this->assertSame(0.0, (float) $this->reseller->fresh()->current_debt);
        $payment = \App\Models\ResellerPayment::latest('id')->first();

        // La recherche de l'écran Créances le retrouve quand même, avec le lien vers sa page.
        $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.index', ['search' => 'ACME']))
            ->assertOk()->assertSee(route('cashier.reseller-payments.show', $this->reseller), false);
        // La fiche revendeur mène aussi à ses paiements.
        $this->actingAs($this->cashier)->get(route('cashier.resellers.show', $this->reseller))
            ->assertOk()->assertSee(route('cashier.reseller-payments.show', $this->reseller), false);
        // Sa page propose l'annulation, et l'annulation rétablit la dette.
        $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.show', $this->reseller))
            ->assertOk()->assertSee(route('cashier.reseller-payments.cancel-form', [$this->reseller, $payment]), false);
        $this->cancelAs($this->cashier, $this->reseller, $payment)->assertSessionHas('success');
        $this->assertSame(20_000.0, (float) $this->reseller->fresh()->current_debt);
    }
}
