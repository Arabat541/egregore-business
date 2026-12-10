<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Les rapports ne parlent plus de « pertes / gains d'échange » : aucun flux ne les
 * enregistrait (toujours 0). L'impact SAV = les remboursements réellement faits.
 */
final class SavImpactReportsTest extends TestCase
{
    public function test_reports_show_refunds_as_the_sav_impact_and_no_exchange_lines(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $admin->assignRole('admin');
        $shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        SavTicket::create([
            'shop_id' => $shop->id, 'ticket_number' => 'SAV-R1', 'type' => 'refund', 'issue_description' => 'Remboursé',
            'priority' => 'medium', 'status' => 'closed', 'created_by' => $admin->id,
            'stock_returned' => true, 'refund_amount' => 7_500, 'resolved_at' => now(),
        ]);
        $period = ['start_date' => today()->toDateString(), 'end_date' => today()->toDateString()];

        $this->actingAs($admin);
        $this->get(route('admin.reports.financial', $period))->assertOk()->assertSee('7 500')->assertDontSee('échanges');
        $this->get(route('admin.reports.sav', $period))->assertOk()->assertSee('7 500')->assertDontSee('ÉCHANGES');
        $this->get(route('admin.reports.financial.pdf', $period))->assertOk();
        $this->get(route('admin.reports.sav.pdf', $period))->assertOk();
        $this->get(route('admin.dashboard'))->assertOk();

        $csv = $this->get(route('admin.reports.export', ['type' => 'sav'] + $period))->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Différence Échange', $csv);
        $this->assertStringContainsString('SAV-R1', $csv);
    }
}
