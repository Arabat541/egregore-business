<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\Notification;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CheckLowStockCommandTest extends TestCase
{
    public function test_uses_each_products_own_alert_threshold(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');
        $shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);

        // Créés sans événements : seule la commande planifiée doit notifier ici.
        [$bigThreshold, $smallThreshold] = Product::withoutEvents(fn() => [
            Product::factory()->create(['shop_id' => $shop->id, 'quantity_in_stock' => 10, 'stock_alert_threshold' => 20, 'is_active' => true]),
            Product::factory()->create(['shop_id' => $shop->id, 'quantity_in_stock' => 3, 'stock_alert_threshold' => 2, 'is_active' => true]),
        ]);

        $this->artisan('app:check-low-stock', ['--force' => true])->assertSuccessful();

        $alerted = Notification::where('type', Notification::TYPE_STOCK_LOW)->pluck('notifiable_id')->all();
        $this->assertContains($bigThreshold->id, $alerted);      // 10 ≤ 20 : bas pour ce produit
        $this->assertNotContains($smallThreshold->id, $alerted); // 3 > 2 : pas bas
    }
}
