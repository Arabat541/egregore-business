<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Couper un compte doit couper TOUS ses accès, y compris l'application mobile. */
final class UserAccessRevocationTest extends TestCase
{
    private User $admin;
    private User $technician;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'caissiere', 'technicien'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $this->shop  = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->technician = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->technician->assignRole('technicien');
    }

    private function apiMe(string $token)
    {
        $this->app['auth']->forgetGuards(); // chaque appel = une nouvelle requête de l'application
        return $this->withHeader('Authorization', "Bearer {$token}")->getJson(route('api.me'));
    }

    public function test_deactivating_a_user_cuts_their_mobile_access(): void
    {
        $token = $this->technician->createToken('telephone')->plainTextToken;
        $this->apiMe($token)->assertOk();

        $this->actingAs($this->admin)->post(route('admin.users.toggle-status', $this->technician));

        $this->assertSame(0, $this->technician->tokens()->count());
        $this->apiMe($token)->assertUnauthorized();
    }

    public function test_reactivating_a_user_does_not_revive_old_mobile_tokens(): void
    {
        $token = $this->technician->createToken('telephone-perdu')->plainTextToken;

        $this->actingAs($this->admin)->post(route('admin.users.toggle-status', $this->technician)); // désactivé
        $this->actingAs($this->admin)->post(route('admin.users.toggle-status', $this->technician)); // réactivé

        $this->assertTrue((bool) $this->technician->fresh()->is_active);
        $this->apiMe($token)->assertUnauthorized(); // il doit se reconnecter
    }

    public function test_changing_the_password_cuts_mobile_access(): void
    {
        $token = $this->technician->createToken('telephone')->plainTextToken;

        $this->actingAs($this->admin)->put(route('admin.users.update', $this->technician), [
            'name' => $this->technician->name, 'email' => $this->technician->email, 'role' => 'technicien',
            'shop_id' => $this->shop->id, 'is_active' => '1',
            'password' => 'NouveauMotDePasse1', 'password_confirmation' => 'NouveauMotDePasse1',
        ])->assertSessionHasNoErrors();

        $this->apiMe($token)->assertUnauthorized();
    }

    public function test_editing_a_deactivated_user_keeps_them_deactivated(): void
    {
        $this->technician->update(['is_active' => false]);

        // Le formulaire n'envoie pas la case « actif » quand elle est décochée.
        $this->actingAs($this->admin)->put(route('admin.users.update', $this->technician), [
            'name' => $this->technician->name, 'email' => $this->technician->email, 'role' => 'technicien',
            'shop_id' => $this->shop->id, 'phone' => '0700000099',
        ])->assertSessionHasNoErrors();

        $fresh = $this->technician->fresh();
        $this->assertSame('0700000099', $fresh->phone);
        $this->assertFalse((bool) $fresh->is_active);
    }
}
