<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** L'export CSV des ventes doit contenir les mêmes ventes que l'écran du rapport. */
final class SalesExportTest extends TestCase
{
    private User $admin;
    private Shop $shopA;
    private Shop $shopB;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->shopA = Shop::create(['name' => 'Boutique A', 'code' => 'SHA', 'is_active' => true]);
        $this->shopB = Shop::create(['name' => 'Boutique B', 'code' => 'SHB', 'is_active' => true]);
    }

    private function sale(Shop $shop, string $status): Sale
    {
        return Sale::create([
            'shop_id' => $shop->id, 'user_id' => $this->admin->id, 'client_type' => 'customer',
            'subtotal' => 50_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 50_000,
            'amount_paid' => 50_000, 'amount_given' => 50_000, 'amount_due' => 0,
            'payment_status' => $status, 'payment_method' => 'cash',
        ]);
    }

    private function export(array $params = []): string
    {
        return $this->actingAs($this->admin)
            ->get(route('admin.reports.export', $params + ['type' => 'sales']))
            ->assertOk()
            ->streamedContent();
    }

    public function test_cancelled_sales_are_not_exported(): void
    {
        $kept      = $this->sale($this->shopA, 'paid');
        $cancelled = $this->sale($this->shopA, 'cancelled');

        $csv = $this->export();

        $this->assertStringContainsString($kept->invoice_number, $csv);
        $this->assertStringNotContainsString($cancelled->invoice_number, $csv);
    }

    public function test_shop_filter_is_applied_and_shop_column_present(): void
    {
        $inA = $this->sale($this->shopA, 'paid');
        $inB = $this->sale($this->shopB, 'paid');

        $csv = $this->export(['shop_id' => $this->shopA->id]);

        $this->assertStringContainsString('Boutique', strtok($csv, "\n"));
        $this->assertStringContainsString($inA->invoice_number, $csv);
        $this->assertStringContainsString('Boutique A', $csv);
        $this->assertStringNotContainsString($inB->invoice_number, $csv);
    }
    public function test_stock_export_labels_normal_price_correctly(): void
    {
        $header = strtok($this->export(["type" => "stock"]), "\n");

        $this->assertStringContainsString("Prix Normal", $header);
        $this->assertStringNotContainsString("Prix Minimum", $header);
    }
}
