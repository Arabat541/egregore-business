<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cashier;

use App\Exceptions\HasHttpStatus;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\StockTransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Gestion des transferts de stock côté caissière.
 * - Consultation + confirmation des transferts entrants
 * - Envoi de pièces (le stock part tout de suite) et demande de pièces à une autre boutique,
 *   que la caissière de cette boutique expédie ou refuse. L'admin ne fait que consulter (et annuler en secours).
 */
class StockTransferController extends Controller
{
    public function __construct(
        private readonly StockTransferService $transferService,
    ) {}

    /**
     * Liste des transferts entrants et sortants pour la boutique de la caissière
     */
    public function index(Request $request)
    {
        $shopId = Auth::user()->shop_id;

        // Transferts entrants
        $inQuery = StockTransfer::with(['fromShop', 'toShop', 'user', 'items'])
            ->where('to_shop_id', $shopId)
            ->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $inQuery->where('status', $request->status);
        } else {
            $inQuery->whereIn('status', ['in_transit', 'received', 'completed']);
        }

        if ($request->filled('date_from')) {
            $inQuery->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $inQuery->whereDate('created_at', '<=', $request->date_to);
        }

        $transfers    = $inQuery->paginate(20)->withQueryString();
        // À traiter : réceptions à confirmer + demandes reçues à expédier ou refuser.
        $pendingCount = StockTransfer::where(fn ($q) => $q->where('to_shop_id', $shopId)->where('status', 'in_transit'))
                            ->orWhere(fn ($q) => $q->where('from_shop_id', $shopId)->where('status', 'pending'))
                            ->count();

        // Transferts sortants (initiés par cette boutique) : paginés à part, mêmes dates que les entrants.
        $outgoingTransfers = StockTransfer::with(['fromShop', 'toShop', 'user', 'items'])
            ->where('from_shop_id', $shopId)
            ->when($request->filled('date_from'), fn($q) => $q->whereDate('created_at', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn($q) => $q->whereDate('created_at', '<=', $request->date_to))
            ->orderBy('created_at', 'desc')
            ->paginate(20, ['*'], 'sortants')
            ->withQueryString();

        // Demandes de pièces faites par cette boutique à une autre (de l'autre boutique vers la sienne).
        $myRequests = StockTransfer::with(['fromShop', 'items'])
            ->where('to_shop_id', $shopId)
            ->whereHas('user', fn ($q) => $q->where('shop_id', $shopId))
            ->orderBy('created_at', 'desc')
            ->paginate(10, ['*'], 'demandes')
            ->withQueryString();

        return view('cashier.stock-transfers.index', compact('transfers', 'pendingCount', 'outgoingTransfers', 'myRequests'));
    }

    /**
     * Formulaire d'initiation d'un transfert sortant
     */
    public function create()
    {
        $shops = Shop::whereIn('id', $this->destinationShopIds())->orderBy('name')->get();

        return view('cashier.stock-transfers.create', compact('shops'));
    }

    /**
     * Boutiques destination possibles : actives, autres que la sienne, et avec au moins
     * une caissière active — sinon personne ne peut confirmer la réception.
     *
     * @return array<int, int>
     */
    private function destinationShopIds(): array
    {
        return Shop::where('is_active', true)
            ->where('id', '!=', Auth::user()->shop_id)
            ->whereHas('users', fn ($q) => $q->where('is_active', true)->role('caissiere'))
            ->pluck('id')
            ->all();
    }

    /**
     * Retourne les produits disponibles de la boutique de la caissière (API JSON)
     */
    public function getMyProducts()
    {
        $products = Product::where('shop_id', Auth::user()->shop_id)
            ->where('quantity_in_stock', '>', 0)
            ->with('category')
            ->orderBy('name')
            ->get()
            ->map(fn($p) => [
                'id'             => $p->id,
                'name'           => $p->name,
                'sku'            => $p->sku,
                'category'       => $p->category->name ?? '-',
                'quantity'       => $p->quantity_in_stock,
            ]);

        return response()->json($products);
    }

    // ── Demander des pièces à une autre boutique ─────────────────────

    /** Boutiques où une caissière peut demander des pièces : actives, autres que la sienne. */
    private function sourceShopIds(): array
    {
        return Shop::where('is_active', true)
            ->where('id', '!=', Auth::user()->shop_id)
            ->pluck('id')
            ->all();
    }

