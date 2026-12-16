<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Product;
use App\Models\PurchasePriceHistory;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StockEvolutionPageTest extends TestCase
{
    private User $admin;
    private Shop $shop;
    private Shop $other;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->shop  = Shop::create(['name' => 'Atelier', 'code' => 'AT', 'is_active' => true]);
        $this->other = Shop::create(['name' => 'Autre', 'code' => 'AU', 'is_active' => true]);
    }

    private function product(Shop $shop, string $name, int $stock = 10): Product
    {
        return Product::factory()->create(['shop_id' => $shop->id, 'name' => $name, 'quantity_in_stock' => $stock, 'purchase_price' => 1_000]);
    }

    private function purchase(Product $p, int $qty): void
    {
        StockMovement::withoutGlobalScopes()->create([
            'shop_id' => $p->shop_id, 'product_id' => $p->id, 'user_id' => $this->admin->id, 'type' => 'purchase',
            'quantity' => $qty, 'quantity_before' => 0, 'quantity_after' => $qty, 'unit_cost' => 1_000,
        ]);
    }

    public function test_admin_sees_monthly_and_product_views_with_default_last_12_months(): void
    {
        $this->product($this->shop, 'Écran Galaxy A10');

        $this->actingAs($this->admin)->get(route('admin.reports.stock-evolution'))->assertOk()
            ->assertSee('Évolution du stock')
            ->assertSee('name="start"', false)->assertSee('value="' . now()->subMonths(11)->format('Y-m') . '"', false)
            ->assertSee('name="end"', false)->assertSee('value="' . now()->format('Y-m') . '"', false)
            ->assertSee(now()->locale('fr')->translatedFormat('M Y'))
            ->assertSee('Écran Galaxy A10');
    }

    public function test_shop_filter_excludes_other_shop_movements(): void
    {
        $this->purchase($this->product($this->shop, 'Ici', 0), 7);
        $this->purchase($this->product($this->other, 'Ailleurs', 0), 50);

        $res = $this->actingAs($this->admin)->get(route('admin.reports.stock-evolution', ['shop_id' => $this->shop->id]))->assertOk();
        $res->assertSee('Ici')->assertDontSee('Ailleurs');
        $monthly = $res->viewData('monthly');
        $this->assertSame(7, end($monthly)['purchases_qty'], 'Achat de 50 de l\'autre boutique non compté');
    }

    public function test_invalid_or_single_month_period_still_renders(): void
    {
        $this->actingAs($this->admin)->get(route('admin.reports.stock-evolution', ['start' => '2026-13', 'end' => 'abc']))->assertOk()
            ->assertSee('value="' . now()->subMonths(11)->format('Y-m') . '"', false);

        $res = $this->actingAs($this->admin)->get(route('admin.reports.stock-evolution', ['start' => '2026-11', 'end' => '2026-11']))->assertOk();
        $this->assertCount(1, $res->viewData('monthly'));
    }

    public function test_product_detail_shows_monthly_stock_and_price_history(): void
    {
        $p = $this->product($this->shop, 'Batterie X');
        $p->update(['purchase_price' => 1_250]);
        PurchasePriceHistory::create(['product_id' => $p->id, 'shop_id' => $this->shop->id, 'new_price' => 900,
            'source' => 'supplier_order', 'reference' => 'CMD-777', 'changed_at' => now()->subMonth()]);

        $this->actingAs($this->admin)->get(route('admin.reports.stock-evolution.product', $p))->assertOk()
            ->assertSee('Batterie X')
            ->assertSee('Modification fiche')
            ->assertSee('Réception commande')
            ->assertSee('CMD-777')
            ->assertSee('1 250');
    }

    public function test_cashier_cannot_open_stock_evolution(): void
    {
        $cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $cashier->assignRole('caissiere');

        $this->actingAs($cashier)->get(route('admin.reports.stock-evolution'))->assertForbidden();
    }

    public function test_reports_index_and_stock_report_link_to_the_page(): void
    {
        $url = route('admin.reports.stock-evolution');

        $this->actingAs($this->admin)->get(route('admin.reports.index'))->assertOk()->assertSee($url, false);
        $this->actingAs($this->admin)->get(route('admin.reports.stock'))->assertOk()->assertSee($url, false);
    }

    public function test_page_flags_inactive_products_and_estimated_prices(): void
    {
        $p = $this->product($this->shop, 'Ancien modèle', 0);
        $p->update(['is_active' => false]);

        $this->actingAs($this->admin)->get(route('admin.reports.stock-evolution'))->assertOk()
            ->assertSee('inactif')
            ->assertSee('title="Prix repris avant le', false);

        $this->actingAs($this->admin)->get(route('admin.reports.stock-evolution.product', $p))->assertOk()
            ->assertSee('estimé');
    }

    public function test_pdf_follows_shop_category_and_period_of_the_page(): void
    {
        $here = $this->product($this->shop, 'Écran Ici', 0);
        $this->purchase($here, 7);
        $this->purchase($this->product($this->other, 'Écran Ailleurs', 0), 50);
        $filters = ['shop_id' => $this->shop->id, 'start' => now()->subMonths(2)->format('Y-m'), 'end' => now()->format('Y-m')];

        $data = new \ArrayObject();
        \Illuminate\Support\Facades\View::composer('admin.reports.stock-evolution-pdf', function ($v) use ($data) { $data->exchangeArray($v->getData()); });

        $res = $this->actingAs($this->admin)->get(route('admin.reports.stock-evolution.pdf', $filters))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $this->assertCount(3, $data['monthly']);
        $this->assertSame(7, end($data['monthly'])['purchases_qty']);
        $this->assertSame(['Écran Ici'], collect($data['products'])->pluck('name')->all());

        $html = view('admin.reports.stock-evolution-pdf', $data->getArrayCopy())->render();
        foreach (['Évolution du stock', 'Boutique : Atelier', 'Écran Ici', 'Mois par mois', 'Par produit'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Écran Ailleurs', $html);

        $this->get(route('admin.reports.stock-evolution', $filters))->assertOk()
            ->assertSee(route('admin.reports.stock-evolution.pdf', $filters));
    }
}
