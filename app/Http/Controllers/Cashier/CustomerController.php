<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\SavTicket;
use App\Services\CustomerService;
use Illuminate\Http\Request;

/**
 * Gestion des clients particuliers - Caissière
 */
class CustomerController extends Controller
{
    public function __construct(
        private readonly CustomerService $customerService,
    ) {}

    public function index(Request $request)
    {
        $query = Customer::query();

        if ($request->filled('search')) {
            $query->search($request->search);
        }

        $customers = $query->active()
            ->withCount(['sales', 'repairs'])
            ->withMax('sales', 'created_at')
            ->withMax('repairs', 'created_at')
            ->latest()
            ->paginate(20);

        return view('cashier.customers.index', compact('customers'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'nullable|string|max:100',
            'phone' => ['required', 'string', 'max:20', 'regex:' . CustomerService::PHONE_RULE],
            'email' => 'nullable|email',
            'address' => 'nullable|string',
            'notes' => 'nullable|string',
        ], ['phone.regex' => CustomerService::PHONE_MESSAGE]);

        // La plupart des clients ne donnent que leur prénom : nom vide (colonne non nulle).
        $validated['last_name'] ??= '';

        ['customer' => $customer, 'created' => $created] = $this->customerService->findOrCreate($validated, auth()->user()->shop_id);

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'success' => true,
                'customer' => $customer,
                'message' => $created ? 'Client créé avec succès.' : 'Client déjà enregistré, récupéré avec succès.',
            ]);
        }

        if (!$created) {
            return redirect()->route('cashier.customers.show', $customer)
                ->with('info', 'Un client avec ce numéro de téléphone existe déjà.');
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
        $payments = $this->customerService->buildPaymentHistory($customer->sales, $customer->repairs, $savTickets);
        $stats    = $this->customerService->getStats($customer->sales, $customer->repairs, $savTickets, $payments);

        return view('cashier.customers.show', compact('customer', 'savTickets', 'stats', 'payments'));
    }

    public function update(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'nullable|string|max:100',
            'phone' => [
                'required', 'string', 'max:20', 'regex:' . CustomerService::PHONE_RULE,
                // Unique même écrit autrement (espaces, points, tirets, +225)
                function (string $attribute, mixed $value, \Closure $fail) use ($customer): void {
                    $other = $this->customerService->findByPhone((string) $value);
                    if ($other && $other->id !== $customer->id) {
                        $fail("Ce numéro est déjà celui du client {$other->full_name}.");
                    }
                },
            ],
            'email' => 'nullable|email',
            'address' => 'nullable|string',
            'notes' => 'nullable|string',
        ], ['phone.regex' => CustomerService::PHONE_MESSAGE]);

        $validated['last_name'] ??= '';
        $this->customerService->update($customer, $validated);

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
