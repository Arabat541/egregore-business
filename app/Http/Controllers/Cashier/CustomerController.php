<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CashTransaction;
use App\Models\Customer;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\SavTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Gestion des clients particuliers - Caissière
 */
class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $query = Customer::query();

        if ($request->filled('search')) {
            $query->search($request->search);
        }

        $customers = $query->active()->latest()->paginate(20);

        return view('cashier.customers.index', compact('customers'));
    }

    public function create()
    {
        return view('cashier.customers.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'phone' => 'required|string|max:20',
            'email' => 'nullable|email',
            'address' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        // Les clients sont partagés entre boutiques : si le numéro existe déjà, retourner le client existant
        $existing = Customer::where('phone', $validated['phone'])->first();
        if ($existing) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'customer' => $existing,
                    'message' => 'Client déjà enregistré, récupéré avec succès.',
                ]);
            }
            return redirect()->route('cashier.customers.show', $existing)
                ->with('info', 'Un client avec ce numéro de téléphone existe déjà.');
        }

        $customer = Customer::create($validated);

        ActivityLog::log('create', $customer, null, $customer->toArray(), "Création client: {$customer->full_name}");

        // Si requête AJAX (depuis le formulaire de vente)
        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'customer' => $customer,
                'message' => 'Client créé avec succès.',
            ]);
        }

        return redirect()->route('cashier.customers.index')
            ->with('success', 'Client créé avec succès.');
    }

    public function show(Customer $customer)
    {
        $customer->load([
            'sales'   => fn($q) => $q->latest()->with('items'),
            'repairs' => fn($q) => $q->latest(),
        ]);

        // SAV tickets liés à ce client
        $savTickets = SavTicket::where('customer_id', $customer->id)
            ->latest()
            ->get();

        // Historique des paiements réels (ventes, acomptes/soldes réparation, remboursements SAV)
        $payments = $this->buildPaymentHistory($customer, $savTickets);
        $totalReceived = $payments->where('direction', 'income')->sum('amount')
            - $payments->where('direction', 'expense')->sum('amount');

        // Statistiques agrégées
        $stats = [
            'total_sales'          => $customer->sales->count(),
            'total_sales_amount'   => $customer->sales->where('payment_status', '!=', 'cancelled')->sum('total_amount'),
            'total_repairs'        => $customer->repairs->count(),
            'active_repairs'       => $customer->repairs->whereNotIn('status', ['delivered', 'cancelled'])->count(),
            'total_sav'            => $savTickets->count(),
            'open_sav'             => $savTickets->whereNotIn('status', ['resolved', 'closed'])->count(),
            'last_visit'           => $customer->sales->max('created_at') ?? $customer->repairs->max('created_at'),
            'credit_outstanding'   => $customer->sales->where('payment_status', 'credit')->sum(fn($s) => $s->total_amount - $s->amount_paid),
            'total_received'       => $totalReceived,
        ];

        return view('cashier.customers.show', compact('customer', 'savTickets', 'stats', 'payments'));
    }

    /**
     * Construit l'historique réel des paiements du client à partir des transactions
     * de caisse liées à ses ventes, réparations (acomptes + soldes) et tickets SAV
     * (remboursements) — plus fiable que de re-dériver depuis les montants des ventes,
     * car un même dossier de réparation peut générer plusieurs encaissements distincts.
     */
    private function buildPaymentHistory(Customer $customer, Collection $savTickets): Collection
    {
        $saleIds      = $customer->sales->pluck('id');
        $repairIds    = $customer->repairs->pluck('id');
        $savTicketIds = $savTickets->pluck('id');

        return CashTransaction::with(['transactionable', 'cashRegister.user', 'cashRegister.shop'])
            ->where(function ($q) use ($saleIds, $repairIds, $savTicketIds) {
                $q->where(fn($sq) => $sq->where('transactionable_type', Sale::class)->whereIn('transactionable_id', $saleIds))
                  ->orWhere(fn($sq) => $sq->where('transactionable_type', Repair::class)->whereIn('transactionable_id', $repairIds))
                  ->orWhere(fn($sq) => $sq->where('transactionable_type', SavTicket::class)->whereIn('transactionable_id', $savTicketIds));
            })
            ->orderByDesc('created_at')
            ->get()
            ->map(function (CashTransaction $tx) {
                $reference = match (true) {
                    $tx->transactionable instanceof Sale      => $tx->transactionable->invoice_number,
                    $tx->transactionable instanceof Repair    => $tx->transactionable->repair_number,
                    $tx->transactionable instanceof SavTicket => $tx->transactionable->ticket_number,
                    default => null,
                };

                return [
                    'date'                 => $tx->created_at,
                    'category_label'       => $tx->category_label,
                    'reference'            => $reference,
                    'description'          => $tx->description,
                    'amount'               => (float) $tx->amount,
                    'direction'            => $tx->type, // income|expense
                    'payment_method_label' => $tx->payment_method_label,
                    'cashier'              => $tx->cashRegister?->user?->name,
                    'shop'                 => $tx->cashRegister?->shop?->name,
                ];
            });
    }

    public function edit(Customer $customer)
    {
        return view('cashier.customers.edit', compact('customer'));
    }

    public function update(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'phone' => 'required|string|unique:customers,phone,' . $customer->id,
            'email' => 'nullable|email',
            'address' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $oldValues = $customer->toArray();
        $customer->update($validated);

        ActivityLog::log('update', $customer, $oldValues, $customer->toArray(), "Modification client: {$customer->full_name}");

        return redirect()->route('cashier.customers.show', $customer)
            ->with('success', 'Client mis à jour.');
    }

    /**
     * Recherche AJAX
     */
    public function search(Request $request)
    {
        $search = $request->get('q');

        $customers = Customer::search($search)
            ->active()
            ->take(10)
            ->get(['id', 'first_name', 'last_name', 'phone']);

        return response()->json($customers);
    }
}
