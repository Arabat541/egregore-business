<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\CashRegister;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Une sortie de caisse sans dépense approuvée doit être visible par l'admin. */
final class ManualCashOutReportTest extends TestCase
{
    public function test_cashier_cash_out_is_listed_in_financial_report(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $shop    = Shop::create(['name' => 'Boutique A', 'code' => 'BA', 'is_active' => true]);
        $cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true, 'name' => 'Awa']);
        $cashier->assignRole('caissiere');
        $admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');
        CashRegister::create([
            'shop_id' => $shop->id, 'user_id' => $cashier->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);

        $this->actingAs($cashier)->post(route('cashier.cash-register.cash-in'), ['amount' => 50_000]);
        $this->actingAs($cashier)->post(route('cashier.cash-register.cash-out'), [
            'amount' => 30_000, 'description' => 'Retrait pour dépôt banque',
        ])->assertSessionHas('success');

        $this->actingAs($admin)
            ->get(route('admin.reports.financial', ['start_date' => today()->toDateString(), 'end_date' => today()->toDateString()]))
            ->assertOk()
            ->assertSee('Sorties manuelles de caisse (1)')
            ->assertSee('Retrait pour dépôt banque')
            ->assertSee('Awa')
            ->assertSee('20 000 F'); // solde net = 50 000 − 30 000 (et non 80 000)
    }

    public function test_register_expense_shortcut_no_longer_exists(): void
    {
        $this->assertFalse(Route::has('cashier.cash-register.add-expense'));
    }
}
