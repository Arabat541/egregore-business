<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\OnlineOrder;
use App\Models\OnlineOrderItem;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class OnlineOrderControllerTest extends TestCase
{
    private Shop $shop;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->shop  = Shop::create(['name' => 'Boutique Test', 'code' => 'TST', 'is_active' => true]);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    private function makeOrderWithItem(int $productQty = 5, int $orderedQty = 2): array
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => $productQty]);
        $order = OnlineOrder::create([
            'shop_id'         => $this->shop->id,
            'customer_name'   => 'Client Test',
            'customer_phone'  => '0700000000',
            'subtotal'        => 10_000,
            'shipping_cost'   => 0,
            'total_amount'    => 10_000,
            'payment_method'  => 'cash_on_delivery',
            'delivery_method' => 'pickup',
            'status'          => 'pending',
        ]);
        OnlineOrderItem::create([
            'online_order_id' => $order->id,
            'product_id'      => $product->id,
            'product_name'    => $product->name,
            'quantity'        => $orderedQty,
            'unit_price'      => 5_000,
            'total_price'     => 5_000 * $orderedQty,
        ]);

        return [$order, $product];
    }

    public function test_guest_cannot_access_online_orders(): void
    {
        $response = $this->get(route('admin.online-orders.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_update_status_to_confirmed_sets_timestamp(): void
    {
        [$order] = $this->makeOrderWithItem();

        $response = $this->actingAs($this->admin)->patch(route('admin.online-orders.update-status', $order), [
            'status' => 'confirmed',
        ]);

        $response->assertRedirect();
        $fresh = $order->fresh();
        $this->assertSame('confirmed', $fresh->status);
        $this->assertNotNull($fresh->confirmed_at);
        $this->assertSame($this->admin->id, $fresh->processed_by);
    }

    public function test_cancelling_order_restores_stock(): void
    {
        [$order, $product] = $this->makeOrderWithItem(productQty: 5, orderedQty: 3);

        $this->actingAs($this->admin)->patch(route('admin.online-orders.update-status', $order), [
            'status' => 'cancelled',
        ]);

        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_cancelling_already_cancelled_order_does_not_restore_stock_twice(): void
    {
        [$order, $product] = $this->makeOrderWithItem(productQty: 5, orderedQty: 3);

        // Première annulation : +3
        $this->actingAs($this->admin)->patch(route('admin.online-orders.update-status', $order), [
            'status' => 'cancelled',
        ]);
        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock);

        // Deuxième soumission du même statut "cancelled" : ne doit pas recréditer le stock.
        $this->actingAs($this->admin)->patch(route('admin.online-orders.update-status', $order->fresh()), [
            'status' => 'cancelled',
        ]);
        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock);
    }

    private function setStatus(OnlineOrder $order, string $status)
    {
        return $this->actingAs($this->admin)->patch(route('admin.online-orders.update-status', $order), ['status' => $status]);
    }

    public function test_cancel_reopen_cancel_does_not_create_phantom_stock(): void
    {
        [$order, $product] = $this->makeOrderWithItem(productQty: 5, orderedQty: 3);

        $this->setStatus($order, 'cancelled');
        $this->setStatus($order, 'confirmed')->assertSessionHas('error');
        $this->setStatus($order, 'cancelled');

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(8, (int) $product->fresh()->quantity_in_stock); // 5 + 3, une seule fois
    }

    public function test_cancellation_records_a_stock_movement(): void
    {
        [$order, $product] = $this->makeOrderWithItem(productQty: 5, orderedQty: 3);

        $this->setStatus($order, 'cancelled');

        $movement = \App\Models\StockMovement::where('product_id', $product->id)->firstOrFail();
        $this->assertSame(3, (int) $movement->quantity);
        $this->assertSame(5, (int) $movement->quantity_before);
        $this->assertSame(8, (int) $movement->quantity_after);
    }

    public function test_delivered_order_cannot_be_cancelled(): void
    {
        [$order, $product] = $this->makeOrderWithItem(productQty: 5, orderedQty: 3);
        $order->update(['status' => 'delivered']);

        $this->setStatus($order, 'cancelled')->assertSessionHas('error');

        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
    }

    // ── paiement : vente + entrée en caisse ─────────────────────────────────

    private function openRegister(?Shop $shop = null): \App\Models\CashRegister
    {
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $shop ??= $this->shop;
        $cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $cashier->assignRole('caissiere');

        return \App\Models\CashRegister::create([
            'shop_id' => $shop->id, 'user_id' => $cashier->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);
    }

    private function markPaid(OnlineOrder $order, ?int $registerId)
    {
        return $this->actingAs($this->admin)->patch(route('admin.online-orders.update-payment', $order), [
            'payment_status' => 'paid', 'cash_register_id' => $registerId,
        ]);
    }

    public function test_paid_order_enters_the_chosen_register_and_the_reports(): void
    {
        [$order, $product] = $this->makeOrderWithItem(productQty: 5, orderedQty: 2); // 10 000 F
        $register = $this->openRegister();

        $this->markPaid($order, $register->id)->assertSessionHas('success');

        $fresh = $order->fresh();
        $this->assertSame('paid', $fresh->payment_status);
        $this->assertNotNull($fresh->sale_id);
        $this->assertSame(10_000.0, $register->fresh()->calculated_balance);   // l'argent est dans la caisse
        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);      // pas de 2e sortie de stock

        $sale = \App\Models\Sale::withoutGlobalScopes()->findOrFail($fresh->sale_id);
        $this->assertSame(10_000.0, (float) $sale->total_amount);
        $this->assertSame(1, $sale->items()->count());

        $today   = today()->toDateString();
        $revenue = app(\App\Services\Reports\FinancialReportService::class)->getRevenue($today, $today, $this->shop->id, 0, 0, 0);
        $this->assertSame(10_000.0, (float) $revenue['salesRevenue']);          // compté dans le CA
    }

    public function test_paid_requires_an_open_register_of_the_orders_shop(): void
    {
        [$order] = $this->makeOrderWithItem();
        $otherShop     = Shop::create(['name' => 'Autre', 'code' => 'AUT', 'is_active' => true]);
        $otherRegister = $this->openRegister($otherShop);
        $closed        = $this->openRegister();
        $closed->update(['status' => 'closed', 'closed_at' => now()]);

        $this->markPaid($order, null)->assertSessionHasErrors('cash_register_id');
        $this->markPaid($order, $otherRegister->id)->assertSessionHas('error');
        $this->markPaid($order, $closed->id)->assertSessionHas('error');

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame(0, \App\Models\Sale::withoutGlobalScopes()->count());
        $this->assertSame(0, \App\Models\CashTransaction::count());
    }

    public function test_marking_paid_twice_records_the_money_once(): void
    {
        [$order] = $this->makeOrderWithItem();
        $register = $this->openRegister();

        $this->markPaid($order, $register->id);
        $this->markPaid($order, $register->id);

        $this->assertSame(1, \App\Models\Sale::withoutGlobalScopes()->count());
        $this->assertSame(10_000.0, $register->fresh()->calculated_balance);
    }

    public function test_paid_order_is_refunded_through_its_sale_then_cancelled_without_double_restock(): void
    {
        [$order, $product] = $this->makeOrderWithItem(productQty: 5, orderedQty: 2);
        $register = $this->openRegister();
        $this->markPaid($order, $register->id);

        // Annuler la commande directement est refusé : l'argent doit d'abord ressortir.
        $this->setStatus($order, 'cancelled')->assertSessionHas('error');
        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);

        // La caissière annule la vente : remboursement + stock remis.
        $sale = \App\Models\Sale::withoutGlobalScopes()->findOrFail($order->fresh()->sale_id);
        app(\App\Services\SaleService::class)->cancel($sale, 'Client rembourse', $register->user);
        $this->assertSame(7, (int) $product->fresh()->quantity_in_stock);

        // La commande peut alors être annulée, sans remettre le stock une 2e fois.
        $this->setStatus($order, 'cancelled')->assertSessionHas('success');
        $this->assertSame(7, (int) $product->fresh()->quantity_in_stock);
        $this->assertSame(0.0, $register->fresh()->calculated_balance);
    }

    public function test_show_lists_open_registers_of_the_orders_shop(): void
    {
        [$order] = $this->makeOrderWithItem();
        $register = $this->openRegister();

        $this->actingAs($this->admin)->get(route('admin.online-orders.show', $order))
            ->assertOk()
            ->assertSee('value="' . $register->id . '"', false)
            ->assertSee($register->user->name);
    }

    public function test_add_note(): void
    {
        [$order] = $this->makeOrderWithItem();

        $this->actingAs($this->admin)->patch(route('admin.online-orders.add-note', $order), [
            'admin_notes' => 'Client à rappeler',
        ]);

        $this->assertSame('Client à rappeler', $order->fresh()->admin_notes);
    }

    public function test_a_delivered_order_cannot_go_back_then_be_cancelled(): void
    {
        [$order, $product] = $this->makeOrderWithItem(productQty: 5, orderedQty: 2);
        $order->update(['status' => 'delivered']);

        $this->actingAs($this->admin)->patch(route('admin.online-orders.update-status', $order), ['status' => 'pending'])
            ->assertSessionHas('error');
        $this->assertSame('delivered', $order->fresh()->status);

        $this->patch(route('admin.online-orders.update-status', $order), ['status' => 'cancelled']);
        $this->assertSame(5, (int) $product->fresh()->quantity_in_stock);
    }

    public function test_refunded_cannot_be_chosen_for_an_unpaid_order(): void
    {
        [$order] = $this->makeOrderWithItem();

        $this->actingAs($this->admin)->patch(route('admin.online-orders.update-payment', $order), ['payment_status' => 'refunded'])
            ->assertSessionHasErrors('payment_status');
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->get(route('admin.online-orders.show', $order))->assertDontSee('value="refunded"', false);
    }

    public function test_status_menu_offers_only_possible_statuses(): void
    {
        [$order] = $this->makeOrderWithItem();

        $order->update(['status' => 'delivered']);
        $page = $this->actingAs($this->admin)->get(route('admin.online-orders.show', $order))->getContent();
        $this->assertStringNotContainsString('name="status"', $page);
        $this->assertStringContainsString('Livrée : statut définitif', $page);

        $order->update(['status' => 'cancelled']);
        $page = $this->get(route('admin.online-orders.show', $order))->getContent();
        $this->assertStringNotContainsString('name="status"', $page);
        $this->assertStringContainsString('statut verrouillé', $page);

        $order->update(['status' => 'confirmed']);
        $this->get(route('admin.online-orders.show', $order))->assertSee('name="status"', false);
    }

    public function test_list_filters_by_shop_and_dates_and_status_tabs_keep_them(): void
    {
        $other = Shop::create(['name' => 'Boutique Cocody', 'code' => 'COC', 'is_active' => true]);
        $make = function (string $name, int $shopId, string $date, string $status = 'pending') {
            $o = OnlineOrder::create([
                'shop_id' => $shopId, 'customer_name' => $name, 'customer_phone' => '0700000000',
                'subtotal' => 10_000, 'shipping_cost' => 0, 'total_amount' => 10_000,
                'payment_method' => 'cash_on_delivery', 'delivery_method' => 'pickup', 'status' => $status,
            ]);
            $o->forceFill(['created_at' => $date])->save();
        };
        $make('Client Décembre', $this->shop->id, '2026-12-10 10:00:00');
        $make('Client Confirmé', $this->shop->id, '2026-12-11 10:00:00', 'confirmed');
        $make('Client Novembre', $this->shop->id, '2026-11-10 10:00:00');
        $make('Client Cocody', $other->id, '2026-12-10 10:00:00');

        $filters = ['shop_id' => $this->shop->id, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31'];

        $page = $this->actingAs($this->admin)->get(route('admin.online-orders.index', $filters))->assertOk()
            ->assertSee('Client Décembre')->assertSee('Client Confirmé')
            ->assertDontSee('Client Novembre')->assertDontSee('Client Cocody')
            ->assertSee('<option value="' . $this->shop->id . '" selected', false)
            ->assertSee('value="2026-12-01"', false);
        // Les compteurs des onglets suivent la boutique et la période.
        $this->assertSame(1, (int) $page->viewData('statusCounts')['pending']);
        $this->assertSame(1, (int) $page->viewData('statusCounts')['confirmed']);
        // Un onglet de statut garde les autres filtres.
        $page->assertSee(route('admin.online-orders.index', $filters + ['status' => 'confirmed']));

        $this->get(route('admin.online-orders.index', $filters + ['status' => 'confirmed']))->assertOk()
            ->assertSee('Client Confirmé')->assertDontSee('Client Décembre');
    }
}
