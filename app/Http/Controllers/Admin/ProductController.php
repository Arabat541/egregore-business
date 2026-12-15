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

    public function index(Request $request)
    {
        // Admin voit tous les produits, peut filtrer par boutique
        $query = Product::withoutGlobalScope('shop')->with(['category', 'shop', 'supplierPrices.supplier']);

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
                default => null,
            };
        }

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

        $products = $query->latest()->paginate(20);
        $categories = Category::active()->ordered()->get();
        $shops = Shop::active()->orderBy('name')->get();

        return view('admin.products.index', compact('products', 'categories', 'shops'));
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
     * Liste des produits en stock faible
     */
    public function lowStock()
    {
        $products = Product::lowStock()
            ->with(['category', 'shop'])
            ->orderBy('shop_id')
            ->orderBy('quantity_in_stock')
            ->get();

        // Grouper par boutique
        $productsByShop = $products->groupBy(function ($product) {
            return $product->shop ? $product->shop->name : 'Sans boutique';
        });

        return view('admin.products.low-stock', compact('productsByShop'));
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
        $shopId = $request->get('shop_id');
        
        $query = Product::withoutGlobalScope('shop')
            ->with(['category', 'shop'])
            ->orderBy('name');
        
        if ($shopId) {
            $query->where('shop_id', $shopId);
            $shop = Shop::find($shopId);
            $title = 'Liste des Prix - ' . ($shop->name ?? 'Boutique');
            $filename = 'prix-' . ($shop->code ?? 'boutique') . '-' . date('Y-m-d') . '.pdf';
        } else {
            $shop = null;
            $title = 'Liste des Prix - Toutes les Boutiques';
            $filename = 'prix-toutes-boutiques-' . date('Y-m-d') . '.pdf';
        }
        
        $products = $query->get();
        $productsByShop = $products->groupBy('shop_id');
        $shops = Shop::all()->keyBy('id');
        
        $pdf = \PDF::loadView('admin.products.prices-pdf', compact('products', 'productsByShop', 'shops', 'shop', 'title'));
        $pdf->setPaper('a4', 'portrait');
        $pdf->setOption('margin-top', 15);
        $pdf->setOption('margin-bottom', 15);
        $pdf->setOption('margin-left', 10);
        $pdf->setOption('margin-right', 10);
        
        return $pdf->download($filename);
    }
}
