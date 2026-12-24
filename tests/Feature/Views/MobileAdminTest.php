<?php

declare(strict_types=1);

namespace Tests\Feature\Views;

use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Écrans de l'administrateur au téléphone (étape 4) : filtres repliés, raccourcis de période visibles. */
final class MobileAdminTest extends TestCase
{
    private const FILTERED_VIEWS = [
        'admin/reports/sales', 'admin/reports/financial', 'admin/reports/repairs', 'admin/reports/sav',
        'admin/reports/customers', 'admin/reports/stock', 'admin/reports/stock-evolution',
        'admin/products/index', 'admin/products/low-stock', 'admin/stock-movements/index',
    ];

    private const SHORTCUT_VIEWS = [
        'admin/reports/sales', 'admin/reports/financial', 'admin/reports/repairs', 'admin/reports/sav', 'admin/reports/customers',
    ];

    public function test_admin_filters_collapse_and_keep_shortcuts(): void
    {
        foreach (self::FILTERED_VIEWS as $view) {
            $source = (string) file_get_contents(resource_path("views/{$view}.blade.php"));
            $this->assertStringContainsString('data-mobile-filters', $source, "Filtres non repliables : {$view}");
            if (in_array($view, self::SHORTCUT_VIEWS, true)) {
                $this->assertStringContainsString('data-mobile-keep', $source, "Raccourcis de période cachés : {$view}");
            }
        }
    }

    /** Étape 5 : écrans restants — filtres repliés, et plus de débordement en largeur (mesuré à 390 px). */
    public function test_remaining_screens_collapse_filters_and_do_not_overflow(): void
    {
        foreach (['sav/index', 'admin/cash-registers/index', 'admin/expenses/index', 'cashier/repairs/index', 'admin/suppliers/orders',
                  'admin/stock-transfers/index', 'admin/online-orders/index', 'admin/inventory/index', 'admin/users/index',
                  'admin/suppliers/index', 'admin/stock-movements/product-history', 'admin/security/login-history',
                  'admin/security/alerts', 'admin/resellers/statement', 'admin/expenses/dashboard', 'admin/customers/statement'] as $view) {
            $this->assertStringContainsString('data-mobile-filters', (string) file_get_contents(resource_path("views/{$view}.blade.php")), "Filtres non repliables : {$view}");
        }
        // Rangées trop larges pour 390 px : elles passent à la ligne au téléphone seulement.
        foreach (['admin/reports/financial', 'admin/suppliers/low-stock'] as $view) {
            $this->assertStringContainsString('flex-wrap flex-md-nowrap', (string) file_get_contents(resource_path("views/{$view}.blade.php")), "Débordement : {$view}");
        }
    }

    public function test_admin_dashboard_and_reports_render(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $shop  = Shop::create(['name' => 'Boutique A', 'code' => 'SHA', 'is_active' => true]);
        $admin = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $admin->assignRole('admin');

        foreach (['admin.dashboard', 'admin.reports.sales', 'admin.reports.financial', 'admin.reports.repairs', 'admin.reports.sav',
                  'admin.reports.customers', 'admin.reports.stock', 'admin.reports.stock-evolution', 'admin.products.index',
                  'admin.products.low-stock', 'admin.stock-movements.index'] as $route) {
            $this->actingAs($admin)->get(route($route))->assertOk();
        }
    }
}
