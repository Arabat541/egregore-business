<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Reports;

use App\Models\Product;
use App\Models\PurchasePriceHistory;
use App\Models\Sale;
use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Reports\StockEvolutionService;
use Carbon\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Stock fin de mois reconstruit depuis les mouvements, valorisé au prix d'achat en vigueur. */
final class StockEvolutionServiceTest extends TestCase
{
    private StockEvolutionService $service;
    private Shop $shop;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-10 12:00:00');
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->service = app(StockEvolutionService::class);
        $this->shop    = Shop::create(['name' => 'Boutique', 'code' => 'BQ', 'is_active' => true]);
        $this->user    = User::factory()->create(['shop_id' => $this->shop->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function product(int $stock, string $createdAt, float $price = 1_000, string $name = 'Écran'): Product
    {
        $p = Product::factory()->create(['shop_id' => $this->shop->id, 'name' => $name, 'quantity_in_stock' => $stock, 'purchase_price' => $price]);
        Product::withoutGlobalScopes()->whereKey($p->id)->update(['created_at' => $createdAt]);

        return $p->fresh();
    }

    private function mv(Product $p, string $type, int $before, int $after, string $at, ?string $moveable = null, ?float $unitCost = null): void
    {
        $m = StockMovement::withoutGlobalScopes()->create([
            'shop_id' => $p->shop_id, 'product_id' => $p->id, 'user_id' => $this->user->id, 'type' => $type,
            'quantity' => $after - $before, 'quantity_before' => $before, 'quantity_after' => $after,
            'moveable_type' => $moveable, 'moveable_id' => $moveable ? 1 : null, 'unit_cost' => $unitCost,
        ]);
        StockMovement::withoutGlobalScopes()->whereKey($m->id)->update(['created_at' => $at]);
    }

    /** @return array<string, array<string, mixed>> indexé par mois Y-m */
    private function monthly(string $from = '2026-03', string $to = '2026-05'): array
    {
        $rows = $this->service->monthly($this->shop->id, null, Carbon::parse($from . '-01'), Carbon::parse($to . '-01'));

        return collect($rows)->keyBy('key')->all();
    }

    public function test_month_end_stock_is_last_quantity_after_of_the_month(): void
    {
        $p = $this->product(12, '2026-01-05');
        $this->mv($p, 'purchase', 10, 15, '2026-03-05 10:00:00');
        $this->mv($p, 'exit', 15, 12, '2026-04-20 10:00:00', Sale::class);

        $m = $this->monthly();
        $this->assertSame([15, 12, 12], [$m['2026-03']['stock_qty'], $m['2026-04']['stock_qty'], $m['2026-05']['stock_qty']]);
    }

    public function test_stock_before_first_movement_uses_its_quantity_before(): void
    {
        $p = $this->product(6, '2026-01-05');
        $this->mv($p, 'exit', 8, 6, '2026-04-15 10:00:00', Sale::class);

        $this->assertSame(8, $this->monthly()['2026-03']['stock_qty']);
    }

    public function test_product_created_mid_period_counts_zero_before_creation(): void
    {
        $p = $this->product(5, '2026-04-10 09:00:00');
        $this->mv($p, 'entry', 0, 5, '2026-04-10 09:00:00');

        $m = $this->monthly();
        $this->assertSame([0, 5], [$m['2026-03']['stock_qty'], $m['2026-04']['stock_qty']]);
    }

    public function test_product_without_movement_keeps_current_stock_since_creation(): void
    {
        $this->product(7, '2026-02-01');

        $m = $this->monthly();
        $this->assertSame([7, 7, 7], [$m['2026-03']['stock_qty'], $m['2026-04']['stock_qty'], $m['2026-05']['stock_qty']]);
    }

    public function test_flows_are_grouped_by_family(): void
    {
        $p = $this->product(0, '2026-01-05');
        $this->mv($p, 'purchase', 0, 10, '2026-04-01 10:00:00');
        $this->mv($p, 'exit', 10, 7, '2026-04-02 10:00:00', Sale::class);
        $this->mv($p, 'sale_cancel', 7, 8, '2026-04-03 10:00:00');
        $this->mv($p, 'repair_usage', 8, 6, '2026-04-04 10:00:00');
        $this->mv($p, 'transfer_out', 6, 2, '2026-04-05 10:00:00');
        $this->mv($p, 'inventory', 2, 1, '2026-04-06 10:00:00');
        $this->mv($p, 'exit', 1, 0, '2026-04-07 10:00:00', SavTicket::class);

        $april = $this->monthly()['2026-04'];
        $this->assertSame(10, $april['purchases_qty']);
        $this->assertSame(2, $april['sales_qty'], '3 vendus − 1 annulé');
        $this->assertSame(2, $april['repairs_qty']);
        $this->assertSame(-4, $april['transfers_qty']);
        $this->assertSame(-2, $april['losses_qty'], 'inventaire −1 et sortie SAV −1');
    }

    public function test_stock_value_uses_price_in_force_at_month_end(): void
    {
        $p = $this->product(10, '2026-01-05');
        PurchasePriceHistory::where('product_id', $p->id)->delete();
        foreach ([['2026-03-01', 1_000], ['2026-04-15', 1_400]] as [$at, $price]) {
            PurchasePriceHistory::create(['product_id' => $p->id, 'shop_id' => $this->shop->id, 'new_price' => $price, 'source' => 'backfill', 'changed_at' => $at]);
        }

        $m = $this->monthly();
        $this->assertEquals(10_000, $m['2026-03']['stock_value']);
        $this->assertEquals(14_000, $m['2026-04']['stock_value']);
    }

    public function test_months_before_go_live_are_estimated(): void
    {
        Carbon::setTestNow('2026-12-20 12:00:00');
        $this->product(3, '2026-01-05');

        $m = $this->monthly('2026-11', '2026-12');
        $this->assertTrue($m['2026-11']['estimated']);
        $this->assertFalse($m['2026-12']['estimated']);
    }

    public function test_products_coverage_and_average_sales(): void
    {
        $sold  = $this->product(4, '2026-01-05', 1_000, 'Vendu');
        $this->mv($sold, 'exit', 10, 7, '2026-03-10 10:00:00', Sale::class);
        $this->mv($sold, 'exit', 7, 4, '2026-05-10 10:00:00', Sale::class);
        $this->product(9, '2026-01-05', 1_000, 'Dormant');

        $rows = $this->service->products($this->shop->id, null, Carbon::parse('2026-03-01'), Carbon::parse('2026-05-01'));

        $this->assertSame(['Vendu', 'Dormant'], $rows->pluck('name')->all());
        $this->assertEquals(2.0, $rows[0]->avg_monthly_sales);
        $this->assertEquals(2.0, $rows[0]->coverage_months);
        $this->assertSame([10, 4], [$rows[0]->stock_start, $rows[0]->stock_end]);
        $this->assertNull($rows[1]->coverage_months);
    }

    public function test_purchases_amount_and_paid_price_use_unit_cost(): void
    {
        $p = $this->product(20, '2026-01-05');
        $this->mv($p, 'purchase', 0, 10, '2026-04-02 10:00:00', null, 1_000);
        $this->mv($p, 'purchase', 10, 20, '2026-04-20 10:00:00', null, 1_200);

        $this->assertEquals(22_000, $this->monthly()['2026-04']['purchases_amount']);

        $detail = collect($this->service->product($p->id, Carbon::parse('2026-03-01'), Carbon::parse('2026-05-01'))['months'])->keyBy('key');
        $this->assertEquals(1_100, $detail['2026-04']['paid_price']);
        $this->assertNull($detail['2026-03']['paid_price']);
    }

    public function test_deleted_product_counts_zero_from_its_deletion(): void
    {
        $p = $this->product(4, '2026-01-05');
        $this->mv($p, 'purchase', 0, 4, '2026-03-02 10:00:00');
        $p->delete();
        Product::withoutGlobalScopes()->withTrashed()->whereKey($p->id)->update(['deleted_at' => '2026-04-10 10:00:00']);

        $m = $this->monthly();
        $this->assertSame([4, 0], [$m['2026-03']['stock_qty'], $m['2026-04']['stock_qty']]);
    }

    public function test_average_sales_counts_only_months_the_product_existed(): void
    {
        $p = $this->product(5, '2026-04-16 00:00:00', 1_000, 'Nouveau');
        $this->mv($p, 'entry', 0, 20, '2026-04-16 00:00:00');
        $this->mv($p, 'exit', 20, 5, '2026-05-10 10:00:00', Sale::class);

        $row = $this->service->products($this->shop->id, null, Carbon::parse('2026-03-01'), Carbon::parse('2026-05-01'))->firstWhere('name', 'Nouveau');

        $this->assertEquals(10.0, $row->avg_monthly_sales, '15 vendus sur 1,5 mois (moitié d\'avril + mai)');
        $this->assertEquals(0.5, $row->coverage_months);
    }

    public function test_current_month_counts_only_elapsed_days(): void
    {
        $p = $this->product(9, '2026-01-05', 1_000, 'Courant');
        $this->mv($p, 'exit', 12, 9, '2026-06-05 10:00:00', Sale::class);

        // 10 juin à midi : un tiers du mois écoulé environ ; plancher d'un mois → moyenne = 3.
        $row = $this->service->products($this->shop->id, null, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-01'))->firstWhere('name', 'Courant');
        $this->assertEquals(3.0, $row->avg_monthly_sales);

        $row = $this->service->products($this->shop->id, null, Carbon::parse('2026-05-01'), Carbon::parse('2026-06-01'))->firstWhere('name', 'Courant');
        $this->assertEqualsWithDelta(3 / (1 + 9.5 / 30), $row->avg_monthly_sales, 0.01);
    }

    public function test_purchase_without_unit_cost_is_valued_at_price_in_force(): void
    {
        $p = $this->product(20, '2026-01-05');
        PurchasePriceHistory::where('product_id', $p->id)->delete();
        PurchasePriceHistory::create(['product_id' => $p->id, 'shop_id' => $this->shop->id, 'new_price' => 5_000, 'source' => 'backfill', 'changed_at' => '2026-02-01']);
        $this->mv($p, 'entry', 0, 20, '2026-04-05 10:00:00');
        StockMovement::withoutGlobalScopes()->where('product_id', $p->id)->update(['unit_cost' => null]);

        $this->assertEquals(100_000, $this->monthly()['2026-04']['purchases_amount']);
    }

    public function test_price_change_is_flagged_estimated_before_live_history(): void
    {
        $this->product(3, '2026-01-05', 1_000, 'Ancien');
        $row = $this->service->products($this->shop->id, null, Carbon::parse('2026-03-01'), Carbon::parse('2026-05-01'))->first();
        $this->assertTrue($row->price_estimated);

        Carbon::setTestNow('2027-02-10 12:00:00');
        $recent = $this->product(3, '2027-01-02', 1_000, 'Récent');
        PurchasePriceHistory::where('product_id', $recent->id)->update(['changed_at' => '2026-12-20 10:00:00']);
        $row = $this->service->products($this->shop->id, null, Carbon::parse('2027-01-01'), Carbon::parse('2027-02-01'))->firstWhere('name', 'Récent');
        $this->assertFalse($row->price_estimated);
    }

    public function test_inactive_products_are_listed_after_active_ones(): void
    {
        $off = $this->product(0, '2026-01-05', 1_000, 'Arrêté');
        $off->update(['is_active' => false]);
        $this->mv($off, 'exit', 3, 0, '2026-04-10 10:00:00', Sale::class);
        $on = $this->product(30, '2026-01-05', 1_000, 'Actif');
        $this->mv($on, 'exit', 33, 30, '2026-04-10 10:00:00', Sale::class);

        $rows = $this->service->products($this->shop->id, null, Carbon::parse('2026-03-01'), Carbon::parse('2026-05-01'));
        $this->assertSame(['Actif', 'Arrêté'], $rows->pluck('name')->all());
    }
}
