<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\OnlineOrder;
use App\Services\OnlineOrderService;
use Illuminate\Http\Request;

class OnlineOrderController extends Controller
{
    public function __construct(
        private readonly OnlineOrderService $onlineOrderService,
    ) {}

    public function index()
    {
        // Boutique et période : appliquées à la liste et aux compteurs des onglets de statut.
        $scope = OnlineOrder::withoutGlobalScope('shop')
            ->when(request('shop_id'), fn ($q, $shopId) => $q->where('shop_id', (int) $shopId))
            ->when(request('date_from'), fn ($q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when(request('date_to'), fn ($q, $to) => $q->whereDate('created_at', '<=', $to));

        $query = (clone $scope)->with('shop', 'items')
            ->orderByDesc('created_at');

        if (request('status')) {
            $query->where('status', request('status'));
        }

        if (request('search')) {
            $search = request('search');
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhere('customer_name', 'like', "%{$search}%")
                  ->orWhere('customer_phone', 'like', "%{$search}%");
            });
        }

        $orders = $query->paginate(20)->appends(request()->query());

        $statusCounts = (clone $scope)->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $shops = \App\Models\Shop::orderBy('name')->get(['id', 'name']);

        return view('admin.online-orders.index', compact('orders', 'statusCounts', 'shops'));
    }

    public function show(OnlineOrder $onlineOrder)
    {
        $onlineOrder->load('items.product', 'shop', 'processedBy', 'sale');

        // Caisses où l'argent d'une commande payée peut entrer : celles ouvertes dans sa boutique.
        $openRegisters = \App\Models\CashRegister::withoutGlobalScope('shop')
            ->with('user:id,name')
            ->where('shop_id', $onlineOrder->shop_id)
            ->where('status', 'open')
            ->get();

        return view('admin.online-orders.show', compact('onlineOrder', 'openRegisters'));
    }

    public function updateStatus(Request $request, OnlineOrder $onlineOrder)
    {
        $request->validate([
            'status' => 'required|in:pending,confirmed,processing,ready,shipped,delivered,cancelled',
        ]);

        $this->onlineOrderService->updateStatus($onlineOrder, $request->status, auth()->id());

        return back()->with('success', 'Statut mis à jour avec succès.');
    }

    public function updatePayment(Request $request, OnlineOrder $onlineOrder)
    {
        $validated = $request->validate([
            'payment_status'   => 'required|in:pending,paid',
            'cash_register_id' => 'nullable|required_if:payment_status,paid|integer',
        ], [
            'payment_status.in' => 'Une commande non payée n\'a rien à rembourser. Une commande payée se rembourse en annulant sa vente depuis la caisse.',
            'cash_register_id.required_if' => 'Choisissez la caisse dans laquelle l\'argent entre.',
        ]);

        $this->onlineOrderService->updatePaymentStatus(
            $onlineOrder,
            $validated['payment_status'],
            isset($validated['cash_register_id']) ? (int) $validated['cash_register_id'] : null,
            auth()->user()
        );

        return back()->with('success', 'Statut de paiement mis à jour.');
    }

    public function addNote(Request $request, OnlineOrder $onlineOrder)
    {
        $request->validate([
            'admin_notes' => 'required|string|max:1000',
        ]);

        $this->onlineOrderService->addNote($onlineOrder, $request->admin_notes);

        return back()->with('success', 'Note ajoutée.');
    }
}
