<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CleanupCommandTest extends TestCase
{
    public function test_cleanup_never_erases_old_deleted_products_or_their_stock_history(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $shop    = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $user    = User::factory()->create(['shop_id' => $shop->id]);
        $product = Product::factory()->create(['shop_id' => $shop->id, 'quantity_in_stock' => 5]);
        StockMovement::create([
            'shop_id' => $shop->id, 'product_id' => $product->id, 'user_id' => $user->id,
            'type' => StockMovement::TYPE_ENTRY, 'quantity' => 5, 'quantity_before' => 0, 'quantity_after' => 5,
        ]);
        $product->delete();
        Product::withTrashed()->whereKey($product->id)->update(['deleted_at' => now()->subYears(3)]);

        $this->artisan('app:cleanup', ['--force' => true])->assertSuccessful();

        $this->assertNotNull(Product::withTrashed()->find($product->id));
        $this->assertSame(1, StockMovement::where('product_id', $product->id)->count());
    }

    public function test_maintenance_page_still_renders(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get(route('admin.maintenance.index'))
            ->assertOk()
            ->assertDontSee('soft-deleted');
    }
}
