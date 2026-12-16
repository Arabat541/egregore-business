<?php

declare(strict_types=1);

namespace Tests\Feature\Views;

use App\Models\CashRegister;
use App\Models\Reseller;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Une caissière peut créer un revendeur : son nom ne doit jamais être inséré tel
 * quel dans une page (sinon script exécuté chez l'admin, page de fusion).
 */
final class ResellerNameEscapingTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        return [
            'fusion (admin)'           => ['admin/resellers/merge.blade.php'],
            'vente en attente (caisse)' => ['cashier/pending-sales/create.blade.php'],
            'ajustement de stock'       => ['admin/stock-movements/adjustment.blade.php'],
            'création de réparation'    => ['cashier/repairs/create.blade.php'],
        ];
    }

    #[DataProvider('pages')]
    public function test_names_are_escaped_before_being_inserted(string $view): void
    {
        $source = (string) file_get_contents(resource_path("views/{$view}"));

        $this->assertStringContainsString('function esc(value)', $source);
        $this->assertDoesNotMatchRegularExpression('/\$\{(r|p|part|reseller)\.(name|phone|sku|category)\}/', $source, 'Nom inséré sans esc()');
        $this->assertDoesNotMatchRegularExpression('/onclick="[^"]*\$\{[^}]*name/', $source, 'Nom placé dans un onclick');
    }
    public function test_both_pages_still_render_with_a_booby_trapped_name(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $shop    = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $admin   = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');
        $cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $cashier->assignRole('caissiere');
        CashRegister::create([
            'shop_id' => $shop->id, 'user_id' => $cashier->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);
        Reseller::create([
            'company_name' => '<img src=x onerror=alert(1)>', 'contact_name' => 'X', 'phone' => '0700000000', 'is_active' => true,
        ]);

        $this->actingAs($admin)->get(route('admin.resellers.merge'))->assertOk()->assertDontSee('<img src=x', false);
        $this->actingAs($cashier)->get(route('cashier.pending-sales.create'))->assertOk()->assertDontSee('<img src=x', false);
    }
}
