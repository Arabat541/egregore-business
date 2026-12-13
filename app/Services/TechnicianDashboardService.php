<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Repair;
use App\Models\SavReplacedPart;
use App\Models\Setting;
use App\Models\User;

final class TechnicianDashboardService
{
    /**
     * CA du technicien = part sur la main d'œuvre des réparations livrées,
     * net des déductions SAV (pièces défectueuses remplacées à sa charge).
     * Comptée à la date de livraison, comme sur le tableau de bord admin.
     *
     * @return array<string,mixed>
     */
    public function getStats(User $technician): array
    {
        $techSharePercent = (int) Setting::get('technician_labor_share', 50);
        $techShare        = $techSharePercent / 100;

        $laborDayTotal = Repair::forTechnician($technician->id)
            ->where('status', Repair::STATUS_DELIVERED)
            ->whereDate('delivered_at', today())
            ->sum('labor_cost');
        $caDayBrut = $laborDayTotal * $techShare;

        $savDeductionDay = SavReplacedPart::forTechnicianToday($technician->id)->sum('defective_part_cost');

        $laborMonthTotal = Repair::forTechnician($technician->id)
            ->where('status', Repair::STATUS_DELIVERED)
            ->whereMonth('delivered_at', now()->month)
            ->whereYear('delivered_at', now()->year)
            ->sum('labor_cost');
        $caMonthBrut = $laborMonthTotal * $techShare;

        $savDeductionMonth = SavReplacedPart::forTechnicianMonth($technician->id)->sum('defective_part_cost');

        return [
            'ca_day'              => max(0, $caDayBrut - $savDeductionDay),
            'ca_day_brut'         => $caDayBrut,
            'sav_deduction_day'   => $savDeductionDay,
            'ca_month'            => max(0, $caMonthBrut - $savDeductionMonth),
            'ca_month_brut'       => $caMonthBrut,
            'sav_deduction_month' => $savDeductionMonth,
            'tech_share_percent'  => $techSharePercent,
        ];
    }
}
