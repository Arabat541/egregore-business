<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Services\ResellerPaymentService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Annuler un paiement de créance « général » (sans facture choisie) défait exactement
 * ce qu'il avait soldé : jamais une facture payée au comptoir, jamais une autre boutique.
 */
final class ResellerPaymentCancelTest extends TestCase
{
    private ResellerPaymentService $service;
    private Shop $shop;
    private Shop $otherShop;
    private User $cashier;
    private CashRegister $register;
    private PaymentMethod $cash;
    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $this->service   = app(ResellerPaymentService::class);
        $this->shop      = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $this->otherShop = Shop::create(['name' => 'Autre', 'code' => 'B2', 'is_active' => true]);
        $this->cashier   = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
        $this->register = CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today(),
            'opening_balance' => 100_000, 'status' => 'open', 'opened_at' => now(),
        ]);
        $this->cash     = PaymentMethod::create(['name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true]);
        $this->reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 500_000, 'current_debt' => 5_000, 'credit_allowed' => true,
        ]);
    }

    private function sale(int $shopId, float $total, float $paid, int $daysAgo, string $number): Sale
    {
        $sale = Sale::withoutEvents(fn () => Sale::withoutGlobalScopes()->create([
            'invoice_number' => $number, 'shop_id' => $shopId, 'user_id' => $this->cashier->id,
            'reseller_id' => $this->reseller->id, 'client_type' => 'reseller',
            'subtotal' => $total, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => $total,
            'amount_paid' => $paid, 'amount_given' => $paid, 'amount_due' => $total - $paid,
            'payment_status' => $total - $paid > 0 ? 'credit' : 'paid', 'payment_method' => 'cash',
        ]));
        $sale->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();

        return $sale;
    }

    /** Facture A à crédit (ancienne), facture B payée entièrement au comptoir (plus récente). */
    private function scenario(): array
    {
        $a = $this->sale($this->shop->id, 5_000, 0, 3, 'A-CREDIT');
        $b = $this->sale($this->shop->id, 10_000, 10_000, 2, 'B-COMPTOIR');
        CashTransaction::create([
            'cash_register_id' => $this->register->id, 'user_id' => $this->cashier->id, 'shop_id' => $this->shop->id,
            'type' => 'income', 'category' => 'sale', 'amount' => 10_000, 'payment_method' => 'cash',
            'transactionable_type' => Sale::class, 'transactionable_id' => $b->id, 'description' => 'Vente comptoir',
        ]);

        $payment = $this->service->processPayment(
            $this->reseller, ['cash_amount' => 5_000], $this->cash, $this->register, $this->cashier->id, $this->shop->id
        );
        $this->assertSame(0.0, (float) $a->fresh()->amount_due);

        return [$a, $b, $payment];
    }

    public function test_cancel_reopens_exactly_the_invoice_the_payment_settled(): void
    {
        [$a, $b, $payment] = $this->scenario();

        $this->service->cancelPayment($payment, 'Erreur de saisie', $this->cashier->id);

        $this->assertSame(5_000.0, (float) $a->fresh()->amount_due);
        $this->assertSame('credit', $a->fresh()->payment_status);
        $this->assertSame(0.0, (float) $b->fresh()->amount_due);
        $this->assertSame('paid', $b->fresh()->payment_status);
        $this->assertSame(5_000.0, (float) $this->reseller->fresh()->current_debt);
    }

    /** Ancien paiement (sans détail des factures soldées) : la part payée au comptoir et les autres boutiques ne bougent pas. */
    public function test_cancel_of_an_old_payment_never_touches_counter_payments_or_other_shops(): void
    {
        [$a, $b, $payment] = $this->scenario();
        $c = $this->sale($this->otherShop->id, 3_000, 3_000, 1, 'C-AUTRE-BOUTIQUE');
        \Illuminate\Support\Facades\DB::table('reseller_payments')->where('id', $payment->id)->update(['allocations' => null]);

        $this->service->cancelPayment($payment->fresh(), 'Erreur de saisie', $this->cashier->id);

        $this->assertSame(5_000.0, (float) $a->fresh()->amount_due);
        $this->assertSame(0.0, (float) $b->fresh()->amount_due);
        $this->assertSame(0.0, (float) $c->fresh()->amount_due);
    }

    /** La fiche du réparateur montre tout l'historique des paiements, page par page. */
    public function test_reseller_page_lists_all_payments_with_pages(): void
    {
        $this->sale($this->shop->id, 100_000, 0, 30, 'GROSSE-FACTURE');
        $this->reseller->update(['current_debt' => 105_000]);
        for ($i = 0; $i < 25; $i++) {
            ResellerPayment::create([
                'reseller_id' => $this->reseller->id, 'user_id' => $this->cashier->id, 'shop_id' => $this->shop->id,
                'amount' => 1_000, 'cash_amount' => 1_000, 'return_amount' => 0, 'has_product_return' => false,
                'debt_before' => 0, 'debt_after' => 0, 'payment_method' => 'cash',
            ]);
        }

        $first = $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.show', $this->reseller))->assertOk();
        $this->assertSame(25, $first->viewData('payments')->total());

        $second = $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.show', [$this->reseller, 'page' => 2]))->assertOk();
        $this->assertGreaterThan(0, $second->viewData('payments')->count());
    }
}
