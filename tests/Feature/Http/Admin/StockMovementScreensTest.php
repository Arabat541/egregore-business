<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Journal des mouvements de stock (admin). */
final class StockMovementScreensTest extends TestCase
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

    private function product(string $name, int $stock = 10, ?Shop $shop = null): Product
    {
        return Product::factory()->create(['name' => $name, 'shop_id' => ($shop ?? $this->shop)->id, 'quantity_in_stock' => $stock]);
    }

    private function movement(Product $p, string $type, int $qty, array $extra = []): StockMovement
    {
        return StockMovement::create(array_merge([
            'shop_id' => $p->shop_id, 'product_id' => $p->id, 'user_id' => $this->admin->id,
            'type' => $type, 'quantity' => $qty, 'quantity_before' => 10, 'quantity_after' => 10 + $qty,
        ], $extra));
    }

    /** Deux ventes (sorties liées à une vente), un achat. */
    private function seedMovements(): void
    {
        $ecran = $this->product('Ecran Galaxy');
        $batt = $this->product('Batterie iPhone');
        $this->movement($ecran, StockMovement::TYPE_EXIT, -2, ['moveable_type' => Sale::class, 'moveable_id' => 1]);
        $this->movement($batt, StockMovement::TYPE_EXIT, -3, ['moveable_type' => Sale::class, 'moveable_id' => 2]);
        $this->movement($batt, StockMovement::TYPE_PURCHASE, 20);
    }

    public function test_movements_of_deleted_products_open_and_show_the_name(): void
    {
        $p = $this->product('Coque Supprimee');
        $m = $this->movement($p, StockMovement::TYPE_PURCHASE, 5);
        $p->delete();

        $this->actingAs($this->admin)->get(route('admin.stock-movements.show', $m))
            ->assertOk()->assertSee('Coque Supprimee')->assertSee('(supprimé)');
        $this->get(route('admin.stock-movements.index'))->assertSee('Coque Supprimee');
    }

    public function test_totals_follow_type_and_search_filters(): void
    {
        $this->seedMovements();

        $this->actingAs($this->admin)->get(route('admin.stock-movements.index', ['type' => 'sale']))
            ->assertViewHas('stats', fn($s) => (int) $s['total_in'] === 0 && (int) $s['total_out'] === -5 && $s['total_movements'] === 2);
        $this->get(route('admin.stock-movements.index', ['search' => 'Batterie']))
            ->assertViewHas('stats', fn($s) => (int) $s['total_in'] === 20 && (int) $s['total_out'] === -3);
    }

    public function test_csv_export_follows_the_list_filters_and_labels(): void
    {
        $this->seedMovements();

        $csv = $this->actingAs($this->admin)->get(route('admin.stock-movements.export', ['type' => 'sale']))->streamedContent();
        $this->assertSame(2, substr_count($csv, ';Vente;'));
        $this->assertStringNotContainsString(';exit;', $csv);

        $csv = $this->get(route('admin.stock-movements.export', ['search' => 'Ecran']))->streamedContent();
        $this->assertStringContainsString('Ecran Galaxy', $csv);
        $this->assertStringNotContainsString('Batterie iPhone', $csv);
    }

    public function test_pdf_export_follows_filters_and_says_when_it_is_cut(): void
    {
        $this->seedMovements();
        $html = view('admin.stock-movements.pdf', app(\App\Http\Controllers\Admin\StockMovementController::class)
            ->pdfData(\Illuminate\Http\Request::create('/', 'GET', ['type' => 'sale'])))->render();
        $this->assertSame(2, substr_count($html, '>Vente<'));
        $this->assertStringNotContainsString('plus récents sur', $html);

        $data = app(\App\Http\Controllers\Admin\StockMovementController::class)->pdfData(\Illuminate\Http\Request::create('/', 'GET'), 2);
        $this->assertStringContainsString('2 mouvements les plus récents sur 3', view('admin.stock-movements.pdf', $data)->render());
    }

    public function test_adjustment_checks_the_product_shop_and_accepts_setting_to_zero(): void
    {
        $other = Shop::create(['name' => 'Autre', 'code' => 'A1', 'is_active' => true]);
        $p = $this->product('Chargeur', 7);

        $this->actingAs($this->admin)->post(route('admin.stock-movements.adjustment.store'), [
            'shop_id' => $other->id, 'product_id' => $p->id, 'adjustment_type' => 'add', 'quantity' => 1, 'reason' => 'test',
        ])->assertSessionHasErrors('product_id');
        $this->assertSame(7, (int) $p->fresh()->quantity_in_stock);

        $this->post(route('admin.stock-movements.adjustment.store'), [
            'shop_id' => $this->shop->id, 'product_id' => $p->id, 'adjustment_type' => 'set', 'quantity' => 0, 'reason' => 'casse',
        ])->assertSessionHas('success');
        $this->assertSame(0, (int) $p->fresh()->quantity_in_stock);

        $this->post(route('admin.stock-movements.adjustment.store'), [
            'shop_id' => $this->shop->id, 'product_id' => $p->id, 'adjustment_type' => 'add', 'quantity' => 0, 'reason' => 'rien',
        ])->assertSessionHasErrors('quantity');
    }

    public function test_index_does_not_load_every_product(): void
    {
        $this->actingAs($this->admin)->get(route('admin.stock-movements.index'))->assertViewMissing('products');
    }

    public function test_user_filter_applies_to_screen_csv_and_pdf(): void
    {
        $cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true, 'name' => 'Awa Caisse']);
        $mine  = $this->product('Ecran Ajuste');
        $other = $this->product('Batterie Vendue');
        $this->movement($mine, StockMovement::TYPE_ADJUSTMENT, -4, ['user_id' => $cashier->id]);
        $this->movement($other, StockMovement::TYPE_PURCHASE, 7);

        $page = $this->actingAs($this->admin)->get(route('admin.stock-movements.index', ['user_id' => $cashier->id]))->assertOk()
            ->assertSee('Ecran Ajuste')->assertDontSee('Batterie Vendue')
            ->assertSee('<option value="' . $cashier->id . '" selected', false);
        $this->assertSame(1, $page->viewData('stats')['total_movements']);

        $csv = $this->get(route('admin.stock-movements.export', ['user_id' => $cashier->id]))->streamedContent();
        $this->assertStringContainsString('Ecran Ajuste', $csv);
        $this->assertStringNotContainsString('Batterie Vendue', $csv);

        $data = app(\App\Http\Controllers\Admin\StockMovementController::class)
            ->pdfData(\Illuminate\Http\Request::create('/', 'GET', ['user_id' => $cashier->id]));
        $this->assertSame(['Ecran Ajuste'], $data['movements']->pluck('product.name')->all());
        $this->assertStringContainsString('Utilisateur : Awa Caisse', view('admin.stock-movements.pdf', $data)->render());
    }
}
