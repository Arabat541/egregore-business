<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Un compte désactivé ou verrouillé pendant qu'il est connecté perd l'accès à la
 * requête suivante (SecurityMiddleware, appliqué à tout le groupe « web »).
 */
final class WebSessionSecurityTest extends TestCase
{
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $shop          = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
    }

    public function test_deactivated_user_is_logged_out_on_next_request(): void
    {
        $this->actingAs($this->cashier)->get(route('cashier.cash-register.index'))->assertOk();

        $this->cashier->update(['is_active' => false]);

        $this->actingAs($this->cashier)->get(route('cashier.cash-register.index'))->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_locked_user_is_logged_out_on_next_request(): void
    {
        $this->cashier->update(['locked_until' => now()->addMinutes(30)]);

        $this->actingAs($this->cashier)->get(route('cashier.cash-register.index'))->assertRedirect(route('login'));
        $this->assertGuest('web');
    }
}
