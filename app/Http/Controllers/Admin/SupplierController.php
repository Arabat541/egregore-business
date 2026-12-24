<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\HasHttpStatus;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderItem;
use App\Models\SupplierProductPrice;
use App\Services\SupplierOrderService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Gestion des fournisseurs et commandes
 */
class SupplierController extends Controller
{
    public function __construct(
        private readonly SupplierOrderService $supplierOrderService,
    ) {}

    /**
     * Liste des fournisseurs
     */
    public function index(Request $request)
    {
        $query = Supplier::withoutGlobalScope('shop');

        if ($request->filled('shop_id')) {
            $query->where(fn($q) => $q->where('shop_id', $request->shop_id)->orWhereNull('shop_id'));
        }

        if ($request->filled('status')) {
            $query->where('is_active', $request->status === 'active');
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('company_name', 'like', "%{$search}%")
                  ->orWhere('contact_name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('city', 'like', "%{$search}%");
            });
        }

        $suppliers = $query->with('shop')
            ->withCount(['orders', 'productPrices', 'priceHistory'])
            ->withSum(['orders as received_total' => fn($q) => $q->where('status', 'received')], 'total_amount')
            ->orderBy('company_name')
            ->paginate(20)
            ->withQueryString();

        $shops = Shop::orderBy('name')->get();

