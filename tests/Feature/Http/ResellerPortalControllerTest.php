<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Reseller;
use Tests\TestCase;

final class ResellerPortalControllerTest extends TestCase
{
    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reseller = Reseller::create([
            'company_name' => 'ACME', 'contact_name' => 'Jean', 'phone' => '0700000000',
            'credit_limit' => 100_000, 'credit_allowed' => true, 'is_active' => true,
        ]);
    }

    public function test_phone_number_alone_no_longer_opens_the_portal(): void
    {
        $this->post('/mon-espace/connexion', ['phone' => '0700000000'])->assertNotFound();
        $this->assertNull(session('reseller_portal_id'));

        $this->get(route('reseller-portal.dashboard'))->assertRedirect(route('reseller-portal.index'));
    }

    public function test_secret_link_opens_the_portal(): void
    {
        $token = $this->reseller->portalToken();

        $this->get(route('reseller-portal.access', $token))
            ->assertRedirect(route('reseller-portal.dashboard'));

        $this->assertSame($this->reseller->id, session('reseller_portal_id'));
    }

    public function test_wrong_link_is_rejected(): void
    {
        $this->reseller->portalToken();

        $this->get(route('reseller-portal.access', str_repeat('x', 48)))
            ->assertRedirect(route('reseller-portal.index'))
            ->assertSessionHasErrors('link');

        $this->assertNull(session('reseller_portal_id'));
    }

    public function test_regenerating_the_link_closes_open_sessions(): void
    {
        $this->get(route('reseller-portal.access', $this->reseller->portalToken()));

        $this->reseller->regeneratePortalToken();

        $this->get(route('reseller-portal.dashboard'))
            ->assertRedirect(route('reseller-portal.index'))
            ->assertSessionHasErrors('link');
    }

    public function test_cashier_sees_link_and_can_regenerate_it(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $shop    = \App\Models\Shop::create(['name' => 'Boutique', 'code' => 'TST', 'is_active' => true]);
        $cashier = \App\Models\User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $cashier->assignRole('caissiere');

        $this->actingAs($cashier)->get(route('cashier.resellers.show', $this->reseller))
            ->assertOk()
            ->assertSee(route('reseller-portal.access', $this->reseller->fresh()->portal_token));

        $old = $this->reseller->fresh()->portal_token;
        $this->actingAs($cashier)->post(route('cashier.resellers.portal-link', $this->reseller))
            ->assertSessionHas('success');

        $this->assertNotSame($old, $this->reseller->fresh()->portal_token);
    }

    public function test_token_is_not_exposed_in_serialized_reseller(): void
    {
        $this->reseller->portalToken();

        $this->assertArrayNotHasKey('portal_token', $this->reseller->fresh()->toArray());
    }

    public function test_statement_shows_each_shop_and_can_be_filtered_by_shop(): void
    {
        $plateau = \App\Models\Shop::create(['name' => 'Boutique Plateau', 'code' => 'PLA', 'is_active' => true]);
        $cocody  = \App\Models\Shop::create(['name' => 'Boutique Cocody', 'code' => 'COC', 'is_active' => true]);
        $user    = \App\Models\User::factory()->create(['shop_id' => $plateau->id]);
        foreach ([[$plateau, 'FAC-PLATEAU-1'], [$cocody, 'FAC-COCODY-1']] as [$shop, $invoice]) {
            \App\Models\Sale::create([
                'shop_id' => $shop->id, 'user_id' => $user->id, 'reseller_id' => $this->reseller->id,
                'invoice_number' => $invoice, 'client_type' => 'reseller',
                'subtotal' => 10_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 10_000,
                'amount_paid' => 0, 'amount_given' => 0, 'amount_due' => 10_000,
                'payment_status' => 'credit', 'payment_method' => 'cash',
            ]);
        }
        $this->get(route('reseller-portal.access', $this->reseller->portalToken()));

        $this->get(route('reseller-portal.dashboard'))->assertOk()
            ->assertSee('FAC-PLATEAU-1')->assertSee('FAC-COCODY-1')
            ->assertSee('Boutique Plateau')->assertSee('Boutique Cocody');

        $this->get(route('reseller-portal.dashboard', ['shop_id' => $cocody->id]))->assertOk()
            ->assertSee('FAC-COCODY-1')->assertDontSee('FAC-PLATEAU-1');
    }
}
