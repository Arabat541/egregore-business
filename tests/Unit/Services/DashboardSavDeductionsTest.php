<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Repair;
use App\Models\RepairPart;
use App\Models\SavReplacedPart;
use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\User;
use App\Services\DashboardService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class DashboardSavDeductionsTest extends TestCase
{
    private function deduction(Shop $shop, float $cost): void
    {
        $user     = User::factory()->create(['shop_id' => $shop->id]);
        $customer = Customer::factory()->create(['shop_id' => $shop->id]);
        $product  = Product::factory()->create(['shop_id' => $shop->id]);
        $repair   = Repair::create([
            'shop_id' => $shop->id, 'customer_id' => $customer->id, 'created_by' => $user->id,
            'device_type' => 'smartphone', 'device_brand' => 'Samsung', 'device_model' => 'A10',
            'reported_issue' => 'Écran', 'status' => Repair::STATUS_DELIVERED,
        ]);
        $part   = RepairPart::create(['repair_id' => $repair->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_cost' => $cost, 'total_cost' => $cost]);
        $ticket = SavTicket::create([
            'shop_id' => $shop->id, 'ticket_number' => 'SAV-' . uniqid(), 'type' => 'repair_warranty', 'repair_id' => $repair->id,
            'issue_description' => 'Pièce défectueuse', 'priority' => 'medium', 'status' => 'open', 'created_by' => $user->id,
        ]);
        SavReplacedPart::create([
            'sav_ticket_id' => $ticket->id, 'repair_id' => $repair->id, 'original_repair_part_id' => $part->id,
            'defective_product_id' => $product->id, 'replacement_product_id' => $product->id, 'technician_id' => $user->id,
            'quantity' => 1, 'defective_part_cost' => $cost, 'replacement_part_cost' => $cost,
            'ca_deducted' => true, 'deducted_at' => now(), 'deducted_by' => $user->id,
        ]);
    }

    public function test_sav_deductions_follow_the_shop_filter(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $a = Shop::create(['name' => 'A', 'code' => 'A', 'is_active' => true]);
        $b = Shop::create(['name' => 'B', 'code' => 'B', 'is_active' => true]);
        $this->deduction($a, 8_000);
        $this->deduction($b, 3_000);

        $service = app(DashboardService::class);

        $this->assertSame(8_000.0, $service->getRepairStats($a->id)['month_sav_repair_deductions']);
        $this->assertSame(11_000.0, $service->getRepairStats(null)['month_sav_repair_deductions']); // toutes boutiques
    }
}
