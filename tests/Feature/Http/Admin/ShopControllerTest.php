<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ShopControllerTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    public function test_guest_cannot_access_shops(): void
    {
        $response = $this->get(route('admin.shops.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_store_generates_code_when_not_provided(): void
    {
        $response = $this->actingAs($this->admin)->post(route('admin.shops.store'), [
            'name' => 'Boutique Plateau',
        ]);

        $shop = Shop::where('name', 'Boutique Plateau')->first();
        $this->assertNotNull($shop);
        $this->assertNotEmpty($shop->code);
        $response->assertRedirect(route('admin.shops.show', $shop));
    }

    public function test_store_generated_codes_are_unique_for_similar_names(): void
    {
        $this->actingAs($this->admin)->post(route('admin.shops.store'), ['name' => 'Boutique Plateau']);
        $this->actingAs($this->admin)->post(route('admin.shops.store'), ['name' => 'Boutique Plateau Nord']);

        $codes = Shop::where('name', 'like', 'Boutique Plateau%')->pluck('code');
        $this->assertSame($codes->count(), $codes->unique()->count());
    }

    public function test_destroy_is_blocked_when_shop_has_users(): void
    {
        $shop = Shop::create(['name' => 'Boutique Avec Staff', 'code' => 'BAS', 'is_active' => true]);
        User::factory()->create(['shop_id' => $shop->id]);

        $response = $this->actingAs($this->admin)->delete(route('admin.shops.destroy', $shop));

        $response->assertSessionHas('error');
        $this->assertDatabaseHas('shops', ['id' => $shop->id]);
    }

    public function test_assign_user_rejects_admin_role(): void
    {
        $shop      = Shop::create(['name' => 'Boutique X', 'code' => 'BX', 'is_active' => true]);
        $otherAdmin = User::factory()->create(['is_active' => true]);
        $otherAdmin->assignRole('admin');

        $response = $this->actingAs($this->admin)->post(route('admin.shops.assign-user', $shop), [
            'user_id' => $otherAdmin->id,
        ]);

        $response->assertSessionHas('error');
        $this->assertNull($otherAdmin->fresh()->shop_id);
    }

    public function test_index_shows_today_cash_snapshot_per_shop(): void
    {
        $shop = Shop::create(['name' => 'Boutique Snapshot', 'code' => 'SNP', 'is_active' => true]);
        $product = Product::factory()->create(['shop_id' => $shop->id, 'purchase_price' => 1_000, 'normal_price' => 3_000]);

        $sale = Sale::create([
            'shop_id'         => $shop->id,
            'user_id'         => $this->admin->id,
            'client_type'     => 'customer',
            'subtotal'        => 3_000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'total_amount'    => 3_000,
            'amount_paid'     => 3_000,
            'amount_given'    => 3_000,
            'amount_due'      => 0,
            'payment_status'  => 'paid',
            'payment_method'  => 'cash',
        ]);
        SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id,
            'quantity' => 1, 'unit_price' => 3_000, 'total_price' => 3_000,
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.shops.index'));

        $response->assertOk();
        $response->assertViewHas('shopCashData', function ($data) use ($shop) {
            return (float) $data[$shop->id]['today_sales'] === 3_000.0
                && (float) $data[$shop->id]['today_ca'] === 3_000.0;
        });
    }

    public function test_dashboard_computes_profit_after_costs(): void
    {
        $shop = Shop::create(['name' => 'Boutique Profit', 'code' => 'PRF', 'is_active' => true]);
        $product = Product::factory()->create(['shop_id' => $shop->id, 'purchase_price' => 1_000, 'normal_price' => 3_000]);

        $sale = Sale::create([
            'shop_id'         => $shop->id,
            'user_id'         => $this->admin->id,
            'client_type'     => 'customer',
            'subtotal'        => 3_000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'total_amount'    => 3_000,
            'amount_paid'     => 3_000,
            'amount_given'    => 3_000,
            'amount_due'      => 0,
            'payment_status'  => 'paid',
            'payment_method'  => 'cash',
        ]);
        SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id,
            'quantity' => 1, 'unit_price' => 3_000, 'total_price' => 3_000,
        ]);

        // ShopObserver crée déjà des catégories de dépenses par défaut à la création
        // de la boutique — on en réutilise une plutôt que d'en dupliquer une.
        $category = ExpenseCategory::where('shop_id', $shop->id)->firstOrFail();
        Expense::create([
            'shop_id'              => $shop->id,
            'user_id'              => $this->admin->id,
            'expense_category_id'  => $category->id,
            'amount'               => 500,
            'description'          => 'Frais divers',
            'expense_date'         => today(),
            'payment_method'       => 'cash',
            'status'               => 'approved',
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.shops.dashboard'));

        $response->assertOk();
        // Revenue 3000, coût achat 1000, dépenses 500 => profit attendu 1500
        $response->assertViewHas('shops', function ($shops) use ($shop) {
            $s = $shops->firstWhere('id', $shop->id);
            return (float) $s->today_revenue === 3_000.0 && (float) $s->today_profit === 1_500.0;
        });
    }

    public function test_dashboard_includes_repair_revenue_in_profit(): void
    {
        $shop = Shop::create(['name' => 'Boutique Repair', 'code' => 'RPR', 'is_active' => true]);
        $customer = Customer::factory()->create(['shop_id' => $shop->id]);
        Repair::create([
            'shop_id'      => $shop->id,
            'customer_id'  => $customer->id,
            'created_by'   => $this->admin->id,
            'device_type'  => 'phone',
            'device_brand' => 'Samsung',
            'device_model' => 'A10',
            'reported_issue' => 'Écran cassé',
            'diagnosis'    => 'Écran à remplacer',
            'status'       => Repair::STATUS_DELIVERED,
            'labor_cost'   => 2_000,
            'parts_cost'   => 1_000,
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.shops.dashboard'));

        $response->assertViewHas('shops', function ($shops) use ($shop) {
            $s = $shops->firstWhere('id', $shop->id);
            return (float) $s->today_revenue === 3_000.0 && (float) $s->today_profit === 3_000.0;
        });
    }
}
