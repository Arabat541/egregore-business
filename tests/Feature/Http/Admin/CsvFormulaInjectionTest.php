<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\LoginAttempt;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Un texte saisi qui commence par = + - @ est exécuté comme formule à l'ouverture
 * du CSV dans Excel. Le navigateur d'une tentative de connexion est choisi par
 * n'importe qui sur Internet : il doit sortir comme simple texte.
 */
final class CsvFormulaInjectionTest extends TestCase
{
    public function test_login_history_export_neutralises_formulas_but_keeps_numbers(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');

        LoginAttempt::create([
            'email'          => 'pirate@example.com',
            'ip_address'     => '10.0.0.1',
            'user_agent'     => '=HYPERLINK("http://evil.test","clic")',
            'successful'     => false,
            'failure_reason' => '-500',
        ]);

        $csv = $this->actingAs($admin)
            ->get(route('admin.security.export-login-history'))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(';"=HYPERLINK', $csv);
        $this->assertStringContainsString(';-500', $csv); // un nombre négatif reste un nombre
    }

    /** Un manque de caisse doit sortir comme un nombre utilisable dans Excel, pas « '-1 500 ». */
    public function test_cash_register_export_writes_amounts_as_plain_numbers(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');
        $shop = \App\Models\Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);

        $register = \App\Models\CashRegister::openRegister($cashier, 10_000);
        $register->close(8_500); // attendu 10 000, compté 8 500 : manque de 1 500

        $csv = $this->actingAs($admin)
            ->get(route('admin.cash-registers.export'))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString(';10000;8500;-1500;', $csv);
        $this->assertStringNotContainsString("'-1", $csv);
    }
}
