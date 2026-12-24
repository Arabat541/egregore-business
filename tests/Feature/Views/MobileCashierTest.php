<?php

declare(strict_types=1);

namespace Tests\Feature\Views;

use App\Models\CashRegister;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Écrans de la caissière au téléphone (étape 2) : barres d'action fixes, sections repliables, filtres repliés. */
final class MobileCashierTest extends TestCase
{
    private Shop $shop;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);
        $this->shop    = Shop::create(['name' => 'Boutique A', 'code' => 'SHA', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
    }

    private function openRegister(): void
    {
        CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);
    }

    public function test_sale_create_has_mobile_action_bar(): void
    {
        $this->openRegister();

        $this->actingAs($this->cashier)->get(route('cashier.sales.create'))->assertOk()
            ->assertSee('mobile-action-bar', false)
            ->assertSee('form="saleForm"', false)
            ->assertSee('data-mirror="#totalAmount"', false)
            ->assertSee('data-mirror-disabled="#submitSale"', false)
            ->assertSee('sale-extra', false);
    }

    public function test_repair_create_has_collapsible_sections_and_action_bar(): void
    {
        $this->openRegister();

        $html = $this->actingAs($this->cashier)->get(route('cashier.repairs.create'))->assertOk()
            ->assertSee('form="repairForm"', false)
            ->assertSee('data-mirror-disabled="#repairSubmitBtn"', false)
            ->getContent();
        $this->assertSame(4, substr_count((string) $html, 'data-mobile-collapse'));
    }

    public function test_cash_register_amounts_and_dashboard_grid(): void
    {
        $this->actingAs($this->cashier)->get(route('cashier.cash-register.open-form'))->assertOk()
            ->assertSee('mobile-amount', false);

        $this->openRegister();
        $this->actingAs($this->cashier)->get(route('cashier.cash-register.close-form'))->assertOk()
            ->assertSee('mobile-amount', false);
        $this->actingAs($this->cashier)->get(route('cashier.dashboard'))->assertOk()
            ->assertSee('col-6 col-md-3', false);
    }

    /** Listes avec plusieurs filtres : repliés au téléphone. Clients et créances (une seule recherche) n'en ont pas besoin. */
    public function test_list_filters_collapse_on_phone(): void
    {
        foreach (['cashier/sales/index', 'cashier/pending-sales/index', 'cashier/expenses/index', 'cashier/stock-transfers/index', 'admin/resellers/index'] as $view) {
            $this->assertStringContainsString(
                'data-mobile-filters',
                (string) file_get_contents(resource_path("views/{$view}.blade.php")),
                "Filtres non repliables : {$view}"
            );
        }
    }
}
