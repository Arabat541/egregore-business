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
    private User $admin;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
    }

    public function test_sends_one_summary_per_shop_instead_of_one_per_product(): void
    {
        // Créés sans événements : seule la commande planifiée doit notifier ici.
        Product::withoutEvents(function () {
            Product::factory()->count(3)->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0, 'is_active' => true]);
            Product::factory()->count(2)->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 1, 'stock_alert_threshold' => 5, 'is_active' => true]);
        });

        $this->artisan('app:check-low-stock')->assertSuccessful();

        $notifications = Notification::where('user_id', $this->admin->id)->get();
        $this->assertCount(1, $notifications);
        $this->assertStringContainsString('3 produit(s) épuisé(s)', $notifications->first()->message);
        $this->assertStringContainsString('2 produit(s) en stock bas', $notifications->first()->message);
        $this->assertStringContainsString('Boutique', $notifications->first()->title);
    }

    public function test_second_run_the_same_day_sends_nothing(): void
    {
        Product::withoutEvents(fn () => Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 0, 'is_active' => true]));

        $this->artisan('app:check-low-stock')->assertSuccessful();
        $this->artisan('app:check-low-stock')->assertSuccessful();

        $this->assertSame(1, Notification::where('user_id', $this->admin->id)->count());
    }

    public function test_uses_each_products_own_alert_threshold(): void
    {
        Product::withoutEvents(function () {
            Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10, 'stock_alert_threshold' => 20, 'is_active' => true]);
            Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 3, 'stock_alert_threshold' => 2, 'is_active' => true]);
        });

        $this->artisan('app:check-low-stock')->assertSuccessful();

        // 10 ≤ 20 : bas pour le premier ; 3 > 2 : pas bas pour le second.
        $this->assertStringContainsString('1 produit(s) en stock bas', Notification::firstOrFail()->message);
    }

    public function test_shop_without_alert_sends_nothing(): void
    {
        Product::withoutEvents(fn () => Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 50, 'stock_alert_threshold' => 5, 'is_active' => true]));

        $this->artisan('app:check-low-stock')->assertSuccessful();

        $this->assertSame(0, Notification::count());
    }
}
