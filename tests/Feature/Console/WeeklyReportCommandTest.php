<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\Notification;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class WeeklyReportCommandTest extends TestCase
{
    public function test_monday_report_covers_last_full_week_only(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');
        Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);

        $this->travelTo('2026-12-14 07:00:00'); // lundi, heure planifiée

        $this->artisan('app:weekly-report')->assertSuccessful();

        $title = Notification::where('user_id', $admin->id)->value('title');
        $this->assertStringContainsString('07/12 – 13/12/2026', $title); // lundi → dimanche dernier
    }
}
