<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ExpenseControllerTest extends TestCase
{
    private Shop $shop;
    private User $cashier;
    private ExpenseCategory $autoApprovedCategory;
    private ExpenseCategory $requiresApprovalCategory;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop    = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');

        // Créées automatiquement par ShopObserver::created()
        $this->autoApprovedCategory     = ExpenseCategory::where('shop_id', $this->shop->id)->where('name', 'Divers')->firstOrFail();
        $this->requiresApprovalCategory = ExpenseCategory::where('shop_id', $this->shop->id)->where('name', 'Salaires')->firstOrFail();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'expense_category_id' => $this->autoApprovedCategory->id,
            'amount'              => 5_000,
            'description'         => 'Achat fournitures',
            'expense_date'        => today()->format('Y-m-d'),
            'payment_method'      => 'bank_transfer',
        ], $overrides);
    }

    public function test_store_auto_approves_when_category_does_not_require_approval(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload());

        $expense = Expense::first();
        $response->assertRedirect(route('cashier.expenses.index'));
        $this->assertSame('approved', $expense->status);
        $this->assertNotNull($expense->approved_at);
    }

    public function test_store_leaves_expense_pending_when_category_requires_approval(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload([
            'expense_category_id' => $this->requiresApprovalCategory->id,
        ]));

        $expense = Expense::first();
        $response->assertRedirect(route('cashier.expenses.index'));
        $this->assertSame('pending', $expense->status);
        $this->assertNull($expense->approved_at);
    }

    public function test_store_cash_payment_requires_open_register(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload([
            'payment_method' => 'cash',
        ]));

        $response->assertSessionHas('error');
        $this->assertSame(0, Expense::count());
    }

    public function test_store_cash_payment_with_open_register_records_cash_transaction(): void
    {
        CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today(),
            'opening_balance' => 10_000, 'status' => 'open', 'opened_at' => now(),
        ]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload([
            'payment_method' => 'cash',
        ]));

        $expense = Expense::first();
        $response->assertRedirect(route('cashier.expenses.index'));
        $this->assertSame('approved', $expense->status);
        $this->assertNotNull($expense->cash_register_id);

        $tx = CashTransaction::where('category', CashTransaction::CATEGORY_EXPENSE)->first();
        $this->assertNotNull($tx);
        $this->assertSame(5_000.0, (float) $tx->amount);
    }

    public function test_store_mobile_money_expense_goes_out_of_the_register(): void
    {
        $this->openRegister(0);

        $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload([
            'payment_method' => 'mobile_money',
        ]))->assertRedirect(route('cashier.expenses.index'));

        $tx = CashTransaction::where('category', CashTransaction::CATEGORY_EXPENSE)->firstOrFail();
        $this->assertSame('mobile_money', $tx->payment_method);
        $this->assertSame(5_000.0, (float) $tx->amount);
        $this->assertNotNull(Expense::firstOrFail()->cash_register_id);
    }

    public function test_store_mobile_money_expense_requires_open_register(): void
    {
        $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload([
            'payment_method' => 'mobile_money',
        ]))->assertSessionHas('error');

        $this->assertSame(0, Expense::count());
    }

    public function test_update_rejects_non_pending_expense(): void
    {
        $expense = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id,
            'expense_category_id' => $this->autoApprovedCategory->id, 'amount' => 1_000,
            'description' => 'Test', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'approved', 'approved_by' => $this->cashier->id, 'approved_at' => now(),
        ]);

        $response = $this->actingAs($this->cashier)->put(route('cashier.expenses.update', $expense), $this->payload([
            'amount' => 2_000,
        ]));

        $response->assertSessionHas('error');
        $this->assertSame(1_000.0, (float) $expense->fresh()->amount);
    }

    public function test_destroy_removes_pending_expense(): void
    {
        $expense = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id,
            'expense_category_id' => $this->requiresApprovalCategory->id, 'amount' => 1_000,
            'description' => 'Test', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'pending',
        ]);

        $response = $this->actingAs($this->cashier)->delete(route('cashier.expenses.destroy', $expense));

        $response->assertRedirect(route('cashier.expenses.index'));
        $this->assertSoftDeleted('expenses', ['id' => $expense->id]);
    }

    public function test_store_category_rejects_duplicate_name(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.expenses.categories.store'), [
            'name'  => 'Divers',
            'color' => '#000000',
        ]);

        $response->assertSessionHasErrors('name');
    }

    public function test_store_category_creates_new_category(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.expenses.categories.store'), [
            'name'  => 'Marketing',
            'color' => '#123456',
        ]);

        $response->assertRedirect();
        $this->assertSame(1, ExpenseCategory::where('shop_id', $this->shop->id)->where('name', 'Marketing')->count());
    }

    public function test_destroy_category_rejects_when_in_use(): void
    {
        Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id,
            'expense_category_id' => $this->autoApprovedCategory->id, 'amount' => 500,
            'description' => 'Test', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'approved',
        ]);

        $response = $this->actingAs($this->cashier)->delete(route('cashier.expenses.categories.destroy', $this->autoApprovedCategory));

        $response->assertSessionHasErrors('category');
        $this->assertNotNull($this->autoApprovedCategory->fresh());
    }

    public function test_receipt_rejects_svg_files_that_can_carry_scripts(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.domain)</script></svg>';

        $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload([
            'receipt_image' => \Illuminate\Http\UploadedFile::fake()->createWithContent('recu.svg', $svg),
        ]))->assertSessionHasErrors('receipt_image');
        $this->assertSame(0, Expense::count());

        $pending = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id,
            'expense_category_id' => $this->requiresApprovalCategory->id, 'amount' => 1_000,
            'description' => 'Test', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'pending',
        ]);
        $this->actingAs($this->cashier)->put(route('cashier.expenses.update', $pending), $this->payload([
            'receipt_image' => \Illuminate\Http\UploadedFile::fake()->createWithContent('recu.svg', $svg),
        ]))->assertSessionHasErrors('receipt_image');
        $this->assertNull($pending->fresh()->receipt_image);

        // Une vraie photo reste acceptée.
        $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload([
            'receipt_image' => \Illuminate\Http\UploadedFile::fake()->image('recu.jpg'),
        ]))->assertSessionHasNoErrors();
        $this->assertNotNull(Expense::latest('id')->first()->receipt_image);
    }

    public function test_update_refuses_category_of_another_shop(): void
    {
        $other = Shop::create(['name' => 'Autre', 'code' => 'AUT', 'is_active' => true]);
        $foreign = ExpenseCategory::where('shop_id', $other->id)->where('name', 'Divers')->firstOrFail();
        $expense = Expense::create($this->payload([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id,
            'expense_category_id' => $this->requiresApprovalCategory->id, 'status' => 'pending',
        ]));

        $this->actingAs($this->cashier)
            ->put(route('cashier.expenses.update', $expense), $this->payload(['expense_category_id' => $foreign->id]))
            ->assertSessionHasErrors('expense_category_id');

        $this->assertSame($this->requiresApprovalCategory->id, $expense->fresh()->expense_category_id);
    }

    public function test_new_category_gets_a_displayable_default_icon(): void
    {
        $this->actingAs($this->cashier)->post(route('cashier.expenses.categories.store'), [
            'name' => 'Nettoyage', 'color' => '#123456',
        ]);

        $this->assertSame('bi-tag', ExpenseCategory::where('name', 'Nettoyage')->value('icon'));
    }

    public function test_category_edit_form_can_deactivate_a_category(): void
    {
        $html = $this->actingAs($this->cashier)->get(route('cashier.expenses.categories'))->assertOk()->getContent();

        // Une case décochée n'est pas envoyée : sans ce champ caché, « Active » ne se décoche jamais.
        $this->assertStringContainsString('<input type="hidden" name="is_active" value="0">', $html);
    }

    public function test_categories_page_shows_real_budget_overrun_on_approved_expenses(): void
    {
        $this->autoApprovedCategory->update(['monthly_budget' => 1_000]);
        foreach ([[1_500, 'approved'], [9_000, 'rejected']] as [$amount, $status]) {
            Expense::create($this->payload([
                'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id,
                'amount' => $amount, 'status' => $status,
            ]));
        }

        $response = $this->actingAs($this->cashier)->get(route('cashier.expenses.categories'));

        $response->assertOk()->assertSee('150% utilisé');
    }

    public function test_show_names_the_cash_register_owner(): void
    {
        $register = CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => '2026-12-01',
            'opening_balance' => 0, 'status' => 'closed', 'opened_at' => now(),
        ]);
        $expense = Expense::create($this->payload([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'status' => 'approved',
            'payment_method' => 'cash', 'cash_register_id' => $register->id,
        ]));

        $this->actingAs($this->cashier)->get(route('cashier.expenses.show', $expense))
            ->assertOk()
            ->assertSee('Caisse de ' . $this->cashier->name)
            ->assertSee('01/12/2026');
    }

    public function test_cashier_cannot_set_approval_or_budget_on_new_category(): void
    {
        $this->actingAs($this->cashier)->post(route('cashier.expenses.categories.store'), [
            'name' => 'Achats divers', 'color' => '#123456',
            'requires_approval' => 0, 'monthly_budget' => 50_000,
        ]);

        $category = ExpenseCategory::where('name', 'Achats divers')->firstOrFail();
        // Nouvelle catégorie de caissière : approbation admin tant que l'admin n'en décide pas autrement.
        $this->assertTrue($category->requires_approval);
        $this->assertNull($category->monthly_budget);
    }

    public function test_cashier_cannot_change_approval_or_budget_of_existing_category(): void
    {
        $this->actingAs($this->cashier)->put(route('cashier.expenses.categories.update', $this->requiresApprovalCategory), [
            'name' => 'Salaires', 'color' => '#20c997',
            'requires_approval' => 0, 'monthly_budget' => 1,
        ])->assertSessionHasNoErrors();

        $fresh = $this->requiresApprovalCategory->fresh();
        $this->assertTrue($fresh->requires_approval);
        $this->assertNull($fresh->monthly_budget);
    }

    public function test_category_forms_offer_only_displayable_icons(): void
    {
        $html = $this->actingAs($this->cashier)->get(route('cashier.expenses.categories'))->assertOk()->getContent();

        $this->assertStringNotContainsString('value="fa-', $html);
        $this->assertStringNotContainsString('name="requires_approval"', $html);
        $this->assertStringNotContainsString('name="monthly_budget"', $html);
    }

    private function openRegister(float $opening): CashRegister
    {
        return CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today(),
            'opening_balance' => $opening, 'status' => 'open', 'opened_at' => now(),
        ]);
    }

    public function test_create_form_blocks_double_submit(): void
    {
        $this->actingAs($this->cashier)->get(route('cashier.expenses.create'))
            ->assertOk()
            ->assertSee('id="expenseSubmitBtn"', false)
            ->assertSee('expenseSubmitBtn.disabled = true', false);
    }

    public function test_edit_button_only_for_own_pending_expenses(): void
    {
        $rejected = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id,
            'expense_category_id' => $this->requiresApprovalCategory->id, 'amount' => 1_000,
            'description' => 'Rejetee', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'rejected', 'approved_by' => $this->cashier->id, 'approved_at' => now(),
        ]);

        $this->actingAs($this->cashier)->get(route('cashier.expenses.index'))
            ->assertOk()->assertDontSee(route('cashier.expenses.edit', $rejected), false);
        $this->actingAs($this->cashier)->get(route('cashier.expenses.show', $rejected))
            ->assertOk()->assertDontSee(route('cashier.expenses.edit', $rejected), false);
    }

    public function test_colleague_cannot_edit_or_delete_someone_elses_pending_expense(): void
    {
        $colleague = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $colleague->assignRole('caissiere');
        $expense = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id,
            'expense_category_id' => $this->requiresApprovalCategory->id, 'amount' => 1_000,
            'description' => 'A moi', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'pending',
        ]);

        $this->actingAs($colleague)->get(route('cashier.expenses.show', $expense))
            ->assertOk()->assertDontSee(route('cashier.expenses.edit', $expense), false);
        $this->actingAs($colleague)->get(route('cashier.expenses.edit', $expense))->assertSessionHas('error');
        $this->actingAs($colleague)->put(route('cashier.expenses.update', $expense), $this->payload([
            'expense_category_id' => $this->requiresApprovalCategory->id, 'amount' => 9_000,
        ]))->assertSessionHas('error');
        $this->actingAs($colleague)->delete(route('cashier.expenses.destroy', $expense))->assertSessionHas('error');

        $this->assertSame(1_000.0, (float) $expense->fresh()->amount);
        $this->assertNotSoftDeleted('expenses', ['id' => $expense->id]);
    }

    public function test_cash_expense_above_cash_in_drawer_is_refused(): void
    {
        $register = $this->openRegister(3_000);
        // Une entrée Mobile Money n'est pas de l'argent dans le tiroir.
        $register->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_SALE, 50_000, 'mobile_money');

        $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload([
            'payment_method' => 'cash', 'amount' => 5_000,
        ]))->assertSessionHas('error', fn ($m) => str_contains($m, '3 000'))
          ->assertSessionHasInput('description', 'Achat fournitures');

        $this->assertSame(0, Expense::count());

        $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload([
            'payment_method' => 'cash', 'amount' => 3_000,
        ]));
        $this->assertSame(1, Expense::count());
    }

    public function test_refused_expense_keeps_no_orphan_receipt(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $this->actingAs($this->cashier)->post(route('cashier.expenses.store'), $this->payload([
            'payment_method' => 'cash',
            'receipt_image'  => \Illuminate\Http\UploadedFile::fake()->image('recu.jpg'),
        ]))->assertSessionHas('error');

        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('public')->allFiles());
    }

    public function test_index_shows_cashier_column_and_payment_method_filter(): void
    {
        Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id,
            'expense_category_id' => $this->autoApprovedCategory->id, 'amount' => 1_000,
            'description' => 'Virement', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'approved', 'approved_by' => $this->cashier->id, 'approved_at' => now(),
        ]);

        $this->actingAs($this->cashier)->get(route('cashier.expenses.index'))
            ->assertOk()
            ->assertSee('Caissière')
            ->assertSee($this->cashier->name)
            ->assertSee('name="payment_method"', false);
    }
}
