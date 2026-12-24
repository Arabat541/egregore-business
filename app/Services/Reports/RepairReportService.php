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

    /**
     * CA réparations = main d'œuvre des réparations LIVRÉES dans la période (date de livraison),
     * la même règle que le rapport financier et les tableaux de bord. Les nombres de fiches,
     * eux, restent comptés à la création (baseQuery).
     *
     * @return \Illuminate\Database\Eloquent\Builder<Repair>
     */
    private function deliveredQuery(string $start, string $end, ?int $shopId): \Illuminate\Database\Eloquent\Builder
    {
        $q = Repair::withoutGlobalScope('shop')
            ->where('status', Repair::STATUS_DELIVERED)
            ->whereBetween('delivered_at', [$start, $end . ' 23:59:59']);
        if ($shopId) $q->where('shop_id', $shopId);

        return $this->applyFilters($q);
    }

    /**
     * Ajoute à chaque ligne de $rows (comptée à la création) le CA livré du même groupe ;
     * un groupe qui n'a que des livraisons (fiche créée avant la période) devient une ligne à 0 fiche.
     *
     * @param Collection<int, \Illuminate\Database\Eloquent\Model> $rows
     * @param Collection<int|string, float> $revenue  CA livré par clé de groupe
     * @return Collection<int, \Illuminate\Database\Eloquent\Model>
     */
    private function withDeliveredRevenue(Collection $rows, string $key, Collection $revenue, string $field, string $countField): Collection
    {
        $rows = $rows->keyBy($key);
        foreach ($revenue as $group => $amount) {
            if (!$rows->has($group)) {
                $rows[$group] = new Repair();
                $rows[$group]->setAttribute($key, $group);
                $rows[$group]->setAttribute($countField, 0);
            }
        }

        return $rows->each(fn ($row, $group) => $row->setAttribute($field, (float) ($revenue[$group] ?? 0)))->values();
    }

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
        $totalRevenue    = (float) $this->deliveredQuery($start, $end, $shopId)->sum('labor_cost');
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
        $counts = $this->baseQuery($start, $end, $shopId)
            ->select(DB::raw('DATE(created_at) as date'), DB::raw('COUNT(*) as count'))
            ->groupBy('date')
            ->get();
        $revenue = $this->deliveredQuery($start, $end, $shopId)
            ->select(DB::raw('DATE(delivered_at) as date'), DB::raw('SUM(labor_cost) as total'))
            ->groupBy('date')
            ->pluck('total', 'date');

        return $this->withDeliveredRevenue($counts, 'date', $revenue, 'total', 'count')->sortBy('date')->values();
    }

    public function getByDevice(string $start, string $end, ?int $shopId): Collection
    {
        $counts = $this->baseQuery($start, $end, $shopId)
            ->select('device_type', DB::raw('COUNT(*) as count'))
            ->groupBy('device_type')
            ->get();
        $revenue = $this->deliveredQuery($start, $end, $shopId)
            ->select('device_type', DB::raw('SUM(labor_cost) as total'))
            ->groupBy('device_type')
            ->pluck('total', 'device_type');

        return $this->withDeliveredRevenue($counts, 'device_type', $revenue, 'total', 'count')->sortByDesc('count')->values();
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
        $n1Revenue   = (float) $this->deliveredQuery($n1Start, $n1End, $shopId)->sum('labor_cost');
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
        $counts = $this->baseQuery($start, $end, $shopId)
            ->whereNotNull('technician_id')
            ->select(
                'technician_id',
                DB::raw('COUNT(*) as total_repairs'),
                DB::raw('SUM(CASE WHEN status = "delivered" THEN 1 ELSE 0 END) as completed'),
            )
            ->groupBy('technician_id')
            ->get();
        $revenue = $this->deliveredQuery($start, $end, $shopId)
            ->whereNotNull('technician_id')
            ->select('technician_id', DB::raw('SUM(labor_cost) as total'))
            ->groupBy('technician_id')
            ->pluck('total', 'technician_id');

        $rows = $this->withDeliveredRevenue($counts, 'technician_id', $revenue, 'total_revenue', 'total_repairs');
        $rows->each(fn ($row) => $row->setAttribute('completed', $row->completed ?? 0));

        return (new \Illuminate\Database\Eloquent\Collection($rows->all()))->load('technician');
    }
}
