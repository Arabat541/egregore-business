<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Inventory;
use App\Models\LoginAttempt;
use App\Models\Product;
use App\Models\Repair;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Chaque filtre des listes doit vraiment filtrer, et la pagination doit garder les filtres.
 */
final class ListFiltersTest extends TestCase
{
    private Shop $shop;
    private Shop $shop2;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'caissiere', 'technicien'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $this->shop  = Shop::create(['name' => 'Boutique A', 'code' => 'BTA', 'is_active' => true]);
        $this->shop2 = Shop::create(['name' => 'Boutique B', 'code' => 'BTB', 'is_active' => true]);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    /** Tous les liens de pagination de la page doivent contenir les filtres donnés. */
    private function assertPaginationKeeps(string $html, array $filters): void
    {
        preg_match_all('#href="([^"]*[?&;]page=\d+[^"]*)"#', $html, $m);
        $this->assertNotEmpty($m[1], 'La page devrait avoir des liens de pagination.');
        foreach ($m[1] as $href) {
            parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $qs);
            foreach ($filters as $k => $v) {
                $this->assertSame((string) $v, $qs[$k] ?? null, "Le lien $href perd le filtre $k.");
            }
        }
    }

    public function test_reseller_list_pagination_keeps_filters(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            Reseller::create(['company_name' => "Ets Test $i", 'contact_name' => 'C', 'phone' => '07000000' . sprintf('%02d', $i), 'credit_limit' => 0, 'current_debt' => 0]);
        }
        $html = $this->actingAs($this->admin)->get(route('admin.resellers.index', ['status' => 'active', 'search' => 'Test']))->assertOk()->getContent();
        $this->assertPaginationKeeps($html, ['status' => 'active', 'search' => 'Test']);
    }

    public function test_sav_list_pagination_keeps_filters(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            SavTicket::create([
                'shop_id' => $this->shop->id, 'ticket_number' => "SAV-$i", 'type' => 'refund', 'issue_description' => 'Test',
                'priority' => 'medium', 'status' => 'open', 'created_by' => $this->admin->id,
            ]);
        }
        $html = $this->actingAs($this->admin)->get(route('sav.index', ['type' => 'refund', 'status' => 'open']))->assertOk()->getContent();
        $this->assertPaginationKeeps($html, ['type' => 'refund', 'status' => 'open']);
    }

    public function test_inventory_list_pagination_keeps_filters(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            Inventory::create(['shop_id' => $this->shop->id, 'user_id' => $this->admin->id, 'reference' => "INV-$i", 'status' => 'validated', 'started_at' => now()]);
        }
        $html = $this->actingAs($this->admin)->get(route('admin.inventory.index', ['status' => 'validated', 'shop_id' => $this->shop->id]))->assertOk()->getContent();
        $this->assertPaginationKeeps($html, ['status' => 'validated', 'shop_id' => $this->shop->id]);
    }

    public function test_sav_type_filter_offers_and_finds_repair_warranty(): void
    {
        SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-GARREP', 'type' => 'repair_warranty', 'issue_description' => 'Test',
            'priority' => 'medium', 'status' => 'open', 'created_by' => $this->admin->id,
        ]);
        $this->actingAs($this->admin)->get(route('sav.index', ['type' => 'repair_warranty']))
            ->assertOk()
            ->assertSee('<option value="repair_warranty" selected', false)
            ->assertSee('SAV-GARREP');
    }

    public function test_admin_expense_category_filter_covers_every_shop(): void
    {
        // Chaque boutique a sa propre catégorie « Loyer » : le filtre admin doit trouver les deux.
        $loyerA = ExpenseCategory::where('shop_id', $this->shop->id)->where('name', 'Loyer')->firstOrFail();
        $loyerB = ExpenseCategory::where('shop_id', $this->shop2->id)->where('name', 'Loyer')->firstOrFail();
        $eauB   = ExpenseCategory::where('shop_id', $this->shop2->id)->where('name', 'Eau')->firstOrFail();
        foreach ([[$this->shop, $loyerA, 'LOYER-A'], [$this->shop2, $loyerB, 'LOYER-B'], [$this->shop2, $eauB, 'EAU-B']] as [$shop, $cat, $desc]) {
            Expense::create([
                'shop_id' => $shop->id, 'user_id' => $this->admin->id, 'expense_category_id' => $cat->id, 'amount' => 1_000,
                'description' => $desc, 'expense_date' => today(), 'payment_method' => 'cash', 'status' => 'approved',
            ]);
        }

        $html = $this->actingAs($this->admin)->get(route('admin.expenses.index'))->assertOk()->getContent();
        preg_match('#<option value="(\d+)"[^>]*>\s*Loyer\s*</option>#', $html, $m);
        $this->assertNotEmpty($m, 'La catégorie Loyer doit être proposée.');

        $this->actingAs($this->admin)->get(route('admin.expenses.index', ['category' => $m[1]]))
            ->assertOk()->assertSee('LOYER-A')->assertSee('LOYER-B')->assertDontSee('EAU-B');
    }

    public function test_stock_movement_sale_filter_finds_sale_exits(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'name' => 'Produit Filtre']);
        $sale = Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id, 'client_type' => 'customer',
            'subtotal' => 1_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 1_000,
            'amount_paid' => 1_000, 'amount_given' => 1_000, 'amount_due' => 0, 'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
        StockMovement::create([
            'shop_id' => $this->shop->id, 'product_id' => $product->id, 'user_id' => $this->admin->id,
            'type' => StockMovement::TYPE_EXIT, 'quantity' => 1, 'quantity_before' => 5, 'quantity_after' => 4,
            'reference' => 'MVT-VENTE', 'moveable_type' => Sale::class, 'moveable_id' => $sale->id,
        ]);
        StockMovement::create([
            'shop_id' => $this->shop->id, 'product_id' => $product->id, 'user_id' => $this->admin->id,
            'type' => StockMovement::TYPE_ENTRY, 'quantity' => 5, 'quantity_before' => 0, 'quantity_after' => 5, 'reference' => 'MVT-ENTREE',
        ]);

        $this->actingAs($this->admin)->get(route('admin.stock-movements.index', ['type' => 'sale']))
            ->assertOk()->assertSee('MVT-VENTE')->assertDontSee('MVT-ENTREE');
    }

    public function test_technician_waiting_filter_shows_repairs_waiting_for_diagnosis(): void
    {
        $tech = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $tech->assignRole('technicien');
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $make = fn(string $status, string $model) => Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $customer->id, 'created_by' => $this->admin->id, 'technician_id' => $tech->id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => $model, 'reported_issue' => 'Écran', 'status' => $status,
        ]);
        $make(Repair::STATUS_PAID_PENDING_DIAGNOSIS, 'MODELE-ATTENTE');
        $make(Repair::STATUS_IN_REPAIR, 'MODELE-ENCOURS');

        $this->actingAs($tech)->get(route('technician.repairs.index', ['status' => 'pending']))
            ->assertOk()->assertSee('MODELE-ATTENTE')->assertDontSee('MODELE-ENCOURS');
    }

    public function test_login_history_finds_part_of_email_or_ip(): void
    {
        LoginAttempt::create(['email' => 'BAMORO@GMAIL.COM', 'ip_address' => '102.67.1.5', 'user_agent' => 'x', 'successful' => true]);
        LoginAttempt::create(['email' => 'autre@test.ci', 'ip_address' => '41.202.9.9', 'user_agent' => 'x', 'successful' => true]);

        $this->actingAs($this->admin)->get(route('admin.security.login-history', ['email' => 'bamoro']))
            ->assertOk()->assertSee('BAMORO@GMAIL.COM')->assertDontSee('autre@test.ci');
        $this->actingAs($this->admin)->get(route('admin.security.login-history', ['ip' => '102.67']))
            ->assertOk()->assertSee('BAMORO@GMAIL.COM')->assertDontSee('autre@test.ci');
    }

    public function test_supplier_shop_filter_keeps_suppliers_shared_by_all_shops(): void
    {
        Supplier::create(['company_name' => 'Fournisseur Commun', 'phone' => '0700000001', 'is_active' => true]);
        Supplier::create(['company_name' => 'Fournisseur Boutique B', 'phone' => '0700000002', 'is_active' => true, 'shop_id' => $this->shop2->id]);

        $this->actingAs($this->admin)->get(route('admin.suppliers.index', ['shop_id' => $this->shop->id]))
            ->assertOk()->assertSee('Fournisseur Commun')->assertDontSee('Fournisseur Boutique B');
    }

    public function test_price_comparison_offers_no_filter_that_does_nothing(): void
    {
        $this->actingAs($this->admin)->get(route('admin.suppliers.price-comparison'))
            ->assertOk()->assertDontSee('value="cheapest"', false);
    }

    public function test_sav_list_and_ticket_show_reseller_or_repair_customer_when_no_customer_card(): void
    {
        $reseller = Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'Moussa', 'phone' => '0799887766', 'credit_limit' => 0, 'current_debt' => 0]);
        $sale = Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id, 'reseller_id' => $reseller->id, 'client_type' => 'reseller',
            'subtotal' => 1_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 1_000,
            'amount_paid' => 1_000, 'amount_given' => 1_000, 'amount_due' => 0, 'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
        $resellerTicket = SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-REV', 'type' => 'refund', 'issue_description' => 'Test',
            'priority' => 'medium', 'status' => 'open', 'created_by' => $this->admin->id, 'sale_id' => $sale->id,
        ]);
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Awa', 'last_name' => 'Koné', 'phone' => '0711223344']);
        $repair = Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $customer->id, 'created_by' => $this->admin->id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => 'A05', 'reported_issue' => 'Écran', 'status' => Repair::STATUS_DELIVERED,
        ]);
        SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-REP', 'type' => 'repair_warranty', 'issue_description' => 'Test',
            'priority' => 'medium', 'status' => 'open', 'created_by' => $this->admin->id, 'repair_id' => $repair->id,
        ]);

        $this->actingAs($this->admin)->get(route('sav.index'))
            ->assertOk()->assertSee('Ets Bamba')->assertSee('0799887766')->assertSee('Awa Koné')->assertSee('0711223344');
        $this->actingAs($this->admin)->get(route('sav.index', ['search' => 'bamba']))
            ->assertOk()->assertSee('SAV-REV')->assertDontSee('SAV-REP');
        $this->actingAs($this->admin)->get(route('sav.index', ['search' => 'Awa']))
            ->assertOk()->assertSee('SAV-REP')->assertDontSee('SAV-REV');
        $this->actingAs($this->admin)->get(route('sav.show', $resellerTicket))
            ->assertOk()->assertSeeInOrder(['Client :', 'Ets Bamba', '0799887766', 'Produit :']);
    }

    public function test_reseller_page_sales_list_marks_cancelled_sales_and_shows_shop(): void
    {
        $reseller = Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'Moussa', 'phone' => '0799887766', 'credit_limit' => 0, 'current_debt' => 0]);
        $make = fn(Shop $shop, string $invoice, string $status, float $due) => Sale::create([
            'shop_id' => $shop->id, 'user_id' => $this->admin->id, 'reseller_id' => $reseller->id, 'client_type' => 'reseller',
            'invoice_number' => $invoice, 'subtotal' => 7_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 7_000,
            'amount_paid' => 7_000 - $due, 'amount_given' => 0, 'amount_due' => $due, 'payment_status' => $status, 'payment_method' => 'cash',
        ]);
        $make($this->shop, 'FAC-ANNULEE', 'cancelled', 0)->forceFill(['amount_paid' => 0])->save();
        $make($this->shop2, 'FAC-CREDIT', 'credit', 2_500);

        $html = $this->actingAs($this->admin)->get(route('admin.resellers.show', $reseller))->assertOk()->getContent();

        preg_match('#<tr[^>]*>(?:(?!</tr>).)*FAC-ANNULEE(?:(?!</tr>).)*</tr>#s', $html, $row);
        $this->assertNotEmpty($row, 'La vente annulée doit être listée.');
        $this->assertStringContainsString('Annulée', $row[0]);
        $this->assertStringNotContainsString('text-danger', $row[0], 'Une vente annulée ne doit pas apparaître comme une dette.');

        preg_match('#<tr[^>]*>(?:(?!</tr>).)*FAC-CREDIT(?:(?!</tr>).)*</tr>#s', $html, $row2);
        $this->assertStringContainsString('2 500', $row2[0]);
        $this->assertStringContainsString('Boutique B', $row2[0]);
        $this->assertStringContainsString(route('admin.resellers.statement', $reseller), $html);
    }

    public function test_reseller_page_payments_list_shows_reference_mode_shop_and_split(): void
    {
        $reseller = Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'Moussa', 'phone' => '0799887766', 'credit_limit' => 0, 'current_debt' => 0]);
        $cash = \App\Models\ResellerPayment::create([
            'reseller_id' => $reseller->id, 'user_id' => $this->admin->id, 'shop_id' => $this->shop2->id,
            'amount' => 5_000, 'cash_amount' => 5_000, 'return_amount' => 0, 'has_product_return' => false,
            'debt_before' => 9_000, 'debt_after' => 4_000, 'payment_method' => 'mobile_money',
        ]);
        \App\Models\ResellerPayment::create([
            'reseller_id' => $reseller->id, 'user_id' => $this->admin->id, 'shop_id' => $this->shop->id,
            'amount' => 4_000, 'cash_amount' => 1_000, 'return_amount' => 3_000, 'has_product_return' => true,
            'debt_before' => 4_000, 'debt_after' => 0, 'payment_method' => 'cash',
        ]);

        $html = $this->actingAs($this->admin)->get(route('admin.resellers.show', $reseller))->assertOk()->getContent();

        preg_match('#Historique des paiements.*?</table>#s', $html, $block);
        $this->assertNotEmpty($block);
        $this->assertStringContainsString('PAY-' . str_pad((string) $cash->id, 5, '0', STR_PAD_LEFT), $block[0]);
        $this->assertStringContainsString('Mobile Money', $block[0]);
        $this->assertStringContainsString('Boutique B', $block[0]);
        $this->assertStringContainsString('Espèces 1 000 + retours 3 000', $block[0]);
    }

    public function test_technician_list_counts_all_shows_delivered_history_and_searches(): void
    {
        $tech = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $tech->assignRole('technicien');
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Awa', 'last_name' => 'Koné', 'phone' => '0711223344']);
        $other    = Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Yao', 'last_name' => 'Brou', 'phone' => '0799000000']);
        $make = fn(string $status, string $model, Customer $c) => Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $c->id, 'created_by' => $this->admin->id, 'technician_id' => $tech->id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => $model, 'reported_issue' => 'Écran', 'status' => $status,
        ]);
        for ($i = 1; $i <= 25; $i++) {
            $make(Repair::STATUS_IN_REPAIR, "MODELE-EC$i", $other);
        }
        $make(Repair::STATUS_DELIVERED, 'MODELE-LIVRE', $customer);

        $this->actingAs($tech)->get(route('technician.repairs.index'))
            ->assertOk()->assertSee('Actives (25)')->assertDontSee('MODELE-LIVRE');
        $this->actingAs($tech)->get(route('technician.repairs.index', ['status' => 'delivered']))
            ->assertOk()->assertSee('MODELE-LIVRE')->assertDontSee('MODELE-EC1<');
        $this->actingAs($tech)->get(route('technician.repairs.index', ['q' => 'awa', 'status' => 'delivered']))
            ->assertOk()->assertSee('MODELE-LIVRE')->assertDontSee('MODELE-EC');
        $this->actingAs($tech)->get(route('technician.repairs.index', ['q' => 'EC7']))
            ->assertOk()->assertSee('MODELE-EC7')->assertDontSee('MODELE-EC8');
    }
}
