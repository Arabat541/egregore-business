<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\Reseller\AtLeastOneDuplicateRequiredException;
use App\Models\PendingSale;
use App\Models\Product;
use App\Models\ProductReturn;
use App\Models\Reseller;
use App\Models\ResellerLoyaltyBonus;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Services\ResellerMergeService;
use Tests\TestCase;

final class ResellerMergeServiceTest extends TestCase
{
    private ResellerMergeService $service;
    private Shop $shop;
    private User $user;
    private Reseller $primary;
    private Reseller $duplicate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(ResellerMergeService::class);
        $this->shop    = Shop::create(['name' => 'Test Shop', 'code' => 'TST', 'is_active' => true]);
        $this->user    = User::factory()->create(['shop_id' => $this->shop->id]);

        $this->primary = Reseller::create([
            'company_name' => 'ACME Distrib', 'contact_name' => 'A', 'phone' => '0700000001',
            'current_debt' => 10_000, 'total_purchases_year' => 100_000, 'loyalty_points' => 5,
        ]);
        $this->duplicate = Reseller::create([
            'company_name' => 'Acme Distrib', 'contact_name' => 'B', 'phone' => '0700000002',
            'current_debt' => 5_000, 'total_purchases_year' => 50_000, 'loyalty_points' => 2,
        ]);
    }

    public function test_merge_throws_when_no_duplicates_given(): void
    {
        $this->expectException(AtLeastOneDuplicateRequiredException::class);
        $this->service->merge($this->primary->id, []);
    }

    public function test_merge_throws_when_only_primary_id_given(): void
    {
        $this->expectException(AtLeastOneDuplicateRequiredException::class);
        $this->service->merge($this->primary->id, [$this->primary->id]);
    }

    public function test_merge_aggregates_cumulative_amounts(): void
    {
        $result = $this->service->merge($this->primary->id, [$this->duplicate->id]);

        $this->assertSame(15_000.0, (float) $result->current_debt);
        $this->assertSame(150_000.0, (float) $result->total_purchases_year);
        $this->assertSame(7.0, (float) $result->loyalty_points);
    }

    public function test_merge_soft_deletes_duplicate(): void
    {
        $this->service->merge($this->primary->id, [$this->duplicate->id]);

        $this->assertSoftDeleted('resellers', ['id' => $this->duplicate->id]);
    }

    public function test_merge_repoints_sales_payments_returns_and_pending_sales(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id]);

        $sale = Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->user->id, 'reseller_id' => $this->duplicate->id,
            'client_type' => 'reseller', 'subtotal' => 10_000, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => 10_000, 'amount_paid' => 0, 'amount_given' => 0, 'amount_due' => 10_000,
            'payment_status' => 'credit', 'payment_method' => 'cash',
        ]);

        $payment = ResellerPayment::create([
            'reseller_id' => $this->duplicate->id, 'user_id' => $this->user->id, 'shop_id' => $this->shop->id,
            'amount' => 2_000, 'debt_before' => 5_000, 'debt_after' => 3_000, 'payment_method' => 'cash',
        ]);

        $return = ProductReturn::create([
            'reseller_id' => $this->duplicate->id, 'product_id' => $product->id, 'user_id' => $this->user->id,
            'shop_id' => $this->shop->id, 'quantity' => 1, 'unit_price' => 1_000, 'total_value' => 1_000,
            'condition' => 'good', 'restock' => false,
        ]);

        $pendingSale = PendingSale::create([
            'shop_id' => $this->shop->id, 'reseller_id' => $this->duplicate->id, 'user_id' => $this->user->id,
            'total_amount' => 0, 'sale_date' => today(), 'status' => 'pending',
        ]);

        $this->service->merge($this->primary->id, [$this->duplicate->id]);

        $this->assertSame($this->primary->id, $sale->fresh()->reseller_id);
        $this->assertSame($this->primary->id, $payment->fresh()->reseller_id);
        $this->assertSame($this->primary->id, $return->fresh()->reseller_id);
        $this->assertSame($this->primary->id, $pendingSale->fresh()->reseller_id);
    }

    public function test_merge_combines_loyalty_bonuses_of_same_year(): void
    {
        ResellerLoyaltyBonus::create([
            'reseller_id' => $this->primary->id, 'year' => 2026,
            'yearly_purchases' => 100_000, 'bonus_rate' => 3, 'bonus_amount' => 3_000, 'status' => 'pending',
        ]);
        ResellerLoyaltyBonus::create([
            'reseller_id' => $this->duplicate->id, 'year' => 2026,
            'yearly_purchases' => 50_000, 'bonus_rate' => 2, 'bonus_amount' => 1_000, 'status' => 'pending',
        ]);

        $this->service->merge($this->primary->id, [$this->duplicate->id]);

        $bonuses = ResellerLoyaltyBonus::where('reseller_id', $this->primary->id)->where('year', 2026)->get();
        $this->assertCount(1, $bonuses);
        $this->assertSame(150_000.0, (float) $bonuses->first()->yearly_purchases);
        $this->assertSame(4_000.0, (float) $bonuses->first()->bonus_amount);
    }

    public function test_merge_moves_loyalty_bonus_of_different_year_untouched(): void
    {
        ResellerLoyaltyBonus::create([
            'reseller_id' => $this->duplicate->id, 'year' => 2025,
            'yearly_purchases' => 20_000, 'bonus_rate' => 1, 'bonus_amount' => 200, 'status' => 'paid',
        ]);

        $this->service->merge($this->primary->id, [$this->duplicate->id]);

        $bonus = ResellerLoyaltyBonus::where('year', 2025)->first();
        $this->assertSame($this->primary->id, $bonus->reseller_id);
        $this->assertSame(20_000.0, (float) $bonus->yearly_purchases);
    }

    public function test_suggested_duplicates_groups_case_insensitively(): void
    {
        $groups = $this->service->suggestedDuplicates();

        $group = $groups->firstWhere('name', 'ACME Distrib');
        $this->assertNotNull($group);
        $this->assertCount(2, $group->resellers);
    }

    public function test_suggested_duplicates_excludes_unique_names(): void
    {
        Reseller::create(['company_name' => 'Unique Corp', 'contact_name' => 'C', 'phone' => '0700000003']);

        $groups = $this->service->suggestedDuplicates();

        $this->assertNull($groups->firstWhere('name', 'Unique Corp'));
    }
}
