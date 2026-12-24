<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Services\ProductService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Gestion des produits et du stock - Admin uniquement
 * L'admin gère le stock par boutique
 */
class ProductController extends Controller
{
    public function __construct(
        private readonly ProductService $productService,
    ) {}

    /** Tris proposés, colonnes de l'ORDER BY. */
    private const SORTS = [
        'name'       => ['Nom', 'name', 'asc'],
        'stock_asc'  => ['Stock croissant', 'quantity_in_stock', 'asc'],
        'stock_desc' => ['Stock décroissant', 'quantity_in_stock', 'desc'],
        'price_asc'  => ['Prix de vente croissant', 'normal_price', 'asc'],
        'price_desc' => ['Prix de vente décroissant', 'normal_price', 'desc'],
        'recent'     => ['Plus récents', 'created_at', 'desc'],
    ];

    private const STOCK_LABELS = [
        'in_stock' => 'en stock', 'low' => 'faible', 'low_stock' => 'faible', 'out' => 'rupture',
        'out_of_stock' => 'rupture', 'to_order' => 'faible ou rupture',
    ];

    private const PRICE_CHECKS = [
        'no_purchase'  => "Sans prix d'achat",
        'no_reseller'  => 'Sans prix réparateur',
        'no_wholesale' => 'Sans prix de gros ou demi-gros',
        'loss'         => "Prix de vente sous le prix d'achat",
    ];

    private const ACTIVITIES = [
        'active_30' => 'Sortis depuis 30 jours',
        'idle_30'   => 'Aucune sortie depuis 30 jours',
        'idle_90'   => 'Aucune sortie depuis 90 jours',
        'idle_180'  => 'Aucune sortie depuis 180 jours',
        'never'     => 'Jamais sortis',
    ];

