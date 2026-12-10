<?php

declare(strict_types=1);

namespace Tests\Feature\Models;

use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ProductStockTest extends TestCase
{
    private Product $product;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']); // ProductObserver (alerte stock bas)

        $shop          = Shop::create(['name' => 'Boutique', 'code' => 'TST', 'is_active' => true]);
        $this->user    = User::factory()->create(['shop_id' => $shop->id]);
        $this->product = Product::factory()->create(['shop_id' => $shop->id, 'quantity_in_stock' => 1]);
    }

    public function test_two_cashiers_cannot_both_sell_the_last_item(): void
    {
        // Deux caisses ont chargé le produit au même moment : chacune voit 1 en stock.
        $cashierA = Product::find($this->product->id);
        $cashierB = Product::find($this->product->id);

        StockMovement::recordExit($cashierA, $this->user, 1);

        try {
            StockMovement::recordExit($cashierB, $this->user, 1);
            $this->fail('La seconde vente aurait dû être refusée.');
        } catch (InsufficientStockException) {
            // attendu
        }

        $this->assertSame(0, (int) $this->product->fresh()->quantity_in_stock);
        $this->assertSame(1, StockMovement::where('product_id', $this->product->id)->count());
    }

    public function test_selling_below_threshold_still_sends_low_stock_alert(): void
    {
        $admin = User::factory()->create(['shop_id' => $this->product->shop_id]);
        $admin->assignRole('admin');
        $this->product->update(['quantity_in_stock' => 6, 'stock_alert_threshold' => 5]);
        \App\Models\Notification::query()->delete();

        StockMovement::recordExit(Product::find($this->product->id), $this->user, 2);

        $this->assertTrue(
            \App\Models\Notification::where('notifiable_type', Product::class)
                ->where('notifiable_id', $this->product->id)
                ->where('type', \App\Models\Notification::TYPE_STOCK_LOW)
                ->exists()
        );
    }

    public function test_exit_records_real_before_and_after_quantities(): void
    {
        $this->product->update(['quantity_in_stock' => 5]);
        $stale = Product::find($this->product->id);
        Product::whereKey($this->product->id)->update(['quantity_in_stock' => 3]); // vendu ailleurs entre-temps

        $movement = StockMovement::recordExit($stale, $this->user, 2);

        $this->assertSame(3, (int) $movement->quantity_before);
        $this->assertSame(1, (int) $movement->quantity_after);
    }
}
