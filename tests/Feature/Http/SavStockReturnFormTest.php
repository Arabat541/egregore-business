<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\CashRegister;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\User;
use App\Services\SavService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Le formulaire propose exactement ce que le serveur acceptera. */
final class SavStockReturnFormTest extends TestCase
{
    public function test_form_offers_only_what_is_left_to_return(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $shop    = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $cashier->assignRole('caissiere');
        CashRegister::create([
            'shop_id' => $shop->id, 'user_id' => $cashier->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);

        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Chargeur USB-C', 'quantity_in_stock' => 5]);
        $sale = Sale::create([
            'shop_id' => $shop->id, 'user_id' => $cashier->id, 'client_type' => 'customer',
            'subtotal' => 15_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 15_000,
            'amount_paid' => 15_000, 'amount_given' => 15_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
        SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => 3,
            'unit_price' => 5_000, 'discount' => 0, 'total_price' => 15_000,
        ]);
        $first = SavTicket::create([
            'shop_id' => $shop->id, 'ticket_number' => 'SAV-F1', 'sale_id' => $sale->id, 'type' => 'return',
            'issue_description' => 'Retour', 'priority' => 'medium', 'status' => 'open', 'created_by' => $cashier->id,
        ]);
        app(SavService::class)->processStockReturn($first, [
            'products' => [['product_id' => $product->id, 'quantity' => 1, 'condition' => 'good']],
        ], $cashier->id);
        $first->update(['status' => 'closed']);
        $second = SavTicket::create([
            'shop_id' => $shop->id, 'ticket_number' => 'SAV-F2', 'sale_id' => $sale->id, 'type' => 'return',
            'issue_description' => 'Retour', 'priority' => 'medium', 'status' => 'open', 'created_by' => $cashier->id,
        ]);

        $this->actingAs($cashier)->get(route('sav.stock-return', $second))
            ->assertOk()
            ->assertSee('Chargeur USB-C')
            ->assertSee('max 2'); // 3 vendues − 1 déjà revenue
    }
}
