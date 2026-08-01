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
        $query = OnlineOrder::withoutGlobalScope('shop')->with('shop', 'items')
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

        $statusCounts = OnlineOrder::withoutGlobalScope('shop')->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('admin.online-orders.index', compact('orders', 'statusCounts'));
    }

    public function show(OnlineOrder $onlineOrder)
    {
        $onlineOrder->load('items.product', 'shop', 'processedBy');

        return view('admin.online-orders.show', compact('onlineOrder'));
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
        $request->validate([
            'payment_status' => 'required|in:pending,paid,refunded',
        ]);

        $this->onlineOrderService->updatePaymentStatus($onlineOrder, $request->payment_status);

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
