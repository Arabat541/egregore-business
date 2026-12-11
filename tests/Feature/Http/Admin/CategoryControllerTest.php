<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Category;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CategoryControllerTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    public function test_update_without_parent_field_saves_the_category(): void
    {
        $category = Category::factory()->create(['name' => 'Ancien nom']);

        // Le formulaire peut ne pas envoyer parent_id du tout.
        $response = $this->actingAs($this->admin)->put(route('admin.categories.update', $category), [
            'name' => 'Nouveau nom',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $this->assertSame('Nouveau nom', $category->fresh()->name);
    }

    public function test_update_refuses_category_as_its_own_parent(): void
    {
        $category = Category::factory()->create(['name' => 'Câbles']);

        $response = $this->actingAs($this->admin)->put(route('admin.categories.update', $category), [
            'name'      => 'Câbles',
            'parent_id' => (string) $category->id,
        ]);

        $response->assertSessionHas('error');
        $this->assertNull($category->fresh()->parent_id);
    }
}
