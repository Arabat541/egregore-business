<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Support\Csv;
use App\Http\Controllers\Controller;
use App\Models\StockMovement;
use App\Models\Product;
use App\Models\Shop;
use App\Services\ProductService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;

class StockMovementController extends Controller
{
    public function __construct(
        private readonly ProductService $productService,
    ) {}

    /**
     * Filtres du journal, communs à la liste, aux totaux, au CSV et au PDF.
     */
    private function filteredQuery(Request $request)
    {
        $query = StockMovement::query();

        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->shop_id);
        }
        if ($request->filled('product_id')) {
            $query->where('product_id', $request->product_id);
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }
        if ($request->filled('type')) {
            // Les ventes sont enregistrées en « sortie » rattachée à la vente.
            match ($request->type) {
                StockMovement::TYPE_SALE => $query->where(fn($q) => $q->where('type', StockMovement::TYPE_SALE)
                    ->orWhere(fn($q) => $q->where('type', StockMovement::TYPE_EXIT)->where('moveable_type', \App\Models\Sale::class))),
                StockMovement::TYPE_EXIT => $query->where('type', StockMovement::TYPE_EXIT)
                    ->where(fn($q) => $q->whereNull('moveable_type')->orWhere('moveable_type', '!=', \App\Models\Sale::class)),
                default => $query->where('type', $request->type),
            };
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('product', fn($q) => $q->withTrashed()
                ->where(fn($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")));
        }

        return $query;
    }

    /**
     * Afficher le journal des mouvements de stock
     */
    public function index(Request $request)
    {
        $filtered = $this->filteredQuery($request);

        $movements = (clone $filtered)->with(['product.category', 'shop', 'user'])
            ->orderBy('created_at', 'desc')->orderBy('id', 'desc')
            ->paginate(50)->withQueryString();

        $shops = Shop::orderBy('name')->get();
        $movementTypes = StockMovement::FILTER_LABELS;
        // Utilisateurs ayant déjà fait au moins un mouvement.
        $users = \App\Models\User::whereIn('id', StockMovement::withoutGlobalScopes()->whereNotNull('user_id')->select('user_id')->distinct())
            ->orderBy('name')->get(['id', 'name']);

        // Totaux : mêmes filtres que la liste
        $stats = [
            'total_in'        => (clone $filtered)->where('quantity', '>', 0)->sum('quantity'),
            'total_out'       => (clone $filtered)->where('quantity', '<', 0)->sum('quantity'),
            'total_movements' => (clone $filtered)->count(),
        ];

        return view('admin.stock-movements.index', compact('movements', 'shops', 'movementTypes', 'stats', 'users'));
    }
    /**
     * Afficher les détails d'un mouvement
     */
    public function show(StockMovement $stockMovement)
    {
        $stockMovement->load(['product.category', 'shop', 'user']);
        
        // Récupérer les mouvements avant/après pour le contexte
        $previousMovements = StockMovement::where('product_id', $stockMovement->product_id)
            ->where('shop_id', $stockMovement->shop_id)
            ->where('created_at', '<', $stockMovement->created_at)
            ->orderBy('created_at', 'desc')
            ->take(5)
            ->get();
            
        $nextMovements = StockMovement::where('product_id', $stockMovement->product_id)
            ->where('shop_id', $stockMovement->shop_id)
            ->where('created_at', '>', $stockMovement->created_at)
            ->orderBy('created_at', 'asc')
            ->take(5)
            ->get();
        
        return view('admin.stock-movements.show', compact(
            'stockMovement',
            'previousMovements',
            'nextMovements'
        ));
    }

    /**
     * Afficher l'historique d'un produit spécifique
     */
    public function productHistory(Request $request, Product $product)
    {
        $query = StockMovement::where('product_id', $product->id)
            ->with(['shop', 'user'])
            ->orderBy('created_at', 'desc');
        
        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->shop_id);
        }
        
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        
        $movements = $query->paginate(50)->withQueryString();
        $shops = Shop::orderBy('name')->get();
        
        return view('admin.stock-movements.product-history', compact(
            'product',
            'movements',
            'shops'
        ));
    }

    /**
     * Formulaire de correction manuelle de stock
     */
    public function createAdjustment()
    {
        $shops = Shop::orderBy('name')->get();
        $products = Product::with('category')->orderBy('name')->get();

        $productsData = $products->map(fn($p) => [
            'id'       => $p->id,
            'name'     => $p->name,
            'category' => $p->category?->name ?? '-',
            'stock'    => (int) $p->quantity_in_stock,
            'shop_id'  => $p->shop_id,
        ])->values();

        return view('admin.stock-movements.adjustment', compact('shops', 'products', 'productsData'));
    }

    /**
     * Enregistrer une correction manuelle de stock
     */
    public function storeAdjustment(Request $request)
    {
        $request->validate([
            'shop_id' => 'required|exists:shops,id',
            'product_id' => 'required|exists:products,id',
            'adjustment_type' => 'required|in:add,remove,set',
            // « Définir à » accepte 0 (produit épuisé) ; ajouter ou retirer demande au moins 1
            'quantity' => ['required', 'integer', $request->adjustment_type === 'set' ? 'min:0' : 'min:1'],
            'reason' => 'required|string|max:500',
        ]);

        $product = Product::findOrFail($request->product_id);

        // Le stock appartient à la boutique du produit : le mouvement aussi
        if ((int) $product->shop_id !== (int) $request->shop_id) {
            return back()->withInput()->withErrors(['product_id' => 'Ce produit n\'appartient pas à la boutique choisie.']);
        }

        $this->productService->adjustStock(
            $product,
            (int) $request->shop_id,
            $request->adjustment_type,
            (int) $request->quantity,
            $request->reason,
            Auth::user()
        );

        return redirect()->route('admin.stock-movements.index')
            ->with('success', 'Ajustement de stock enregistré avec succès.');
    }

    /**
     * Export CSV des mouvements (mêmes filtres que la liste)
     */
    public function export(Request $request)
    {
        $query = $this->filteredQuery($request)->with(['product', 'shop', 'user'])
            ->orderBy('created_at', 'desc')->orderBy('id', 'desc');

        $filename = 'mouvements-stock-' . date('Y-m-d-His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $callback = function () use ($query) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8 pour Excel

            Csv::put($file, ['Date/Heure', 'Boutique', 'Produit', 'SKU', 'Type', 'Quantité', 'Stock avant', 'Stock après', 'Référence', 'Utilisateur', 'Notes'], ';');

            $query->chunk(500, function ($movements) use ($file) {
                foreach ($movements as $movement) {
                    Csv::put($file, [
                        $movement->created_at->format('d/m/Y H:i:s'),
                        $movement->shop->name ?? '-',
                        ($movement->product->name ?? '-') . ($movement->product?->trashed() ? ' (supprimé)' : ''),
                        $movement->product->sku ?? '-',
                        $movement->type_label,
                        $movement->quantity,
                        $movement->quantity_before,
                        $movement->quantity_after,
                        $movement->reference ?? '-',
                        $movement->user->name ?? '-',
                        $movement->reason ?? '-',
                    ], ';');
                }
            });

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Données du PDF : mêmes filtres que la liste, limité aux plus récents.
     *
     * @return array<string, mixed>
     */
    public function pdfData(Request $request, int $limit = 500): array
    {
        $filtered  = $this->filteredQuery($request);
        $total     = (clone $filtered)->count();
        $movements = (clone $filtered)->with(['product', 'shop', 'user'])
            ->orderBy('created_at', 'desc')->orderBy('id', 'desc')
            ->limit($limit)->get();

        return [
            'movements' => $movements,
            'total'     => $total,
            'shop'      => $request->filled('shop_id') ? Shop::find($request->shop_id) : null,
            'dateFrom'  => $request->date_from,
            'dateTo'    => $request->date_to,
            'typeLabel' => $request->filled('type') ? (StockMovement::FILTER_LABELS[$request->type] ?? $request->type) : null,
            'userName'  => $request->filled('user_id') ? (\App\Models\User::find($request->integer('user_id'))->name ?? '?') : null,
            'totalIn'   => (clone $filtered)->where('quantity', '>', 0)->sum('quantity'),
            'totalOut'  => (clone $filtered)->where('quantity', '<', 0)->sum('quantity'),
        ];
    }

    /**
     * Export PDF du journal des mouvements de stock
     */
    public function exportPdf(Request $request)
    {
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.stock-movements.pdf', $this->pdfData($request))
            ->setPaper('a4', 'landscape');

        return $pdf->download('mouvements_stock_' . date('Y-m-d') . '.pdf');
    }
}
