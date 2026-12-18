<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Services\Reports\RepairProfitService;

final class TechnicianDashboardService
{
    public function __construct(
        private readonly RepairProfitService $repairProfit,
    ) {}

    /**
     * CA du technicien = part sur la main d'œuvre des réparations livrées,
     * net des déductions SAV (pièces défectueuses remplacées à sa charge).
     * Même calcul que la « Part technicien » du tableau de bord admin (service partagé).
     *
     * @return array<string,mixed>
     */
    public function getStats(User $technician): array
    {
        $day   = $this->repairProfit->forPeriod(today()->toDateString(), today()->toDateString(), null, $technician->id);
        $month = $this->repairProfit->forPeriod(now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString(), null, $technician->id);

        return [
            'ca_day'              => $day['tech_payout'],
            'ca_day_brut'         => $day['tech_share'],
            'sav_deduction_day'   => $day['sav_deducted'],
            'ca_month'            => $month['tech_payout'],
            'ca_month_brut'       => $month['tech_share'],
            'sav_deduction_month' => $month['sav_deducted'],
            'tech_share_percent'  => $month['tech_share_percent'],
        ];
    }
}
