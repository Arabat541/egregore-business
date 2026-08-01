<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StockMovementControllerTest extends TestCase
{
    private Shop $shop;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->shop  = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    public function test_guest_cannot_access(): void
    {
        $response = $this->get(route('admin.stock-movements.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_add_adjustment_increases_stock(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 10]);

        $response = $this->actingAs($this->admin)->post(route('admin.stock-movements.adjustment.store'), [
            'shop_id'         => $this->shop->id,
            'product_id'      => $product->id,
            'adjustment_type' => 'add',
            'quantity'        => 5,
            'reason'          => 'Réception non facturée',
        ]);

        $response->assertRedirect(route('admin.stock-movements.index'));
        $this->assertSame(15, (int) $product->fresh()->quantity_in_stock);

        $movement = StockMovement::where('product_id', $product->id)->first();
        $this->assertSame(5, $movement->quantity);
        $this->assertSame(10, $movement->quantity_before);
        $this->assertSame(15, $movement->quantity_after);
    }

    public function test_remove_adjustment_never_goes_below_zero(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 3]);

        $this->actingAs($this->admin)->post(route('admin.stock-movements.adjustment.store'), [
            'shop_id'         => $this->shop->id,
            'product_id'      => $product->id,
            'adjustment_type' => 'remove',
            'quantity'        => 10, // supérieur au stock disponible
            'reason'          => 'Casse',
        ]);

        $this->assertSame(0, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_set_adjustment_computes_correct_delta(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 8]);

        $this->actingAs($this->admin)->post(route('admin.stock-movements.adjustment.store'), [
            'shop_id'         => $this->shop->id,
            'product_id'      => $product->id,
            'adjustment_type' => 'set',
            'quantity'        => 20,
            'reason'          => 'Inventaire physique',
        ]);

        $this->assertSame(20, (int) $product->fresh()->quantity_in_stock);
        $movement = StockMovement::where('product_id', $product->id)->first();
        $this->assertSame(12, $movement->quantity); // delta = 20 - 8
    }
}
