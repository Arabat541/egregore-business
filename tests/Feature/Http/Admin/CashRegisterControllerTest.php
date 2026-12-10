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
}
