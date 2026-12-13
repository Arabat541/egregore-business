<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CustomerControllerTest extends TestCase
{
    private Shop $shop;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop    = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('cashier.customers.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_non_cashier_role_is_forbidden(): void
    {
        $other = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $other->assignRole('admin');

        $response = $this->actingAs($other)->get(route('cashier.customers.index'));

        $response->assertForbidden();
    }

    public function test_index_lists_active_customers(): void
    {
        Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Awa', 'last_name' => 'Koffi', 'is_active' => true]);
        Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Inactif', 'last_name' => 'Client', 'is_active' => false]);

        $response = $this->actingAs($this->cashier)->get(route('cashier.customers.index'));

        $response->assertOk();
        $response->assertViewHas('customers', fn ($customers) => $customers->total() === 1);
    }

    public function test_store_creates_new_customer(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.customers.store'), [
            'first_name' => 'Jean',
            'last_name'  => 'Kouassi',
            'phone'      => '0700000010',
        ]);

        $customer = Customer::where('phone', '0700000010')->first();
        $this->assertNotNull($customer);
        $response->assertRedirect(route('cashier.customers.index'));
        $response->assertSessionHas('success');
    }

    public function test_store_returns_existing_customer_instead_of_duplicate(): void
    {
        $existing = Customer::factory()->create(['phone' => '0700000020']);

        $response = $this->actingAs($this->cashier)->post(route('cashier.customers.store'), [
            'first_name' => 'Autre',
            'last_name'  => 'Nom',
            'phone'      => '0700000020',
        ]);

        // Les clients sont partagés entre boutiques : pas de doublon créé.
        $this->assertSame(1, Customer::where('phone', '0700000020')->count());
        $response->assertRedirect(route('cashier.customers.show', $existing));
        $response->assertSessionHas('info');
    }

    public function test_customer_from_another_shop_is_visible_and_editable(): void
    {
        $otherShop = Shop::create(['name' => 'Autre Boutique', 'code' => 'OTH', 'is_active' => true]);
        $customer  = Customer::factory()->create(['shop_id' => $otherShop->id, 'first_name' => 'Cross']);

        $showResponse = $this->actingAs($this->cashier)->get(route('cashier.customers.show', $customer));
        $showResponse->assertOk();

        $updateResponse = $this->actingAs($this->cashier)->put(route('cashier.customers.update', $customer), [
            'first_name' => 'CrossUpdated',
            'last_name'  => $customer->last_name,
            'phone'      => $customer->phone,
        ]);
        $updateResponse->assertRedirect(route('cashier.customers.show', $customer));
        $this->assertSame('CrossUpdated', $customer->fresh()->first_name);
    }

    public function test_store_ajax_returns_json(): void
    {
        // Le frontend (repairs/create.blade.php) envoie X-Requested-With, ce que
        // $request->ajax() vérifie — postJson() seul ne le fait pas.
        $response = $this->actingAs($this->cashier)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson(route('cashier.customers.store'), [
                'first_name' => 'Ajax',
                'last_name'  => 'Client',
                'phone'      => '0700000030',
            ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);
        $response->assertJsonPath('customer.phone', '0700000030');
    }

    public function test_update_modifies_customer(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Old', 'phone' => '0700000040']);

        $response = $this->actingAs($this->cashier)->put(route('cashier.customers.update', $customer), [
            'first_name' => 'New',
            'last_name'  => $customer->last_name,
            'phone'      => $customer->phone,
        ]);

        $response->assertRedirect(route('cashier.customers.show', $customer));
        $this->assertSame('New', $customer->fresh()->first_name);
    }

    public function test_search_returns_matching_customers(): void
    {
        Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Fatou', 'last_name' => 'Diallo', 'is_active' => true]);
        Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Autre', 'last_name' => 'Personne', 'is_active' => true]);

        $response = $this->actingAs($this->cashier)->getJson(route('cashier.customers.search', ['q' => 'Fatou']));

        $response->assertOk();
        $response->assertJsonCount(1);
        $response->assertJsonFragment(['first_name' => 'Fatou']);
    }

    public function test_show_displays_stats_and_payment_history(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);

        $cashRegister = CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->cashier->id,
            'date'            => now()->toDateString(),
            'opening_balance' => 0,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);

        $sale = Sale::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->cashier->id,
            'customer_id'     => $customer->id,
            'client_type'     => 'customer',
            'subtotal'        => 15_000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'total_amount'    => 15_000,
            'amount_paid'     => 15_000,
            'amount_given'    => 15_000,
            'amount_due'      => 0,
            'payment_status'  => 'paid',
            'payment_method'  => 'cash',
        ]);

        $cashRegister->addTransaction(
            CashTransaction::TYPE_INCOME,
            CashTransaction::CATEGORY_SALE,
            15_000,
            'cash',
            $sale,
            "Vente #{$sale->invoice_number}"
        );

        $response = $this->actingAs($this->cashier)->get(route('cashier.customers.show', $customer));

        $response->assertOk();
        $response->assertViewHas('stats', function ($stats) {
            return $stats['total_sales'] === 1
                && (float) $stats['total_sales_amount'] === 15_000.0
                && (float) $stats['total_received'] === 15_000.0;
        });
        $response->assertViewHas('payments', fn ($payments) => $payments->count() === 1
            && $payments->first()['reference'] === $sale->invoice_number
            && $payments->first()['direction'] === 'income');
    }

    public function test_edit_button_on_customer_page_opens_a_working_page(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id, 'phone' => '0701020304']);

        $page = $this->actingAs($this->cashier)->get(route('cashier.customers.show', $customer));
        $page->assertOk();

        // Le bouton « Modifier » mène à la liste filtrée sur ce client, où la fenêtre
        // de modification existe (il n'y a pas de page de modification séparée).
        preg_match('/<a href="([^"]+)"[^>]*>\s*<i class="bi bi-pencil"><\/i> Modifier/', $page->getContent(), $m);
        $this->assertNotEmpty($m, 'Bouton « Modifier » introuvable');

        $target = $this->actingAs($this->cashier)->get(html_entity_decode($m[1]));
        $target->assertOk();
        $target->assertSee('0701020304');
    }

    public function test_quick_create_needs_only_first_name_and_phone(): void
    {
        $response = $this->actingAs($this->cashier)->postJson(route('cashier.customers.store'), [
            'first_name' => 'Moussa', 'phone' => '0755667788',
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertOk()->assertJsonPath('customer.full_name', 'Moussa');
        $customer = Customer::where('phone', '0755667788')->firstOrFail();
        $this->assertSame('Moussa', $customer->full_name);
    }

    private function customerRepair(Customer $customer, string $at): void
    {
        $repair = \App\Models\Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $customer->id, 'created_by' => $this->cashier->id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => 'A10',
            'reported_issue' => 'Écran cassé', 'status' => \App\Models\Repair::STATUS_IN_REPAIR,
        ]);
        $repair->forceFill(['created_at' => $at])->save();
    }

    private function customerSale(Customer $customer, string $at): void
    {
        static $n = 0;
        $sale = Sale::create([
            'invoice_number' => 'FAC-CLI-' . (++$n),
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'customer_id' => $customer->id,
            'client_type' => 'customer', 'subtotal' => 5_000, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => 5_000, 'amount_paid' => 5_000, 'amount_given' => 5_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
        $sale->forceFill(['created_at' => $at])->save();
    }

    public function test_index_shows_real_sales_and_repairs_counts_and_last_visit(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Awa']);
        $customer->forceFill(['updated_at' => '2026-01-05 10:00:00'])->save();
        $this->customerSale($customer, '2026-03-10 10:00:00');
        $this->customerRepair($customer, '2026-04-02 10:00:00');
        $this->customerRepair($customer, '2026-06-20 10:00:00');

        $html = $this->actingAs($this->cashier)->get(route('cashier.customers.index'))->assertOk()->getContent();

        $this->assertStringContainsString('<span class="badge bg-primary">1</span>', $html, '1 vente');
        $this->assertStringContainsString('<span class="badge bg-warning">2</span>', $html, '2 réparations');
        $this->assertStringContainsString('20/06/2026', $html, 'Dernière visite = dernière réparation');
        $this->assertStringNotContainsString('05/01/2026', $html, 'Pas la date de modification de la fiche');
    }

    public function test_show_last_visit_takes_the_latest_of_sales_and_repairs(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $this->customerSale($customer, '2026-03-10 10:00:00');
        $this->customerRepair($customer, '2026-06-20 10:00:00');

        $this->actingAs($this->cashier)->get(route('cashier.customers.show', $customer))
            ->assertViewHas('stats', fn($s) => \Carbon\Carbon::parse($s['last_visit'])->format('Y-m-d') === '2026-06-20');
    }

    public function test_customer_modal_does_not_require_a_last_name(): void
    {
        $html = $this->actingAs($this->cashier)->get(route('cashier.customers.index'))->getContent();

        $this->assertDoesNotMatchRegularExpression('#name="last_name"[^>]*required#', $html);
    }

    public function test_phone_needs_at_least_eight_digits(): void
    {
        $this->actingAs($this->cashier)->post(route('cashier.customers.store'), ['first_name' => 'Ali', 'phone' => '07 12'])
            ->assertSessionHasErrors('phone');
        $this->assertSame(0, Customer::count());

        $customer = Customer::factory()->create(['shop_id' => $this->shop->id, 'phone' => '0700000040']);
        $this->actingAs($this->cashier)->put(route('cashier.customers.update', $customer), ['first_name' => 'Ali', 'phone' => '123'])
            ->assertSessionHasErrors('phone');
    }

    public function test_same_phone_written_with_spaces_finds_the_existing_customer(): void
    {
        $existing = Customer::factory()->create(['shop_id' => $this->shop->id, 'phone' => '0708091011']);

        $this->actingAs($this->cashier)->post(route('cashier.customers.store'), ['first_name' => 'Awa', 'phone' => '07 08 09 10 11'])
            ->assertRedirect(route('cashier.customers.show', $existing));
        $this->assertSame(1, Customer::count());

        $other = Customer::factory()->create(['shop_id' => $this->shop->id, 'phone' => '0101010101']);
        $this->actingAs($this->cashier)->put(route('cashier.customers.update', $other), ['first_name' => 'Ali', 'phone' => '07.08.09.10.11'])
            ->assertSessionHasErrors('phone');
    }

    // ── Fiche client, préremplissage, fenêtre client, recherche ───────────────

    /** Onglet Réparations : la panne déclarée s'affiche ; onglet SAV : statut en français. */
    public function test_customer_page_shows_repair_issue_and_french_sav_status(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        \App\Models\Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $customer->id, 'created_by' => $this->cashier->id,
            'device_type' => 'phone', 'device_brand' => 'Tecno', 'device_model' => 'Pop 8',
            'reported_issue' => 'Ecran fissure coin', 'status' => 'in_repair', 'final_cost' => 10_000,
        ]);
        \App\Models\SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-C1', 'customer_id' => $customer->id, 'type' => 'complaint',
            'issue_description' => 'Bruit', 'priority' => 'medium', 'status' => 'open', 'created_by' => $this->cashier->id,
        ]);

        $this->actingAs($this->cashier)->get(route('cashier.customers.show', $customer))->assertOk()
            ->assertSee('Ecran fissure coin')
            ->assertSee('Ouvert')
            ->assertDontSee('>Open<', false);
    }

    /** « Nouvelle vente » / « Nouvelle réparation » depuis la fiche : le client est déjà choisi. */
    public function test_new_sale_and_repair_from_customer_page_preselect_the_customer(): void
    {
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);

        $this->actingAs($this->cashier)->get(route('cashier.sales.create', ['customer_id' => $customer->id]))->assertOk()
            ->assertSee('"customer_id":"' . $customer->id . '"', false);
        $this->actingAs($this->cashier)->get(route('cashier.repairs.create', ['customer_id' => $customer->id]))->assertOk()
            ->assertSee('id="customerId" value="' . $customer->id . '"', false);
    }

    /** Fenêtre client refusée : elle se rouvre avec la saisie et le message. */
    public function test_refused_customer_form_reopens_with_input(): void
    {
        $this->actingAs($this->cashier)->from(route('cashier.customers.index'))
            ->post(route('cashier.customers.store'), ['first_name' => 'Saisie-gardee', 'phone' => '123'])
            ->assertRedirect(route('cashier.customers.index'));

        $this->actingAs($this->cashier)->get(route('cashier.customers.index'))->assertOk()
            ->assertSee('id="customerFormErrors"', false)
            ->assertSee('"first_name":"Saisie-gardee"', false);
    }

    /** Recherche par téléphone quel que soit le format tapé. */
    public function test_search_finds_phone_typed_with_spaces(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id, 'phone' => '0715371476', 'is_active' => true]);

        $this->actingAs($this->cashier)->get(route('cashier.customers.index', ['search' => '07 15 37']))->assertOk()
            ->assertViewHas('customers', fn ($c) => $c->contains('id', $customer->id));
    }
}
