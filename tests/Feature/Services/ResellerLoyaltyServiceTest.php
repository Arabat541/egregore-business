<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Exceptions\Reseller\LoyaltyBonusAlreadyPaidException;
use App\Models\Reseller;
use App\Models\ResellerLoyaltyBonus;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Services\ResellerLoyaltyService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ResellerLoyaltyServiceTest extends TestCase
{
    private User $admin;
    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $shop        = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');

        $this->reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 1_000_000, 'credit_allowed' => true, 'current_debt' => 50_000,
        ]);

        // Dette actuelle : 50 000 sur une vente à crédit.
        $this->sale($shop, 50_000, 0, now()->toDateTimeString());
        // 2025 : 1 000 000 payés → palier or, 3 % → bonus de 30 000.
        $this->sale($shop, 1_000_000, 1_000_000, '2025-06-15 10:00:00');
    }

    private function sale(Shop $shop, float $total, float $paid, string $at): void
    {
        $sale = Sale::create([
            'shop_id' => $shop->id, 'user_id' => $this->admin->id, 'reseller_id' => $this->reseller->id,
            'client_type' => 'reseller', 'subtotal' => $total, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => $total, 'amount_paid' => $paid, 'amount_given' => $paid,
            'amount_due' => $total - $paid, 'payment_status' => $paid < $total ? 'credit' : 'paid',
            'payment_method' => 'cash',
        ]);
        $sale->forceFill(['created_at' => $at])->save();
    }

    private function payBonus()
    {
        return $this->actingAs($this->admin)->post(route('admin.resellers.pay-bonus'), [
            'reseller_id' => $this->reseller->id, 'year' => 2025, 'payment_method' => 'credit',
        ]);
    }

    public function test_bonus_paid_on_credit_reduces_the_debt_once(): void
    {
        $this->payBonus()->assertSessionHas('success');
        $this->payBonus()->assertSessionHas('error');   // déjà versé

        $this->assertSame(20_000.0, (float) $this->reseller->fresh()->current_debt); // 50 000 − 30 000, une seule fois
        $this->assertSame(1, ResellerPayment::where('payment_method', 'loyalty_bonus')->count());
        $this->assertSame('paid', ResellerLoyaltyBonus::firstOrFail()->status);
    }

    public function test_simultaneous_payments_only_pay_once(): void
    {
        // Deux requêtes qui ont chacune lu « pas encore versé » avant d'agir.
        $service = app(ResellerLoyaltyService::class);
        $first   = Reseller::findOrFail($this->reseller->id);
        $second  = Reseller::findOrFail($this->reseller->id);

        $service->payBonus($first, 2025, 'credit', null, $this->admin);
        try {
            $service->payBonus($second, 2025, 'credit', null, $this->admin);
            $this->fail('Le second versement aurait dû être refusé.');
        } catch (LoyaltyBonusAlreadyPaidException) {
        }

        $this->assertSame(20_000.0, (float) $this->reseller->fresh()->current_debt);
    }
}
