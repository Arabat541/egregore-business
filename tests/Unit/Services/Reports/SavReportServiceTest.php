<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Reports;

use App\Models\Shop;
use App\Models\SavTicket;
use App\Models\User;
use App\Services\Reports\SavReportService;
use Tests\TestCase;

final class SavReportServiceTest extends TestCase
{
    private SavReportService $service;
    private Shop $shop;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(SavReportService::class);
        $this->shop    = Shop::create(['name' => 'Test Shop', 'code' => 'TST', 'is_active' => true]);
        $this->user    = User::factory()->create(['shop_id' => $this->shop->id]);
    }

    private function makeTicket(?\Carbon\Carbon $createdAt, ?\Carbon\Carbon $resolvedAt): SavTicket
    {
        $ticket = SavTicket::create([
            'shop_id'           => $this->shop->id,
            'ticket_number'     => 'SAV-' . uniqid(),
            'type'              => 'complaint',
            'issue_description' => 'Test',
            'priority'          => 'medium',
            'status'            => $resolvedAt ? 'resolved' : 'open',
            'created_by'        => $this->user->id,
            'resolved_at'       => $resolvedAt,
        ]);

        if ($createdAt) {
            $ticket->forceFill(['created_at' => $createdAt])->save();
        }

        return $ticket;
    }

    public function test_average_resolution_time_computed_in_hours(): void
    {
        $this->makeTicket(now()->subHours(12), now());
        $this->makeTicket(now()->subHours(24), now());

        $avg = $this->service->getAvgResolutionTime(
            now()->subDays(2)->format('Y-m-d'),
            now()->format('Y-m-d'),
            $this->shop->id
        );

        $this->assertEqualsWithDelta(18.0, $avg, 0.1);
    }

    public function test_average_resolution_time_is_null_when_no_resolved_tickets(): void
    {
        $this->makeTicket(now()->subHours(5), null);

        $avg = $this->service->getAvgResolutionTime(
            now()->subDays(2)->format('Y-m-d'),
            now()->format('Y-m-d'),
            $this->shop->id
        );

        $this->assertNull($avg);
    }

    private function ticket(array $attrs, ?string $createdAt = null): SavTicket
    {
        $ticket = SavTicket::withoutGlobalScopes()->create(array_merge([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-' . uniqid('', true), 'type' => 'refund',
            'issue_description' => 'Test', 'priority' => 'medium', 'status' => 'resolved', 'created_by' => $this->user->id,
        ], $attrs));
        if ($createdAt) {
            $ticket->forceFill(['created_at' => $createdAt])->save();
        }

        return $ticket;
    }

    private function resellerSale(\App\Models\Reseller $reseller): \App\Models\Sale
    {
        return \App\Models\Sale::withoutGlobalScopes()->create([
            'shop_id' => $this->shop->id, 'user_id' => $this->user->id, 'client_type' => 'reseller', 'reseller_id' => $reseller->id,
            'subtotal' => 10_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 10_000,
            'amount_paid' => 10_000, 'amount_given' => 10_000, 'amount_due' => 0, 'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
    }

    public function test_refund_total_follows_the_filters_and_growth_compares_resolved_refunds_only(): void
    {
        $this->ticket(['type' => 'refund', 'refund_amount' => 9_000], '2026-11-10 10:00:00');
        $this->ticket(['type' => 'exchange', 'refund_amount' => 2_000], '2026-11-10 10:00:00');
        // Octobre : un remboursement résolu de 3 000 et un remboursement encore ouvert de 50 000.
        $this->ticket(['type' => 'refund', 'refund_amount' => 3_000], '2026-10-10 10:00:00');
        $this->ticket(['type' => 'refund', 'refund_amount' => 50_000, 'status' => 'open'], '2026-10-11 10:00:00');

        $this->assertEquals(11_000, $this->service->getFinancialImpact('2026-11-01', '2026-11-30', null)['totalRefunds']);
        $this->assertEquals(2_000, $this->service->getFinancialImpact('2026-11-01', '2026-11-30', null, 'exchange')['totalRefunds'], 'Le filtre « type » s\'applique aussi au montant');

        $prev = $this->service->getPreviousPeriod('2026-11-01', '2026-11-30', null, 2, 11_000);
        $this->assertEquals(3_000, $prev['previousRefunds'], 'Comme le total actuel : seulement les tickets résolus');

        $prevExchange = $this->service->getPreviousPeriod('2026-11-01', '2026-11-30', null, 1, 2_000, 'exchange');
        $this->assertSame(0, $prevExchange['previousTotalTickets']);
    }

    public function test_clients_with_most_sav_include_resellers(): void
    {
        $reseller = \App\Models\Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'M', 'phone' => '0700000001', 'credit_limit' => 0, 'current_debt' => 0]);
        $sale1 = $this->resellerSale($reseller);
        $sale2 = $this->resellerSale($reseller);
        $this->ticket(['sale_id' => $sale1->id, 'refund_amount' => 4_000]);
        $this->ticket(['sale_id' => $sale2->id, 'refund_amount' => 1_000]);
        $customer = \App\Models\Customer::factory()->create(['shop_id' => $this->shop->id]);
        $this->ticket(['customer_id' => $customer->id]);

        $rows = $this->service->getCustomersWithMostSav(now()->subDay()->format('Y-m-d'), now()->format('Y-m-d'), null);

        $this->assertCount(1, $rows, 'Le client avec un seul ticket n\'apparaît pas');
        $this->assertSame('Ets Bamba', $rows[0]->name);
        $this->assertTrue($rows[0]->reseller);
        $this->assertSame(2, $rows[0]->sav_count);
        $this->assertEquals(5_000, $rows[0]->total_refunds);
    }
}