    /** Formulaire « Demander des pièces » : même écran que l'envoi, dans l'autre sens. */
    public function requestCreate()
    {
        $shops = Shop::whereIn('id', $this->sourceShopIds())->orderBy('name')->get();

        return view('cashier.stock-transfers.create', ['shops' => $shops, 'isRequest' => true]);
    }

    /** Pièces en stock d'une autre boutique (JSON), sans prix d'achat. */
    public function shopProducts(Shop $shop)
    {
        abort_unless(in_array($shop->id, $this->sourceShopIds(), true), 404);

        $products = Product::withoutGlobalScope('shop')
            ->where('shop_id', $shop->id)
            ->where('is_active', true)
            ->where('quantity_in_stock', '>', 0)
            ->with('category')
            ->orderBy('name')
            ->get()
            ->map(fn ($p) => [
                'id'       => $p->id,
                'name'     => $p->name,
                'sku'      => $p->sku,
                'category' => $p->category->name ?? '-',
                'quantity' => $p->quantity_in_stock,
            ]);

        return response()->json($products);
    }

    /** Enregistre la demande : un transfert en attente de l'autre boutique vers la sienne. */
    public function requestStore(Request $request, NotificationService $notifications)
    {
        $user   = Auth::user();
        $shopId = $user->shop_id;

        $request->validate([
            'from_shop_id'       => ['required', 'integer', Rule::in($this->sourceShopIds())],
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity'   => 'required|integer|min:1',
            'notes'              => 'nullable|string|max:1000',
        ], [
            'from_shop_id.in' => 'Choisissez une autre boutique active.',
        ]);

        $fromShopId = (int) $request->from_shop_id;
        $quantities = collect($request->items)->groupBy('product_id')->map(fn ($lines) => (int) $lines->sum('quantity'));

        foreach ($quantities as $productId => $quantity) {
            $product = Product::withoutGlobalScope('shop')->where('id', $productId)->where('shop_id', $fromShopId)->first();
            if (! $product) {
                return back()->withInput()->with('error', "Un produit demandé n'appartient pas à la boutique choisie.");
            }
            if ($product->quantity_in_stock < $quantity) {
                return back()->withInput()->with('error', "Stock insuffisant pour {$product->name} dans cette boutique. Disponible : {$product->quantity_in_stock}");
            }
        }

        try {
            $items = $quantities->map(fn ($q, $id) => ['product_id' => (int) $id, 'quantity' => $q])->values()->all();
            $transfer = $this->transferService->create($fromShopId, $shopId, $user->id, $items, $request->notes);

            $fromShop = Shop::find($fromShopId);
            $this->notifyShopCashiers($notifications, $fromShopId, $transfer, 'Demande de pièces',
                "{$user->shop->name} vous demande des pièces ({$transfer->total_items} article(s)). Expédiez ou refusez la demande.");

            return redirect()->route('cashier.stock-transfers.index')
                ->with('success', "Demande de pièces {$transfer->reference} envoyée. {$fromShop->name} va l'expédier ou la refuser.");
        } catch (\Exception $e) {
            return back()->withInput()->with('error', $this->handleException($e, 'Erreur lors de la demande de pièces'));
        }
    }

