<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\StockTransfer\TransferCannotBeCancelledException;
use App\Http\Controllers\Controller;
use App\Models\StockTransfer;
use App\Models\Shop;
use App\Services\StockTransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StockTransferController extends Controller
{
    public function __construct(
        private readonly StockTransferService $transferService,
    ) {}
    /**
     * Liste des transferts de stock
     */
    /** Filtres de la liste des transferts, partagés par l'écran et le PDF. */
    private function filteredQuery(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $query = StockTransfer::with(['fromShop', 'toShop', 'user', 'items'])
            ->orderBy('created_at', 'desc');
        
        // Filtres
        if ($request->filled('from_shop_id')) {
            $query->where('from_shop_id', $request->from_shop_id);
        }
        
        if ($request->filled('to_shop_id')) {
            $query->where('to_shop_id', $request->to_shop_id);
        }
        
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        
        return $query;
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        $transfers = $query->paginate(20)->withQueryString();
        $shops = Shop::orderBy('name')->get();
        
        return view('admin.stock-transfers.index', compact('transfers', 'shops'));
    }

    /** Liste des transferts en PDF, avec les filtres de l'écran. */
    public function pdf(Request $request)
    {
        $transfers = $this->filteredQuery($request)->with(['items.product' => fn ($q) => $q->withoutGlobalScope('shop')->withTrashed()])->get();
        $shops     = Shop::pluck('name', 'id');

        $filterLabels = array_values(array_filter([
            $request->filled('from_shop_id') ? 'Départ : ' . ($shops[$request->from_shop_id] ?? '?') : null,
            $request->filled('to_shop_id') ? 'Arrivée : ' . ($shops[$request->to_shop_id] ?? '?') : null,
            $request->filled('status') ? 'Statut : ' . (new StockTransfer(['status' => $request->status]))->status_label : null,
            $request->filled('date_from') ? 'Du ' . \Carbon\Carbon::parse($request->date_from)->format('d/m/Y') : null,
            $request->filled('date_to') ? 'Au ' . \Carbon\Carbon::parse($request->date_to)->format('d/m/Y') : null,
        ]));

        return \PDF::loadView('stock-transfers.list-pdf', compact('transfers', 'filterLabels') + ['shopId' => null])
            ->setPaper('a4', 'landscape')
            ->download('transferts-' . date('Y-m-d') . '.pdf');
    }

    /** Bon de transfert à imprimer et faire signer à l'expédition et à la réception. */
    public function slip(StockTransfer $stockTransfer)
    {
        return self::slipPdf($stockTransfer);
    }

    /** Partagé avec la caisse. */
    public static function slipPdf(StockTransfer $stockTransfer): \Symfony\Component\HttpFoundation\Response
    {
        $stockTransfer->load([
            'fromShop', 'toShop', 'user', 'sentBy', 'receivedBy',
            'items.product' => fn ($q) => $q->withoutGlobalScope('shop')->withTrashed(),
        ]);

        return \PDF::loadView('stock-transfers.slip-pdf', ['transfer' => $stockTransfer])
            ->setPaper('a4', 'portrait')
            ->download('bon-transfert-' . $stockTransfer->reference . '.pdf');
    }

    /**
     * Afficher les détails d'un transfert
     */
    public function show(StockTransfer $stockTransfer)
    {
        $stockTransfer->load([
            'fromShop', 
            'toShop', 
            'user', 
            'validatedBy',
            'sentBy',
            'receivedBy',
            // withTrashed : un produit supprimé depuis garde son nom sur la fiche.
            'items.product' => fn ($q) => $q->withTrashed()->with('category'),
        ]);
        
        return view('admin.stock-transfers.show', compact('stockTransfer'));
    }

    /**
     * Annuler un transfert en attente
     */
    public function cancel(Request $request, StockTransfer $stockTransfer)
    {
        if (!in_array($stockTransfer->status, [StockTransfer::STATUS_PENDING, StockTransfer::STATUS_IN_TRANSIT], true)) {
            return back()->with('error', 'Ce transfert ne peut plus être annulé.');
        }

        $request->validate([
            'cancel_reason' => 'required|string|max:500',
        ]);

        $wasInTransit = $stockTransfer->status === StockTransfer::STATUS_IN_TRANSIT;

        try {
            $this->transferService->cancel($stockTransfer, $request->cancel_reason, Auth::id());
        } catch (TransferCannotBeCancelledException $e) {
            // Double clic : le premier envoi a déjà annulé le transfert.
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.stock-transfers.index')
            ->with('success', $wasInTransit
                ? "Transfert {$stockTransfer->reference} annulé. Les articles sont revenus dans le stock de {$stockTransfer->fromShop->name}."
                : 'Transfert annulé avec succès.');
    }
}
