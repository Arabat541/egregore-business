<?php

declare(strict_types=1);

namespace Tests\Feature\Views;

use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Le bouton activer/désactiver de la liste des utilisateurs doit vraiment fonctionner. */
final class UserToggleStatusFormTest extends TestCase
{
    public function test_toggle_button_form_switches_the_account(): void
    {
        foreach (['admin', 'caissiere', 'technicien'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $shop  = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');
        $cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $cashier->assignRole('caissiere');

        $html = $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()->getContent();

        // Rejoue le formulaire tel que le navigateur l'envoie : son action, sa méthode, ses champs.
        $action = route('admin.users.toggle-status', $cashier);
        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        $form = null;
        foreach ($dom->getElementsByTagName('form') as $candidate) {
            if ($candidate->getAttribute('action') === $action) {
                $form = $candidate;
            }
        }
        $this->assertNotNull($form, 'Formulaire activer/désactiver introuvable');
        $this->assertSame('post', strtolower($form->getAttribute('method')));

        $fields = [];
        foreach ($form->getElementsByTagName('input') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $this->post($action, $fields)->assertRedirect();
        $this->assertFalse((bool) $cashier->fresh()->is_active);
    }
}
