<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cashier;

use App\Exceptions\HasHttpStatus;
use App\Http\Controllers\Controller;
use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Setting;
use App\Http\Requests\Cashier\StoreSaleRequest;
use App\Services\SaleService;
use Illuminate\Http\Request;
use App\Support\QrSvg;

/**
 * Gestion des ventes - Caissière uniquement
 */
class SaleController extends Controller
{
    public function __construct(
        private readonly SaleService $saleService,
    ) {}

    public function index(Request $request)
    {
        $query = $this->filteredSales($request)->with(['customer', 'reseller', 'user'])->withCount('items');

        $perPage = in_array((int) $request->input('per_page'), [10, 20, 50, 100]) ? (int) $request->input('per_page') : 20;
        $sales = $query->latest()->paginate($perPage)->withQueryString();

        return view('cashier.sales.index', compact('sales', 'perPage'));
    }

    /**
     * Filtres de l'historique, communs à la liste et à l'export PDF.
     * Une vente comptoir est enregistrée en client_type « customer » sans fiche client :
     * « walk-in » = sans fiche, « customer » = avec fiche.
     */
    private function filteredSales(Request $request)
    {
        $query = Sale::query();

        if ($request->filled('search')) {
            $query->search((string) $request->search);
        }

        match ((string) $request->input('client_type')) {
            'walk-in'  => $query->where('client_type', 'customer')->whereNull('customer_id'),
            'customer' => $query->where('client_type', 'customer')->whereNotNull('customer_id'),
            'reseller' => $query->where('client_type', 'reseller'),
            default    => null,
        };

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        if (in_array($request->input('payment_method'), ['cash', 'mobile_money', 'card'], true)) {
            $query->where('payment_method', $request->input('payment_method'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        return $query;
    }

    /**
     * Export PDF des ventes (liste filtrée)
     */
    public function exportPdf(Request $request)
    {
        // Les totaux portent sur toutes les ventes filtrées ; seule la liste est limitée à 500 lignes.
        $t = $this->filteredSales($request)->toBase()->selectRaw("
            COUNT(*) AS total_count,
            SUM(CASE WHEN payment_status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_count,
            SUM(CASE WHEN payment_status <> 'cancelled' THEN total_amount ELSE 0 END) AS revenue,
            SUM(CASE WHEN payment_status <> 'cancelled' THEN amount_paid ELSE 0 END) AS paid,
            SUM(CASE WHEN payment_status = 'credit' THEN amount_due ELSE 0 END) AS credit,
            SUM(CASE WHEN payment_status <> 'cancelled' THEN discount_amount ELSE 0 END) AS discount
        ")->first();

        $totalCount     = (int) $t->total_count;
        $cancelledCount = (int) $t->cancelled_count;
        $activeCount    = $totalCount - $cancelledCount;
        $totalRevenue   = (float) $t->revenue;
        $totalPaid      = (float) $t->paid;
        $totalCredit    = (float) $t->credit; // ce qui reste dû, pas le montant des ventes à crédit
        $totalDiscount  = (float) $t->discount;
        $dateFrom       = $request->date_from;
        $dateTo         = $request->date_to;

        $sales = $this->filteredSales($request)
            ->with(['customer', 'reseller', 'user', 'items.product'])
            ->latest()->limit(500)->get();

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('cashier.sales.pdf', compact(
            'sales', 'totalRevenue', 'totalPaid', 'totalCredit', 'totalDiscount', 'dateFrom', 'dateTo',
            'totalCount', 'activeCount', 'cancelledCount'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('ventes_' . date('Y-m-d') . '.pdf');
    }

    /**
     * Nouvelle vente - Interface POS
     */
    public function create()
    {
        // Vérifier si une caisse est ouverte
        $cashRegister = CashRegister::getOpenRegisterForUser(auth()->id());
        if (!$cashRegister) {
            return redirect()->route('cashier.cash-register.open-form')
                ->with('warning', 'Veuillez ouvrir la caisse avant de faire une vente.');
        }

        $customers = Customer::active()->orderBy('first_name')->get();
        $resellers = Reseller::active()->orderBy('company_name')->get();
        $paymentMethods = \App\Models\PaymentMethod::where('is_active', true)->orderBy('sort_order')->get();
        $products = Product::with('category')->where('is_active', true)->where('quantity_in_stock', '>', 0)->orderBy('name')->get();

        $resellersData = $resellers->map(fn($r) => [
            'id'           => $r->id,
            'company_name' => $r->company_name,
            'contact_name' => $r->contact_name ?? '',
            'phone'        => $r->phone ?? '',
            'credit'       => max(0, (float) $r->credit_limit - (float) $r->current_debt),
        ])->values();

        return view('cashier.sales.create', compact('customers', 'resellers', 'cashRegister', 'paymentMethods', 'products', 'resellersData'));
    }

    /**
     * Enregistrer la vente
     */
    public function store(StoreSaleRequest $request)
    {
        $validated = $request->validated();

        $cashRegister = CashRegister::getOpenRegisterForUser(auth()->id());
        if (!$cashRegister) {
            return back()->with('error', 'Aucune caisse ouverte.');
        }

        try {
            $sale = $this->saleService->create($validated, auth()->user(), $cashRegister);

            return redirect()->route('cashier.sales.receipt', ['sale' => $sale, 'auto' => 1]);

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->with('error', $this->handleException($e, 'sale.store'));
        }
    }

    public function show(Sale $sale)
    {
        $sale->load(['customer', 'reseller', 'user', 'items.product']);
        return view('cashier.sales.show', compact('sale'));
    }

    /**
     * Recherche de produit par nom ou SKU (AJAX)
     */
    public function findProduct(Request $request)
    {
        $search = $request->get('search');

        $product = Product::where('sku', $search)
            ->active()
            ->inStock()
            ->first();

        if (!$product) {
            // Essayer une recherche par nom
            $products = Product::search($search)
                ->active()
                ->inStock()
                ->take(10)
                ->get();

            if ($products->isEmpty()) {
                return $this->errorResponse('Produit non trouvé', 404);
            }

            return $this->successResponse($products, 'Produits trouvés');
        }

        if (!$product->hasStock()) {
            return $this->errorResponse('Produit en rupture de stock', 400);
        }

        return $this->successResponse($product, 'Produit trouvé');
    }

    /**
     * Imprimer le ticket thermique avec QR code
     */
    public function printReceipt(Sale $sale)
    {
        $sale->load(['customer', 'reseller', 'items.product', 'user', 'shop']);

        $shop = $sale->shop;
        $settings = [
            'shop_name'     => $shop?->name     ?: Setting::get('shop_name', 'EGREGORE BUSINESS'),
            'shop_activity' => $shop?->activity ?: '',
            'shop_phone'    => $shop?->phone    ?: (Setting::get('shop_phone') ?: Setting::get('company_phone', '')),
            'shop_address'  => $shop?->address  ?: (Setting::get('shop_address') ?: Setting::get('company_address', '')),
            'shop_email'    => $shop?->email    ?: Setting::get('shop_email', ''),
            'shop_siret'    => Setting::get('shop_siret', ''),
            'print_logo'    => (string) Setting::get('print_logo', '1'),
        ];
        
        // Générer l'URL de suivi public
        $trackingUrl = route('track.receipt', $sale->publicToken());
        
        // Générer le QR code en base64
        $qrCode = base64_encode(
            QrSvg::make($trackingUrl, 150, 1)
        );
        
        return view('cashier.sales.thermal-ticket', compact('sale', 'settings', 'qrCode', 'trackingUrl'));
    }

    /**
     * Annuler une vente
     */
    public function cancel(Request $request, Sale $sale)
    {
        if (!$sale->created_at->isToday()) {
            return back()->with('error', 'Seules les ventes du jour peuvent être annulées.');
        }

        $request->validate([
            'cancel_reason' => 'required|string|max:500',
        ]);

        try {
            $this->saleService->cancel($sale, $request->cancel_reason, auth()->user());

            return redirect()->route('cashier.sales.show', $sale)
                ->with('success', "Vente #{$sale->invoice_number} annulée. Stock et caisse restaurés.");

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Throwable $e) {
            return back()->with('error', $this->handleException($e, 'sale.cancel'));
        }
    }

    /**
     * Formulaire de modification d'une vente
     */
    public function edit(Sale $sale)
    {
        if ($sale->payment_status === 'cancelled') {
            return redirect()->route('cashier.sales.show', $sale)
                ->with('error', 'Une vente annulée ne peut pas être modifiée.');
        }

        $sale->load(['customer', 'reseller', 'items.product.category', 'user']);
        $products = Product::with('category')
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return view('cashier.sales.edit', compact('sale', 'products'));
    }

    /**
     * Enregistrer les modifications d'une vente
     */
    public function update(Request $request, Sale $sale)
    {
        if ($sale->payment_status === 'cancelled') {
            return redirect()->route('cashier.sales.show', $sale)
                ->with('error', 'Une vente annulée ne peut pas être modifiée.');
        }

        $request->validate([
            'items'               => 'required|array|min:1',
            'items.*.product_id'  => 'required|exists:products,id',
            'items.*.quantity'    => 'required|integer|min:1',
            'items.*.unit_price'  => 'required|numeric|min:0',
            'items.*.discount'    => 'nullable|numeric|min:0',
            'discount_amount'     => 'nullable|numeric|min:0',
            'notes'               => 'nullable|string|max:1000',
        ]);

        // Grille tarifaire, remises et crédit revendeur : vérifiés par le service.
        try {
            $sale = $this->saleService->update(
                $sale,
                $request->items,
                (float) ($request->discount_amount ?? 0),
                $request->notes,
                auth()->user()
            );

            return redirect()->route('cashier.sales.show', $sale)
                ->with('success', "Vente #{$sale->invoice_number} modifiée avec succès.");

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->with('error', $this->handleException($e, 'sale.update'));
        }
    }

    /**
     * Vérifier si le prix est en dessous du seuil minimum
     * Appelé en AJAX lors de la modification du prix de vente
     */
    public function checkMinimumPrice(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'price' => 'required|numeric|min:0',
        ]);

        $product = Product::find($request->product_id);
        $shopId = auth()->user()->shop_id;
        
        // Récupérer le prix minimum pour cette boutique
        $minimumPrice = $product->getMinimumPriceForShop($shopId);
        
        // Si pas de prix minimum défini pour cette boutique, pas d'alerte
        if ($minimumPrice === null) {
            return response()->json([
                'is_below_minimum' => false,
                'minimum_price' => null,
                'message' => null,
            ]);
        }

        $isBelowMinimum = $request->price < $minimumPrice;

        return response()->json([
            'is_below_minimum' => $isBelowMinimum,
            'minimum_price' => $minimumPrice,
            'price_entered' => $request->price,
            'difference' => $minimumPrice - $request->price,
            'message' => $isBelowMinimum 
                ? "⚠️ Prix en dessous du seuil ! Minimum: " . number_format($minimumPrice, 0, ',', ' ') . " FCFA"
                : null,
        ]);
    }
}
