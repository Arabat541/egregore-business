<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Écran Boutiques (admin) : suppression, désactivation, caisses, employés. */
final class ShopScreensTest extends TestCase
{
    private User $admin;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'caissiere', 'technicien'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
    }

    private function employee(Shop $shop, string $role = 'caissiere', array $attrs = []): User
    {
        $u = User::factory()->create(array_merge(['shop_id' => $shop->id, 'is_active' => true], $attrs));
        $u->assignRole($role);

        return $u;
    }

    private function openRegister(User $u, Shop $shop): void
    {
        DB::table('cash_registers')->insert([
            'user_id' => $u->id, 'shop_id' => $shop->id, 'date' => today()->toDateString(), 'opening_balance' => 1000,
            'status' => 'open', 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function sale(Shop $shop, ?string $at = null): void
    {
        static $n = 0;
        $n++;
        $s = Sale::create([
            'shop_id' => $shop->id, 'user_id' => $this->admin->id, 'client_type' => 'customer',
            'invoice_number' => 'FAC-SHOP-' . $n,
            'subtotal' => 1000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 1000,
            'amount_paid' => 1000, 'amount_given' => 1000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
        if ($at) {
            $s->forceFill(['created_at' => $at])->save();
        }
    }

    public function test_a_shop_with_history_cannot_be_deleted_and_shows_no_delete_button(): void
    {
        Product::factory()->create(['shop_id' => $this->shop->id]);
        $empty = Shop::create(['name' => 'Vide', 'code' => 'V1', 'is_active' => true]);

        $page = $this->actingAs($this->admin)->get(route('admin.shops.show', $this->shop))->getContent();
        $this->assertStringNotContainsString('action="' . route('admin.shops.destroy', $this->shop) . '"', $page);

        $this->delete(route('admin.shops.destroy', $this->shop))->assertSessionHas('error');
        $this->assertNotSoftDeleted($this->shop);
        $this->assertStringContainsString('Désactivez', session('error'));

        $this->get(route('admin.shops.show', $empty))
            ->assertSee('action="' . route('admin.shops.destroy', $empty) . '"', false);
        $this->delete(route('admin.shops.destroy', $empty))->assertSessionHas('success');
        $this->assertSoftDeleted($empty);
    }

    public function test_a_shop_cannot_be_deactivated_while_it_has_open_registers_or_active_staff(): void
    {
        $cashier = $this->employee($this->shop);
        $this->openRegister($cashier, $this->shop);

        $this->actingAs($this->admin)->post(route('admin.shops.toggle-status', $this->shop))->assertSessionHas('error');
        $this->assertTrue($this->shop->fresh()->is_active);
        $this->assertStringContainsString('caisse', session('error'));

        DB::table('cash_registers')->update(['status' => 'closed']);
        $this->post(route('admin.shops.toggle-status', $this->shop))->assertSessionHas('error');
        $this->assertTrue($this->shop->fresh()->is_active);
        $this->assertStringContainsString('employé', session('error'));

        $cashier->update(['is_active' => false]);
        $this->post(route('admin.shops.toggle-status', $this->shop))->assertSessionHas('success');
        $this->assertFalse($this->shop->fresh()->is_active);

        // Le bouton demande confirmation
        $this->get(route('admin.shops.index'))->assertSee('data-confirm="Réactiver', false);
    }

    public function test_index_lists_every_open_register_of_a_shop(): void
    {
        $a = $this->employee($this->shop, 'caissiere', ['name' => 'Aminata Caisse']);
        $b = $this->employee($this->shop, 'caissiere', ['name' => 'Bintou Caisse']);
        $this->openRegister($a, $this->shop);
        $this->openRegister($b, $this->shop);

        $this->actingAs($this->admin)->get(route('admin.shops.index'))
            ->assertSee('Aminata Caisse')->assertSee('Bintou Caisse')->assertSee('2 caisses ouvertes');
    }

    public function test_assign_moves_an_employee_from_another_shop_and_remove_is_gone(): void
    {
        $other = Shop::create(['name' => 'Autre', 'code' => 'A1', 'is_active' => true]);
        $tech = $this->employee($other, 'technicien', ['name' => 'Yao Technicien']);
        $busy = $this->employee($other, 'caissiere', ['name' => 'Mariam Occupee']);
        $this->openRegister($busy, $other);
        $here = $this->employee($this->shop, 'caissiere');

        $page = $this->actingAs($this->admin)->get(route('admin.shops.show', $this->shop))->getContent();
        $this->assertStringContainsString('Yao Technicien', $page);
        $this->assertStringNotContainsString('remove-user', $page);
        $this->assertStringContainsString('Caissière', $page);

        $this->post(route('admin.shops.assign-user', $this->shop), ['user_id' => $tech->id])->assertSessionHas('success');
        $this->assertSame($this->shop->id, $tech->fresh()->shop_id);

        $this->post(route('admin.shops.assign-user', $this->shop), ['user_id' => $busy->id])->assertSessionHas('error');
        $this->assertSame($other->id, $busy->fresh()->shop_id);

        $this->delete('/admin/shops/' . $this->shop->id . '/remove-user/' . $here->id);
        $this->assertSame($this->shop->id, $here->fresh()->shop_id);
    }

    public function test_unchecking_active_in_the_edit_form_deactivates_the_shop(): void
    {
        $form = ['name' => 'Boutique', 'code' => 'B1'];

        $this->actingAs($this->admin)->put(route('admin.shops.update', $this->shop), $form)->assertSessionHas('success');
        $this->assertFalse($this->shop->fresh()->is_active);

        $this->put(route('admin.shops.update', $this->shop), $form + ['is_active' => '1']);
        $this->assertTrue($this->shop->fresh()->is_active);

        $this->employee($this->shop);
        $this->put(route('admin.shops.update', $this->shop), $form)->assertSessionHas('error');
        $this->assertTrue($this->shop->fresh()->is_active);
    }

    public function test_small_defects(): void
    {
        $this->employee($this->shop, 'technicien', ['is_active' => false]);
        $page = $this->actingAs($this->admin)->get(route('admin.shops.show', $this->shop))->getContent();
        $this->assertStringContainsString('Technicien', $page);
        $this->assertStringContainsString('Inactif', $page);
        $this->assertStringNotContainsString('irréversible', $page);

        // Tableau multi-boutiques : ventes du jour, pas depuis le début
        $this->sale($this->shop);
        $this->sale($this->shop, '2026-01-05 10:00:00');
        $this->get(route('admin.shops.dashboard'))
            ->assertViewHas('totals', fn($t) => $t['sales_today'] === 1)
            ->assertSee('Ventes du jour');
    }
}
