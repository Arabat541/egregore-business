<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\Repair;
use App\Models\RepairPart;
use App\Models\SavReplacedPart;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/**
 * Bénéfice des réparations livrées sur une période (tableau de bord et rapport des réparations) :
 * main d'œuvre + marge sur les pièces (prix normal facturé − prix d'achat figé), puis après la part
 * versée au technicien, calculée comme sur son tableau de bord : part de la main d'œuvre moins les
 * pièces SAV déduites sur la période, jamais négative.
 */
final class RepairProfitService
{
    /**
     * @param string $start date de début (Y-m-d), incluse
     * @param string $end   date de fin (Y-m-d), incluse
     * @return array{count:int, labor:float, parts:float, parts_purchase:float, parts_margin:float, profit:float, avg:float, tech_share_percent:int, tech_share:float, sav_deducted:float, tech_payout:float, after_tech:float}
     */
    public function forPeriod(string $start, string $end, ?int $shopId, ?int $technicianId = null): array
    {
        // delivered_at : repaired_at est null pour les appareils livrés sans passer par « réparé ».
        $repairs = Repair::withoutGlobalScope('shop')
            ->where('status', Repair::STATUS_DELIVERED)
            ->whereBetween('delivered_at', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
            ->when($technicianId, fn ($q) => $q->where('technician_id', $technicianId))
            ->get(['id', 'shop_id', 'labor_cost', 'parts_cost']);

        $labor         = (float) $repairs->sum('labor_cost');
        $parts         = (float) $repairs->sum('parts_cost');
        $partsPurchase = (float) RepairPart::whereIn('repair_id', $repairs->pluck('id'))
            ->sum(DB::raw('repair_parts.quantity * repair_parts.purchase_cost'));

        $savDeducted = (float) SavReplacedPart::where('ca_deducted', true)
            ->whereBetween('deducted_at', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->when($shopId, fn ($q) => $q->whereHas('savTicket', fn ($t) => $t->withoutGlobalScope('shop')->where('shop_id', $shopId)))
            ->when($technicianId, fn ($q) => $q->where('technician_id', $technicianId))
            ->sum('defective_part_cost');

        $count      = $repairs->count();
        $margin     = $parts - $partsPurchase;
        $profit     = $labor + $margin;
        $techShare  = $this->techShareOf($repairs);
        $techPayout = max(0.0, $techShare - $savDeducted);
        // Toutes boutiques aux taux différents : taux moyen réellement appliqué.
        $techSharePercent = $shopId || $labor <= 0 ? $this->rate($shopId) : (int) round($techShare / $labor * 100);

        return [
            'count'              => $count,
            'labor'              => $labor,
            'parts'              => $parts,
            'parts_purchase'     => $partsPurchase,
            'parts_margin'       => $margin,
            'profit'             => $profit,
            'avg'                => $count > 0 ? $profit / $count : 0.0,
            'tech_share_percent' => $techSharePercent,
            'tech_share'         => $techShare,
            'sav_deducted'       => $savDeducted,
            'tech_payout'        => $techPayout,
            'after_tech'         => $profit - $techPayout,
        ];
    }

    /**
     * Part du technicien sur la main d'œuvre, au taux de la boutique de chaque réparation.
     *
     * @param iterable<Repair> $repairs avec shop_id et labor_cost
     */
    public function techShareOf(iterable $repairs): float
    {
        return (float) collect($repairs)->groupBy('shop_id')
            ->map(fn ($shopRepairs, $shopId) => (float) $shopRepairs->sum('labor_cost') * $this->rate((int) $shopId) / 100)
            ->sum();
    }

    private function rate(?int $shopId): int
    {
        return (int) Setting::get('technician_labor_share', 50, $shopId);
    }
}
