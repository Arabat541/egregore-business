<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\Customer;
use App\Models\Notification;
use App\Models\Repair;
use App\Models\Shop;
use App\Models\User;
use Carbon\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CheckStaleRepairsCommandTest extends TestCase
{
    public function test_stale_repair_is_reminded_every_day_not_every_other_day(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $admin->assignRole('admin');
        $shop = Shop::create(['name' => 'Boutique A', 'code' => 'A', 'is_active' => true]);

        Carbon::setTestNow('2026-12-01 10:00:00');
        $repair = Repair::create([
            'shop_id' => $shop->id, 'customer_id' => Customer::factory()->create()->id, 'created_by' => $admin->id,
            'device_type' => 'smartphone', 'device_brand' => 'Samsung', 'device_model' => 'A10',
            'reported_issue' => 'Écran', 'status' => Repair::STATUS_IN_REPAIR,
        ]);

        // Jour 1 : la tâche de 8 h finit quelques secondes après 8 h.
        Carbon::setTestNow('2026-12-10 08:00:05');
        $this->artisan('app:check-stale-repairs')->assertExitCode(0);
        // Jour 2 : la tâche démarre pile à 8 h, un peu moins de 24 h plus tard.
        Carbon::setTestNow('2026-12-11 08:00:00');
        $this->artisan('app:check-stale-repairs')->assertExitCode(0);

        $this->assertSame(2, Notification::where('user_id', $admin->id)
            ->where('notifiable_type', Repair::class)->where('notifiable_id', $repair->id)->count());

        Carbon::setTestNow();
    }
}
