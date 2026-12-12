<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Support\Csv;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Gestion des caisses par l'admin
 * Avec filtre par boutique
 */
class CashRegisterController extends Controller
{
    /**
     * Liste de toutes les caisses, avec totaux par période et par boutique
     */
    /**
     * Raccourci de période → remplit date_from/date_to s'ils sont vides
     */
    private function applyPeriodShortcut(Request $request): void
    {
        if (!$request->filled('period') || $request->filled('date_from') || $request->filled('date_to')) {
            return;
        }

        [$from, $to] = match ($request->period) {
            'today'      => [today(), today()],
            'week'       => [now()->startOfWeek(), now()->endOfWeek()],
            'month'      => [now()->startOfMonth(), now()->endOfMonth()],
            'last_month' => [now()->subMonth()->startOfMonth(), now()->subMonth()->endOfMonth()],
            'year'       => [now()->startOfYear(), now()->endOfYear()],
            default      => [null, null],
        };

        if ($from) {
            $request->merge([
                'date_from' => $from->format('Y-m-d'),
                'date_to'   => $to->format('Y-m-d'),
            ]);
        }
    }

    public function index(Request $request)
    {
        $this->applyPeriodShortcut($request);

        $applyFilters = function ($q) use ($request) {
            if ($request->filled('shop_id'))   $q->where('shop_id', $request->shop_id);
            if ($request->filled('user_id'))   $q->where('user_id', $request->user_id);
            if ($request->filled('status'))    $q->where('status', $request->status);
            if ($request->filled('date_from')) $q->whereDate('date', '>=', $request->date_from);
            if ($request->filled('date_to'))   $q->whereDate('date', '<=', $request->date_to);
            return $q;
        };

        $query = $applyFilters(
            CashRegister::withoutGlobalScope('shop')->with(['user', 'transactions', 'shop'])
        );

        $cashRegisters = $query->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate(20)
            ->withQueryString();

        // ── Totaux sur le périmètre filtré (toutes pages confondues) ──
        $baseQuery   = $applyFilters(CashRegister::withoutGlobalScope('shop'));
        $registerIds = (clone $baseQuery)->pluck('id');

        $txTotals = CashTransaction::whereIn('cash_register_id', $registerIds)
            ->selectRaw("
                COALESCE(SUM(CASE WHEN type = 'income'  THEN amount ELSE 0 END), 0) as total_income,
                COALESCE(SUM(CASE WHEN type = 'expense' THEN amount ELSE 0 END), 0) as total_expense,
                COALESCE(SUM(CASE WHEN type = 'income' AND payment_method = 'cash' THEN amount ELSE 0 END), 0) as cash_income,
                COALESCE(SUM(CASE WHEN type = 'income' AND payment_method = 'mobile_money' THEN amount ELSE 0 END), 0) as mobile_money_income,
                COALESCE(SUM(CASE WHEN type = 'income' AND payment_method = 'card' THEN amount ELSE 0 END), 0) as card_income
            ")
            ->first();

        $stats = [
            'registers_count'     => $registerIds->count(),
            'open_count'          => (clone $baseQuery)->where('status', 'open')->count(),
            'closed_count'        => (clone $baseQuery)->where('status', 'closed')->count(),
            'total_income'        => (float) $txTotals->total_income,
            'total_expense'       => (float) $txTotals->total_expense,
            'net'                 => (float) $txTotals->total_income - (float) $txTotals->total_expense,
            'cash_income'         => (float) $txTotals->cash_income,
            'mobile_money_income' => (float) $txTotals->mobile_money_income,
            'card_income'         => (float) $txTotals->card_income,
            'total_difference'    => (float) (clone $baseQuery)->where('status', 'closed')->sum('difference'),
        ];

        // ── Répartition par boutique (utile quand « Toutes » est sélectionné) ──
        $byShop = CashTransaction::whereIn('cash_register_id', $registerIds)
            ->join('cash_registers', 'cash_transactions.cash_register_id', '=', 'cash_registers.id')
            ->leftJoin('shops', 'cash_registers.shop_id', '=', 'shops.id')
            ->selectRaw("
                cash_registers.shop_id,
                COALESCE(shops.name, 'Sans boutique') as shop_name,
                COUNT(DISTINCT cash_registers.id) as registers_count,
                COALESCE(SUM(CASE WHEN cash_transactions.type = 'income'  THEN cash_transactions.amount ELSE 0 END), 0) as total_income,
                COALESCE(SUM(CASE WHEN cash_transactions.type = 'expense' THEN cash_transactions.amount ELSE 0 END), 0) as total_expense
            ")
            ->groupBy('cash_registers.shop_id', 'shops.name')
            ->orderByDesc('total_income')
            ->get();

        $differencesByShop = (clone $baseQuery)
            ->where('status', 'closed')
            ->selectRaw('shop_id, COALESCE(SUM(difference), 0) as total_difference')
            ->groupBy('shop_id')
            ->pluck('total_difference', 'shop_id');

        $cashiers = User::role('caissiere')->where('is_active', true)->get();
        $shops = Shop::active()->orderBy('name')->get();

        return view('admin.cash-registers.index', compact(
            'cashRegisters', 'cashiers', 'shops', 'stats', 'byShop', 'differencesByShop'
        ));
    }

    /**
     * Voir les détails d'une caisse
     */
    public function show(CashRegister $cashRegister)
    {
        // Pièces liées chargées en une fois (vente, réparation, paiement revendeur…)
        $cashRegister->load(['user', 'shop', 'transactions.transactionable' => function ($morphTo) {
            $morphTo->morphWith([\App\Models\ResellerPayment::class => ['reseller']]);
        }]);

        return view('admin.cash-registers.show', compact('cashRegister'));
    }

    /**
     * Réouvrir une caisse fermée
     */
    public function reopen(CashRegister $cashRegister)
    {
        if ($cashRegister->status !== 'closed') {
            return back()->with('error', 'Cette caisse n\'est pas fermée.');
        }

        // Une caisse rouverte reçoit toutes les opérations suivantes de la caissière :
        // rouvrir celle d'un autre jour daterait les ventes d'aujourd'hui de ce jour-là.
        if (!$cashRegister->date->isToday()) {
            return back()->with('error', 'Seule une caisse du jour peut être réouverte. Pour corriger une ancienne journée, passez par une entrée ou une sortie de caisse aujourd\'hui.');
        }

        // Vérifier s'il n'y a pas déjà une caisse ouverte pour cet utilisateur
        $openRegister = CashRegister::getOpenRegisterForUser($cashRegister->user_id);
        if ($openRegister) {
            return back()->with('error', 'Cet utilisateur a déjà une caisse ouverte. Fermez-la d\'abord.');
        }

        $oldData = $cashRegister->toArray();

        $cashRegister->update([
            'status' => 'open',
            'closed_at' => null,
            'closing_balance' => null,
            'expected_balance' => null,
            'difference' => null,
            'closing_notes' => null,
        ]);

        ActivityLog::log(
            'update',
            $cashRegister,
            $oldData,
            $cashRegister->fresh()->toArray(),
            'Réouverture de caisse par admin'
        );

        return back()->with('success', 'Caisse réouverte avec succès.');
    }

    /**
     * Supprimer une caisse (seulement si vide)
     */
    public function destroy(CashRegister $cashRegister)
    {
        // Vérifier si la caisse a des transactions
        if ($cashRegister->transactions()->count() > 0) {
            return back()->with('error', 'Impossible de supprimer une caisse avec des transactions. Vous pouvez la réouvrir à la place.');
        }

        $cashRegister->delete();

        ActivityLog::log('delete', $cashRegister, $cashRegister->toArray(), null, 'Suppression de caisse vide par admin');

        return redirect()->route('admin.cash-registers.index')
            ->with('success', 'Caisse supprimée avec succès.');
    }

    /**
     * Forcer la fermeture d'une caisse
     */
    public function forceClose(Request $request, CashRegister $cashRegister)
    {
        if ($cashRegister->status !== 'open') {
            return back()->with('error', 'Cette caisse n\'est pas ouverte.');
        }

        $validated = $request->validate([
            'closing_balance' => 'required|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        $oldData = $cashRegister->toArray();

        // Même calcul que la clôture caissière (CashRegister::close) : solde attendu
        // = fond d'ouverture + espèces + Mobile Money (+ carte), entrées moins sorties.
        // C'est la règle de la boutique — ne pas le réduire aux seules espèces.
        $cashRegister->close(
            (float) $validated['closing_balance'],
            trim(($validated['notes'] ?? '') . ' [Fermée par admin]')
        );

        ActivityLog::log(
            'update',
            $cashRegister,
            $oldData,
            $cashRegister->fresh()->toArray(),
            'Fermeture forcée de caisse par admin'
        );

        return back()->with('success', 'Caisse fermée de force avec succès.');
    }

    /**
     * Export PDF — liste des caisses avec filtres actifs
     */
    public function exportPdf(Request $request)
    {
        $this->applyPeriodShortcut($request);

        $query = CashRegister::withoutGlobalScope('shop')->with(['user', 'transactions', 'shop']);

        $shopId = $request->input('shop_id');
        if ($request->filled('shop_id'))   $query->where('shop_id', $shopId);
        if ($request->filled('user_id'))   $query->where('user_id', $request->user_id);
        if ($request->filled('status'))    $query->where('status', $request->status);
        if ($request->filled('date_from')) $query->whereDate('date', '>=', $request->date_from);
        if ($request->filled('date_to'))   $query->whereDate('date', '<=', $request->date_to);

        $cashRegisters = $query->orderBy('date', 'desc')->orderBy('created_at', 'desc')->get();

        $shop     = $shopId ? Shop::find($shopId) : null;
        $dateFrom = $request->date_from;
        $dateTo   = $request->date_to;

        // Agrégats pour les KPIs
        $closed         = $cashRegisters->where('status', 'closed');
        $totalIncome    = $cashRegisters->sum(fn($cr) => $cr->total_income);
        $totalExpense   = $cashRegisters->sum(fn($cr) => $cr->total_expense);
        $totalDiff      = $closed->sum('difference');
        $totalPositive  = $closed->where('difference', '>', 0)->sum('difference');
        $totalNegative  = $closed->where('difference', '<', 0)->sum('difference');

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.cash-registers.pdf', compact(
            'cashRegisters', 'shop', 'dateFrom', 'dateTo',
            'totalIncome', 'totalExpense', 'totalDiff', 'totalPositive', 'totalNegative'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('caisses_' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export PDF — détail d'une caisse avec toutes ses transactions
     */
    public function showPdf(CashRegister $cashRegister)
    {
        $cashRegister->load(['user', 'transactions', 'shop']);

        $transactions = $cashRegister->transactions->sortBy('created_at');

        // Agrégats par catégorie
        $byCategory = $transactions->groupBy('category')->map(fn($g) => [
            'count'   => $g->count(),
            'income'  => $g->where('type', CashTransaction::TYPE_INCOME)->sum('amount'),
            'expense' => $g->where('type', CashTransaction::TYPE_EXPENSE)->sum('amount'),
        ]);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.cash-registers.show-pdf', compact(
            'cashRegister', 'transactions', 'byCategory'
        ))->setPaper('a4', 'portrait');

        $filename = 'caisse_' . $cashRegister->date->format('Y-m-d') . '_' . \Illuminate\Support\Str::slug($cashRegister->user?->name ?? 'caissiere') . '.pdf';

        return $pdf->download($filename);
    }

    /**
     * Export CSV des caisses
     */
    public function export(Request $request)
    {
        $this->applyPeriodShortcut($request);

        $query = CashRegister::withoutGlobalScope('shop')->with(['user', 'transactions', 'shop']);

        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->shop_id);
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('date', '<=', $request->date_to);
        }

        $cashRegisters = $query->orderBy('date', 'desc')->get();

        $filename = 'caisses_' . now()->format('Y-m-d_His') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function () use ($cashRegisters) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF));

            Csv::put($file, [
                'Date',
                'Boutique',
                'Caissière',
                'Ouverture',
                'Fermeture',
                'Solde ouverture',
                'Solde attendu',
                'Solde fermeture',
                'Différence',
                'Statut',
                'Nb transactions',
            ], ';');

            foreach ($cashRegisters as $cr) {
                $isOpen = $cr->status === 'open';
                Csv::put($file, [
                    $cr->date->format('d/m/Y'),
                    $cr->shop?->name ?? '-',
                    $cr->user?->name ?? 'N/A',
                    $cr->opened_at?->format('H:i') ?? '-',
                    $cr->closed_at?->format('H:i') ?? '-',
                    // Nombres bruts : « -1 500 » serait du texte dans Excel (ni somme ni tri).
                    round((float) $cr->opening_balance),
                    // Caisse ouverte : solde attendu en cours ; pas encore de comptage ni d'écart.
                    round($isOpen ? $cr->calculated_balance : (float) $cr->expected_balance),
                    $isOpen ? '' : round((float) $cr->closing_balance),
                    $isOpen ? '' : round((float) $cr->difference),
                    $cr->status === 'open' ? 'Ouverte' : 'Fermée',
                    $cr->transactions->count(),
                ], ';');
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}
