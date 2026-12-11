<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\SavTicket;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SavControllerTest extends TestCase
{
    private Shop $shop;
    private User $cashier;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop     = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->cashier  = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
        $this->customer = Customer::factory()->create(['shop_id' => $this->shop->id]);

        CashRegister::create([
            'shop_id'         => $this->shop->id,
            'user_id'         => $this->cashier->id,
            'date'            => today(),
            'opening_balance' => 0,
            'status'          => 'open',
            'opened_at'       => now(),
        ]);
    }

    private function baseTicketPayload(array $overrides = []): array
    {
        return array_merge([
            'customer_id'       => $this->customer->id,
            'type'              => 'complaint',
            'issue_description' => 'Ne fonctionne plus',
            'priority'          => 'medium',
        ], $overrides);
    }

    private function makeSale(?int $shopId = null, ?\Carbon\Carbon $completedAt = null): Sale
    {
        return Sale::create([
            'shop_id'         => $shopId ?? $this->shop->id,
            'user_id'         => $this->cashier->id,
            'customer_id'     => $this->customer->id,
            'client_type'     => 'customer',
            'subtotal'        => 10_000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'total_amount'    => 10_000,
            'amount_paid'     => 10_000,
            'amount_given'    => 10_000,
            'amount_due'      => 0,
            'payment_status'  => 'paid',
            'payment_method'  => 'cash',
            'completed_at'    => $completedAt ?? now(),
        ]);
    }

    public function test_store_creates_ticket(): void
    {
        $response = $this->actingAs($this->cashier)->post(route('sav.store'), $this->baseTicketPayload());

        $ticket = SavTicket::first();
        $this->assertNotNull($ticket);
        $response->assertRedirect(route('sav.show', $ticket));
    }

    public function test_store_rejects_sale_from_another_shop(): void
    {
        $otherShop = Shop::create(['name' => 'Autre Boutique', 'code' => 'OTH', 'is_active' => true]);
        $foreignSale = $this->makeSale($otherShop->id);

        $response = $this->actingAs($this->cashier)->post(route('sav.store'), $this->baseTicketPayload([
            'type'    => 'return',
            'sale_id' => $foreignSale->id,
        ]));

        $response->assertSessionHas('error');
        $this->assertSame(0, SavTicket::count());
    }

    public function test_store_rejects_duplicate_active_ticket_on_same_sale(): void
    {
        $sale = $this->makeSale();
        $this->actingAs($this->cashier)->post(route('sav.store'), $this->baseTicketPayload([
            'type'    => 'return',
            'sale_id' => $sale->id,
        ]));
        $this->assertSame(1, SavTicket::count());

        $response = $this->actingAs($this->cashier)->post(route('sav.store'), $this->baseTicketPayload([
            'type'    => 'return',
            'sale_id' => $sale->id,
        ]));

        $response->assertSessionHas('error');
        $this->assertSame(1, SavTicket::count());
    }

    public function test_store_rejects_expired_sale_warranty(): void
    {
        Setting::set('sale_warranty_days', 7);
        $sale = $this->makeSale(completedAt: now()->subDays(10));

        $response = $this->actingAs($this->cashier)->post(route('sav.store'), $this->baseTicketPayload([
            'type'    => 'return',
            'sale_id' => $sale->id,
        ]));

        $response->assertSessionHas('error');
        $this->assertSame(0, SavTicket::count());
    }

    public function test_store_allows_return_within_warranty(): void
    {
        Setting::set('sale_warranty_days', 7);
        $sale = $this->makeSale(completedAt: now()->subDays(2));

        $response = $this->actingAs($this->cashier)->post(route('sav.store'), $this->baseTicketPayload([
            'type'    => 'return',
            'sale_id' => $sale->id,
        ]));

        $response->assertSessionDoesntHaveErrors();
        $this->assertSame(1, SavTicket::count());
    }

    public function test_update_status_to_resolved_adds_comment_and_timestamp(): void
    {
        $ticket = SavTicket::create([
            'shop_id'           => $this->shop->id,
            'ticket_number'     => 'SAV-TEST-001',
            'type'              => 'complaint',
            'issue_description' => 'Test',
            'priority'          => 'medium',
            'status'            => 'open',
            'created_by'        => $this->cashier->id,
        ]);

        $response = $this->actingAs($this->cashier)->put(route('sav.update-status', $ticket), [
            'status'           => 'resolved',
            'resolution_type'  => 'repaired',
            'resolution_notes' => 'Réparé sur place',
        ]);

        $response->assertRedirect();
        $fresh = $ticket->fresh();
        $this->assertSame('resolved', $fresh->status);
        $this->assertNotNull($fresh->resolved_at);
        $this->assertSame(1, $fresh->comments()->count());
    }

    public function test_closing_a_ticket_keeps_the_real_refund_amount(): void
    {
        // Ticket déjà remboursé de 5 000 F par le retour en stock (argent sorti de la caisse).
        $ticket = SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-TEST-REF', 'type' => 'return',
            'issue_description' => 'Test', 'priority' => 'medium', 'status' => 'in_progress',
            'created_by' => $this->cashier->id, 'stock_returned' => true, 'refund_amount' => 5_000,
        ]);

        // Clôture avec un montant saisi à la main (ou vide) : il ne doit rien changer.
        $this->actingAs($this->cashier)->put(route('sav.update-status', $ticket), [
            'status' => 'closed', 'resolution_type' => 'refunded', 'refund_amount' => 0,
        ])->assertRedirect();

        $this->assertSame(5_000.0, (float) $ticket->fresh()->refund_amount);
    }

    public function test_exchanged_resolution_is_no_longer_accepted(): void
    {
        // « Échangé » ne sortait aucun produit du stock : chaque échange laissait une pièce fictive.
        $ticket = SavTicket::create([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-TEST-EXC', 'type' => 'exchange',
            'issue_description' => 'Échange', 'priority' => 'medium', 'status' => 'open',
            'created_by' => $this->cashier->id,
        ]);

        $this->actingAs($this->cashier)->put(route('sav.update-status', $ticket), [
            'status' => 'resolved', 'resolution_type' => 'exchanged',
        ])->assertSessionHasErrors('resolution_type');

        $this->assertSame('open', $ticket->fresh()->status);
    }

    public function test_assign_ticket_adds_comment(): void
    {
        $ticket = SavTicket::create([
            'shop_id'           => $this->shop->id,
            'ticket_number'     => 'SAV-TEST-002',
            'type'              => 'complaint',
            'issue_description' => 'Test',
            'priority'          => 'medium',
            'status'            => 'open',
            'created_by'        => $this->cashier->id,
        ]);

        $response = $this->actingAs($this->cashier)->put(route('sav.assign', $ticket), [
            'assigned_to' => $this->cashier->id,
        ]);

        $response->assertRedirect();
        $this->assertSame($this->cashier->id, $ticket->fresh()->assigned_to);
        $this->assertSame(1, $ticket->fresh()->comments()->count());
    }

    public function test_assign_ticket_accepts_user_id_sent_as_text_like_a_browser(): void
    {
        $ticket = SavTicket::create([
            'shop_id'           => $this->shop->id,
            'ticket_number'     => 'SAV-TEST-003',
            'type'              => 'complaint',
            'issue_description' => 'Test',
            'priority'          => 'medium',
            'status'            => 'open',
            'created_by'        => $this->cashier->id,
        ]);

        // Le navigateur envoie la valeur de la liste déroulante en texte.
        $this->actingAs($this->cashier)->put(route('sav.assign', $ticket), [
            'assigned_to' => (string) $this->cashier->id,
        ])->assertRedirect();

        $this->assertSame($this->cashier->id, $ticket->fresh()->assigned_to);
    }

    public function test_sav_searches_answer_empty_list_for_missing_or_too_short_text(): void
    {
        foreach (['sav.search-sale', 'sav.search-repair'] as $route) {
            $this->actingAs($this->cashier)->getJson(route($route))->assertOk()->assertExactJson([]);
            $this->actingAs($this->cashier)->getJson(route($route, ['q' => ' a ']))->assertOk()->assertExactJson([]);
        }
    }
}
