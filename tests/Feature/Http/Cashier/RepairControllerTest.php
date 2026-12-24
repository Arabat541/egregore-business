<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RepairControllerTest extends TestCase
{
    private Shop $shop;
    private User $cashier;
    private User $technician;
    private Customer $customer;
    private PaymentMethod $paymentMethod;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);

        $this->shop       = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->cashier    = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
        $this->technician = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->technician->assignRole('technicien');
        $this->customer   = Customer::factory()->create(['shop_id' => $this->shop->id]);

        CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);

        $this->paymentMethod = PaymentMethod::create(['name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true]);
    }

    private function basePayload(array $overrides = []): array
    {
        return array_merge([
            'customer_id'               => $this->customer->id,
            'device_type'               => 'phone',
            'device_brand'              => 'Samsung',
            'device_model'              => 'A10',
            'reported_issue'            => 'Écran cassé',
            'diagnosis'                 => 'Écran à remplacer',
            'technician_id'             => $this->technician->id,
            'labor_cost'                => 5_000,
            'final_cost'                => 15_000,
            'amount_paid'               => 15_000,
            'amount_given'              => 15_000,
            'payment_method_id'         => $this->paymentMethod->id,
            'estimated_completion_date' => now()->addDays(3)->format('Y-m-d'),
        ], $overrides);
    }

    public function test_store_creates_repair_and_records_deposit(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('cashier.repairs.store'), $this->basePayload());

        $repair = Repair::first();
        $this->assertNotNull($repair);
        $response->assertRedirect(route('cashier.repairs.show', $repair));
        $this->assertSame(15_000.0, (float) $repair->amount_paid);

        $tx = CashTransaction::where('category', CashTransaction::CATEGORY_REPAIR)->first();
        $this->assertNotNull($tx);
        $this->assertSame(15_000.0, (float) $tx->amount);
    }

    /**
     * Les techniciens sont prévenus APRÈS l'enregistrement : pendant la création, la
     * caisse est verrouillée (encaissement) et une clôture attendrait les notifications.
     */
    public function test_store_notifies_technicians_after_the_repair_is_saved(): void
    {
        $baseline = \Illuminate\Support\Facades\DB::transactionLevel();
        $levels = [];
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$levels): void {
            if (str_starts_with(strtolower($q->sql), 'insert into "notifications"')) {
                $levels[] = \Illuminate\Support\Facades\DB::transactionLevel();
            }
        });

        $this->actingAs($this->cashier)->post(route('cashier.repairs.store'), $this->basePayload())
            ->assertSessionHasNoErrors();

        $this->assertNotEmpty($levels, 'Le technicien aurait dû être notifié.');
        $this->assertSame([$baseline], array_values(array_unique($levels)));
    }

    public function test_store_refuses_to_cash_more_than_the_repair_cost(): void
    {
        // Faute de frappe : 150 000 au lieu de 15 000 pour une réparation à 15 000.
        $response = $this->actingAs($this->cashier)->post(route('cashier.repairs.store'), $this->basePayload([
            'amount_paid' => 150_000, 'amount_given' => 150_000,
        ]));

        $response->assertSessionHasErrors('amount_paid');
        $this->assertSame(0, Repair::count());
        $this->assertSame(0, CashTransaction::count());
    }

    public function test_store_without_open_register_and_payment_is_rejected(): void
    {
        $this->cashier->fresh()->cashRegisters()->delete();
        CashRegister::where('user_id', $this->cashier->id)->delete();

        $response = $this->actingAs($this->cashier)->post(route('cashier.repairs.store'), $this->basePayload());

        $response->assertSessionHas('error');
        $this->assertSame(0, Repair::count());
    }

    public function test_pay_records_deposit_and_updates_status(): void
    {
        $repair = Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'created_by' => $this->cashier->id,
            'technician_id' => $this->technician->id, 'device_type' => 'phone', 'device_brand' => 'Samsung',
            'device_model' => 'A10', 'reported_issue' => 'Test', 'diagnosis' => 'Test',
            'status' => Repair::STATUS_PENDING_PAYMENT, 'final_cost' => 10_000, 'amount_paid' => 0,
        ]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.repairs.pay', $repair), [
            'deposit_amount'    => 4_000,
            'payment_method_id' => $this->paymentMethod->id,
        ]);

        $response->assertRedirect();
        $fresh = $repair->fresh();
        $this->assertSame(Repair::STATUS_PAID_PENDING_DIAGNOSIS, $fresh->status);
        $this->assertSame(4_000.0, (float) $fresh->amount_paid);
    }

    public function test_deliver_records_balance_payment(): void
    {
        $repair = Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'created_by' => $this->cashier->id,
            'technician_id' => $this->technician->id, 'device_type' => 'phone', 'device_brand' => 'Samsung',
            'device_model' => 'A10', 'reported_issue' => 'Test', 'diagnosis' => 'Test',
            'status' => Repair::STATUS_READY_FOR_PICKUP, 'final_cost' => 10_000, 'amount_paid' => 6_000,
        ]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.repairs.deliver', $repair), [
            'paid_amount'       => 4_000,
            'payment_method_id' => $this->paymentMethod->id,
        ]);

        $response->assertRedirect(route('cashier.repairs.ticket', $repair));
        $fresh = $repair->fresh();
        $this->assertSame(Repair::STATUS_DELIVERED, $fresh->status);
        $this->assertSame(10_000.0, (float) $fresh->amount_paid);
    }

    private function readyRepair(string $status = Repair::STATUS_READY_FOR_PICKUP): Repair
    {
        return Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'created_by' => $this->cashier->id,
            'technician_id' => $this->technician->id, 'device_type' => 'phone', 'device_brand' => 'Samsung',
            'device_model' => 'A10', 'reported_issue' => 'Test', 'diagnosis' => 'Test',
            'status' => $status, 'final_cost' => 10_000, 'amount_paid' => 6_000,
        ]);
    }

    private function partsSale(Repair $repair): \App\Models\Sale
    {
        return \App\Models\Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'repair_id' => $repair->id,
            'is_repair_parts' => true, 'client_type' => 'customer', 'subtotal' => 3_000, 'discount_amount' => 0,
            'tax_amount' => 0, 'total_amount' => 3_000, 'amount_paid' => 0, 'amount_due' => 3_000,
            'payment_status' => 'credit',
        ]);
    }

    private function deliver(Repair $repair, float $amount)
    {
        return $this->actingAs($this->cashier)->post(route('cashier.repairs.deliver', $repair), [
            'paid_amount' => $amount, 'payment_method_id' => $this->paymentMethod->id,
        ]);
    }

    public function test_repaired_device_cannot_leave_without_paying_the_balance(): void
    {
        $repair = $this->readyRepair();
        $parts  = $this->partsSale($repair);

        $this->deliver($repair, 0)->assertSessionHas('error');

        $this->assertSame(Repair::STATUS_READY_FOR_PICKUP, $repair->fresh()->status);
        $this->assertSame('credit', $parts->fresh()->payment_status);
    }

    public function test_delivery_cannot_collect_more_than_the_balance(): void
    {
        $repair = $this->readyRepair();

        $this->deliver($repair, 1_000_000)->assertSessionHas('error');

        $this->assertSame(Repair::STATUS_READY_FOR_PICKUP, $repair->fresh()->status);
        $this->assertSame(0, CashTransaction::where('category', CashTransaction::CATEGORY_REPAIR)->count());
    }

    public function test_paying_the_exact_balance_settles_the_parts(): void
    {
        $repair = $this->readyRepair();
        $parts  = $this->partsSale($repair);

        $this->deliver($repair, 4_000)->assertRedirect(route('cashier.repairs.ticket', $repair));

        $this->assertSame(Repair::STATUS_DELIVERED, $repair->fresh()->status);
        $this->assertSame('paid', $parts->fresh()->payment_status);
    }

    public function test_unrepairable_device_partially_paid_keeps_parts_unpaid(): void
    {
        $repair = $this->readyRepair(Repair::STATUS_UNREPAIRABLE);
        $parts  = $this->partsSale($repair);

        $this->deliver($repair, 1_000)->assertRedirect(route('cashier.repairs.ticket', $repair));

        $fresh = $repair->fresh();
        $this->assertSame(Repair::STATUS_DELIVERED, $fresh->status);
        $this->assertSame(7_000.0, (float) $fresh->amount_paid);
        $this->assertSame(3_000.0, $fresh->remaining_amount);          // le reste dû reste visible
        $this->assertSame('credit', $parts->fresh()->payment_status);  // pièces non encaissées
    }

    public function test_cancel_refunds_paid_deposit(): void
    {
        $repair = Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'created_by' => $this->cashier->id,
            'technician_id' => $this->technician->id, 'device_type' => 'phone', 'device_brand' => 'Samsung',
            'device_model' => 'A10', 'reported_issue' => 'Test', 'diagnosis' => 'Test',
            'status' => Repair::STATUS_IN_REPAIR, 'final_cost' => 10_000, 'amount_paid' => 5_000,
            'payment_method' => 'cash',
        ]);

        $response = $this->actingAs($this->cashier)->post(route('cashier.repairs.cancel', $repair), [
            'cancel_reason' => 'Client a changé d\'avis',
        ]);

        $response->assertRedirect(route('cashier.repairs.index'));
        $this->assertSame(Repair::STATUS_CANCELLED, $repair->fresh()->status);

        $refund = CashTransaction::where('category', CashTransaction::CATEGORY_REPAIR_REFUND)->first();
        $this->assertNotNull($refund);
        $this->assertSame(5_000.0, (float) $refund->amount);
    }
    public function test_repair_page_shows_the_real_remaining_amount(): void
    {
        // 20 000 de coût, 10 000 d'acompte (amount_paid contient l'acompte) : il reste 10 000.
        $repair = Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'created_by' => $this->cashier->id,
            'technician_id' => $this->technician->id, 'device_type' => 'phone', 'device_brand' => 'Samsung',
            'device_model' => 'A10', 'reported_issue' => 'Test', 'diagnosis' => 'Test',
            'status' => Repair::STATUS_REPAIRED, 'final_cost' => 20_000,
            'deposit_amount' => 10_000, 'amount_paid' => 10_000, 'payment_method' => 'cash',
        ]);

        $this->actingAs($this->cashier)->get(route('cashier.repairs.show', $repair))
            ->assertOk()
            ->assertSee('Reste à payer')
            ->assertDontSee('PAYÉ EN TOTALITÉ');
    }

    public function test_create_page_lets_cashier_search_customers_and_quick_add_without_last_name(): void
    {
        Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Awa', 'last_name' => 'Koné', 'phone' => '0711223344']);

        $html = $this->actingAs($this->cashier)->get(route('cashier.repairs.create'))->assertOk()->getContent();

        // Champ de recherche + id caché envoyé avec le formulaire, plus de longue liste déroulante.
        $this->assertStringContainsString('id="customerSearch"', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*type="hidden"[^>]*name="customer_id"/', $html);
        $this->assertStringNotContainsString('id="customerSelect"', $html);
        $this->assertStringContainsString('0711223344', $html);
        // Fenêtre « Nouveau client » : prénom et téléphone seulement.
        $this->assertStringContainsString('name="first_name"', $html);
        $this->assertStringContainsString('name="phone"', $html);
        $this->assertStringNotContainsString('name="last_name"', $html);
    }

    public function test_edit_page_searches_customers_and_keeps_current_customer(): void
    {
        $repair = $this->readyRepair(Repair::STATUS_IN_REPAIR);

        $html = $this->actingAs($this->cashier)->get(route('cashier.repairs.edit', $repair))->assertOk()->getContent();

        $this->assertStringContainsString('id="customerSearch"', $html);
        $this->assertStringNotContainsString('<select class="form-select" name="customer_id"', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*type="hidden"[^>]*name="customer_id"[^>]*value="' . $this->customer->id . '"/', $html);
        $this->assertStringContainsString('value="' . e($this->customer->full_name . ' - ' . $this->customer->phone) . '"', $html);
    }

    public function test_repair_list_shows_customer_name_next_to_phone(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Awa', 'last_name' => 'Koné', 'phone' => '0711223344']);
        Repair::create([
            'shop_id' => $this->shop->id, 'customer_id' => $customer->id, 'created_by' => $this->cashier->id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => 'A10', 'reported_issue' => 'Écran',
            'status' => Repair::STATUS_REPAIRED,
        ]);

        $this->actingAs($this->cashier)->get(route('cashier.repairs.index'))
            ->assertOk()
            ->assertSeeInOrder(['Awa Koné', '0711223344'])
            ->assertSee('<strong>Client:</strong> Awa Koné', false);
    }

    // ── Écran « Nouvelle réparation » ────────────────────────────────────────

    /** Le client a donné moins que l'avance : refusé, rien en caisse. */
    public function test_store_refuses_amount_given_below_amount_paid(): void
    {
        $this->actingAs($this->cashier)->post(route('cashier.repairs.store'), $this->basePayload(['amount_given' => 10_000]))
            ->assertSessionHasErrors('amount_given');

        $this->assertSame(0, Repair::count());
        $this->assertSame(0, CashTransaction::count());
    }

    /** Le technicien doit être un technicien actif de la boutique. */
    public function test_store_refuses_a_technician_outside_the_shop(): void
    {
        $other = Shop::create(['name' => 'Autre', 'code' => 'AUT', 'is_active' => true]);
        $foreignTech = User::factory()->create(['shop_id' => $other->id, 'is_active' => true]);
        $foreignTech->assignRole('technicien');

        foreach ([$foreignTech->id, $this->cashier->id] as $id) {
            $this->actingAs($this->cashier)->post(route('cashier.repairs.store'), $this->basePayload(['technician_id' => $id]))
                ->assertSessionHasErrors('technician_id');
        }
        $this->assertSame(0, Repair::count());
    }

    /** La date de livraison estimée ne peut pas être passée. */
    public function test_store_refuses_a_past_estimated_date(): void
    {
        $this->actingAs($this->cashier)->post(route('cashier.repairs.store'), $this->basePayload([
            'estimated_completion_date' => now()->subDay()->format('Y-m-d'),
        ]))->assertSessionHasErrors('estimated_completion_date');
        $this->assertSame(0, Repair::count());
    }

    /** La case « Imprimer le ticket » décide de l'ouverture de la fenêtre d'impression. */
    public function test_print_ticket_box_controls_the_print_window(): void
    {
        $this->actingAs($this->cashier)->post(route('cashier.repairs.store'), $this->basePayload())
            ->assertSessionMissing('show_print_modal');

        $this->actingAs($this->cashier)->post(route('cashier.repairs.store'), $this->basePayload([
            'device_model' => 'A20', 'print_ticket' => '1',
        ]))->assertSessionHas('show_print_modal', true);
    }

    /** Après un refus, les pièces, le type de paiement et l'avance saisie reviennent ; garde contre le double envoi ; recherche par code. */
    public function test_refused_repair_keeps_parts_and_payment_choice(): void
    {
        $part = \App\Models\Product::factory()->create([
            'shop_id' => $this->shop->id, 'quantity_in_stock' => 1, 'normal_price' => 10_000, 'sku' => 'ECR-A10',
        ]);

        $this->actingAs($this->cashier)->from(route('cashier.repairs.create'))
            ->post(route('cashier.repairs.store'), $this->basePayload([
                'parts' => [['product_id' => $part->id, 'quantity' => 3, 'unit_price' => 10_000]],
                'payment_type' => 'custom', 'amount_paid' => 4_000, 'amount_given' => 5_000,
            ]))->assertRedirect(route('cashier.repairs.create'));
        $this->assertSame(0, Repair::count());

        $html = $this->actingAs($this->cashier)->get(route('cashier.repairs.create'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/"product_id":"?' . $part->id . '"?,"quantity":"?3"?/', $html);
        $this->assertStringContainsString('"payment_type":"custom"', $html);
        $this->assertStringContainsString('data-sku="ECR-A10"', $html);
        $this->assertStringContainsString('id="repairSubmitBtn"', $html);
        $this->assertDoesNotMatchRegularExpression('/id="amountGiven"[^>]*required/', $html);
    }

    // ── Écran « Réparations » (liste, fiche, livraison, modification) ────────

    private function makeRepair(array $attrs = []): Repair
    {
        return Repair::create(array_merge([
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'created_by' => $this->cashier->id,
            'technician_id' => $this->technician->id, 'device_type' => 'phone', 'device_brand' => 'Samsung',
            'device_model' => 'A10', 'reported_issue' => 'Test', 'diagnosis' => 'Test',
            'status' => Repair::STATUS_IN_REPAIR, 'estimated_cost' => 15_000, 'final_cost' => 15_000,
            'parts_cost' => 10_000, 'labor_cost' => 5_000,
            'deposit_amount' => 10_000, 'amount_paid' => 10_000, 'payment_method' => 'cash',
        ], $attrs));
    }

    private function text(string $url): string
    {
        $html = $this->actingAs($this->cashier)->get($url)->assertOk()->getContent();
        $html = preg_replace('#<(style|script)\b.*?</\1>#s', '', $html);

        return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html)));
    }

    /** Liste : vrai coût total, vrai reste ; une réparation annulée n'affiche ni avance ni reste. */
    public function test_list_shows_real_cost_and_remaining(): void
    {
        $this->makeRepair();
        $this->makeRepair(['status' => Repair::STATUS_CANCELLED, 'device_model' => 'ANNUL', 'final_cost' => 9_000, 'amount_paid' => 4_000]);

        $text = $this->text(route('cashier.repairs.index'));
        $this->assertStringContainsString('15 000 F Avance: 10 000 F Reste: 5 000 F', $text);
        $this->assertStringNotContainsString('Avance: 4 000 F', $text);
    }

    /** Le ticket de dépôt indique le reste à payer. */
    public function test_deposit_ticket_shows_remaining(): void
    {
        $repair = $this->makeRepair();
        $text = $this->text(route('cashier.repairs.ticket', ['repair' => $repair, 'format' => 'thermal']));
        $this->assertStringContainsString('Reste à payer: 5 000 F', $text);
    }

    /** Fiche : IMEI, accessoires, état et notes saisis sont affichés ; annulation : remboursement automatique annoncé. */
    public function test_repair_page_shows_intake_details_and_true_refund_message(): void
    {
        $repair = $this->makeRepair([
            'device_imei' => '356789012345678', 'accessories_received' => ['Chargeur'],
            'device_condition' => 'Écran rayé', 'repair_notes' => 'Client pressé',
        ]);
        $text = $this->text(route('cashier.repairs.show', $repair));

        $this->assertStringContainsString('356789012345678', $text);
        $this->assertStringContainsString('Chargeur', $text);
        $this->assertStringContainsString('Écran rayé', $text);
        $this->assertStringContainsString('Client pressé', $text);
        $this->assertStringContainsString('10 000 F sera remboursé : il sortira de votre caisse', $text);
        $this->assertStringNotContainsString('manuellement', $text);
        $this->assertStringNotContainsString('manuellement', $this->text(route('cashier.repairs.index')));
    }

    /** Un appareil non réparable peut être rendu depuis l'écran caissière, sans paiement. */
    public function test_unrepairable_device_can_be_returned(): void
    {
        $repair = $this->makeRepair(['status' => Repair::STATUS_UNREPAIRABLE]);

        $this->actingAs($this->cashier)->get(route('cashier.repairs.show', $repair))->assertOk()->assertSee("Rendre l'appareil");
        $this->actingAs($this->cashier)->get(route('cashier.repairs.index'))->assertOk()->assertSee('deliverModal' . $repair->id, false);

        $this->actingAs($this->cashier)->post(route('cashier.repairs.deliver', $repair), ['paid_amount' => 0])->assertRedirect();
        $this->assertSame(Repair::STATUS_DELIVERED, $repair->fresh()->status);
    }

    /** Les notes de livraison sont enregistrées. */
    public function test_delivery_notes_are_saved(): void
    {
        $repair = $this->makeRepair(['status' => Repair::STATUS_REPAIRED]);

        $this->actingAs($this->cashier)->post(route('cashier.repairs.deliver', $repair), [
            'paid_amount' => 5_000, 'payment_method_id' => $this->paymentMethod->id, 'delivery_notes' => 'Récupéré par le frère',
        ])->assertRedirect();

        $this->assertStringContainsString('Récupéré par le frère', (string) $repair->fresh()->repair_notes);
    }

    /** Sans caisse ouverte : liste, fiche, ticket et étiquette consultables ; l'annulation reste bloquée. */
    public function test_consultation_without_open_register(): void
    {
        $repair = $this->makeRepair();
        CashRegister::query()->update(['status' => 'closed']);

        foreach ([route('cashier.repairs.index'), route('cashier.repairs.show', $repair),
                  route('cashier.repairs.ticket', $repair), route('cashier.repairs.sticker', $repair)] as $url) {
            $this->actingAs($this->cashier)->get($url)->assertOk();
        }
        $this->actingAs($this->cashier)->post(route('cashier.repairs.cancel', $repair), ['cancel_reason' => 'x'])
            ->assertRedirect(route('cashier.cash-register.index'));
        $this->assertSame(Repair::STATUS_IN_REPAIR, $repair->fresh()->status);
    }

    /** La tuile « CA réparations du jour » ne compte pas les réparations annulées. */
    public function test_revenue_tile_excludes_cancelled_repairs(): void
    {
        $this->makeRepair(['status' => Repair::STATUS_DELIVERED, 'delivered_at' => now()]);
        $this->makeRepair(['status' => Repair::STATUS_CANCELLED, 'labor_cost' => 7_000]);

        $stats = $this->actingAs($this->cashier)->get(route('cashier.repairs.index'))->viewData('stats');
        $this->assertSame(5_000.0, (float) $stats['revenue_today']);
    }

    /** Modification : le coût n'est pas modifiable, le technicien doit être actif et de la boutique. */
    public function test_edit_cannot_change_cost_or_pick_a_non_technician(): void
    {
        $repair = $this->makeRepair();
        $this->actingAs($this->cashier)->get(route('cashier.repairs.edit', $repair))->assertOk()
            ->assertDontSee('name="estimated_cost"', false);

        $payload = ['customer_id' => $this->customer->id, 'device_type' => 'phone', 'reported_issue' => 'Test'];
        $this->actingAs($this->cashier)->put(route('cashier.repairs.update', $repair), $payload + ['technician_id' => $this->cashier->id])
            ->assertSessionHasErrors('technician_id');

        $this->actingAs($this->cashier)->put(route('cashier.repairs.update', $repair), $payload + ['technician_id' => $this->technician->id, 'estimated_cost' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame(15_000.0, (float) $repair->fresh()->estimated_cost);
    }
}
