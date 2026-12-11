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
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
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
}
