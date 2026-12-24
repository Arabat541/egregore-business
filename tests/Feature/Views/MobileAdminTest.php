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
