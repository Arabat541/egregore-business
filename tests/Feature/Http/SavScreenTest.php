<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\CashRegister;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SavTicket;
use App\Models\SavTicketComment;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Écran SAV côté caissière : retour en stock, historique, ancienneté, liens admin. */
final class SavScreenTest extends TestCase
{
    private Shop $shop;
    private User $cashier;
    private Product $product;
    private Sale $sale;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop    = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
        CashRegister::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today(),
            'opening_balance' => 50_000, 'status' => 'open', 'opened_at' => now(),
        ]);

        $this->product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 5, 'normal_price' => 5_000]);
        $this->sale = Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'client_type' => 'customer',
            'subtotal' => 15_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 15_000,
            'amount_paid' => 15_000, 'amount_given' => 15_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
        SaleItem::create([
            'sale_id' => $this->sale->id, 'product_id' => $this->product->id, 'quantity' => 3,
            'unit_price' => 5_000, 'discount' => 0, 'total_price' => 15_000,
        ]);
    }

    private function ticket(array $attrs = []): SavTicket
    {
        static $n = 0;
        $n++;

        return SavTicket::create(array_merge([
            'shop_id' => $this->shop->id, 'ticket_number' => "SAV-T{$n}", 'sale_id' => $this->sale->id, 'type' => 'return',
            'issue_description' => 'Retour', 'priority' => 'medium', 'status' => 'open', 'created_by' => $this->cashier->id,
        ], $attrs));
    }

    private function returnOne(SavTicket $ticket)
    {
        return $this->actingAs($this->cashier)->post(route('sav.process-stock-return', $ticket), [
            'products' => [['product_id' => $this->product->id, 'quantity' => 1, 'condition' => 'good']],
        ]);
    }

    /** Retour avec remboursement : le ticket passe « Résolu / Remboursé », le message annonce le montant sorti. */
    public function test_stock_return_with_refund_resolves_the_ticket(): void
    {
        $ticket = $this->ticket();

        $this->returnOne($ticket)->assertSessionHas('success', fn ($m) => str_contains($m, 'Remboursement de 5 000 F'));

        $ticket->refresh();
        $this->assertSame('resolved', $ticket->status);
        $this->assertSame('refunded', $ticket->resolution_type);
        $this->assertNotNull($ticket->resolved_at);
    }

    /** Montant payé déjà rendu : aucun remboursement annoncé, ticket résolu « Autre ». */
    public function test_stock_return_without_cash_refund_says_so(): void
    {
        $this->sale->update(['refund_amount' => 15_000]);
        $ticket = $this->ticket();

        $this->returnOne($ticket)->assertSessionHas('success', fn ($m) => !str_contains($m, 'Remboursement de') && str_contains($m, 'aucun remboursement'));

        $ticket->refresh();
        $this->assertSame('resolved', $ticket->status);
        $this->assertSame('other', $ticket->resolution_type);
        $this->assertStringContainsString('sans remboursement', (string) $ticket->resolution_notes);
    }

    /** L'historique des statuts est écrit en français. */
    public function test_status_history_is_in_french(): void
    {
        $ticket = $this->ticket();

        $this->actingAs($this->cashier)->put(route('sav.update-status', $ticket), ['status' => 'in_progress'])->assertRedirect();

        $comment = SavTicketComment::where('sav_ticket_id', $ticket->id)->latest('id')->first();
        $this->assertSame('Statut changé de « Ouvert » à « En cours »', $comment->comment);
    }

    /** La liste indique depuis combien de jours un ticket ouvert attend. */
    public function test_list_shows_how_long_open_tickets_wait(): void
    {
        $old = $this->ticket();
        $old->forceFill(['created_at' => now()->subDays(12)])->save();
        $done = $this->ticket(['status' => 'resolved']);
        $done->forceFill(['created_at' => now()->subDays(40)])->save();

        $this->actingAs($this->cashier)->get(route('sav.index'))->assertOk()
            ->assertSee('Ouvert depuis 12 jours')
            ->assertDontSee('depuis 40 jours');
    }

    /** L'admin ne reçoit pas de lien vers les pages réservées aux caissières. */
    public function test_admin_ticket_page_has_no_cashier_only_links(): void
    {
        $ticket = $this->ticket();
        $admin  = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get(route('sav.show', $ticket))->assertOk()
            ->assertSee($this->sale->invoice_number)
            ->assertDontSee(route('cashier.sales.show', $this->sale), false);

        $this->actingAs($this->cashier)->get(route('sav.show', $ticket))->assertOk()
            ->assertSee(route('cashier.sales.show', $this->sale), false);
    }

    public function test_list_filters_tickets_by_creation_date(): void
    {
        $inside = $this->ticket(['ticket_number' => 'SAV-DECEMBRE']);
        $inside->forceFill(['created_at' => '2026-12-10 10:00:00'])->save();
        $before = $this->ticket(['ticket_number' => 'SAV-NOVEMBRE']);
        $before->forceFill(['created_at' => '2026-11-10 10:00:00'])->save();

        $this->actingAs($this->cashier)->get(route('sav.index', ['date_from' => '2026-12-01', 'date_to' => '2026-12-31']))->assertOk()
            ->assertSee('SAV-DECEMBRE')->assertDontSee('SAV-NOVEMBRE')
            ->assertSee('value="2026-12-01"', false);
        $this->get(route('sav.index', ['date_to' => '2026-11-30']))->assertOk()
            ->assertSee('SAV-NOVEMBRE')->assertDontSee('SAV-DECEMBRE');
    }
}