    /**
     * Enregistrer un transfert sortant initié par la caissière
     */
    public function store(Request $request, NotificationService $notifications)
    {
        $user   = Auth::user();
        $shopId = $user->shop_id;

        $request->validate([
            // La boutique source est celle de la caissière (le formulaire ne l'envoie pas).
            'to_shop_id'             => ['required', 'exists:shops,id', Rule::notIn([$shopId]), Rule::in($this->destinationShopIds())],
            'items'                  => 'required|array|min:1',
            'items.*.product_id'     => 'required|exists:products,id',
            'items.*.quantity'       => 'required|integer|min:1',
            'notes'                  => 'nullable|string|max:1000',
        ], [
            'to_shop_id.not_in' => 'La boutique destination doit être différente de votre boutique.',
            'to_shop_id.in'     => 'Cette boutique n\'a aucune caissière active pour réceptionner le transfert.',
        ]);

        // Un même produit sur deux lignes : on contrôle le stock sur la quantité cumulée.
        $quantities = collect($request->items)->groupBy('product_id')->map(fn ($lines) => $lines->sum('quantity'));

        foreach ($quantities as $productId => $quantity) {
            $product = Product::where('id', $productId)
                ->where('shop_id', $shopId)
                ->first();

            if (!$product) {
                return back()->withInput()->with('error', "Un produit sélectionné n'appartient pas à votre boutique.");
            }

            if ($product->quantity_in_stock < $quantity) {
                return back()->withInput()->with('error', "Stock insuffisant pour {$product->name}. Disponible: {$product->quantity_in_stock}");
            }
        }

        try {
            // Création et expédition ensemble : un stock vendu entre-temps n'y laisse pas de transfert orphelin.
            $transfer = DB::transaction(function () use ($shopId, $request, $user): StockTransfer {
                $transfer = $this->transferService->create($shopId, (int) $request->to_shop_id, $user->id, $request->items, $request->notes);
                $this->transferService->ship($transfer, $user->id);

                return $transfer;
            });

            $toShop = Shop::find($request->to_shop_id);
            $this->notifyShopCashiers($notifications, $toShop->id, $transfer, 'Pièces en route',
                "{$user->shop->name} vous envoie {$transfer->total_items} article(s). Confirmez la réception à leur arrivée.");

            return redirect()->route('cashier.stock-transfers.index')
                ->with('success', "Transfert {$transfer->reference} envoyé à {$toShop->name}. Le stock a quitté votre boutique ; {$toShop->name} doit confirmer la réception.");

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            // Le détail technique va dans le journal, pas à l'écran de la caissière.
            return back()->withInput()->with('error', $this->handleException($e, 'Erreur lors de la création du transfert'));
        }
    }

    /** La boutique qui a les pièces expédie une demande : le stock part, l'autre boutique est prévenue. */
    public function ship(StockTransfer $stockTransfer, NotificationService $notifications)
    {
        abort_unless($stockTransfer->from_shop_id === Auth::user()->shop_id, 403, 'Seule la boutique qui a les pièces peut les expédier.');

        $this->transferService->ship($stockTransfer, Auth::id());

        $this->notifyShopCashiers($notifications, $stockTransfer->to_shop_id, $stockTransfer, 'Pièces en route',
            "{$stockTransfer->fromShop->name} a expédié votre demande {$stockTransfer->reference}. Confirmez la réception à leur arrivée.");

        return redirect()->route('cashier.stock-transfers.show', $stockTransfer)
            ->with('success', "Pièces expédiées. {$stockTransfer->toShop->name} doit maintenant confirmer la réception.");
    }

    /** La boutique qui a les pièces refuse une demande encore en attente (le stock n'a pas bougé). */
    public function refuse(Request $request, StockTransfer $stockTransfer, NotificationService $notifications)
    {
        abort_unless($stockTransfer->from_shop_id === Auth::user()->shop_id, 403, 'Seule la boutique qui a les pièces peut refuser la demande.');

        $request->validate(['reason' => 'required|string|max:500'], ['reason.required' => 'Indiquez pourquoi vous refusez.']);

        // Un transfert déjà parti ne s'annule que par l'admin : sinon on rendrait du stock déjà remis en main.
        if ($stockTransfer->status !== StockTransfer::STATUS_PENDING) {
            return back()->with('error', 'Ce transfert est déjà parti ou terminé : il ne peut plus être refusé.');
        }

        $this->transferService->cancel($stockTransfer, 'Refusé par ' . Auth::user()->name . ' : ' . $request->reason, Auth::id());

        $this->notifyShopCashiers($notifications, $stockTransfer->to_shop_id, $stockTransfer, 'Demande de pièces refusée',
            "{$stockTransfer->fromShop->name} a refusé votre demande {$stockTransfer->reference} : {$request->reason}");

        return redirect()->route('cashier.stock-transfers.show', $stockTransfer)->with('success', 'Demande refusée.');
    }

    private function notifyShopCashiers(NotificationService $notifications, int $shopId, StockTransfer $transfer, string $title, string $message): void
    {
        $cashiers = User::role('caissiere')->where('shop_id', $shopId)->where('is_active', true)->get();
        $notifications->createForUsers($cashiers, Notification::TYPE_STOCK_TRANSFER_REQUESTED, $title, $message,
            route('cashier.stock-transfers.show', $transfer), $transfer);
    }

