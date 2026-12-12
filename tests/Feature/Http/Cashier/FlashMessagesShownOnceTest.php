<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Cashier;

use App\Models\CashRegister;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * La mise en page affiche déjà les messages de réussite et d'erreur :
 * un écran qui les répète les montrait deux fois.
 */
final class FlashMessagesShownOnceTest extends TestCase
{
    public function test_cashier_screens_show_each_message_once(): void
    {
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $shopA   = Shop::create(['name' => 'Boutique A', 'code' => 'BA', 'is_active' => true]);
        $shopB   = Shop::create(['name' => 'Boutique B', 'code' => 'BB', 'is_active' => true]);
        $cashier = User::factory()->create(['shop_id' => $shopA->id, 'is_active' => true]);
        $cashier->assignRole('caissiere');
        CashRegister::create([
            'shop_id' => $shopA->id, 'user_id' => $cashier->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now(),
        ]);
        $transfer = StockTransfer::create([
            'reference' => 'TRF-FLASH', 'from_shop_id' => $shopB->id, 'to_shop_id' => $shopA->id, // la fiche n'est ouverte qu'à la boutique qui reçoit
            'user_id' => $cashier->id, 'status' => StockTransfer::STATUS_PENDING,
        ]);

        $screens = [
            'nouvelle vente en attente' => route('cashier.pending-sales.create'),
            'ventes en attente'         => route('cashier.pending-sales.index'),
            'transferts'                => route('cashier.stock-transfers.index'),
            'fiche transfert'           => route('cashier.stock-transfers.show', $transfer),
        ];

        foreach ($screens as $name => $url) {
            $html = $this->actingAs($cashier)
                ->withSession(['success' => 'Réussite-unique-42', 'error' => 'Erreur-unique-42'])
                ->get($url)->assertOk()->getContent();

            $this->assertSame(1, substr_count($html, 'Réussite-unique-42'), "Message de réussite en double : $name");
            $this->assertSame(1, substr_count($html, 'Erreur-unique-42'), "Message d'erreur en double : $name");
        }
    }
}
