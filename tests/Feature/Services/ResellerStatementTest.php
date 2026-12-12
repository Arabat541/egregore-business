<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\CashRegister;
use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Services\ResellerLoyaltyService;
use App\Services\ResellerPaymentService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Relevé revendeur : chaque règlement apparaît à la date où il a été fait. */
final class ResellerStatementTest extends TestCase
{
    private Reseller $reseller;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $shop        = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $cashier = User::factory()->create(['shop_id' => $shop->id]);
        $this->reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'J', 'phone' => '0700000000',
            'credit_limit' => 200_000, 'current_debt' => 40_000,
        ]);

        // 15 janvier : vente à crédit de 50 000, 10 000 versés à la vente.
        $this->travelTo('2026-01-15 10:00:00');
        Sale::create([
            'shop_id' => $shop->id, 'user_id' => $cashier->id, 'reseller_id' => $this->reseller->id,
            'client_type' => 'reseller', 'subtotal' => 50_000, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => 50_000, 'amount_paid' => 10_000, 'amount_given' => 10_000, 'amount_due' => 40_000,
            'payment_status' => 'credit', 'payment_method' => 'cash',
        ]);

        // 10 mars : règlement de 30 000.
        $this->travelTo('2026-03-10 10:00:00');
        $register = CashRegister::create([
            'shop_id' => $shop->id, 'user_id' => $cashier->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);
        $cash = PaymentMethod::create(['name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true]);
        app(ResellerPaymentService::class)->processPayment(
            $this->reseller->fresh(), ['cash_amount' => 30_000], $cash, $register, $cashier->id, $shop->id,
        );
        $this->travelBack();
    }

    public function test_january_statement_shows_only_the_deposit(): void
    {
        $st = app(ResellerLoyaltyService::class)->buildStatement($this->reseller, '2026-01-01', '2026-01-31');

        $this->assertSame(10_000.0, $st['summary']['total_payments']); // pas les 30 000 de mars
        $this->assertSame(40_000.0, $st['summary']['balance']);
    }

    public function test_march_statement_shows_the_march_payment_with_correct_opening(): void
    {
        $st = app(ResellerLoyaltyService::class)->buildStatement($this->reseller, '2026-03-01', '2026-03-31');

        $this->assertSame(40_000.0, $st['openingBalance']);            // dû au 1er mars
        $this->assertSame(30_000.0, $st['summary']['total_payments']); // le règlement de mars
        $this->assertSame(10_000.0, $st['summary']['balance']);        // = dette réelle
        $this->assertSame((float) $this->reseller->fresh()->current_debt, $st['summary']['balance']);

        $payment = $st['movements']->firstWhere('type', 'payment');
        $this->assertSame('2026-03-10', $payment['date']->format('Y-m-d'));
    }

    public function test_statement_page_and_pdf_render(): void
    {
        $period = ['start_date' => '2026-01-01', 'end_date' => '2026-03-31'];
        $this->actingAs($this->admin)->get(route('admin.resellers.statement', [$this->reseller] + $period))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.resellers.export-statement', [$this->reseller] + $period))->assertOk();
    }

    public function test_statement_page_lists_period_purchases_newest_first(): void
    {
        $shop    = Shop::first();
        $cashier = User::where('shop_id', $shop->id)->first();
        foreach (['2026-04-05 09:00:00' => 'FAC-AVRIL-05', '2026-04-20 16:00:00' => 'FAC-AVRIL-20', '2026-04-12 11:00:00' => 'FAC-AVRIL-12'] as $at => $number) {
            $this->travelTo($at);
            Sale::create([
                'shop_id' => $shop->id, 'user_id' => $cashier->id, 'reseller_id' => $this->reseller->id, 'invoice_number' => $number,
                'client_type' => 'reseller', 'subtotal' => 1_000, 'discount_amount' => 0, 'tax_amount' => 0,
                'total_amount' => 1_000, 'amount_paid' => 1_000, 'amount_given' => 1_000, 'amount_due' => 0,
                'payment_status' => 'paid', 'payment_method' => 'cash',
            ]);
        }
        $this->travelBack();

        $html = $this->actingAs($this->admin)
            ->get(route('admin.resellers.statement', [$this->reseller, 'start_date' => '2026-04-01', 'end_date' => '2026-04-30']))
            ->assertOk()->getContent();

        // Section « Achats de la période » : de la plus récente à la plus ancienne
        $section = substr($html, strpos($html, 'id="salesAccordion"'));
        $p20 = strpos($section, 'FAC-AVRIL-20');
        $p12 = strpos($section, 'FAC-AVRIL-12');
        $p05 = strpos($section, 'FAC-AVRIL-05');
        $this->assertNotFalse($p05);
        $this->assertTrue($p20 < $p12 && $p12 < $p05, 'Factures de la plus récente à la plus ancienne');

        // Le calcul du relevé reste chronologique (solde progressif)
        $st = app(ResellerLoyaltyService::class)->buildStatement($this->reseller, '2026-04-01', '2026-04-30');
        $this->assertSame(['FAC-AVRIL-05', 'FAC-AVRIL-12', 'FAC-AVRIL-20'], $st['sales']->pluck('invoice_number')->all());
    }
}
