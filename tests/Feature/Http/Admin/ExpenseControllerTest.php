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
            'opening_balance' => 10_000, 'status' => 'open', 'opened_at' => now(),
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

    private function pendingCashExpense(User $requester, CashRegister $register): Expense
    {
        return Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $requester->id,
            'expense_category_id' => $this->category->id, 'amount' => 2_500,
            'description' => 'Ampoules', 'expense_date' => today(), 'payment_method' => 'cash',
            'cash_register_id' => $register->id, 'status' => 'pending',
        ]);
    }

    private function registerFor(User $user, string $status, $date): CashRegister
    {
        return CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $user->id, 'date' => $date,
            'opening_balance' => 10_000, 'status' => $status, 'opened_at' => now(),
            'closed_at' => $status === 'closed' ? now() : null,
        ]);
    }

    public function test_approving_after_closing_takes_cash_from_the_requesters_open_register(): void
    {
        $cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $closed  = $this->registerFor($cashier, 'closed', today()->subDay());
        $today   = $this->registerFor($cashier, 'open', today());
        $expense = $this->pendingCashExpense($cashier, $closed);

        $this->actingAs($this->admin)->post(route('admin.expenses.approve', $expense))->assertSessionHasNoErrors();

        $this->assertSame(0, $closed->transactions()->count());             // caisse clôturée intacte
        $this->assertSame(7_500.0, $today->fresh()->calculated_balance);    // la sortie est ici
        $this->assertSame($today->id, $expense->fresh()->cash_register_id);
        $this->assertSame('approved', $expense->fresh()->status);
    }

    public function test_approving_a_cash_expense_without_any_open_register_is_refused(): void
    {
        $cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $closed  = $this->registerFor($cashier, 'closed', today());
        $expense = $this->pendingCashExpense($cashier, $closed);

        $this->actingAs($this->admin)->post(route('admin.expenses.approve', $expense))->assertSessionHasErrors('error');

        $this->assertSame('pending', $expense->fresh()->status);
        $this->assertSame(0, CashTransaction::count());
    }

    public function test_approving_a_cash_expense_larger_than_the_drawer_is_refused(): void
    {
        $cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $open    = $this->registerFor($cashier, 'open', today());      // 10 000 F dans le tiroir
        $expense = $this->pendingCashExpense($cashier, $open);
        $expense->update(['amount' => 50_000]);

        $this->actingAs($this->admin)->post(route('admin.expenses.approve', $expense))->assertSessionHasErrors('error');

        $this->assertSame('pending', $expense->fresh()->status);
        $this->assertSame(0, CashTransaction::count());
    }

    public function test_approving_a_mobile_money_expense_takes_it_out_of_the_register(): void
    {
        $cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $open    = $this->registerFor($cashier, 'open', today());
        $expense = $this->pendingCashExpense($cashier, $open);
        $expense->update(['payment_method' => 'mobile_money']);

        $this->actingAs($this->admin)->post(route('admin.expenses.approve', $expense))->assertSessionHasNoErrors();

        $tx = CashTransaction::firstOrFail();
        $this->assertSame(CashTransaction::TYPE_EXPENSE, $tx->type);
        $this->assertSame('mobile_money', $tx->payment_method);
        $this->assertSame(2_500.0, (float) $tx->amount);
        $this->assertSame('approved', $expense->fresh()->status);
    }

    public function test_simultaneous_approvals_only_take_the_cash_once(): void
    {
        $cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $open    = $this->registerFor($cashier, 'open', today());
        $expense = $this->pendingCashExpense($cashier, $open);
        $first   = Expense::findOrFail($expense->id);
        $second  = Expense::findOrFail($expense->id);
        $service = app(\App\Services\ExpenseService::class);

        $service->approve($first, $this->admin);
        try {
            $service->approve($second, $this->admin);
            $this->fail('La seconde approbation aurait dû être refusée.');
        } catch (\App\Exceptions\Expense\ExpenseNotPendingException) {
        }

        $this->assertSame(1, CashTransaction::count());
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

    public function test_two_shops_can_record_an_expense_the_same_day(): void
    {
        $shop2 = \App\Models\Shop::create(['name' => 'Boutique 2', 'code' => 'BT2', 'is_active' => true]);
        $cat2  = ExpenseCategory::where('shop_id', $shop2->id)->where('name', 'Divers')->firstOrFail();
        $a = Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id, 'expense_category_id' => $this->category->id,
            'amount' => 1_000, 'description' => 'A', 'expense_date' => today(), 'payment_method' => 'cash', 'status' => 'approved',
        ]);
        $b = Expense::create([
            'shop_id' => $shop2->id, 'user_id' => $this->admin->id, 'expense_category_id' => $cat2->id,
            'amount' => 1_000, 'description' => 'B', 'expense_date' => today(), 'payment_method' => 'cash', 'status' => 'approved',
        ]);
        $this->assertNotSame($a->reference, $b->reference);
    }

    private function makeExpense(string $category, int $amount, string $status, string $description): Expense
    {
        $cat = ExpenseCategory::where('shop_id', $this->shop->id)->where('name', $category)->firstOrFail();

        return Expense::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id,
            'expense_category_id' => $cat->id, 'amount' => $amount,
            'description' => $description, 'expense_date' => today(), 'payment_method' => 'bank_transfer',
            'status' => $status,
        ]);
    }

    public function test_csv_export_follows_list_filters(): void
    {
        $this->makeExpense('Divers', 1_000, 'approved', 'Ampoules');
        $this->makeExpense('Transport', 2_000, 'approved', 'Taxi');
        $this->makeExpense('Divers', 3_000, 'pending', 'Ampoules bis');

        $divers = $this->category->id;

        $csv = $this->actingAs($this->admin)
            ->get(route('admin.expenses.export', ['category' => $divers]))->streamedContent();
        $this->assertStringContainsString('Ampoules', $csv);
        $this->assertStringNotContainsString('Taxi', $csv);

        $csv = $this->actingAs($this->admin)
            ->get(route('admin.expenses.export', ['status' => 'pending']))->streamedContent();
        $this->assertStringContainsString('Ampoules bis', $csv);
        $this->assertStringNotContainsString('Taxi', $csv);

        $csv = $this->actingAs($this->admin)
            ->get(route('admin.expenses.export', ['search' => 'Taxi']))->streamedContent();
        $this->assertStringContainsString('Taxi', $csv);
        $this->assertStringNotContainsString('Ampoules', $csv);
    }

    public function test_pdf_follows_search_filter(): void
    {
        $this->makeExpense('Divers', 1_000, 'approved', 'Ampoules');
        $this->makeExpense('Transport', 2_000, 'approved', 'Taxi');

        $captured = null;
        \Illuminate\Support\Facades\View::composer('admin.expenses.pdf', function ($v) use (&$captured) {
            $captured = $v->getData();
        });

        $this->actingAs($this->admin)->get(route('admin.expenses.pdf', ['search' => 'Taxi']))->assertOk();

        $this->assertSame(1, $captured['expenses']->count());
        $this->assertSame(2_000.0, (float) $captured['totalApproved']);
    }

    public function test_list_shows_total_of_whole_filtered_selection(): void
    {
        for ($i = 0; $i < 26; $i++) {
            $this->makeExpense('Divers', 1_000, 'approved', "Achat $i");
        }
        $this->makeExpense('Divers', 500, 'pending', 'En attente');
        $this->makeExpense('Transport', 9_000, 'approved', 'Taxi');

        $response = $this->actingAs($this->admin)
            ->get(route('admin.expenses.index', ['category' => $this->category->id]));

        $response->assertOk();
        $response->assertViewHas('selection', fn($s) => (int) $s->count === 27
            && (float) $s->approved_total === 26_000.0
            && (float) $s->pending_total === 500.0);
        $response->assertSee('26 000');
    }

    private function approvedOn(Shop $shop, string $category, int $amount, string $date, string $status = 'approved'): Expense
    {
        $cat = ExpenseCategory::where('shop_id', $shop->id)->where('name', $category)->firstOrFail();

        return Expense::create([
            'shop_id' => $shop->id, 'user_id' => $this->admin->id,
            'expense_category_id' => $cat->id, 'amount' => $amount,
            'description' => 'Test', 'expense_date' => $date, 'payment_method' => 'bank_transfer',
            'status' => $status,
        ]);
    }

    public function test_dashboard_compares_with_previous_period_of_same_length(): void
    {
        $this->approvedOn($this->shop, 'Divers', 4_000, '2026-12-05');
        $this->approvedOn($this->shop, 'Divers', 2_000, '2026-11-25'); // dans les 10 jours précédents
        $this->approvedOn($this->shop, 'Divers', 9_000, '2026-11-05'); // hors période précédente

        $response = $this->actingAs($this->admin)->get(route('admin.expenses.dashboard', [
            'start_date' => '2026-12-01', 'end_date' => '2026-12-10',
        ]));

        $response->assertOk();
        $response->assertViewHas('previousTotal', fn($v) => (float) $v === 2_000.0);
        $response->assertViewHas('variation', fn($v) => round((float) $v, 1) === 100.0);
    }

    public function test_dashboard_groups_categories_by_name_across_shops(): void
    {
        $other = Shop::create(['name' => 'Boutique B', 'code' => 'TSB', 'is_active' => true]);
        $this->approvedOn($this->shop, 'Divers', 1_000, '2026-12-05');
        $this->approvedOn($other, 'Divers', 3_000, '2026-12-06');

        $response = $this->actingAs($this->admin)->get(route('admin.expenses.dashboard', [
            'start_date' => '2026-12-01', 'end_date' => '2026-12-10',
        ]));

        $response->assertViewHas('expensesByCategory', fn($c) => $c->count() === 1
            && (float) $c->first()['total'] === 4_000.0);
    }

    public function test_dashboard_export_link_keeps_period_and_shop(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.expenses.dashboard', [
            'start_date' => '2026-12-01', 'end_date' => '2026-12-10', 'shop_id' => $this->shop->id,
        ]));

        $response->assertSee(e(route('admin.expenses.export', [
            'shop_id' => $this->shop->id, 'status' => 'approved',
            'date_from' => '2026-12-01', 'date_to' => '2026-12-10',
        ])), false);
    }

    public function test_budget_tracking_ignores_rejected_and_pending_expenses(): void
    {
        $this->category->update(['monthly_budget' => 10_000]);
        $day = today()->toDateString();
        $this->approvedOn($this->shop, 'Divers', 1_000, $day);
        $this->approvedOn($this->shop, 'Divers', 5_000, $day, 'rejected');
        $this->approvedOn($this->shop, 'Divers', 2_000, $day, 'pending');

        $response = $this->actingAs($this->admin)->get(route('admin.expenses.dashboard', ['shop_id' => $this->shop->id]));

        $response->assertViewHas('categoriesWithBudget', fn($c) => (float) $c->firstWhere('name', 'Divers')['spent'] === 1_000.0);
    }

    public function test_categories_page_shows_real_budget_overrun(): void
    {
        $this->category->update(['monthly_budget' => 1_000]);
        $day = today()->toDateString();
        $this->approvedOn($this->shop, 'Divers', 1_500, $day);
        $this->approvedOn($this->shop, 'Divers', 9_000, $day, 'rejected');

        $response = $this->actingAs($this->admin)
            ->get(route('admin.expenses.categories', ['shop_id' => $this->shop->id]));

        $response->assertOk();
        $response->assertSee('150% utilisé');
        $response->assertViewHas('categories', fn($c) => (float) $c->firstWhere('name', 'Divers')->month_total === 1_500.0);
    }

    public function test_admin_expense_pages_use_loaded_icon_font(): void
    {
        $expense = $this->approvedOn($this->shop, 'Divers', 1_000, today()->toDateString());

        foreach ([
            route('admin.expenses.index'),
            route('admin.expenses.dashboard'),
            route('admin.expenses.categories'),
            route('admin.expenses.show', $expense),
            route('admin.reports.financial'),
        ] as $url) {
            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
            // Font Awesome n'est pas chargé dans le layout : seules les icônes Bootstrap s'affichent.
            $this->assertDoesNotMatchRegularExpression('/class="fa[srb]? /', $html, $url);
        }
    }

    public function test_show_page_asks_confirmation_before_approve_and_reject(): void
    {
        $expense = $this->approvedOn($this->shop, 'Divers', 2_500, today()->toDateString(), 'pending');

        $html = $this->actingAs($this->admin)->get(route('admin.expenses.show', $expense))->assertOk()->getContent();

        $approveForms = preg_match_all('#<form[^>]*expenses/' . $expense->id . '/approve"[^>]*data-confirm=#', $html);
        $rejectForms  = preg_match_all('#<form[^>]*expenses/' . $expense->id . '/reject"[^>]*data-confirm=#', $html);
        $allForms     = preg_match_all('#<form[^>]*expenses/' . $expense->id . '/(approve|reject)"#', $html);

        $this->assertGreaterThan(0, $allForms);
        $this->assertSame($allForms, $approveForms + $rejectForms);
    }

    public function test_show_page_names_the_cash_register_owner(): void
    {
        $cashier = User::factory()->create(['name' => 'Awa Caisse', 'shop_id' => $this->shop->id]);
        $register = CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $cashier->id, 'date' => '2026-12-01',
            'opening_balance' => 0, 'status' => 'closed', 'opened_at' => now(),
        ]);
        $expense = $this->approvedOn($this->shop, 'Divers', 2_500, today()->toDateString());
        $expense->update(['cash_register_id' => $register->id, 'payment_method' => 'cash']);

        $this->actingAs($this->admin)->get(route('admin.expenses.show', $expense))
            ->assertOk()
            ->assertSee('Caisse de Awa Caisse')
            ->assertSee('01/12/2026');
    }

    public function test_approve_and_reject_are_written_to_activity_log(): void
    {
        $a = $this->approvedOn($this->shop, 'Divers', 1_000, today()->toDateString(), 'pending');
        $b = $this->approvedOn($this->shop, 'Divers', 2_000, today()->toDateString(), 'pending');

        $this->actingAs($this->admin)->post(route('admin.expenses.approve', $a));
        $this->actingAs($this->admin)->post(route('admin.expenses.reject', $b));

        $this->assertDatabaseHas('activity_logs', ['model_id' => $a->id, 'model_type' => Expense::class, 'description' => "Dépense approuvée: {$a->reference}"]);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $b->id, 'model_type' => Expense::class, 'description' => "Dépense rejetée: {$b->reference}"]);
    }

    public function test_admin_sets_approval_and_budget_of_a_category(): void
    {
        $salaires = ExpenseCategory::where('shop_id', $this->shop->id)->where('name', 'Salaires')->firstOrFail();

        $this->actingAs($this->admin)->put(route('admin.expenses.categories.update', $salaires), [
            'requires_approval' => 0, 'monthly_budget' => 200_000,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $salaires->fresh();
        $this->assertFalse($fresh->requires_approval);
        $this->assertSame(200_000.0, (float) $fresh->monthly_budget);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $salaires->id, 'model_type' => ExpenseCategory::class]);

        $this->actingAs($this->admin)->put(route('admin.expenses.categories.update', $salaires), [
            'requires_approval' => 1, 'monthly_budget' => '',
        ]);
        $this->assertTrue($salaires->fresh()->requires_approval);
        $this->assertNull($salaires->fresh()->monthly_budget);
    }

    public function test_admin_categories_page_has_approval_and_budget_form(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.expenses.categories'))->assertOk()->getContent();

        $this->assertStringContainsString('<input type="hidden" name="requires_approval" value="0">', $html);
        $this->assertStringContainsString('name="monthly_budget"', $html);
    }
}
