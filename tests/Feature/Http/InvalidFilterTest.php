<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Filtres invalides tapés dans l'adresse : jamais d'erreur 500.
 */
final class InvalidFilterTest extends TestCase
{
    private User $admin;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $shop          = Shop::create(['name' => 'Boutique', 'code' => 'TST', 'is_active' => true]);
        $this->admin   = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
    }

    public function test_unreadable_date_resets_the_filters_instead_of_crashing(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.reports.sales', ['start_date' => 'abc', 'end_date' => 'abc']))
            ->assertRedirect(route('admin.reports.sales'))
            ->assertSessionHas('error');

        $this->actingAs($this->admin)
            ->get(route('admin.reports.sales.pdf', ['start_date' => 'abc']))
            ->assertRedirect(route('admin.reports.sales.pdf'));

        $this->actingAs($this->cashier)
            ->get(route('cashier.sales.export-pdf', ['date_from' => 'abc', 'date_to' => 'abc']))
            ->assertRedirect(route('cashier.sales.export-pdf'));

        $this->actingAs($this->admin)
            ->getJson(route('admin.reports.sales', ['start_date' => 'abc']))
            ->assertStatus(422);
    }

    public function test_list_sent_instead_of_text_in_the_address_is_a_bad_request(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.products.index', ['search' => ['x']]))
            ->assertStatus(400);

        $this->actingAs($this->cashier)
            ->get('/search?q[]=x')
            ->assertStatus(400);

        // Les filtres normaux passent toujours.
        $this->actingAs($this->admin)
            ->get(route('admin.products.index', ['search' => 'x']))
            ->assertOk();
    }
}
