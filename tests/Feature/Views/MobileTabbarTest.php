<?php

declare(strict_types=1);

namespace Tests\Feature\Views;

use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Barre d'onglets du téléphone : les bons onglets par rôle, l'onglet de la page courante en évidence. */
final class MobileTabbarTest extends TestCase
{
    private function userWithRole(?string $role): User
    {
        $shop = Shop::create(['name' => 'Boutique A', 'code' => 'SHA' . random_int(100, 999), 'is_active' => true]);
        $user = User::factory()->create(['shop_id' => $role === 'admin' ? null : $shop->id, 'is_active' => true]);
        if ($role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            $user->assignRole($role);
        }

        return $user;
    }

    /** @return array{0: list<string>, 1: list<string>, 2: string} libellés, liens, libellé de l'onglet actif */
    private function tabsOf(string $html): array
    {
        $this->assertSame(1, preg_match('#<nav class="mobile-tabbar[^"]*"[^>]*>(.*?)</nav>#s', $html, $m), 'Barre d\'onglets absente');
        preg_match_all('#<span class="mobile-tab-label">([^<]+)</span>#', $m[1], $labels);
        preg_match_all('#<a [^>]*href="([^"]+)"#', $m[1], $links);
        preg_match('#class="mobile-tab active"[^>]*>.*?<span class="mobile-tab-label">([^<]+)</span>#s', $m[1], $active);

        return [$labels[1], $links[1], $active[1] ?? ''];
    }

    public function test_cashier_tabs(): void
    {
        $html = $this->actingAs($this->userWithRole('caissiere'))->get(route('cashier.dashboard'))->assertOk()->getContent();
        [$labels, $links, $active] = $this->tabsOf($html);

        $this->assertSame(['Accueil', 'Vente', 'Réparation', 'Caisse', 'Plus'], $labels);
        $this->assertSame([route('cashier.dashboard'), route('cashier.sales.create'), route('cashier.repairs.create'), route('cashier.cash-register.index')], $links);
        $this->assertSame('Accueil', $active);
    }

    public function test_technician_tabs(): void
    {
        $html = $this->actingAs($this->userWithRole('technicien'))->get(route('technician.repairs.index'))->assertOk()->getContent();
        [$labels, $links, $active] = $this->tabsOf($html);

        $this->assertSame(['Accueil', 'Réparations', 'Déductions SAV', 'Plus'], $labels);
        $this->assertSame([route('technician.dashboard'), route('technician.repairs.index'), route('technician.sav-deductions')], $links);
        $this->assertSame('Réparations', $active);
    }

    public function test_admin_tabs(): void
    {
        $html = $this->actingAs($this->userWithRole('admin'))->get(route('admin.reports.sales'))->assertOk()->getContent();
        [$labels, $links, $active] = $this->tabsOf($html);

        $this->assertSame(['Accueil', 'Rapports', 'Produits', 'Transferts', 'Plus'], $labels);
        $this->assertSame([route('admin.dashboard'), route('admin.reports.index'), route('admin.products.index'), route('admin.stock-transfers.index')], $links);
        $this->assertSame('Rapports', $active);
    }

    public function test_page_without_role_tabs_still_renders(): void
    {
        $this->actingAs($this->userWithRole(null))->get(route('profile.edit'))->assertOk()
            ->assertDontSee('class="mobile-tabbar', false);
    }
}
