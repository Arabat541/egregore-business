<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Models\Customer;
use App\Models\Notification;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class RepairStatusChangedTest extends TestCase
{
    public function test_status_change_notifies_each_cashier_once(): void
    {
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $shop    = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $cashier = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $cashier->assignRole('caissiere');

        $repair = Repair::create([
            'shop_id'        => $shop->id,
            'customer_id'    => Customer::factory()->create(['shop_id' => $shop->id])->id,
            'created_by'     => $cashier->id,
            'device_type'    => 'phone',
            'device_brand'   => 'Samsung',
            'device_model'   => 'A10',
            'reported_issue' => 'Écran cassé',
            'status'         => Repair::STATUS_IN_REPAIR,
        ]);

        // L'écouteur est découvert automatiquement par Laravel : l'enregistrer
        // aussi à la main le faisait tourner deux fois (notification en double).
        $repair->updateStatus(Repair::STATUS_READY_FOR_PICKUP);

        $this->assertSame(1, Notification::where('user_id', $cashier->id)->count());
    }
}
