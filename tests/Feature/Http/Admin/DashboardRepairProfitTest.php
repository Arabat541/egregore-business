<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Repair;
use App\Models\RepairPart;
use App\Models\SavReplacedPart;
use App\Models\SavTicket;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\User;
use App\Services\DashboardService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Bénéfice réparations = main d'œuvre + (prix normal − prix d'achat) des pièces,
 * sur les réparations livrées du mois, puis « après part technicien ».
 */
final class DashboardRepairProfitTest extends TestCase
{
    private User $admin;
    private Shop $shop;
    private Shop $otherShop;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $this->admin->assignRole('admin');
        $this->shop      = Shop::create(['name' => 'Atelier', 'code' => 'AT', 'is_active' => true]);
        $this->otherShop = Shop::create(['name' => 'Autre', 'code' => 'AU', 'is_active' => true]);
        Setting::set('technician_labor_share', 40, 'integer', 'repairs');
    }

    /** @param array<int, array{int, float, float}> $parts [quantité, prix normal, prix d'achat] */
    private function repair(Shop $shop, string $status, float $labor, array $parts = [], $deliveredAt = null): Repair
    {
        $customer = Customer::factory()->create(['shop_id' => $shop->id]);
        $repair   = Repair::create([
            'shop_id' => $shop->id, 'customer_id' => $customer->id, 'created_by' => $this->admin->id,
            'device_type' => 'smartphone', 'device_brand' => 'Samsung', 'device_model' => 'A10',
            'reported_issue' => 'Écran', 'status' => $status, 'labor_cost' => $labor,
            'parts_cost' => array_sum(array_map(fn ($p) => $p[0] * $p[1], $parts)),
            'delivered_at' => $status === Repair::STATUS_DELIVERED ? ($deliveredAt ?? now()) : null,
        ]);
        foreach ($parts as [$qty, $price, $purchase]) {
            $product = Product::factory()->create(['shop_id' => $shop->id, 'purchase_price' => $purchase, 'normal_price' => $price]);
            RepairPart::create([
                'repair_id' => $repair->id, 'product_id' => $product->id, 'quantity' => $qty,
                'unit_cost' => $price, 'total_cost' => $qty * $price, 'purchase_cost' => $purchase,
            ]);
        }

        return $repair;
    }

    private function savDeduction(Repair $repair, float $cost): void
    {
        $product = Product::factory()->create(['shop_id' => $repair->shop_id]);
        $ticket  = SavTicket::create([
            'shop_id' => $repair->shop_id, 'ticket_number' => 'SAV-' . uniqid(), 'type' => 'repair_warranty',
            'repair_id' => $repair->id, 'issue_description' => 'Pièce défectueuse', 'priority' => 'medium',
            'status' => 'open', 'created_by' => $this->admin->id,
        ]);
        SavReplacedPart::create([
            'sav_ticket_id' => $ticket->id, 'repair_id' => $repair->id, 'defective_product_id' => $product->id,
            'replacement_product_id' => $product->id, 'technician_id' => $this->admin->id, 'quantity' => 1,
            'defective_part_cost' => $cost, 'replacement_part_cost' => $cost,
            'ca_deducted' => true, 'deducted_at' => now(), 'deducted_by' => $this->admin->id,
        ]);
    }

    private function scenario(): void
    {
        // Comptées : livrées ce mois-ci dans l'atelier.
        $first = $this->repair($this->shop, Repair::STATUS_DELIVERED, 10_000, [[2, 5_000, 3_000]]);
        $this->repair($this->shop, Repair::STATUS_DELIVERED, 6_000);
        $this->savDeduction($first, 1_000);
        // Non comptées : pas livrée, livrée le mois dernier, autre boutique.
        $this->repair($this->shop, Repair::STATUS_IN_REPAIR, 9_000, [[1, 4_000, 1_000]]);
        $this->repair($this->shop, Repair::STATUS_DELIVERED, 7_000, [], now()->subMonthNoOverflow()->startOfMonth());
        $this->repair($this->otherShop, Repair::STATUS_DELIVERED, 50_000, [[1, 20_000, 5_000]]);
    }

    public function test_repair_profit_is_labor_plus_parts_margin_then_after_technician_share(): void
    {
        $this->scenario();

        $s = app(DashboardService::class)->getRepairStats($this->shop->id);

        $this->assertSame(2, $s['month_repair_profit_card']['count']);
        $this->assertSame(16_000.0, $s['month_repair_labor']);
        $this->assertSame(10_000.0, $s['month_repair_parts']);          // 2 × 5 000 au prix normal
        $this->assertSame(6_000.0, $s['month_repair_profit_card']['parts_purchase']);  // 2 × 3 000 au prix d'achat
        $this->assertSame(4_000.0, $s['month_repair_profit_card']['parts_margin']);
        $this->assertSame(20_000.0, $s['month_repair_profit_card']['profit']);         // 16 000 + 4 000
        $this->assertSame(10_000.0, $s['month_repair_profit_card']['avg']);     // 20 000 / 2
        // Part versée au technicien : 16 000 × 40 % − 1 000 de SAV déduit = 5 400.
        $this->assertSame(5_400.0, $s['month_repair_profit_card']['tech_payout']);
        $this->assertSame(14_600.0, $s['month_repair_profit_card']['after_tech']);
    }

    public function test_profit_card_shows_every_detail_for_the_selected_shop(): void
    {
        $this->scenario();

        $this->actingAs($this->admin)->get(route('admin.dashboard', ['shop_id' => $this->shop->id]))->assertOk()
            ->assertSeeInOrder([
                'Bénéfice réparations (mois)', '20 000',
                '2 réparations livrées',
                "Main d'œuvre", '16 000',
                'Pièces au prix normal', '10 000',
                "Pièces au prix d'achat", '6 000',
                'Marge sur les pièces', '4 000',
                'Moyenne par réparation', '10 000',
                'Part technicien (40 %, moins SAV déduit)', '5 400',
                'Après part technicien', '14 600',
            ]);
    }

    public function test_technician_payout_never_goes_below_zero(): void
    {
        $repair = $this->repair($this->shop, Repair::STATUS_DELIVERED, 1_000);
        $this->savDeduction($repair, 5_000);

        $s = app(DashboardService::class)->getRepairStats($this->shop->id);

        $this->assertSame(0.0, $s['month_repair_profit_card']['tech_payout']);
        $this->assertSame(1_000.0, $s['month_repair_profit_card']['after_tech']);
    }
}
