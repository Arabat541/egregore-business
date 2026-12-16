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
