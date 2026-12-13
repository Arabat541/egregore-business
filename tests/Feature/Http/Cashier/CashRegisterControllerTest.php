<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CashRegisterControllerTest extends TestCase
{
    private Shop $shop;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop    = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('cashier.cash-register.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_open_creates_register_with_opening_balance(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.cash-register.open'), [
            'opening_balance' => 50_000,
        ]);

        $response->assertRedirect(route('cashier.cash-register.index'));
        $response->assertSessionHas('success');

        $register = CashRegister::where('user_id', $this->cashier->id)->first();
        $this->assertNotNull($register);
        $this->assertSame('open', $register->status);
        $this->assertSame(50_000.0, (float) $register->opening_balance);
    }

    public function test_open_twice_shows_error_without_creating_second_register(): void
    {
        $this->actingAs($this->cashier)->post(route('cashier.cash-register.open'), ['opening_balance' => 10_000]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.cash-register.open'), ['opening_balance' => 20_000]);

        $response->assertSessionHas('error');
        $this->assertSame(1, CashRegister::where('user_id', $this->cashier->id)->count());
    }

    public function test_open_after_already_closed_today_is_rejected(): void
    {
        $register = CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->cashier->id,
            'date'            => today(),
            'opening_balance' => 10_000,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);
        $register->close(10_000);

        $response = $this->actingAs($this->cashier)->post(route('cashier.cash-register.open'), ['opening_balance' => 5_000]);

        $response->assertSessionHas('error');
        $this->assertSame(1, CashRegister::where('user_id', $this->cashier->id)->count());
    }

    public function test_close_computes_expected_balance_and_difference(): void
    {
        $register = CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->cashier->id,
            'date'            => today(),
            'opening_balance' => 10_000,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);
        $register->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_SALE, 5_000, 'cash');

        $response = $this->actingAs($this->cashier)->post(route('cashier.cash-register.close'), [
            'closing_balance' => 14_000,
        ]);

        $response->assertRedirect(route('cashier.cash-register.index'));
        $fresh = $register->fresh();
        $this->assertSame('closed', $fresh->status);
        $this->assertSame(15_000.0, (float) $fresh->expected_balance);
        $this->assertSame(-1_000.0, (float) $fresh->difference);
    }

    public function test_close_expects_opening_plus_cash_plus_mobile_money(): void
    {
        $register = CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today(),
            'opening_balance' => 10_000, 'status' => 'open', 'opened_at' => now(),
        ]);
        $register->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_SALE, 5_000, 'cash');
        $register->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_SALE, 20_000, 'mobile_money');
        $register->addTransaction(CashTransaction::TYPE_EXPENSE, CashTransaction::CATEGORY_EXPENSE, 2_000, 'mobile_money');

        $this->actingAs($this->cashier)->get(route('cashier.cash-register.close-form'))
            ->assertOk()
            ->assertSee('33 000 FCFA', false);

        $this->actingAs($this->cashier)->post(route('cashier.cash-register.close'), ['closing_balance' => 33_000]);

        $fresh = $register->fresh();
        $this->assertSame(33_000.0, (float) $fresh->expected_balance); // 10 000 + 5 000 + 20 000 − 2 000
        $this->assertSame(0.0, (float) $fresh->difference);
    }

    public function test_close_without_open_register_shows_error(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.cash-register.close'), [
            'closing_balance' => 1_000,
        ]);

        $response->assertSessionHas('error');
    }

    private function openRegisterForCashier(): CashRegister
    {
        return CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->cashier->id,
            'date'            => today(),
            'opening_balance' => 0,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);
    }

    public function test_cash_in_and_cash_out_use_consistent_adjustment_category(): void
    {
        $this->openRegisterForCashier();

        $this->actingAs($this->cashier)->post(route('cashier.cash-register.cash-in'), ['amount' => 3_000]);
        $this->actingAs($this->cashier)->post(route('cashier.cash-register.cash-out'), [
            'amount'      => 1_000,
            'description' => 'Retrait test',
        ]);

        $in = CashTransaction::where('type', CashTransaction::TYPE_INCOME)
            ->where('category', CashTransaction::CATEGORY_ADJUSTMENT)->first();
        $out = CashTransaction::where('type', CashTransaction::TYPE_EXPENSE)
            ->where('category', CashTransaction::CATEGORY_ADJUSTMENT)->first();

        $this->assertNotNull($in);
        $this->assertNotNull($out);
        $this->assertSame(3_000.0, (float) $in->amount);
        $this->assertSame(1_000.0, (float) $out->amount);
        // Régression : cashIn/cashOut doivent attribuer la transaction à l'auteur
        // réel de l'action, pas uniquement au titulaire de la caisse.
        $this->assertSame($this->cashier->id, $in->user_id);
        $this->assertSame($this->cashier->id, $out->user_id);
    }

    public function test_admin_cannot_access_cashier_only_routes(): void
    {
        // Les routes /caisse/* exigent le rôle caissiere (middleware role:caissiere) :
        // un admin est bloqué avant même le middleware cash.open.
        $this->openRegisterForCashier();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $response = $this->actingAs($admin)->post(route('cashier.cash-register.cash-in'), ['amount' => 7_000]);

        $response->assertForbidden();
        $this->assertSame(0, CashTransaction::where('category', CashTransaction::CATEGORY_ADJUSTMENT)->count());
    }

    private function openRegister(): CashRegister
    {
        return CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today(),
            'opening_balance' => 10_000, 'status' => 'open', 'opened_at' => now(),
        ]);
    }

    public function test_index_shows_outflows_as_outflows(): void
    {
        $register = $this->openRegister();
        $register->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_SALE, 5_000, 'mobile_money', null, 'Vente VNT-1');
        $register->addTransaction(CashTransaction::TYPE_EXPENSE, CashTransaction::CATEGORY_EXPENSE, 2_000, 'cash', null, 'Ampoules');

        $html = $this->actingAs($this->cashier)->get(route('cashier.cash-register.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('>expense<', $html);
        $this->assertStringNotContainsString('>income<', $html);
        $this->assertMatchesRegularExpression('#bg-danger">Sortie</span>#', $html);
        $this->assertMatchesRegularExpression('#bg-success">Entrée</span>#', $html);
        $this->assertStringContainsString('- 2 000', $html);
        $this->assertStringContainsString('Mobile Money', $html);
    }

    public function test_index_sends_closing_to_full_close_page(): void
    {
        $this->openRegister();

        $html = $this->actingAs($this->cashier)->get(route('cashier.cash-register.index'))->assertOk()->getContent();

        // Une seule façon de clôturer : la page qui détaille espèces + Mobile Money et demande confirmation.
        $this->assertStringNotContainsString('action="' . route('cashier.cash-register.close') . '"', $html);
        $this->assertStringContainsString('href="' . route('cashier.cash-register.close-form') . '"', $html);
    }

    public function test_history_shows_expected_balance_and_difference(): void
    {
        CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today()->subDay(),
            'opening_balance' => 0, 'status' => 'closed', 'opened_at' => now()->subDay(), 'closed_at' => now()->subDay(),
            'expected_balance' => 25_000, 'closing_balance' => 0, 'difference' => -25_000,
        ]);

        $this->actingAs($this->cashier)->get(route('cashier.cash-register.index'))
            ->assertOk()
            ->assertSee('Écart')
            ->assertSee('25 000')
            ->assertSee('-25 000');
    }

    public function test_cash_in_out_and_open_forms_block_double_submit(): void
    {
        $this->actingAs($this->cashier)->get(route('cashier.cash-register.open-form'))
            ->assertOk()->assertSee('js-once', false)->assertSee('dataset.sent', false);

        $this->openRegisterForCashier();
        $page = $this->actingAs($this->cashier)->get(route('cashier.cash-register.index'))->assertOk();
        $this->assertSame(2, substr_count($page->getContent(), 'class="js-once"'));
        $page->assertSee('dataset.sent', false);
    }

    public function test_cash_out_above_cash_in_drawer_is_refused(): void
    {
        $register = $this->openRegisterForCashier();
        $register->update(['opening_balance' => 2_000]);
        $register->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_SALE, 40_000, 'mobile_money');

        $this->actingAs($this->cashier)->post(route('cashier.cash-register.cash-out'), [
            'amount' => 5_000, 'description' => 'Trop',
        ])->assertSessionHas('error', fn ($m) => str_contains($m, '2 000'));

        $this->assertSame(0, CashTransaction::where('type', CashTransaction::TYPE_EXPENSE)->count());

        $this->actingAs($this->cashier)->post(route('cashier.cash-register.cash-out'), [
            'amount' => 2_000, 'description' => 'Tout le tiroir',
        ])->assertSessionHas('success');
    }

    public function test_register_left_open_since_an_earlier_day_is_flagged(): void
    {
        $register = $this->openRegisterForCashier();
        $register->forceFill(['date' => today()->subDays(5), 'opened_at' => now()->subDays(5)])->save();

        $this->actingAs($this->cashier)->get(route('cashier.cash-register.index'))
            ->assertOk()
            ->assertSee('Caisse ouverte depuis le ' . now()->subDays(5)->format('d/m/Y') . ' (5 jours)');
    }

    public function test_history_is_shown_while_register_is_open(): void
    {
        CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today()->subDays(2),
            'opening_balance' => 0, 'status' => 'closed', 'opened_at' => now()->subDays(2), 'closed_at' => now()->subDays(2),
            'expected_balance' => 7_000, 'closing_balance' => 6_500, 'difference' => -500,
        ]);
        $this->openRegisterForCashier();

        $this->actingAs($this->cashier)->get(route('cashier.cash-register.index'))
            ->assertOk()
            ->assertSee('Historique')
            ->assertSee('-500');
    }

    public function test_open_page_date_is_in_french(): void
    {
        $this->actingAs($this->cashier)->get(route('cashier.cash-register.open-form'))
            ->assertOk()
            ->assertSee(now()->locale('fr')->translatedFormat('l d F Y'))
            ->assertDontSee(now()->format('l d F Y'));
    }

    public function test_index_shows_cash_part_of_expected_balance(): void
    {
        $register = $this->openRegisterForCashier();
        $register->update(['opening_balance' => 1_500]);
        $register->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_SALE, 40_000, 'mobile_money');

        $this->actingAs($this->cashier)->get(route('cashier.cash-register.index'))
            ->assertOk()
            ->assertSee('dont espèces : 1 500 FCFA');
    }
}