    /**
     * Filtres de la liste des produits, partagés par l'écran et les PDF.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Product>
     */
    private function filteredQuery(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        // Admin voit tous les produits, peut filtrer par boutique
        $query = Product::withoutGlobalScope('shop');

        if ($request->filled('search')) {
            $query->search($request->search);
        }

        if ($request->filled('category')) {
            $query->where('category_id', $request->category);
        }

        if ($request->filled('type')) {
            $query->byType($request->type);
        }

        // Filtre par boutique pour l'admin
        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->shop_id);
        }

        if ($request->filled('stock_status')) {
            match ($request->stock_status) {
                // « Stock faible » : il en reste, mais sous le seuil. Les ruptures ont leur propre filtre.
                'low', 'low_stock' => $query->lowStock()->where('quantity_in_stock', '>', 0),
                'out' => $query->outOfStock(),
                'out_of_stock' => $query->outOfStock(),
                'in_stock' => $query->inStock(),
                'to_order' => $query->lowStock(),
                default => null,
            };
        }

        if ($request->filled('brand')) {
            $query->where('brand', $request->brand);
        }

        match ($request->input('status')) {
            'active'   => $query->where('is_active', true),
            'inactive' => $query->where('is_active', false),
            default    => null,
        };

        if (is_numeric($request->input('price_min'))) {
            $query->where('normal_price', '>=', (float) $request->input('price_min'));
        }
        if (is_numeric($request->input('price_max'))) {
            $query->where('normal_price', '<=', (float) $request->input('price_max'));
        }

        // Prix à compléter ou à corriger : un prix à 0 compte comme absent.
        $missing = fn (string $column) => fn ($q) => $q->whereNull($column)->orWhere($column, '<=', 0);
        match ($request->input('price_check')) {
            'no_purchase'  => $query->where($missing('purchase_price')),
            'no_reseller'  => $query->where($missing('reseller_price')),
            'no_wholesale' => $query->where(fn ($q) => $q->where($missing('wholesale_price'))->orWhere($missing('semi_wholesale_price'))),
            'loss'         => $query->whereColumn('normal_price', '<', 'purchase_price'),
            default        => null,
        };

        $this->filterActivity($query, (string) $request->input('activity'));

        // Filtre par fournisseur
        if ($request->filled('supplier_id')) {
            if ($request->supplier_id === 'none') {
                // Produits sans fournisseur associé
                $query->whereDoesntHave('supplierPrices');
            } else {
                // Produits de ce fournisseur
                $query->whereHas('supplierPrices', function ($q) use ($request) {
                    $q->where('supplier_id', $request->supplier_id);
                });
            }
        }

        return $query;
    }

    /**
     * Sortie = vente ou pièce posée en réparation, hors ventes et réparations annulées.
     *
     * @param \Illuminate\Database\Eloquent\Builder<Product> $query
     */
    private function filterActivity(\Illuminate\Database\Eloquent\Builder $query, string $activity): void
    {
        if (!isset(self::ACTIVITIES[$activity])) {
            return;
        }

        $days  = (int) preg_replace('/\D/', '', $activity);
        $since = $days > 0 ? now()->subDays($days) : null;
        $sold  = fn ($q) => $q->whereHas('sale', fn ($s) => $s->where('payment_status', '!=', 'cancelled')
            ->when($since, fn ($x) => $x->where('created_at', '>=', $since)));
        $used  = fn ($q) => $q->when($since, fn ($x) => $x->where('created_at', '>=', $since))
            ->whereHas('repair', fn ($r) => $r->where('status', '!=', \App\Models\Repair::STATUS_CANCELLED));

        if ($activity === 'active_30') {
            $query->where(fn ($q) => $q->whereHas('saleItems', $sold)->orWhereHas('repairParts', $used));

            return;
        }

        $query->whereDoesntHave('saleItems', $sold)->whereDoesntHave('repairParts', $used)
            // Un produit créé après cette date n'a pas encore eu le temps de sortir.
            ->when($since, fn ($q) => $q->where('created_at', '<', $since));
    }

    /**
     * Filtres en cours (hors boutique), écrits en clair dans les PDF.
     *
     * @return list<string>
     */
    private function filterLabels(Request $request): array
    {
        $supplierId = $request->input('supplier_id');
        $price      = fn (string $key) => is_numeric($request->input($key)) ? number_format((float) $request->input($key), 0, ',', ' ') : null;
        $min        = $price('price_min');
        $max        = $price('price_max');
        $stock      = self::STOCK_LABELS[(string) $request->input('stock_status')] ?? null;

        return array_values(array_filter([
            $request->filled('search') ? 'Recherche : « ' . $request->input('search') . ' »' : null,
            $request->filled('category') ? 'Catégorie : ' . (Category::find($request->input('category'))?->name ?? '?') : null,
            $request->filled('type') ? 'Type : ' . $request->input('type') : null,
            $request->filled('brand') ? 'Marque : ' . $request->input('brand') : null,
            $stock ? 'Stock : ' . $stock : null,
            $supplierId === 'none' ? 'Sans fournisseur'
                : ($supplierId ? 'Fournisseur : ' . (\App\Models\Supplier::withoutGlobalScopes()->find((int) $supplierId)?->name ?? '?') : null),
            ['active' => 'Produits actifs', 'inactive' => 'Produits inactifs'][(string) $request->input('status')] ?? null,
            match (true) {
                $min !== null && $max !== null => "Prix de vente : de {$min} à {$max} F",
                $min !== null                  => "Prix de vente : à partir de {$min} F",
                $max !== null                  => "Prix de vente : jusqu'à {$max} F",
                default                        => null,
            },
            self::PRICE_CHECKS[(string) $request->input('price_check')] ?? null,
            self::ACTIVITIES[(string) $request->input('activity')] ?? null,
        ]));
    }

    /** @param \Illuminate\Database\Eloquent\Builder<Product> $query */
    private function applySort(\Illuminate\Database\Eloquent\Builder $query, Request $request, string $default): void
    {
        [, $column, $direction] = self::SORTS[(string) $request->input('sort')] ?? self::SORTS[$default];
        $query->orderBy($column, $direction)->orderBy('id', $direction);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request)->with(['category', 'shop', 'supplierPrices.supplier']);

        $this->applySort($query, $request, 'recent');
        $products = $query->paginate(20);
        $categories = Category::active()->ordered()->get();
        $shops = Shop::active()->orderBy('name')->get();

        $brands = Product::withoutGlobalScope('shop')->whereNotNull('brand')->where('brand', '!=', '')
            ->distinct()->orderBy('brand')->pluck('brand');

        return view('admin.products.index', compact('products', 'categories', 'shops', 'brands') + [
            'priceChecks' => self::PRICE_CHECKS,
            'activities'  => self::ACTIVITIES,
            'sorts'       => array_map(fn (array $sort) => $sort[0], self::SORTS),
        ]);
    }

    public function create()
    {
        $categories = Category::active()->ordered()->get();
        $shops = Shop::active()->orderBy('name')->get();
        return view('admin.products.form', compact('categories', 'shops'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|unique:products,sku,NULL,id,shop_id,' . $request->shop_id,
            'category_id' => 'required|exists:categories,id',
            'shop_id' => 'required|exists:shops,id',
            'description' => 'nullable|string',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'purchase_price' => 'required|numeric|min:0',
            'normal_price' => 'required|numeric|min:0',
            'reseller_price' => 'nullable|numeric|min:0',
            'semi_wholesale_price' => 'nullable|numeric|min:0',
            'wholesale_price' => 'nullable|numeric|min:0',
            'quantity_in_stock' => 'required|integer|min:0',
            'stock_alert_threshold' => 'required|integer|min:0',
            'brand' => 'nullable|string|max:100',
            'model' => 'nullable|string|max:100',
            'is_active' => 'boolean',
            'char_keys' => 'nullable|array',
            'char_keys.*' => 'nullable|string|max:100',
            'char_values' => 'nullable|array',
            'char_values.*' => 'nullable|string|max:255',
            // Fournisseur optionnel
            'supplier_id' => 'nullable|exists:suppliers,id',
            'supplier_price' => 'nullable|numeric|min:0',
            'supplier_lead_time' => 'nullable|integer|min:0',
        ]);

        // Case décochée = rien d'envoyé : sans cette ligne, le produit resterait actif.
        $validated['is_active'] = $request->boolean('is_active');
        $product = $this->productService->create($validated, $request->file('image'), Auth::user());

        return redirect()->route('admin.products.index')
            ->with('success', 'Produit créé avec succès.');
    }

    public function show(Product $product)
    {
        $product->load(['category', 'shop', 'stockMovements' => function ($q) {
            $q->with('user')->latest()->take(20);
        }]);

        return view('admin.products.show', compact('product'));
    }

    public function edit(Product $product)
    {
        $categories = Category::active()->ordered()->get();
        $shops = Shop::active()->orderBy('name')->get();
        return view('admin.products.form', compact('product', 'categories', 'shops'));
    }

    public function update(Request $request, Product $product)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|unique:products,sku,' . $product->id . ',id,shop_id,' . $product->shop_id,
            'category_id' => 'required|exists:categories,id',
            // Pas de shop_id : changer la boutique déplacerait tout le stock sans
            // aucun mouvement. Pour déplacer des pièces : transfert de stock.
            'description' => 'nullable|string',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'purchase_price' => 'required|numeric|min:0',
            'normal_price' => 'required|numeric|min:0',
            'reseller_price' => 'nullable|numeric|min:0',
            'semi_wholesale_price' => 'nullable|numeric|min:0',
            'wholesale_price'      => 'nullable|numeric|min:0',
            'qty_semi_wholesale_min' => 'nullable|integer|min:1|max:9999',
            'qty_wholesale_min'      => 'nullable|integer|min:1|max:9999',
            'stock_alert_threshold' => 'required|integer|min:0',
            'brand' => 'nullable|string|max:100',
            'model' => 'nullable|string|max:100',
            'is_active' => 'boolean',
            'char_keys' => 'nullable|array',
            'char_keys.*' => 'nullable|string|max:100',
            'char_values' => 'nullable|array',
            'char_values.*' => 'nullable|string|max:255',
        ]);

        // Case décochée = rien d'envoyé : sans cette ligne, le produit ne passerait jamais inactif.
        $validated['is_active'] = $request->boolean('is_active');
        $this->productService->update($product, $validated, $request->file('image'));

        return redirect()->route('admin.products.index')
            ->with('success', 'Produit mis à jour avec succès.');
    }

    public function destroy(Product $product)
    {
        $this->productService->delete($product);

        return redirect()->route('admin.products.index')
            ->with('success', 'Produit supprimé avec succès.');
    }

    /**
     * Formulaire de réapprovisionnement
     */
    public function stockEntry(Product $product)
    {
        return view('admin.products.stock-entry', compact('product'));
    }

    /**
     * Enregistrer une entrée de stock
     */
    public function storeStockEntry(Request $request, Product $product)
    {
        $validated = $request->validate([
            'quantity' => 'required|integer|min:1',
            'unit_price' => 'nullable|numeric|min:0',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'reference' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);

        $this->productService->addStockEntry($product, $validated, Auth::user());

        return redirect()->route('admin.products.show', $product)
            ->with('success', "Stock mis à jour: +{$validated['quantity']} unités.");
    }

    /**
     * Produits en alerte de stock, avec les filtres boutique, catégorie et niveau (écran et PDF).
     *
     * @return \Illuminate\Database\Eloquent\Builder<Product>
     */
    private function lowStockQuery(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        return Product::lowStock()
            ->when($request->filled('shop_id'), fn($q) => $q->where('shop_id', $request->get('shop_id')))
            ->when($request->filled('category'), fn($q) => $q->where('category_id', $request->get('category')))
            ->when($request->get('level') === 'out', fn($q) => $q->where('quantity_in_stock', '<=', 0))
            ->when($request->get('level') === 'low', fn($q) => $q->where('quantity_in_stock', '>', 0))
            ->with(['category', 'shop'])
            ->orderBy('shop_id')
            ->orderBy('quantity_in_stock')
            ->orderBy('name');
    }

    public function lowStock(Request $request)
    {
        $products = $this->lowStockQuery($request)->get();

        // Grouper par boutique
        $productsByShop = $products->groupBy(function ($product) {
            return $product->shop ? $product->shop->name : 'Sans boutique';
        });
        $shops      = Shop::active()->orderBy('name')->get();
        $categories = Category::active()->ordered()->get();

        return view('admin.products.low-stock', compact('productsByShop', 'shops', 'categories'));
    }

    /** Liste à commander : mêmes filtres que l'écran « Stock faible ». */
    public function lowStockPdf(Request $request)
    {
        $products = $this->lowStockQuery($request)->get();
        $productsByShop = $products->groupBy(fn($p) => $p->shop?->name ?? 'Sans boutique');

        $filterLabels = array_values(array_filter([
            $request->filled('shop_id') ? 'Boutique : ' . (Shop::find($request->get('shop_id'))?->name ?? '?') : 'Toutes boutiques',
            $request->filled('category') ? 'Catégorie : ' . (Category::find($request->get('category'))?->name ?? '?') : null,
            match ($request->get('level')) {
                'out'   => 'Ruptures seulement',
                'low'   => 'Stock faible seulement (hors ruptures)',
                default => null,
            },
        ]));

        return \PDF::loadView('admin.products.low-stock-pdf', compact('products', 'productsByShop', 'filterLabels'))
            ->setPaper('a4', 'portrait')
            ->download('liste-a-commander-' . date('Y-m-d') . '.pdf');
    }

    /**
     * Recherche par nom ou SKU (AJAX)
     */
    public function findBySearch(Request $request)
    {
        $search = $request->input('search', $request->input('q'));
        
        $products = Product::search($search)
            ->active()
            ->take(10)
            ->get();

        if ($products->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Produit non trouvé'], 404);
        }

        // Si un seul résultat, retourner le produit directement
        if ($products->count() === 1) {
            return response()->json([
                'success' => true,
                'product' => $products->first()->load('category'),
            ]);
        }

        return response()->json([
            'success' => true,
            'products' => $products->load('category'),
        ]);
    }

    /**
     * Mettre à jour les prix du produit
     * Note: Fonctionnalité simplifiée - met à jour les prix principaux du produit
     */
    public function updateShopPrices(Request $request, Product $product)
    {
        $validated = $request->validate([
            'normal_price' => 'required|numeric|min:0',
            'semi_wholesale_price' => 'nullable|numeric|min:0',
            'wholesale_price' => 'nullable|numeric|min:0',
        ]);

        $product->update([
            'normal_price' => $validated['normal_price'],
            'semi_wholesale_price' => $validated['semi_wholesale_price'] ?? null,
            'wholesale_price' => $validated['wholesale_price'] ?? null,
        ]);

        ActivityLog::log('update', $product, null, [
            'action' => 'prices_updated',
        ], "Prix mis à jour pour {$product->name}");

        return redirect()->route('admin.products.show', $product)
            ->with('success', 'Prix mis à jour avec succès.');
    }

    /**
     * Exporter la liste des prix de vente en PDF
     */
    public function exportPricesPdf(Request $request)
    {
        // Mêmes filtres que la liste des produits
        $query = $this->filteredQuery($request)->with(['category', 'shop'])->orderBy('name');
        $shopId = $request->get('shop_id');

        if ($shopId) {
            $shop = Shop::find($shopId);
            $title = 'Liste des Prix - ' . ($shop->name ?? 'Boutique');
            $filename = 'prix-' . ($shop->code ?? 'boutique') . '-' . date('Y-m-d') . '.pdf';
        } else {
            $shop = null;
            $title = 'Liste des Prix - Toutes les Boutiques';
            $filename = 'prix-toutes-boutiques-' . date('Y-m-d') . '.pdf';
        }

        $filterLabels = $this->filterLabels($request);

        $products = $query->get();
        $productsByShop = $products->groupBy('shop_id');
        $shops = Shop::all()->keyBy('id');
        
        $pdf = \PDF::loadView('admin.products.prices-pdf', compact('products', 'productsByShop', 'shops', 'shop', 'title', 'filterLabels'));
        $pdf->setPaper('a4', 'portrait');
        $pdf->setOption('margin-top', 15);
        $pdf->setOption('margin-bottom', 15);
        $pdf->setOption('margin-left', 10);
        $pdf->setOption('margin-right', 10);
        
        return $pdf->download($filename);
    }

    /** Catalogue complet : tous les prix, le stock et sa valeur, avec les filtres de la liste. */
    public function cataloguePdf(Request $request)
    {
        $query = $this->filteredQuery($request)->with(['category', 'shop', 'supplierPrices.supplier']);
        $this->applySort($query, $request, 'name');
        $products = $query->get();

        $shop         = $request->filled('shop_id') ? Shop::find($request->input('shop_id')) : null;
        $filterLabels = array_merge([$shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques'], $this->filterLabels($request));
        if (isset(self::SORTS[(string) $request->input('sort')])) {
            $filterLabels[] = 'Tri : ' . mb_strtolower(self::SORTS[$request->input('sort')][0]);
        }

        $totals = [
            'pieces'   => (int) $products->sum('quantity_in_stock'),
            'purchase' => (float) $products->sum(fn (Product $p) => $p->quantity_in_stock * (float) $p->purchase_price),
            'selling'  => (float) $products->sum(fn (Product $p) => $p->quantity_in_stock * (float) $p->normal_price),
            'out'      => $products->where('quantity_in_stock', '<=', 0)->count(),
            'low'      => $products->filter(fn (Product $p) => $p->is_low_stock && $p->quantity_in_stock > 0)->count(),
        ];

        return \PDF::loadView('admin.products.catalogue-pdf', compact('products', 'shop', 'filterLabels', 'totals'))
            ->setPaper('a4', 'landscape')
            ->download('produits-' . ($shop->code ?? 'toutes-boutiques') . '-' . date('Y-m-d') . '.pdf');
    }
}
