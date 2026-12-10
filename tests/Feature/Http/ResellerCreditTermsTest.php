<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Reseller;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Le plafond et l'autorisation de crédit d'un réparateur sont réservés à l'admin. */
final class ResellerCreditTermsTest extends TestCase
{
    private User $admin;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $shop          = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $this->admin   = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->cashier->assignRole('caissiere');
    }

    private function form(array $overrides = []): array
    {
        return $overrides + [
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 5_000_000, 'credit_allowed' => '1', 'is_active' => '1',
        ];
    }

    public function test_cashier_cannot_raise_the_credit_limit(): void
    {
        $reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 100_000, 'credit_allowed' => false, 'is_active' => true,
        ]);

        $this->actingAs($this->cashier)
            ->put(route('cashier.resellers.update', $reseller), $this->form(['contact_name' => 'Paul']))
            ->assertSessionHasNoErrors();

        $reseller->refresh();
        $this->assertSame('Paul', $reseller->contact_name);       // le reste est bien modifié
        $this->assertSame(100_000.0, (float) $reseller->credit_limit);
        $this->assertFalse((bool) $reseller->credit_allowed);
    }

    public function test_reseller_created_by_cashier_starts_without_credit(): void
    {
        $this->actingAs($this->cashier)
            ->post(route('cashier.resellers.store'), $this->form())
            ->assertSessionHasNoErrors();

        $reseller = Reseller::firstOrFail();
        $this->assertSame(0.0, (float) $reseller->credit_limit);
        $this->assertFalse((bool) $reseller->credit_allowed);
    }

    public function test_admin_sets_the_credit_terms(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.resellers.store'), $this->form())
            ->assertSessionHasNoErrors();

        $reseller = Reseller::firstOrFail();
        $this->assertSame(5_000_000.0, (float) $reseller->credit_limit);
        $this->assertTrue((bool) $reseller->credit_allowed);
    }

    public function test_cashier_form_shows_credit_terms_read_only(): void
    {
        $this->actingAs($this->cashier)
            ->get(route('cashier.resellers.create'))
            ->assertOk()
            ->assertDontSee('name="credit_limit"', false)
            ->assertSee("Fixée par l'administrateur.", false);
    }
}