        return view('admin.suppliers.index', compact('suppliers', 'shops'));
    }

    /**
     * Formulaire de création
     */
    public function create()
    {
        $categories = Category::orderBy('name')->pluck('name', 'id');
        $shops = Shop::orderBy('name')->get();

        return view('admin.suppliers.create', compact('categories', 'shops'));
    }

    /**
     * Enregistrer un fournisseur
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'company_name'     => 'required|string|max:255',
            'contact_name'     => 'nullable|string|max:255',
            'email'            => 'nullable|email|max:255',
            'phone'            => 'required|string|max:20',
            'phone_secondary'  => 'nullable|string|max:20',
            'whatsapp'         => 'nullable|string|max:20',
            'address'          => 'nullable|string',
            'city'             => 'nullable|string|max:100',
            'country'          => 'nullable|string|max:100',
            'notes'            => 'nullable|string',
            'categories'       => 'nullable|array',
            'shop_id'          => 'nullable|exists:shops,id',
        ]);

        $validated['is_active'] = true;
        Supplier::create($validated);

        return redirect()->route('admin.suppliers.index')
            ->with('success', 'Fournisseur créé avec succès.');
    }

    /**
     * Afficher un fournisseur
     */
    public function show(Supplier $supplier)
    {
        // 10 dernières factures, dans le même ordre que la liste des factures
        $recentOrders = $supplier->orders()
            ->with('shop')
            ->withCount('items')
            ->latest('order_date')->latest('id')
            ->take(10)
            ->get();

        // Statistiques sur toutes les factures du fournisseur (la liste ci-dessous n'en montre que 10)
        $orderStats = $supplier->orders()->toBase()->selectRaw("
            COUNT(*) AS total,
            SUM(CASE WHEN status = 'received' THEN 1 ELSE 0 END) AS received,
            SUM(CASE WHEN status IN ('draft', 'sent', 'confirmed') THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN status = 'received' THEN total_amount ELSE 0 END) AS received_amount,
            MAX(order_date) AS last_order_date
        ")->first();

        // Produits fournis : les produits supprimés ne sont ni affichés ni comptés
        $productPrices = $supplier->productPrices()
            ->whereHas('product', fn($q) => $q->withoutGlobalScope('shop'))
            ->with(['product' => fn($q) => $q->withoutGlobalScope('shop')->with('category')])
            ->orderByDesc('updated_at')
            ->get();

        // Produits pouvant être associés (toutes boutiques), avec leur boutique pour les distinguer
        $availableProducts = Product::withoutGlobalScope('shop')
            ->whereNotIn('id', $supplier->productPrices()->pluck('product_id'))
            ->where('is_active', true)
            ->with(['category', 'shop'])
            ->orderBy('name')
            ->get();

        return view('admin.suppliers.show', compact('supplier', 'orderStats', 'recentOrders', 'productPrices', 'availableProducts'));
    }

    /**
     * Formulaire d'édition
     */
    public function edit(Supplier $supplier)
    {
        $categories = Category::orderBy('name')->pluck('name', 'id');
        $shops = Shop::orderBy('name')->get();

        return view('admin.suppliers.edit', compact('supplier', 'categories', 'shops'));
    }

    /**
     * Mettre à jour un fournisseur
     */
    public function update(Request $request, Supplier $supplier)
    {
        $validated = $request->validate([
            'company_name'    => 'required|string|max:255',
            'contact_name'    => 'nullable|string|max:255',
            'email'           => 'nullable|email|max:255',
            'phone'           => 'required|string|max:20',
            'phone_secondary' => 'nullable|string|max:20',
            'whatsapp'        => 'nullable|string|max:20',
            'address'         => 'nullable|string',
            'city'            => 'nullable|string|max:100',
            'country'         => 'nullable|string|max:100',
            'notes'           => 'nullable|string',
            'categories'      => 'nullable|array',
            'shop_id'         => 'nullable|exists:shops,id',
            'is_active'       => 'boolean',
        ]);

        $validated['is_active'] = $request->has('is_active');
        $supplier->update($validated);

        return redirect()->route('admin.suppliers.index')
            ->with('success', 'Fournisseur mis à jour avec succès.');
    }

    /**
     * Supprimer un fournisseur
     */
    public function destroy(Supplier $supplier)
    {
        // Un fournisseur qui a des factures ou des prix enregistrés n'est jamais supprimé :
        // la suppression effacerait aussi ses prix et leur historique. On le désactive.
        $invoices = $supplier->orders()->count();
        $prices   = $supplier->productPrices()->count();
        $history  = $supplier->priceHistory()->count();

        if ($invoices || $prices || $history) {
            $reasons = array_filter([
                $invoices ? "{$invoices} facture(s)" : null,
                $prices ? "{$prices} prix enregistré(s)" : null,
                $history ? "{$history} entrée(s) d'historique de prix" : null,
            ]);

            return back()->with('error', 'Impossible de supprimer ce fournisseur : il a ' . implode(', ', $reasons)
                . '. Désactivez-le plutôt (Modifier, puis décocher « Fournisseur actif ») : il ne sera plus proposé et rien ne sera perdu.');
        }

        $supplier->delete();

        return redirect()->route('admin.suppliers.index')
            ->with('success', 'Fournisseur supprimé avec succès.');
    }

    /**
     * Liste des produits à commander (stock faible/rupture)
     */
    public function lowStockProducts(Request $request)
    {
        $shopId = $request->shop_id;

        $query = Product::withoutGlobalScope('shop')
            ->where('is_active', true)
            ->where(function ($q) {
                $q->where('quantity_in_stock', 0)
                  ->orWhereColumn('quantity_in_stock', '<=', 'stock_alert_threshold');
            });

        if ($shopId) {
            $query->where('shop_id', $shopId);
        }

        $products = $query->with(['category', 'shop'])
            ->orderBy('quantity_in_stock')
            ->orderBy('name')
            ->get();

        $suppliers  = Supplier::active()->orderBy('company_name')->get();
        $shops      = Shop::orderBy('name')->get();
        $outOfStock = $products->where('quantity_in_stock', '<=', 0)->count();
        $lowStock   = $products->where('quantity_in_stock', '>', 0)->count();

        return view('admin.suppliers.low-stock', compact(
            'products', 'suppliers', 'shops', 'outOfStock', 'lowStock', 'shopId'
        ));
    }

    /**
     * Générer une commande PDF pour un fournisseur
     */
    public function generateOrderPdf(Request $request)
    {
        $validated = $request->validate([
            'supplier_id'          => 'required|exists:suppliers,id',
            'products'             => 'required|array|min:1',
            'products.*.id'        => 'required|exists:products,id',
            'products.*.quantity'  => 'required|integer|min:1',
            'notes'                => 'nullable|string',
        ]);

        $supplier = Supplier::findOrFail($validated['supplier_id']);

        // Les produits appartiennent chacun à une boutique : une commande enregistrée
        // est réceptionnée dans UNE boutique, celle de ses produits (pas celle de l'admin).
        $productShopIds = Product::withoutGlobalScope('shop')
            ->whereIn('id', collect($validated['products'])->pluck('id'))
            ->distinct()->pluck('shop_id');

        if ($request->has('save_order') && $productShopIds->count() > 1) {
            return back()->withInput()->with('error',
                'Une commande enregistrée ne peut concerner qu\'une seule boutique. Filtrez la liste par boutique, puis sélectionnez ses produits.');
        }

        $orderItems = [];
        foreach ($validated['products'] as $item) {
            $product = Product::withoutGlobalScope('shop')->find($item['id']);
            if ($product) {
                $orderItems[] = [
                    'product'       => $product,
                    'quantity'      => $item['quantity'],
                    'current_stock' => $product->quantity_in_stock,
                ];
            }
        }

        /** @var \App\Models\User $user */
        $user       = Auth::user();
        $shop       = $productShopIds->count() === 1 ? Shop::find($productShopIds->first()) : $user->shop;
        $reference  = SupplierOrder::generateReference();
        $orderDate  = now();
        $notes      = $validated['notes'] ?? '';

        if ($request->has('save_order')) {
            // Tout ou rien : une erreur n'est plus masquée derrière le PDF.
            $order = DB::transaction(function () use ($shop, $supplier, $reference, $orderDate, $notes, $orderItems) {
                $order = SupplierOrder::create([
                    'shop_id'     => $shop?->id,
                    'supplier_id' => $supplier->id,
                    'user_id'     => Auth::id(),
                    'reference'   => $reference,
                    'status'      => 'draft',
                    'order_date'  => $orderDate,
                    'notes'       => $notes,
                ]);

                foreach ($orderItems as $item) {
                    SupplierOrderItem::create([
                        'supplier_order_id' => $order->id,
                        'product_id'        => $item['product']->id,
                        'product_name'      => $item['product']->name,
                        'quantity_ordered'  => $item['quantity'],
                        'unit_price'        => $item['product']->purchase_price,
                        'total_price'       => $item['quantity'] * ($item['product']->purchase_price ?? 0),
                    ]);
                }

                $order->calculateTotal();

                return $order;
            });

            // On quitte le formulaire : un second clic ne peut plus enregistrer la commande deux fois.
            return redirect()->route('admin.suppliers.orders.show', $order)
                ->with('success', "Commande {$order->reference} enregistrée en brouillon. Téléchargez le bon de commande pour l'envoyer au fournisseur.");
        }

        return $this->downloadPurchaseOrder($supplier, $orderItems, $reference, $orderDate, $notes, $shop);
    }

    /**
     * Bon de commande (PDF à envoyer au fournisseur) d'une commande enregistrée
     */
    public function purchaseOrderPdf(SupplierOrder $order)
    {
        $order->load(['supplier', 'shop', 'items.product']);

        $orderItems = $order->items->map(fn (SupplierOrderItem $item) => [
            'product'       => $item->product ?? new Product(['name' => $item->product_name]),
            'quantity'      => $item->quantity_ordered,
            'current_stock' => $item->product?->quantity_in_stock ?? 0,
        ])->all();

        return $this->downloadPurchaseOrder($order->supplier, $orderItems, $order->reference, $order->order_date, (string) $order->notes, $order->shop);
    }

    private function downloadPurchaseOrder(Supplier $supplier, array $orderItems, string $reference, $orderDate, string $notes, ?Shop $shop)
    {
        $shopName    = $shop?->name ?? Setting::get('shop_name', 'EGREGORE BUSINESS');
        $shopAddress = $shop?->address ?? Setting::get('shop_address', '');
        $shopPhone   = $shop?->phone ?? Setting::get('shop_phone', '');
        $shopEmail   = $shop?->email ?? Setting::get('shop_email', '');

        $pdf = Pdf::loadView('admin.suppliers.order-pdf', compact(
            'supplier', 'orderItems', 'reference', 'orderDate', 'notes',
            'shop', 'shopName', 'shopAddress', 'shopPhone', 'shopEmail'
        ));
        $pdf->setPaper('A4', 'portrait');

        return $pdf->download('Commande_' . $reference . '_' . str_replace(' ', '_', $supplier->company_name) . '.pdf');
    }

    /**
     * Liste des commandes
     */
    /**
     * Factures fournisseurs selon les filtres de la liste (écran et PDF).
     *
     * @return \Illuminate\Database\Eloquent\Builder<SupplierOrder>
     */
    private function filteredOrders(Request $request)
    {
        $query = SupplierOrder::withoutGlobalScope('shop');

        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->shop_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->supplier_id);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('order_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('order_date', '<=', $request->date_to);
        }

        return $query;
    }

    public function orders(Request $request)
    {
        $query = $this->filteredOrders($request)->with(['supplier', 'user', 'shop']);

        // Cartes du haut : toutes les factures filtrées, pas seulement la page affichée.
        $stats = (clone $query)->toBase()->selectRaw("
            SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_count,
            SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent_count,
            SUM(CASE WHEN status = 'received' THEN 1 ELSE 0 END) AS received_count,
            SUM(CASE WHEN status = 'received' THEN total_amount ELSE 0 END) AS received_total
        ")->first();

        // withCount après les cartes : MySQL refuse le sous-comptage mêlé aux SUM (erreur 1140).
        $orders    = $query->withCount('items')->latest('order_date')->latest('id')->paginate(20)->withQueryString();
        $suppliers = Supplier::orderBy('company_name')->get();
        $shops     = Shop::orderBy('name')->get();

        return view('admin.suppliers.orders', compact('orders', 'suppliers', 'shops', 'stats'));
    }

    /** Liste des factures fournisseurs en PDF, selon les filtres de la liste. */
    public function ordersPdf(Request $request)
    {
        $query       = $this->filteredOrders($request);
        $totalCount  = (clone $query)->count();
        $totalAmount = (float) (clone $query)->where('status', '!=', 'cancelled')->sum('total_amount');
        $orders      = $query->with(['supplier', 'user', 'shop'])->withCount('items')
            ->latest('order_date')->latest('id')->limit(500)->get();

        $shop     = $request->filled('shop_id') ? Shop::find($request->shop_id) : null;
        $supplier = $request->filled('supplier_id') ? Supplier::withoutGlobalScopes()->find((int) $request->supplier_id) : null;
        // Mêmes mots que la liste à l'écran.
        $statusLabels = ['draft' => 'Brouillon', 'sent' => 'Envoyée', 'confirmed' => 'Confirmée', 'received' => 'Réceptionnée', 'cancelled' => 'Annulée'];
        $status   = $statusLabels[(string) $request->input('status')] ?? null;

        $filterLabels = array_values(array_filter([
            $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
            $supplier ? 'Fournisseur : ' . $supplier->company_name : null,
            $status ? 'Statut : ' . $status : null,
        ]));
        $showShop = $shop === null;
        $dateFrom = $request->date_from;
        $dateTo   = $request->date_to;

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.suppliers.orders-pdf', compact(
            'orders', 'totalCount', 'totalAmount', 'filterLabels', 'showShop', 'dateFrom', 'dateTo', 'statusLabels'
        ))->setPaper('a4', 'landscape')->download('factures-fournisseurs-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Afficher une commande
     */
    public function showOrder(SupplierOrder $order)
    {
        $order->load(['supplier', 'user', 'items.product', 'shop']);

        return view('admin.suppliers.order-show', compact('order'));
    }

    /**
     * Formulaire de création d'une facture fournisseur (réapprovisionnement)
     */
    public function createOrder(Request $request)
    {
        $suppliers       = Supplier::active()->orderBy('company_name')->get();
        $shops           = Shop::active()->orderBy('name')->get();
        $categories      = Category::active()->ordered()->get();
        $products        = Product::withoutGlobalScope('shop')
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'purchase_price', 'quantity_in_stock', 'shop_id']);
        $selectedSupplier = $request->supplier_id ? Supplier::find($request->supplier_id) : null;

        return view('admin.suppliers.order-create', compact('suppliers', 'shops', 'categories', 'products', 'selectedSupplier'));
    }

    /**
     * Enregistrer une facture fournisseur (réapprovisionnement)
     */
    public function storeOrder(Request $request)
    {
        $validated = $request->validate([
            'supplier_id'            => 'required|exists:suppliers,id',
            'shop_id'                => 'required|exists:shops,id',
            'invoice_number'         => 'nullable|string|max:100',
            'order_date'             => 'required|date',
            'notes'                  => 'nullable|string',
            'items'                  => 'required|array|min:1',
            'items.*.product_id'     => 'required|exists:products,id',
            'items.*.quantity'       => 'required|integer|min:1',
            'items.*.unit_price'     => 'required|numeric|min:0',
        ]);

        try {
            $order = $this->supplierOrderService->createOrder(
                $validated,
                $validated['invoice_number'] ?: null,
                Auth::id(),
            );

            return redirect()->route('admin.suppliers.orders.show', $order)
                ->with('success', 'Facture fournisseur créée avec succès.');

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->withInput()->with('error', $this->handleException($e, 'Erreur lors de la création'));
        }
    }

    /**
     * Réceptionner une commande (entrée en stock)
     */
    public function receiveOrder(Request $request, SupplierOrder $order)
    {
        if ($order->status === 'received') {
            return back()->with('error', 'Cette commande a déjà été réceptionnée.');
        }

        $validated = $request->validate([
            'items'                          => 'required|array',
            'items.*.item_id'                => 'required|exists:supplier_order_items,id',
            'items.*.quantity_received'      => 'required|integer|min:0',
            'items.*.unit_price'             => 'required|numeric|min:0',
            'reception_notes'                => 'nullable|string|max:2000',
        ]);

        try {
            $hasDiscrepancy = $this->supplierOrderService->receiveOrder(
                $order,
                $validated['items'],
                $request->reception_notes,
                Auth::id(),
            );

            $msg = $hasDiscrepancy
                ? 'Réception enregistrée avec écarts. Vérifiez le détail des quantités reçues.'
                : 'Commande réceptionnée avec succès. Stock mis à jour.';

            return redirect()->route('admin.suppliers.orders.show', $order)->with('success', $msg);

        } catch (\App\Exceptions\HasHttpStatus $e) {
            throw $e; // message métier affiché tel quel (« déjà réceptionnée »)
        } catch (\Exception $e) {
            return back()->with('error', $this->handleException($e, 'Erreur lors de la réception'));
        }
    }

    /**
     * Supprimer une commande (brouillon uniquement)
     */
    public function destroyOrder(SupplierOrder $order)
    {
        if ($order->status !== 'draft') {
            return back()->with('error', 'Seules les commandes en brouillon peuvent être supprimées.');
        }

        $order->items()->delete();
        $order->delete();

        return redirect()->route('admin.suppliers.orders')
            ->with('success', 'Commande supprimée.');
    }

    /**
     * Générer PDF d'une commande
     */
    public function orderPdf(SupplierOrder $order)
    {
        $order->load(['supplier', 'shop', 'items.product', 'user']);

        $pdf = Pdf::loadView('admin.suppliers.order-pdf-detail', compact('order'));
        $pdf->setPaper('A4', 'portrait');

        return $pdf->download('Facture_' . $order->reference . '.pdf');
    }

    /**
     * Marquer une commande comme envoyée
     */
    public function markOrderSent(SupplierOrder $order)
    {
        $order->markAsSent();

        return back()->with('success', 'Commande marquée comme envoyée.');
    }

    /**
     * Afficher les prix des fournisseurs pour un produit
     */
    public function productPrices(Product $product)
    {
        $prices = $product->supplierPrices()
            ->with('supplier:id,company_name,phone,whatsapp')
            ->orderBy('unit_price', 'asc')
            ->get();

        $priceHistory = $product->priceHistory()
            ->with(['supplier:id,company_name', 'order:id,reference'])
            ->orderBy('recorded_at', 'desc')
            ->limit(50)
            ->get();

        return view('admin.suppliers.product-prices', compact('product', 'prices', 'priceHistory'));
    }

    /**
     * Ajouter/Modifier un prix produit pour un fournisseur
     */
    public function storePrice(Request $request)
    {
        $validated = $request->validate([
            'supplier_id'        => 'required|exists:suppliers,id',
            'product_id'         => 'required|exists:products,id',
            'unit_price'         => 'required|numeric|min:0',
            'min_order_quantity' => 'nullable|integer|min:1',
            'lead_time_days'     => 'nullable|integer|min:0',
            'notes'              => 'nullable|string',
        ]);

        $this->supplierOrderService->recordSupplierPrice(
            (int) $validated['supplier_id'],
            (int) $validated['product_id'],
            (float) $validated['unit_price'],
            null,
            Auth::id(),
        );

        $price = SupplierProductPrice::where('supplier_id', $validated['supplier_id'])
            ->where('product_id', $validated['product_id'])
            ->first();

        if ($price) {
            $price->update([
                'min_order_quantity' => $validated['min_order_quantity'] ?? 1,
                'lead_time_days'     => $validated['lead_time_days'] ?? null,
                'notes'              => $validated['notes'] ?? null,
            ]);
        }

        return back()->with('success', 'Prix fournisseur enregistré.');
    }

    /**
     * Comparaison des prix pour les produits à commander
     */
    public function priceComparison(Request $request)
    {
        $shopId = $request->shop_id;

        $query = Product::withoutGlobalScope('shop')
            ->where('is_active', true)
            ->where(function ($q) {
                $q->where('quantity_in_stock', 0)
                  ->orWhereColumn('quantity_in_stock', '<=', 'stock_alert_threshold');
            });

        if ($shopId) {
            $query->where('shop_id', $shopId);
        }

        $products = $query->with(['category', 'supplierPrices.supplier'])
            ->orderBy('quantity_in_stock')
            ->orderBy('name')
            ->get()
            ->each(fn ($product) => $product->all_prices = $product->supplierPrices->sortBy('unit_price'));

        $suppliers = Supplier::active()->orderBy('company_name')->get();
        $shops     = Shop::orderBy('name')->get();

        return view('admin.suppliers.price-comparison', compact('products', 'suppliers', 'shops'));
    }

    /**
     * Création rapide d'un produit depuis la facture fournisseur (AJAX)
     */
    public function quickStoreProduct(Request $request)
    {
        $validated = $request->validate([
            'name'                 => 'required|string|max:255',
            'sku'                  => 'nullable|string|max:100',
            'category_id'          => 'required|exists:categories,id',
            'shop_id'              => 'required|exists:shops,id',
            'purchase_price'       => 'required|numeric|min:0',
            'normal_price'         => 'required|numeric|min:0',
            'reseller_price'       => 'nullable|numeric|min:0',
            'semi_wholesale_price' => 'nullable|numeric|min:0',
            'wholesale_price'      => 'nullable|numeric|min:0',
            'quantity_in_stock'    => 'required|integer|min:0',
            'brand'                => 'nullable|string|max:100',
            'type'                 => 'required|in:phone,accessory,spare_part',
            'supplier_id'          => 'nullable|exists:suppliers,id',
        ]);

        if (!empty($validated['sku'])) {
            $skuExists = Product::where('sku', $validated['sku'])
                ->where('shop_id', $validated['shop_id'])
                ->exists();

            if ($skuExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ce code SKU existe déjà pour cette boutique.',
                ], 422);
            }
        }

        try {
            $product = $this->supplierOrderService->quickCreateProduct($validated, Auth::id());

            return response()->json([
                'success' => true,
                'message' => 'Produit créé avec succès!',
                'product' => [
                    'id'               => $product->id,
                    'name'             => $product->name,
                    'sku'              => $product->sku,
                    'purchase_price'   => $product->purchase_price,
                    'quantity_in_stock' => $product->quantity_in_stock,
                    'shop_id'          => $product->shop_id,
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $this->handleException($e, 'Erreur lors de la création'),
            ], 500);
        }
    }
}
