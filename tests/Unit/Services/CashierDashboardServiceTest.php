<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Services\CashierDashboardService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CashierDashboardServiceTest extends TestCase
{
    public function test_payment_tiles_show_money_received_and_credit_shows_what_is_still_due(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $shop     = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $cashier  = User::factory()->create(['shop_id' => $shop->id]);
        $reseller = Reseller::create(['company_name' => 'ACME', 'contact_name' => 'J', 'phone' => '0700000000', 'credit_limit' => 100_000]);
        $sale = fn(array $a) => Sale::create($a + [
            'shop_id' => $shop->id, 'user_id' => $cashier->id, 'discount_amount' => 0, 'tax_amount' => 0, 'payment_method' => 'cash',
        ]);

        // Vente à crédit de 50 000, réglée 10 000 en espèces.
        $sale(['client_type' => 'reseller', 'reseller_id' => $reseller->id, 'subtotal' => 50_000, 'total_amount' => 50_000,
               'amount_paid' => 10_000, 'amount_given' => 10_000, 'amount_due' => 40_000, 'payment_status' => 'credit']);
        // Vente comptant de 5 000.
        $sale(['client_type' => 'customer', 'subtotal' => 5_000, 'total_amount' => 5_000,
               'amount_paid' => 5_000, 'amount_given' => 5_000, 'amount_due' => 0, 'payment_status' => 'paid']);

        $stats = app(CashierDashboardService::class)->getStats($cashier);

        $this->assertSame(55_000.0, $stats['today_sales_amount']); // CA facturé du jour
        $this->assertSame(15_000.0, $stats['today_cash_sales']);   // espèces réellement reçues
        $this->assertSame(40_000.0, $stats['today_credit_sales']); // reste dû
    }
}
