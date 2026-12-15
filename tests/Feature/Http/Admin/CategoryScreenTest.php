<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Écran Catégories de produits (admin). */
final class CategoryScreenTest extends TestCase
{
    private User $admin;
    private Shop $shop1;
    private Shop $shop2;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->shop1 = Shop::create(['name' => 'Boutique Une', 'code' => 'B1', 'is_active' => true]);
        $this->shop2 = Shop::create(['name' => 'Boutique Deux', 'code' => 'B2', 'is_active' => true]);
    }

    private function category(string $name, ?Shop $shop = null, array $attrs = []): Category
    {
        return Category::create(array_merge(['name' => $name, 'shop_id' => $shop?->id, 'is_global' => $shop === null, 'is_active' => true], $attrs));
    }

    public function test_a_category_whose_products_are_all_deleted_cannot_be_deleted(): void
    {
        $cat = $this->category('Telephone', $this->shop2);
        $p = Product::factory()->create(['shop_id' => $this->shop2->id, 'category_id' => $cat->id]);
        $p->delete();

        $page = $this->actingAs($this->admin)->get(route('admin.categories.index'))->getContent();
        $this->assertStringNotContainsString('<form action="' . route('admin.categories.destroy', $cat) . '"', $page);

        $this->delete(route('admin.categories.destroy', $cat))->assertSessionHas('error');
        $this->assertNotNull(Category::find($cat->id));
        $this->assertNotNull(Product::withTrashed()->find($p->id));

        $empty = $this->category('Vide');
        $this->get(route('admin.categories.index'))->assertSee('<form action="' . route('admin.categories.destroy', $empty) . '"', false);
    }

    public function test_unchecking_active_deactivates_the_category(): void
    {
        $cat = $this->category('Micro');

        $this->actingAs($this->admin)->put(route('admin.categories.update', $cat), ['name' => 'Micro'])->assertSessionHas('success');
        $this->assertFalse($cat->fresh()->is_active);

        $this->post(route('admin.categories.store'), ['name' => 'Baffe']);
        $this->assertFalse(Category::where('name', 'Baffe')->first()->is_active);
    }

    public function test_edit_button_survives_line_breaks_and_quotes(): void
    {
        $this->category('Coque "luxe"', null, ['description' => "Ligne 1\nL'autre ligne"]);

        $page = $this->actingAs($this->admin)->get(route('admin.categories.index'))->getContent();
        $this->assertStringNotContainsString("onclick=\"editCategory(", $page);
        $this->assertStringContainsString('data-description="Ligne 1' . "\n" . 'L&#039;autre ligne"', $page);
    }

    public function test_color_field_is_gone(): void
    {
        $this->actingAs($this->admin)->get(route('admin.categories.index'))->assertDontSee('name="color"', false);
    }

    public function test_shop_filter_shows_categories_used_by_that_shops_products_with_counts(): void
    {
        $ecran = $this->category('Ecran', $this->shop1);
        Product::factory()->count(2)->create(['shop_id' => $this->shop1->id, 'category_id' => $ecran->id]);
        Product::factory()->count(3)->create(['shop_id' => $this->shop2->id, 'category_id' => $ecran->id]);
        $this->category('Seulement Une', $this->shop1);

        $this->actingAs($this->admin)->get(route('admin.categories.index', ['shop_id' => $this->shop2->id]))
            ->assertSee('Ecran')->assertDontSee('Seulement Une')
            ->assertSee('B1 : 2')->assertSee('B2 : 3');
    }

    public function test_duplicate_name_is_refused_whatever_the_shop_accents_or_case(): void
    {
        $this->category('Batterie', $this->shop1);

        $this->actingAs($this->admin)->post(route('admin.categories.store'), ['name' => 'BATTERIE', 'shop_id' => $this->shop1->id, 'is_active' => '1'])
            ->assertSessionHasErrors('name');
        // Même nom dans une autre boutique : refusé aussi (sinon « ÉCRAN » et « ECRAN » cohabitent).
        $this->post(route('admin.categories.store'), ['name' => 'Batterie', 'shop_id' => $this->shop2->id, 'is_active' => '1'])
            ->assertSessionHasErrors(['name' => 'Une catégorie « Batterie » existe déjà (Boutique Une).']);

        $this->category('Ecran');
        $this->post(route('admin.categories.store'), ['name' => 'écran', 'shop_id' => $this->shop2->id, 'is_active' => '1'])
            ->assertSessionHasErrors(['name' => 'Une catégorie « Ecran » existe déjà (toutes les boutiques).']);
        $this->assertSame(2, Category::count());
    }

    public function test_editing_a_category_keeps_its_own_name(): void
    {
        $cat = $this->category('Écran', $this->shop1);

        $this->actingAs($this->admin)->put(route('admin.categories.update', $cat), ['name' => 'ÉCRAN', 'is_active' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame('ÉCRAN', $cat->fresh()->name);
    }

    public function test_category_form_is_protected_against_double_click(): void
    {
        $this->actingAs($this->admin)->get(route('admin.categories.index'))->assertOk()
            ->assertSee('id="categoryForm" class="js-once"', false)
            ->assertSee("form.js-once", false);
    }
}
