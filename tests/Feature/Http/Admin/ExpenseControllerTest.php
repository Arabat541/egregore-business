<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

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
    private User $admin;
    private ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->shop  = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');

        $this->category = ExpenseCategory::where('shop_id', $this->shop->id)->where('name', 'Divers')->firstOrFail();
    }

    public function test_approve_sets_status_and_approver(): void
    {
        $expense = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id,
            'expense_category_id' => $this->category->id, 'amount' => 3_000,
            'description' => 'Test', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'pending',
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.expenses.approve', $expense));

        $response->assertRedirect();
        $fresh = $expense->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertSame($this->admin->id, $fresh->approved_by);
    }

    public function test_approve_records_cash_transaction_for_deferred_cash_expense(): void
    {
        $register = CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);
        $expense = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id,
            'expense_category_id' => $this->category->id, 'amount' => 2_500,
            'description' => 'Test', 'expense_date' => today(), 'payment_method' => 'cash',
            'cash_register_id' => $register->id, 'status' => 'pending',
        ]);

        $this->actingAs($this->admin)->post(route('admin.expenses.approve', $expense));

        $tx = CashTransaction::where('category', CashTransaction::CATEGORY_EXPENSE)->first();
        $this->assertNotNull($tx);
        $this->assertSame(2_500.0, (float) $tx->amount);
    }

    public function test_approve_rejects_already_processed_expense(): void
    {
        $expense = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id,
            'expense_category_id' => $this->category->id, 'amount' => 1_000,
            'description' => 'Test', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'approved', 'approved_by' => $this->admin->id, 'approved_at' => now(),
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.expenses.approve', $expense));

        $response->assertSessionHasErrors('error');
    }

    public function test_reject_sets_status_rejected(): void
    {
        $expense = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id,
            'expense_category_id' => $this->category->id, 'amount' => 1_500,
            'description' => 'Test', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'pending',
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.expenses.reject', $expense));

        $response->assertRedirect();
        $this->assertSame('rejected', $expense->fresh()->status);
    }

    public function test_show_forbidden_for_shop_scoped_admin_of_other_shop(): void
    {
        $otherShop        = Shop::create(['name' => 'Autre Boutique', 'code' => 'OTR', 'is_active' => true]);
        $shopScopedAdmin  = User::factory()->create(['shop_id' => $otherShop->id, 'is_active' => true]);
        $shopScopedAdmin->assignRole('admin');

        $expense = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id,
            'expense_category_id' => $this->category->id, 'amount' => 1_000,
            'description' => 'Test', 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => 'pending',
        ]);

        $response = $this->actingAs($shopScopedAdmin)->get(route('admin.expenses.show', $expense));

        $response->assertForbidden();
    }
}