    /** Transferts entrants et sortants de la boutique en PDF, avec les filtres de l'écran. */
    public function listPdf(Request $request)
    {
        $shopId = Auth::user()->shop_id;

        $transfers = StockTransfer::with(['fromShop', 'toShop', 'user', 'items'])
            ->where(fn ($q) => $q->where('to_shop_id', $shopId)->orWhere('from_shop_id', $shopId))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('created_at', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('created_at', '<=', $request->date_to))
            ->orderBy('created_at', 'desc')
            ->with(['items.product' => fn ($q) => $q->withoutGlobalScope('shop')->withTrashed()])
            ->get();

        $filterLabels = array_values(array_filter([
            'Boutique : ' . (Auth::user()->shop?->name ?? '?'),
            $request->filled('status') ? 'Statut : ' . (new StockTransfer(['status' => $request->status]))->status_label : null,
            $request->filled('date_from') ? 'Du ' . \Carbon\Carbon::parse($request->date_from)->format('d/m/Y') : null,
            $request->filled('date_to') ? 'Au ' . \Carbon\Carbon::parse($request->date_to)->format('d/m/Y') : null,
        ]));

        return \PDF::loadView('stock-transfers.list-pdf', compact('transfers', 'filterLabels', 'shopId'))
            ->setPaper('a4', 'landscape')
            ->download('transferts-' . date('Y-m-d') . '.pdf');
    }

    /** Bon de transfert : seulement pour un transfert qui concerne la boutique. */
    public function slip(StockTransfer $stockTransfer)
    {
        $shopId = Auth::user()->shop_id;
        if ($stockTransfer->to_shop_id !== $shopId && $stockTransfer->from_shop_id !== $shopId) {
            abort(403, 'Ce transfert ne concerne pas votre boutique.');
        }

        return \App\Http\Controllers\Admin\StockTransferController::slipPdf($stockTransfer);
    }

    /**
     * Détail d'un transfert : entrant (avec la réception) ou sortant demandé par la boutique (lecture seule)
     */
    public function show(StockTransfer $stockTransfer)
    {
        $shopId     = Auth::user()->shop_id;
        $isOutgoing = $stockTransfer->from_shop_id === $shopId;

        if ($stockTransfer->to_shop_id !== $shopId && !$isOutgoing) {
            abort(403, 'Ce transfert ne concerne pas votre boutique.');
        }

        $stockTransfer->load([
            'fromShop', 'toShop', 'user', 'sentBy', 'receivedBy',
            'items' => function ($q) {
                $q->with(['product' => function ($pq) {
                    // withTrashed : un produit supprimé depuis garde son nom sur la fiche.
                    $pq->withoutGlobalScope('shop')->withTrashed()->with('category');
                }]);
            },
        ]);

        return view('cashier.stock-transfers.show', compact('stockTransfer', 'isOutgoing'));
    }

    /**
     * Confirmer la réception du transfert côté caissière destination
     */
    public function confirmReception(Request $request, StockTransfer $stockTransfer)
    {
        if ($stockTransfer->to_shop_id !== Auth::user()->shop_id) {
            abort(403, 'Ce transfert ne concerne pas votre boutique.');
        }

        $request->validate([
            'items'                     => 'required|array',
            'items.*.item_id'           => 'required|exists:stock_transfer_items,id',
            'items.*.quantity_received' => 'required|integer|min:0',
            'reception_notes'           => 'nullable|string|max:1000',
        ]);

        try {
            $hasDiscrepancy = $this->transferService->confirmReception(
                $stockTransfer,
                $request->items,
                $request->reception_notes,
                Auth::id(),
            );

            $msg = $hasDiscrepancy
                ? 'Réception confirmée avec écarts. Les stocks ont été ajustés et les écarts sont tracés.'
                : 'Réception confirmée avec succès. Tous les articles correspondent.';

            return redirect()->route('cashier.stock-transfers.show', $stockTransfer)->with('success', $msg);

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            // Le détail technique va dans le journal, pas à l'écran de la caissière.
            return back()->withInput()->with('error', $this->handleException($e, 'Erreur lors de la confirmation de réception'));
        }
    }
}
