<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Écran Utilisateurs (admin) : liste, formulaire, suppression. */
final class UserScreensTest extends TestCase
{
    private User $admin;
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
    }

    private function employee(string $role = 'caissiere', array $attrs = []): User
    {
        $u = User::factory()->create(array_merge(['shop_id' => $this->shop->id, 'is_active' => true], $attrs));
        $u->assignRole($role);

        return $u;
    }

    private function giveHistory(User $u): void
    {
        DB::table('cash_registers')->insert([
            'user_id' => $u->id, 'date' => '2026-06-01', 'opening_balance' => 0,
            'status' => 'closed', 'opened_at' => '2026-06-01 08:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'Awa', 'email' => 'awa@example.com', 'phone' => '0700000000',
            'password' => 'secret123', 'password_confirmation' => 'secret123',
            'role' => 'caissiere', 'shop_id' => $this->shop->id, 'is_active' => '1',
        ], $over);
    }

    public function test_a_user_with_history_cannot_be_deleted_and_has_no_delete_button(): void
    {
        $worked = $this->employee();
        $this->giveHistory($worked);
        $fresh = $this->employee('technicien');

        $page = $this->actingAs($this->admin)->get(route('admin.users.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('action="' . route('admin.users.destroy', $worked) . '"', $page);
        $this->assertStringContainsString('action="' . route('admin.users.destroy', $fresh) . '"', $page);

        $this->delete(route('admin.users.destroy', $worked))->assertSessionHas('error');
        $this->assertNotSoftDeleted($worked);
        $this->assertStringContainsString('Désactivez', session('error'));

        $this->delete(route('admin.users.destroy', $fresh))->assertSessionHas('success');
        $this->assertSoftDeleted($fresh);
    }

    public function test_the_admin_role_cannot_be_forced_through_the_form(): void
    {
        $this->actingAs($this->admin)->post(route('admin.users.store'), $this->payload(['role' => 'admin']))
            ->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'awa@example.com']);

        $cashier = $this->employee();
        $this->put(route('admin.users.update', $cashier), $this->payload(['role' => 'admin', 'email' => $cashier->email]))
            ->assertSessionHasErrors('role');
        $this->assertFalse($cashier->fresh()->hasRole('admin'));
    }

    public function test_admin_rows_show_no_action_buttons(): void
    {
        $otherAdmin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $otherAdmin->assignRole('admin');

        $page = $this->actingAs($this->admin)->get(route('admin.users.index'))->getContent();
        foreach ([$this->admin, $otherAdmin] as $a) {
            $this->assertStringNotContainsString(route('admin.users.edit', $a), $page);
            $this->assertStringNotContainsString(route('admin.users.toggle-status', $a), $page);
            $this->assertStringNotContainsString(route('admin.users.destroy', $a) . '"', $page);
        }
    }

    public function test_the_list_has_a_filter_bar_that_filters(): void
    {
        $this->employee('caissiere', ['name' => 'Fatou Caisse']);
        $this->employee('technicien', ['name' => 'Kouame Tech', 'is_active' => false]);

        $page = $this->actingAs($this->admin)->get(route('admin.users.index'))->getContent();
        $this->assertStringContainsString('name="search"', $page);
        $this->assertStringContainsString('name="role"', $page);
        $this->assertStringContainsString('name="status"', $page);

        $this->get(route('admin.users.index', ['status' => 'inactive']))
            ->assertSee('Kouame Tech')->assertDontSee('Fatou Caisse');
        $this->get(route('admin.users.index', ['role' => 'caissiere', 'search' => 'Fatou']))
            ->assertSee('Fatou Caisse')->assertDontSee('Kouame Tech');
        $this->get(route('admin.users.index', ['search' => 'zzz']))
            ->assertSee('Aucun utilisateur ne correspond à ces filtres.');
    }

    public function test_unchecked_active_box_stays_unchecked_after_a_validation_error(): void
    {
        $cashier = $this->employee();
        $taken = $this->employee();

        $this->actingAs($this->admin)
            ->from(route('admin.users.edit', $cashier))
            ->put(route('admin.users.update', $cashier), [
                'name' => $cashier->name, 'email' => $taken->email, 'role' => 'caissiere',
                'shop_id' => $this->shop->id, // is_active décoché : absent
            ])->assertSessionHasErrors('email');

        $page = $this->get(route('admin.users.edit', $cashier))->getContent();
        $this->assertDoesNotMatchRegularExpression('/name="is_active" value="1"\s+checked/', $page);
    }

    public function test_small_defects(): void
    {
        // Téléphone affiché, message vide sur toute la largeur
        $this->employee('caissiere', ['phone' => '0711223344']);
        $page = $this->actingAs($this->admin)->get(route('admin.users.index'))->getContent();
        $this->assertStringContainsString('0711223344', $page);
        $this->get(route('admin.users.index', ['search' => 'zzz']))->assertSee('colspan="8"', false);

        // E-mail d'un compte supprimé : message explicite
        $gone = $this->employee('caissiere', ['email' => 'parti@example.com']);
        $gone->delete();
        $this->post(route('admin.users.store'), $this->payload(['email' => 'parti@example.com']))
            ->assertSessionHasErrors(['email' => 'Cet e-mail appartient à un compte supprimé. Utilisez une autre adresse.']);

        // Boutique désactivée : reste proposée pour l'employé qui y est
        $closed = Shop::create(['name' => 'Fermée', 'code' => 'F1', 'is_active' => false]);
        $there = $this->employee('caissiere', ['shop_id' => $closed->id]);
        $this->get(route('admin.users.edit', $there))
            ->assertSee('<option value="' . $closed->id . '"', false);
    }
}
