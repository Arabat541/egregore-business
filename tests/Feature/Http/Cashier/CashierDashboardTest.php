<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\Customer;
use App\Models\Repair;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CashierDashboardTest extends TestCase
{
    private Shop $shop;
    private Shop $other;
    private User $cashier;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $this->shop    = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $this->other   = Shop::create(['name' => 'Autre', 'code' => 'B2', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
        $this->customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
    }

    private function sale(Shop $shop, array $attrs): Sale
    {
        static $n = 0;
        $number = 'FAC-DB-' . (++$n);
        return Sale::withoutEvents(fn () => Sale::create(array_merge([
            'invoice_number' => $number, 'shop_id' => $shop->id, 'user_id' => $this->cashier->id,
            'client_type' => 'customer', 'customer_id' => $this->customer->id, 'subtotal' => 10_000, 'discount_amount' => 0,
            'tax_amount' => 0, 'total_amount' => 10_000, 'amount_paid' => 10_000, 'amount_given' => 10_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ], $attrs)));
    }

    private function repair(array $attrs): Repair
    {
        return Repair::create(array_merge([
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'created_by' => $this->cashier->id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => 'A10',
            'reported_issue' => 'Écran', 'status' => Repair::STATUS_IN_REPAIR, 'labor_cost' => 5_000,
        ], $attrs));
    }

    /** Créances : seulement ce qui est dû à la boutique de la caissière. */
    public function test_reseller_debts_are_those_owed_to_this_shop(): void
    {
        $local = Reseller::create(['company_name' => 'Doit Ici', 'contact_name' => 'A', 'phone' => '0700000001', 'credit_limit' => 0, 'current_debt' => 30_000, 'credit_allowed' => true]);
        $away  = Reseller::create(['company_name' => 'Doit Ailleurs', 'contact_name' => 'B', 'phone' => '0700000002', 'credit_limit' => 0, 'current_debt' => 900_000, 'credit_allowed' => true]);
        $this->sale($this->shop, ['client_type' => 'reseller', 'customer_id' => null, 'reseller_id' => $local->id, 'amount_paid' => 0, 'amount_due' => 10_000, 'payment_status' => 'credit']);
        $this->sale($this->other, ['client_type' => 'reseller', 'customer_id' => null, 'reseller_id' => $local->id, 'amount_paid' => 0, 'amount_due' => 20_000, 'payment_status' => 'credit']);
        $this->sale($this->other, ['client_type' => 'reseller', 'customer_id' => null, 'reseller_id' => $away->id, 'amount_paid' => 0, 'amount_due' => 900_000, 'payment_status' => 'credit']);

        $this->actingAs($this->cashier)->get(route('cashier.dashboard'))->assertOk()
            ->assertSee('Doit Ici')->assertSee('10 000 FCFA')
            ->assertDontSee('Doit Ailleurs')->assertDontSee('30 000 FCFA');
    }

    /** Une vente annulée porte son badge ; liste vide = « Aucune vente ». */
    public function test_recent_sales_show_cancelled_badge(): void
    {
        $this->actingAs($this->cashier)->get(route('cashier.dashboard'))->assertSee('Aucune vente')->assertDontSee('Aucune vente aujourd');

        $this->sale($this->shop, ['payment_status' => 'cancelled', 'amount_paid' => 0]);
        $this->actingAs($this->cashier)->get(route('cashier.dashboard'))->assertSee('>Annulée<', false);
    }

    /** Terminées & livrées : une livraison récente remonte en tête. */
    public function test_finished_repairs_sorted_by_last_event(): void
    {
        $this->repair(['repair_number' => 'REP-RECENTE', 'status' => Repair::STATUS_REPAIRED, 'repaired_at' => now()->subDay()]);
        $this->repair(['repair_number' => 'REP-LIVREE', 'status' => Repair::STATUS_DELIVERED, 'repaired_at' => now()->subDays(10), 'delivered_at' => now()]);

        $order = $this->actingAs($this->cashier)->get(route('cashier.dashboard'))->viewData('deliveredRepairs')->pluck('repair_number')->all();
        $this->assertSame(['REP-LIVREE', 'REP-RECENTE'], $order);
    }

    /** Une réparation annulée ne compte pas dans le CA du jour. */
    public function test_cancelled_repairs_are_not_counted(): void
    {
        $this->repair(['labor_cost' => 5_000, 'status' => Repair::STATUS_DELIVERED, 'delivered_at' => now()]);
        $this->repair(['labor_cost' => 7_000, 'status' => Repair::STATUS_CANCELLED]);

        $stats = app(\App\Services\CashierDashboardService::class)->getStats($this->cashier);
        $this->assertSame(1, $stats['today_repairs_count']);
        $this->assertEquals(5_000, $stats['today_repairs_amount']);
    }

    /** Client supprimé sur une réparation prête : la page s'affiche quand même. */
    public function test_ready_repair_with_deleted_customer_does_not_crash(): void
    {
        $this->repair(['repair_number' => 'REP-PRETE', 'status' => Repair::STATUS_READY_FOR_PICKUP, 'repaired_at' => now()]);
        $this->customer->delete();

        $this->actingAs($this->cashier)->get(route('cashier.dashboard'))->assertOk()->assertSee('REP-PRETE')->assertSee('Client supprimé');
    }
}
