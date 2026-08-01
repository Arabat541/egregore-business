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
}
