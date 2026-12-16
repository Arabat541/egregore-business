<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CashRegisterControllerTest extends TestCase
{
    private User $admin;
    private CashRegister $register;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $shop        = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);

        // Fond 10 000 + 5 000 espèces + 20 000 Mobile Money = 35 000 attendus en caisse.
        $this->register = CashRegister::create([
            'shop_id' => $shop->id, 'user_id' => $cashier->id, 'date' => today(),
            'opening_balance' => 10_000, 'status' => 'open', 'opened_at' => now(),
        ]);
        $this->register->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_SALE, 5_000, 'cash');
        $this->register->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_SALE, 20_000, 'mobile_money');
    }

    public function test_force_close_uses_the_same_rule_as_the_cashier(): void
    {
        $this->actingAs($this->admin)->post(route('admin.cash-registers.force-close', $this->register), [
            'closing_balance' => 35_000,
        ])->assertSessionHas('success');

        $fresh = $this->register->fresh();
        $this->assertSame('closed', $fresh->status);
        $this->assertSame(35_000.0, (float) $fresh->expected_balance);
        $this->assertSame(0.0, (float) $fresh->difference);
        $this->assertStringContainsString('[Fermée par admin]', $fresh->closing_notes);
    }

    public function test_force_close_form_shows_detail_and_prefills_expected_total(): void
    {
        $this->actingAs($this->admin)->get(route('admin.cash-registers.index'))
            ->assertOk()
            ->assertSee('Espèces (entrées − sorties) : 5 000 F', false)
            ->assertSee('Mobile Money (entrées − sorties) : 20 000 F', false)
            ->assertSee('value="35000"', false);
    }

    public function test_index_offers_force_close_only_on_open_registers(): void
    {
        $old = CashRegister::create([
            'shop_id' => $this->register->shop_id, 'user_id' => $this->register->user_id, 'date' => today()->subDays(3),
            'opening_balance' => 0, 'status' => 'closed', 'opened_at' => now()->subDays(3), 'closed_at' => now()->subDays(3),
            'expected_balance' => 0, 'closing_balance' => 0, 'difference' => 0,
        ]);

        $html = $this->actingAs($this->admin)->get(route('admin.cash-registers.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-bs-target="#forceCloseModal' . $this->register->id . '"', $html);
        $this->assertStringNotContainsString('data-bs-target="#forceCloseModal' . $old->id . '"', $html);
    }

    public function test_show_labels_every_transaction_category_in_french(): void
    {
        $this->register->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_DEBT_PAYMENT, 3_000, 'cash');
        $this->register->addTransaction(CashTransaction::TYPE_EXPENSE, CashTransaction::CATEGORY_ADJUSTMENT, 1_000, 'cash');
        $this->register->addTransaction(CashTransaction::TYPE_EXPENSE, CashTransaction::CATEGORY_SAV_REFUND, 500, 'cash');

        $html = $this->actingAs($this->admin)->get(route('admin.cash-registers.show', $this->register))->assertOk()->getContent();

        $this->assertStringContainsString('Paiement créance', $html);
        $this->assertStringContainsString('Ajustement', $html);
        $this->assertStringContainsString('Remboursement SAV', $html);
        $this->assertDoesNotMatchRegularExpression('/>\s*(debt_payment|adjustment|sav_refund)\s*</', $html);
    }

    public function test_wave_payments_are_labelled(): void
    {
        $tx = new CashTransaction(['payment_method' => 'wave']);

        $this->assertSame('Wave', $tx->payment_method_label);
    }

    public function test_csv_has_shop_and_expected_balance_of_open_register(): void
    {
        $csv = $this->actingAs($this->admin)->get(route('admin.cash-registers.export'))->streamedContent();

        $this->assertStringContainsString('Boutique', $csv);
        $this->assertStringContainsString('"Boutique Test"', $csv);
        // Caisse ouverte : solde attendu en cours (35 000), pas 0 ; ni solde de fermeture ni écart.
        $this->assertMatchesRegularExpression('/;10000;35000;;;Ouverte;/', $csv);
    }
    public function test_gap_filter_keeps_only_closed_registers_with_a_difference_on_screen_pdf_and_csv(): void
    {
        $base = [
            'shop_id' => $this->register->shop_id, 'user_id' => $this->register->user_id,
            'opening_balance' => 0, 'status' => 'closed', 'opened_at' => now(), 'closed_at' => now(),
        ];
        $balanced = CashRegister::create($base + ['date' => today()->subDays(1), 'expected_balance' => 7_000, 'closing_balance' => 7_000, 'difference' => 0]);
        $short    = CashRegister::create($base + ['date' => today()->subDays(2), 'expected_balance' => 8_000, 'closing_balance' => 6_765, 'difference' => -1_235]);
        $over     = CashRegister::create($base + ['date' => today()->subDays(3), 'expected_balance' => 9_000, 'closing_balance' => 9_432, 'difference' => 432]);

        $data = null;
        \Illuminate\Support\Facades\View::composer('admin.cash-registers.pdf', function ($v) use (&$data) { $data = $v->getData(); });

        $screen = $this->actingAs($this->admin)->get(route('admin.cash-registers.index', ['with_gap' => 1]))->assertOk();
        $ids = $screen->viewData('cashRegisters')->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$short->id, $over->id])->sort()->values()->all(), $ids);
        $this->assertSame(-803.0, $screen->viewData('stats')['total_difference']);

        $this->get(route('admin.cash-registers.export-pdf', ['with_gap' => 1]))->assertOk();
        $this->assertSame(collect([$short->id, $over->id])->sort()->values()->all(), $data['cashRegisters']->pluck('id')->sort()->values()->all());

        $csv = $this->get(route('admin.cash-registers.export', ['with_gap' => 1]))->streamedContent();
        $this->assertStringContainsString(';-1235;', $csv);
        $this->assertStringContainsString(';432;', $csv);
        $this->assertStringNotContainsString(';7000;', $csv);
        $this->assertStringNotContainsString('Ouverte', $csv);
    }
}
