<?php

declare(strict_types=1);

namespace App\Http\Controllers\Technician;

use App\Http\Controllers\Controller;
use App\Models\Repair;
use App\Models\SavReplacedPart;
use App\Services\TechnicianDashboardService;
use Illuminate\Http\Request;

/**
 * Tableau de bord Technicien - Réparations assignées
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly TechnicianDashboardService $dashboardService,
    ) {}

    public function index()
    {
        $user = auth()->user();

        // Réparations assignées au technicien
        // Travail encore à faire : les appareils réparés, prêts ou non réparables vont dans « Terminées ».
        $myRepairs = Repair::forTechnician($user->id)
            ->whereIn('status', [
                Repair::STATUS_PAID_PENDING_DIAGNOSIS,
                Repair::STATUS_IN_DIAGNOSIS,
                Repair::STATUS_WAITING_PARTS,
                Repair::STATUS_IN_REPAIR,
            ])
            ->with('customer')
            // CASE plutôt que FIELD() : portable MySQL/SQLite (FIELD() n'existe
            // pas sous SQLite, utilisé par la suite de tests).
            ->orderByRaw("CASE status
                WHEN 'paid_pending_diagnosis' THEN 1
                WHEN 'in_diagnosis' THEN 2
                WHEN 'waiting_parts' THEN 3
                WHEN 'in_repair' THEN 4
                WHEN 'repaired' THEN 5
                WHEN 'ready_for_pickup' THEN 6
                ELSE 7
            END")
            ->get();

        // Réparations non assignées (disponibles)
        $unassignedRepairs = Repair::unassigned()
            ->whereIn('status', [
                Repair::STATUS_PAID_PENDING_DIAGNOSIS,
            ])
            ->with('customer')
            ->latest()
            ->get();

        $caStats = $this->dashboardService->getStats($user);

        // Réparations terminées et livrées (historique)
        $deliveredRepairs = Repair::forTechnician($user->id)
            ->whereIn('status', [Repair::STATUS_DELIVERED, Repair::STATUS_REPAIRED, Repair::STATUS_READY_FOR_PICKUP, Repair::STATUS_UNREPAIRABLE])
            ->with('customer')
            ->orderByRaw('COALESCE(delivered_at, repaired_at, updated_at) DESC')
            ->take(10)
            ->get();

        // Statistiques
        $stats = array_merge($caStats, [
            'assigned_count' => $myRepairs->count(),
            'in_diagnosis' => $myRepairs->where('status', Repair::STATUS_IN_DIAGNOSIS)->count(),
            'in_repair' => $myRepairs->where('status', Repair::STATUS_IN_REPAIR)->count(),
            'waiting_parts' => $myRepairs->where('status', Repair::STATUS_WAITING_PARTS)->count(),
            'repaired_today' => Repair::forTechnician($user->id)
                ->whereDate('repaired_at', today())
                ->count(),
        ]);

        // Grouper par statut pour affichage
        $repairsByStatus = $myRepairs->groupBy('status');

        return view('technician.dashboard', compact(
            'myRepairs',
            'unassignedRepairs',
            'stats',
            'repairsByStatus',
            'deliveredRepairs'
        ));
    }

    /**
     * Affiche les déductions SAV du technicien
     */
    public function savDeductions()
    {
        $user = auth()->user();

        // Récupérer toutes les pièces remplacées pour ce technicien
        $savDeductions = SavReplacedPart::where('technician_id', $user->id)
            ->with([
                'savTicket.repair.customer',
                'defectiveProduct',
                'replacementProduct',
                'deductedBy'
            ])
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        // Statistiques
        $stats = [
            'total_deductions' => SavReplacedPart::where('technician_id', $user->id)->sum('defective_part_cost'),
            'deductions_this_month' => SavReplacedPart::forTechnicianMonth($user->id)->sum('defective_part_cost'),
            'deductions_today' => SavReplacedPart::forTechnicianToday($user->id)->sum('defective_part_cost'),
            'total_count' => SavReplacedPart::where('technician_id', $user->id)->count(),
        ];

        return view('technician.sav-deductions', compact('savDeductions', 'stats'));
    }
}
