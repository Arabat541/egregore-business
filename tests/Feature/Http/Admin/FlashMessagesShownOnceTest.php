<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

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
    public function test_admin_screens_show_each_message_once(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $admin->assignRole('admin');
        $shopA = Shop::create(['name' => 'Boutique A', 'code' => 'BA', 'is_active' => true]);
        $shopB = Shop::create(['name' => 'Boutique B', 'code' => 'BB', 'is_active' => true]);
        $transfer = StockTransfer::create([
            'reference' => 'TRF-FLASH', 'from_shop_id' => $shopA->id, 'to_shop_id' => $shopB->id,
            'user_id' => $admin->id, 'status' => StockTransfer::STATUS_PENDING,
        ]);

        $screens = [
            'maintenance'       => route('admin.maintenance.index'),
            'liste boutiques'   => route('admin.shops.index'),
            'fiche boutique'    => route('admin.shops.show', $shopA),
            'fiche transfert'   => route('admin.stock-transfers.show', $transfer),
        ];

        foreach ($screens as $name => $url) {
            $html = $this->actingAs($admin)
                ->withSession(['success' => 'Réussite-unique-42', 'error' => 'Erreur-unique-42'])
                ->get($url)->assertOk()->getContent();

            $this->assertSame(1, substr_count($html, 'Réussite-unique-42'), "Message de réussite en double : $name");
            $this->assertSame(1, substr_count($html, 'Erreur-unique-42'), "Message d'erreur en double : $name");
        }
    }
}
