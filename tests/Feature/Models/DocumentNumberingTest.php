<?php

declare(strict_types=1);

namespace Tests\Feature\Models;

use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\User;
use Tests\TestCase;

/**
 * Numéros de commande, vente, réparation et ticket SAV : uniques en base,
 * ils ne doivent jamais être recalculés à l'identique.
 */
final class DocumentNumberingTest extends TestCase
{
    private Shop $shop;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Boutique', 'code' => 'TST', 'is_active' => true]);
        $this->user = User::factory()->create(['shop_id' => $this->shop->id]);
    }

    private function makeOrder(): OnlineOrder
    {
        return OnlineOrder::create([
            'shop_id' => $this->shop->id, 'customer_name' => 'Client', 'customer_phone' => '0700000000',
            'subtotal' => 10_000, 'shipping_cost' => 0, 'total_amount' => 10_000,
            'payment_method' => 'cash_on_delivery', 'delivery_method' => 'pickup', 'status' => 'pending',
        ]);
    }

    private function makeRepair(int $shopId): Repair
    {
        return Repair::create([
            'shop_id' => $shopId, 'customer_id' => Customer::factory()->create(['shop_id' => $shopId])->id,
            'created_by' => $this->user->id, 'device_type' => 'smartphone', 'device_brand' => 'Samsung',
            'device_model' => 'S21', 'reported_issue' => 'Écran', 'status' => Repair::STATUS_PENDING_PAYMENT,
        ]);
    }

    private function makeSale(): Sale
    {
        return Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->user->id, 'client_type' => 'customer',
            'subtotal' => 1_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 1_000,
            'amount_paid' => 1_000, 'amount_given' => 1_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
    }

    private function makeSavTicket(int $shopId): SavTicket
    {
        return SavTicket::create([
            'shop_id' => $shopId, 'ticket_number' => SavTicket::generateTicketNumber(), 'type' => 'return',
            'issue_description' => 'Écran', 'priority' => 'medium', 'status' => 'open', 'created_by' => $this->user->id,
        ]);
    }

    public function test_online_orders_get_consecutive_numbers(): void
    {
        $first  = $this->makeOrder();
        $second = $this->makeOrder();

        $this->assertStringEndsWith('-0001', $first->order_number);
        $this->assertStringEndsWith('-0002', $second->order_number);
    }

    public function test_deleted_repair_number_is_not_reused(): void
    {
        $this->actingAs($this->user);
        $first = $this->makeRepair($this->shop->id);
        $first->delete(); // soft delete : le numéro reste dans l'index unique

        $second = $this->makeRepair($this->shop->id);

        $this->assertNotSame($first->repair_number, $second->repair_number);
    }

    public function test_deleted_sale_number_is_not_reused(): void
    {
        $this->actingAs($this->user);
        $first = $this->makeSale();
        $first->delete();

        $second = $this->makeSale();

        $this->assertNotSame($first->invoice_number, $second->invoice_number);
    }

    public function test_sav_ticket_numbers_stay_unique_across_shops(): void
    {
        $this->actingAs($this->user);
        $first = $this->makeSavTicket($this->shop->id);

        // Caissière d'une autre boutique : le scope boutique lui masque le 1er ticket
        $otherShop = Shop::create(['name' => 'Autre', 'code' => 'AUT', 'is_active' => true]);
        $this->actingAs(User::factory()->create(['shop_id' => $otherShop->id]));
        $second = $this->makeSavTicket($otherShop->id);

        $this->assertNotSame($first->ticket_number, $second->ticket_number);
    }
}
