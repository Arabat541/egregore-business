<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Reseller;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\View;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ResellerDebtsPdfTest extends TestCase
{
    private Shop $shop1;
    private Shop $shop2;
    private User $admin;
    private User $cashier;
    private Reseller $bamba;
    private Reseller $koffi;
    private Reseller $soldé;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop1   = Shop::create(['name' => 'Boutique Plateau', 'code' => 'PLT', 'is_active' => true]);
        $this->shop2   = Shop::create(['name' => 'Boutique Cocody', 'code' => 'COC', 'is_active' => true]);
        $this->admin   = User::factory()->create(['shop_id' => $this->shop1->id, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->cashier = User::factory()->create(['shop_id' => $this->shop1->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');

        $mk = fn(string $name, float $debt) => Reseller::create(['company_name' => $name, 'contact_name' => 'C', 'phone' => '07' . (++$this->n) . '0000000',
            'credit_limit' => 50_000, 'current_debt' => $debt, 'is_active' => true]);
        $this->bamba = $mk('Ets Bamba', 35_000);
        $this->koffi = $mk('Ets Koffi', 8_000);
        $this->soldé = $mk('Ets Soldé', 0);

        $this->creditSale($this->bamba, $this->shop1, 20_000, '2026-11-01 09:00:00');
        $this->creditSale($this->bamba, $this->shop1, 5_000, '2026-12-01 09:00:00');
        $this->creditSale($this->bamba, $this->shop2, 10_000, '2026-10-01 09:00:00');
        $this->creditSale($this->koffi, $this->shop2, 8_000, '2026-12-02 09:00:00');

        $pay = ResellerPayment::create(['reseller_id' => $this->bamba->id, 'user_id' => $this->cashier->id, 'shop_id' => $this->shop1->id,
            'amount' => 3_000, 'cash_amount' => 3_000, 'debt_before' => 38_000, 'debt_after' => 35_000, 'payment_method' => 'cash']);
        $pay->forceFill(['created_at' => '2026-12-05 10:00:00'])->save();
    }

    private function creditSale(Reseller $r, Shop $shop, float $due, string $date): void
    {
        $sale = Sale::withoutGlobalScopes()->create([
            'shop_id' => $shop->id, 'user_id' => $this->cashier->id, 'invoice_number' => 'FAC-D' . (++$this->n),
            'client_type' => 'reseller', 'reseller_id' => $r->id,
            'subtotal' => $due, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => $due,
            'amount_paid' => 0, 'amount_given' => 0, 'amount_due' => $due,
            'payment_status' => 'credit', 'payment_method' => 'credit',
        ]);
        $sale->forceFill(['created_at' => $date])->save();
    }

    private function capture(): \ArrayObject
    {
        $data = new \ArrayObject();
        View::composer('resellers.debts-pdf', function ($v) use ($data) { $data->exchangeArray($v->getData()); });

        return $data;
    }

    public function test_admin_debts_pdf_follows_status_search_and_shop_filters(): void
    {
        $data = $this->capture();
        $filters = ['status' => 'with_debt', 'shop_id' => $this->shop1->id];

        $res = $this->actingAs($this->admin)->get(route('admin.resellers.debts-pdf', $filters))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));

        $rows = collect($data['rows']);
        $this->assertSame(['Ets Bamba'], $rows->pluck('company_name')->all(), 'Seul Bamba doit dans cette boutique');
        $this->assertEquals(25_000, $rows[0]->debt, 'Dette dans la boutique choisie, pas la dette totale');
        $this->assertSame('2026-11-01', $rows[0]->oldest_due_at->format('Y-m-d'));
        $this->assertSame('2026-12-05', $rows[0]->last_payment_at->format('Y-m-d'));

        // Sans boutique : dette totale, triée de la plus grosse à la plus petite.
        $this->actingAs($this->admin)->get(route('admin.resellers.debts-pdf', ['status' => 'with_debt']))->assertOk();
        $rows = collect($data['rows']);
        $this->assertSame(['Ets Bamba', 'Ets Koffi'], $rows->pluck('company_name')->all());
        $this->assertEquals(35_000, $rows[0]->debt);

        // L'écran filtre aussi par boutique et transmet tous les filtres au PDF.
        $this->actingAs($this->admin)->get(route('admin.resellers.index', $filters))->assertOk()
            ->assertSee('Ets Bamba')->assertDontSee('Ets Koffi')
            ->assertSee(route('admin.resellers.debts-pdf', $filters));
    }

    public function test_cashier_debts_pdf_lists_what_is_owed_to_her_shop(): void
    {
        $data = $this->capture();

        $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.debts-pdf'))->assertOk();
        $rows = collect($data['rows']);
        $this->assertSame(['Ets Bamba'], $rows->pluck('company_name')->all());
        $this->assertEquals(25_000, $rows[0]->debt);

        // Avec une recherche : comme l'écran, aussi les revendeurs qui ne doivent plus rien.
        $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.debts-pdf', ['search' => 'Soldé']))->assertOk();
        $this->assertSame(['Ets Soldé'], collect($data['rows'])->pluck('company_name')->all());

        $this->actingAs($this->cashier)->get(route('cashier.reseller-payments.index', ['search' => 'Soldé']))->assertOk()
            ->assertSee(route('cashier.reseller-payments.debts-pdf', ['search' => 'Soldé']));
    }

    public function test_over_limit_filter_keeps_resellers_whose_debt_exceeds_their_credit_limit(): void
    {
        Reseller::create(['company_name' => 'Ets Dépassé', 'contact_name' => 'C', 'phone' => '0799999999',
            'credit_limit' => 10_000, 'current_debt' => 12_500, 'is_active' => true]);
        Reseller::create(['company_name' => 'Ets Sans Plafond', 'contact_name' => 'C', 'phone' => '0788888888',
            'credit_limit' => 0, 'current_debt' => 4_000, 'is_active' => true]);

        $this->actingAs($this->admin)->get(route('admin.resellers.index', ['status' => 'over_limit']))->assertOk()
            ->assertSee('Ets Dépassé')->assertDontSee('Ets Bamba')->assertDontSee('Ets Sans Plafond')
            ->assertSee('<option value="over_limit" selected', false);

        $data = $this->capture();
        $this->actingAs($this->admin)->get(route('admin.resellers.debts-pdf', ['status' => 'over_limit']))->assertOk();
        $this->assertSame(['Ets Dépassé'], collect($data['rows'])->pluck('company_name')->all());
        $this->assertTrue(collect($data['rows'])->first()->over_limit);
    }
}
