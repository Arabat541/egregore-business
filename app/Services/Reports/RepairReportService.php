<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\Repair;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RepairReportService
{
    private ?int $technicianId = null;
    private ?string $status = null;

    /** Copie du service dont toutes les requêtes ne gardent que ce technicien et ce statut. */
    public function filteredBy(?int $technicianId, ?string $status): self
    {
        $copy = clone $this;
        $copy->technicianId = $technicianId ?: null;
        $copy->status       = $status ?: null;

        return $copy;
    }

    // ──────────────────────────────────────────────────────────────
    //  Query builder partagé
    // ──────────────────────────────────────────────────────────────

    private function baseQuery(string $start, string $end, ?int $shopId): \Illuminate\Database\Eloquent\Builder
    {
        $q = Repair::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$start, $end . ' 23:59:59']);
        if ($shopId) $q->where('shop_id', $shopId);

        return $this->applyFilters($q);
    }

    private function applyFilters(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        if ($this->technicianId) $q->where('technician_id', $this->technicianId);
        if ($this->status)       $q->where('status', $this->status);

        return $q;
    }

    /** Main-d'œuvre comptée en CA : les réparations annulées ne rapportent rien. */
    private const REVENUE_SQL = "SUM(CASE WHEN status <> 'cancelled' THEN labor_cost ELSE 0 END)";

    // ──────────────────────────────────────────────────────────────
    //  KPIs
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array{
     *   totalRepairs:int,
     *   totalRevenue:float,
     *   averageRepairTime:float|null,
     *   deliveredCount:int,
     *   successRate:float,
     * }
     */
    public function getKpis(string $start, string $end, ?int $shopId): array
    {
        $q = $this->baseQuery($start, $end, $shopId);

        $totalRepairs    = (clone $q)->count();
        $totalRevenue    = (float) (clone $q)->where('status', '!=', Repair::STATUS_CANCELLED)->sum('labor_cost');
        $deliveredCount  = (clone $q)->where('status', 'delivered')->count();
        $successRate     = $totalRepairs > 0 ? round(($deliveredCount / $totalRepairs) * 100, 1) : 0.0;
        // Calcul en PHP plutôt que TIMESTAMPDIFF() (MySQL uniquement, absent de
        // SQLite utilisé par la suite de tests) : portable sur les deux moteurs.
        $repairTimes = (clone $q)->whereNotNull('repaired_at')->get(['created_at', 'repaired_at']);
        $averageRepairTime = $repairTimes->isNotEmpty()
            ? $repairTimes->avg(fn($r) => $r->created_at->diffInHours($r->repaired_at))
            : null;

        return compact('totalRepairs', 'totalRevenue', 'averageRepairTime', 'deliveredCount', 'successRate');
    }

    // ──────────────────────────────────────────────────────────────
    //  Répartitions
    // ──────────────────────────────────────────────────────────────

    public function getByStatus(string $start, string $end, ?int $shopId): Collection
    {
        return $this->baseQuery($start, $end, $shopId)
            ->select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->get()
            ->each(function ($row) {
                // Libellé et couleur du statut, les mêmes que partout ailleurs dans l'application
                $repair     = new Repair(['status' => $row->status]);
                $row->label = $repair->status_label;
                $row->color = $repair->status_color;
            });
    }

    public function getByDay(string $start, string $end, ?int $shopId): Collection
    {
        return $this->baseQuery($start, $end, $shopId)
            ->select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('COUNT(*) as count'),
                DB::raw(self::REVENUE_SQL . ' as total'),
            )
            ->groupBy('date')
            ->orderBy('date')
            ->get();
    }

    public function getByDevice(string $start, string $end, ?int $shopId): Collection
    {
        return $this->baseQuery($start, $end, $shopId)
            ->select('device_type', DB::raw('COUNT(*) as count'), DB::raw(self::REVENUE_SQL . ' as total'))
            ->groupBy('device_type')
            ->orderByDesc('count')
            ->get();
    }

    public function getByBrand(string $start, string $end, ?int $shopId, int $limit = 10): Collection
    {
        return $this->baseQuery($start, $end, $shopId)
            ->whereNotNull('device_brand')
            ->select('device_brand', DB::raw('COUNT(*) as count'))
            ->groupBy('device_brand')
            ->orderByDesc('count')
            ->limit($limit)
            ->get();
    }

    // ──────────────────────────────────────────────────────────────
    //  Performance des techniciens
    // ──────────────────────────────────────────────────────────────

    public function getTechnicianPerformance(string $start, string $end, ?int $shopId): Collection
    {
        $stats = $this->baseQuery($start, $end, $shopId)
            ->whereNotNull('technician_id')
            ->with('technician')
            ->select(
                'technician_id',
                DB::raw('COUNT(*) as total_repairs'),
                DB::raw('SUM(CASE WHEN status = "delivered" THEN 1 ELSE 0 END) as completed'),
            )
            ->groupBy('technician_id')
            ->get()
            ->keyBy('technician_id');

        // avg_repair_hours calculé en PHP : TIMESTAMPDIFF() est MySQL uniquement
        // (absent de SQLite utilisé par la suite de tests).
        $this->baseQuery($start, $end, $shopId)
            ->whereNotNull('technician_id')
            ->whereNotNull('diagnosis_at')
            ->whereNotNull('repaired_at')
            ->get(['technician_id', 'diagnosis_at', 'repaired_at'])
            ->groupBy('technician_id')
            ->each(function ($repairs, $technicianId) use ($stats) {
                if ($stats->has($technicianId)) {
                    $stats[$technicianId]->avg_repair_hours = $repairs->avg(
                        fn($r) => $r->diagnosis_at->diffInHours($r->repaired_at)
                    );
                }
            });

        return $stats->values();
    }

    // ──────────────────────────────────────────────────────────────
    //  Problèmes fréquents
    // ──────────────────────────────────────────────────────────────

    public function getCommonIssues(string $start, string $end, ?int $shopId, int $limit = 10): Collection
    {
        return $this->baseQuery($start, $end, $shopId)
            ->select('reported_issue', DB::raw('COUNT(*) as count'))
            ->groupBy('reported_issue')
            ->orderByDesc('count')
            ->limit($limit)
            ->get();
    }

    // ──────────────────────────────────────────────────────────────
    //  Comparaison N-1
    // ──────────────────────────────────────────────────────────────

    /** @return array{n1Repairs:int,n1Revenue:float,n1RepGrowth:float|null} */
    public function getN1(string $start, string $end, ?int $shopId, float $totalRevenue): array
    {
        $n1Start = Carbon::parse($start)->subYear()->format('Y-m-d');
        $n1End   = Carbon::parse($end)->subYear()->format('Y-m-d');

        $q = Repair::withoutGlobalScope('shop')
            ->whereBetween('created_at', [$n1Start, $n1End . ' 23:59:59']);
        if ($shopId) $q->where('shop_id', $shopId);
        $this->applyFilters($q); // même technicien, même statut que la période comparée

        $n1Repairs   = (clone $q)->count();
        $n1Revenue   = (float) (clone $q)->where('status', '!=', Repair::STATUS_CANCELLED)->sum('labor_cost');
        $n1RepGrowth = $n1Revenue > 0
            ? round((($totalRevenue - $n1Revenue) / $n1Revenue) * 100, 1)
            : null;

        return compact('n1Repairs', 'n1Revenue', 'n1RepGrowth');
    }

    // ──────────────────────────────────────────────────────────────
    //  Données pour le PDF (requêtes communes mais légèrement différentes)
    // ──────────────────────────────────────────────────────────────

    public function getTechnicianPerformancePdf(string $start, string $end, ?int $shopId): Collection
    {
        return $this->baseQuery($start, $end, $shopId)
            ->whereNotNull('technician_id')
            ->with('technician')
            ->select(
                'technician_id',
                DB::raw('COUNT(*) as total_repairs'),
                DB::raw('SUM(CASE WHEN status = "delivered" THEN 1 ELSE 0 END) as completed'),
                DB::raw(self::REVENUE_SQL . ' as total_revenue'),
            )
            ->groupBy('technician_id')
            ->get();
    }
}
