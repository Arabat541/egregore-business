<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cashier;

use App\Exceptions\HasHttpStatus;
use App\Http\Controllers\Controller;
use App\Models\CashRegister;
use App\Models\PaymentMethod;
use App\Models\ProductReturn;
use App\Models\Reseller;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Shop;
use App\Services\ResellerPaymentService;
use Illuminate\Http\Request;

/**
 * Gestion des créances revendeurs - Caissière
 */
class ResellerPaymentController extends Controller
{
    public function __construct(
        private readonly ResellerPaymentService $resellerPaymentService,
    ) {}

    /** État des créances de la boutique en PDF : mêmes revendeurs que l'écran. */
    public function debtsPdf(Request $request, \App\Services\ResellerDebtReport $report)
    {
        $shopId = (int) auth()->user()->shop_id;

        $query = Reseller::query();
        if ($request->filled('search')) {
            $query->search((string) $request->search);
        } else {
            $query->whereHas('sales', fn ($q) => $q->withoutGlobalScope('shop')
                ->where('shop_id', $shopId)
                ->where('amount_due', '>', 0));
        }
        $rows = $report->rows($query, $shopId);

        $filterLabels = array_filter([
            'Boutique : ' . (Shop::find($shopId)?->name ?? '?'),
            $request->filled('search') ? 'Recherche : « ' . $request->search . ' »' : null,
        ]);

        return \PDF::loadView('resellers.debts-pdf', compact('rows', 'filterLabels', 'shopId'))
            ->setPaper('a4', 'portrait')
            ->download('etat-des-creances-' . date('Y-m-d') . '.pdf');
    }

    /**
     * Liste des revendeurs avec créances
     */
    public function index(Request $request)
    {
        $shopId = auth()->user()->shop_id;

        // Resellers avec des ventes à crédit non soldées dans cette boutique
        $query = Reseller::withSum(
            ['sales as shop_debt' => fn($q) => $q->withoutGlobalScope('shop')
                ->where('shop_id', $shopId)
                ->where('amount_due', '>', 0)
            ], 'amount_due'
        );

        if ($request->filled('search')) {
            // Recherche : aussi les revendeurs qui ne doivent plus rien, pour pouvoir
            // ouvrir leur page et annuler un paiement fait par erreur.
            $query->search((string) $request->search); // nom, contact ou téléphone
        } else {
            $query->whereHas('sales', fn($q) => $q->withoutGlobalScope('shop')
                ->where('shop_id', $shopId)
                ->where('amount_due', '>', 0)
            );
        }

        $resellersWithDebt = $query->orderByDesc('shop_debt')->paginate(20);

        $totalDebt = Sale::withoutGlobalScope('shop')
            ->where('shop_id', $shopId)
            ->where('amount_due', '>', 0)
            ->sum('amount_due');

        // Argent réellement reçu aujourd'hui : hors paiements annulés, hors marchandises
        // rendues (comptées à part dans « Retours du jour »).
        $todayPayments = ResellerPayment::where('shop_id', $shopId)
            ->active()
            ->whereDate('created_at', today())
            ->sum('cash_amount');

        $paymentMethods = PaymentMethod::where('is_active', true)->orderBy('sort_order')->get();

        return view('cashier.reseller-payments.index', compact('resellersWithDebt', 'totalDebt', 'todayPayments', 'paymentMethods'));
    }

    /**
     * Détail des créances d'un revendeur
     */
    public function show(Reseller $reseller)
    {
        $shopId = auth()->user()->shop_id;

        // Sale global scope filtre déjà par shop pour les caissières.
        // On charge explicitement en précisant le scope pour clarté.
        $reseller->load([
            'sales'    => fn($q) => $q->withoutGlobalScope('shop')
                ->where('shop_id', $shopId)
                ->onCredit()
                ->latest(),
        ]);

        // Relevé complet, paginé : paiements de toutes les boutiques (colonne Boutique) ;
        // Reçu/Annuler ne s'affichent que pour la boutique de la caissière.
        $payments = $reseller->payments()
            ->with(['shop', 'cancelledBy', 'productReturns.product'])
            ->latest()
            ->paginate(20);

        $shopDebt = $reseller->getShopDebt($shopId);
        $paymentMethods = PaymentMethod::where('is_active', true)->orderBy('sort_order')->get();

        return view('cashier.reseller-payments.show', compact('reseller', 'shopDebt', 'paymentMethods', 'shopId', 'payments'));
    }

    /**
     * Formulaire de paiement
     */
    public function createPayment(Request $request, Reseller $reseller)
    {
        $shopId   = auth()->user()->shop_id;
        $shopDebt = $reseller->getShopDebt($shopId);

        if ($shopDebt <= 0) {
            return back()->with('info', 'Ce revendeur n\'a pas de dette dans votre boutique.');
        }

        $dateFrom       = $request->get('date_from');
        $dateTo         = $request->get('date_to');
        $selectedSaleId = $request->get('sale_id');

        $salesQuery = Sale::withoutGlobalScope('shop')
            ->where('reseller_id', $reseller->id)
            ->where('shop_id', $shopId)
            ->where('amount_due', '>', 0)
            ->with('items.product');

        if ($dateFrom) {
            $salesQuery->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $salesQuery->whereDate('created_at', '<=', $dateTo);
        }

        $filteredSales = $salesQuery->oldest()->get();

        // Ventes avec produits physiquement retournables : inclut les factures payées
        // (payment_status = 'paid') car les paiements automatiques FIFO peuvent avoir
        // soldé une facture dont le client rapporte encore physiquement les articles.
        $returnableSalesQuery = Sale::withoutGlobalScope('shop')
            ->where('reseller_id', $reseller->id)
            ->where('shop_id', $shopId)
            ->whereIn('payment_status', ['credit', 'paid'])
            ->with('items.product');

        if ($dateFrom) {
            $returnableSalesQuery->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $returnableSalesQuery->whereDate('created_at', '<=', $dateTo);
        }
        // Si aucune période sélectionnée, limiter aux 6 derniers mois pour la lisibilité
        if (!$dateFrom && !$dateTo) {
            $returnableSalesQuery->where('created_at', '>=', now()->subMonths(6));
        }

        $returnableSales = $returnableSalesQuery->oldest()->get();

        // Quantités déjà rendues par ligne, en une seule requête (même règle que
        // ResellerPaymentService::assertReturnsAvailable).
        $returnedQty = ProductReturn::withoutGlobalScopes()
            ->whereIn('sale_item_id', $returnableSales->flatMap->items->pluck('id'))
            ->groupBy('sale_item_id')
            ->selectRaw('sale_item_id, SUM(quantity) as qty')
            ->pluck('qty', 'sale_item_id');

        $selectedSale = null;
        if ($selectedSaleId) {
            $selectedSale = Sale::withoutGlobalScope('shop')
                ->where('id', $selectedSaleId)
                ->where('reseller_id', $reseller->id)
                ->where('shop_id', $shopId)
                ->with('items.product')
                ->first();
        }

        $paymentMethods = PaymentMethod::where('is_active', true)->orderBy('sort_order')->get();

        return view('cashier.reseller-payments.create', compact(
            'reseller', 'shopDebt', 'paymentMethods', 'filteredSales', 'dateFrom', 'dateTo', 'selectedSale', 'returnableSales', 'returnedQty'
        ));
    }

    /**
     * Enregistrer un paiement (espèces + retour produits optionnel)
     */
    public function storePayment(Request $request, Reseller $reseller)
    {
        // Une facture désignée sans retour de marchandise = paiement de CETTE facture
        // (bouton « Payer » de l'écran Créances, page de paiement d'une facture).
        if ($request->filled('sale_id') && empty($request->input('returns'))) {
            return $this->storeInvoicePartialPayment($request, $reseller);
        }

        $rules = [
            'cash_amount'            => 'nullable|numeric|min:0',
            'payment_method_id'      => 'required_if:cash_amount,>,0|nullable|exists:payment_methods,id',
            'sale_id'                => 'nullable|exists:sales,id',
            'notes'                  => 'nullable|string|max:500',
            'returns'                => 'nullable|array',
            'returns.*.product_id'   => 'required_with:returns|exists:products,id',
            'returns.*.quantity'     => 'required_with:returns|integer|min:1',
            'returns.*.unit_price'   => 'required_with:returns|numeric|min:0',
            'returns.*.condition'    => 'required_with:returns|in:new,good,damaged',
            'returns.*.restock'      => 'nullable|boolean',
            'returns.*.sale_id'      => 'nullable|exists:sales,id',
            'returns.*.sale_item_id' => 'nullable|exists:sale_items,id',
        ];

        $validated = $request->validate($rules);

        $cashAmount   = (float) ($validated['cash_amount'] ?? 0);
        $returns      = $this->resellerPaymentService->priceReturns($validated['returns'] ?? []);
        $returnAmount = (float) collect($returns)->sum(
            fn($r) => !empty($r['product_id']) && !empty($r['quantity']) ? (float) $r['unit_price'] * (int) $r['quantity'] : 0
        );

        $shopDebt      = $reseller->getShopDebt(auth()->user()->shop_id);
        $paymentMethod = $cashAmount > 0 ? PaymentMethod::find($validated['payment_method_id'] ?? null) : null;

        $this->resellerPaymentService->validatePaymentRequest($returns, $cashAmount, $returnAmount, $shopDebt, $paymentMethod);

        $cashRegister = CashRegister::getOpenRegisterForUser(auth()->id());
        if (!$cashRegister) {
            return back()->with('error', 'Veuillez ouvrir la caisse.');
        }

        try {
            $payment = $this->resellerPaymentService->processPayment(
                $reseller, $validated, $paymentMethod, $cashRegister, auth()->id(), auth()->user()->shop_id
            );

            $message = 'Paiement enregistré. ';
            if ($cashAmount > 0 && $returnAmount > 0) {
                $message .= 'Espèces: ' . number_format($cashAmount, 0, ',', ' ') . ' FCFA + Retours: ' . number_format($returnAmount, 0, ',', ' ') . ' FCFA. ';
            } elseif ($cashAmount > 0) {
                $message .= 'Montant: ' . number_format($cashAmount, 0, ',', ' ') . ' FCFA. ';
            } else {
                $message .= 'Retour produits: ' . number_format($returnAmount, 0, ',', ' ') . ' FCFA. ';
            }
            $message .= 'Nouvelle dette: ' . number_format((float) $payment->debt_after, 0, ',', ' ') . ' FCFA';

            return redirect()->route('cashier.reseller-payments.receipt', [$reseller, $payment])
                ->with('success', $message);

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->with('error', $this->handleException($e, 'Erreur lors du paiement'));
        }
    }

    /**
     * Paiement partiel d'une facture spécifique
     */
    protected function storeInvoicePartialPayment(Request $request, Reseller $reseller)
    {
        $validated = $request->validate([
            'sale_id'           => 'required|exists:sales,id',
            'cash_amount'       => 'required|numeric|min:1',
            'payment_method_id' => 'required|exists:payment_methods,id',
            'notes'             => 'nullable|string|max:500',
        ]);

        $sale       = Sale::findOrFail($validated['sale_id']);
        $cashAmount = (float) $validated['cash_amount'];

        $cashRegister = CashRegister::getOpenRegisterForUser(auth()->id());
        if (!$cashRegister) {
            return back()->with('error', 'Veuillez ouvrir la caisse.');
        }

        $paymentMethod = PaymentMethod::findOrFail($validated['payment_method_id']);
        $newAmountDue  = max(0.0, (float) $sale->amount_due - $cashAmount);

        try {
            $payment = $this->resellerPaymentService->processInvoicePartialPayment(
                $reseller, $sale, $cashAmount, $paymentMethod, $cashRegister, auth()->id(), auth()->user()->shop_id
            );

            $message  = 'Paiement enregistré pour la facture ' . $sale->invoice_number . '. ';
            $message .= 'Montant payé: ' . number_format($cashAmount, 0, ',', ' ') . ' FCFA. ';
            if ($newAmountDue > 0) {
                $message .= 'Reste à payer sur cette facture: ' . number_format($newAmountDue, 0, ',', ' ') . ' FCFA. ';
            } else {
                $message .= 'Facture entièrement soldée! ';
            }
            $message .= 'Nouvelle dette totale: ' . number_format((float) $payment->debt_after, 0, ',', ' ') . ' FCFA';

            return redirect()->route('cashier.reseller-payments.receipt', [$reseller, $payment])
                ->with('success', $message);

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->with('error', $this->handleException($e, 'Erreur lors du paiement'));
        }
    }

    /**
     * Reçu d'un paiement de créance
     */
    public function paymentReceipt(Reseller $reseller, ResellerPayment $payment)
    {
        $this->authorizePayment($reseller, $payment);

        $payment->load(['user', 'sale.items.product', 'productReturns.product', 'cancelledBy']);

        $shop = Shop::find(auth()->user()->shop_id);
        $settings = [
            'shop_name'    => $shop?->name    ?: Setting::get('shop_name',    'EGREGORE BUSINESS'),
            'shop_address' => $shop?->address ?: (Setting::get('shop_address') ?: Setting::get('company_address', '')),
            'shop_phone'   => $shop?->phone   ?: (Setting::get('shop_phone') ?: Setting::get('company_phone', '')),
            'print_logo'   => (string) Setting::get('print_logo', '1'),
        ];

        return view('cashier.reseller-payments.payment-receipt', compact('reseller', 'payment', 'settings'));
    }

    /**
     * Formulaire de confirmation d'annulation
     */
    public function cancelForm(Reseller $reseller, ResellerPayment $payment)
    {
        $this->authorizePayment($reseller, $payment);

        if ($payment->is_cancelled) {
            return redirect()->route('cashier.reseller-payments.show', $reseller)
                ->with('error', 'Ce paiement est déjà annulé.');
        }

        $payment->load(['user', 'sale', 'productReturns.product']);

        return view('cashier.reseller-payments.cancel-form', compact('reseller', 'payment'));
    }

    /**
     * Exécuter l'annulation
     */
    public function cancel(Request $request, Reseller $reseller, ResellerPayment $payment)
    {
        $this->authorizePayment($reseller, $payment);

        $request->validate([
            'cancellation_reason' => 'required|string|min:5|max:500',
        ]);

        if ($payment->is_cancelled) {
            return redirect()->route('cashier.reseller-payments.show', $reseller)
                ->with('error', 'Ce paiement est déjà annulé.');
        }

        try {
            $this->resellerPaymentService->cancelPayment($payment, $request->cancellation_reason, auth()->id());

            return redirect()->route('cashier.reseller-payments.show', $reseller)
                ->with('success', 'Paiement PAY-' . str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT) . ' annulé. La dette du revendeur a été recalculée.');
        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->with('error', $this->handleException($e, 'Erreur lors de l\'annulation'));
        }
    }

    /**
     * ResellerPayment n'a pas de scope boutique : sans ce contrôle, n'importe quel
     * paiement (autre revendeur, autre boutique) s'ouvrait en changeant l'id.
     */
    private function authorizePayment(Reseller $reseller, ResellerPayment $payment): void
    {
        if ((int) $payment->reseller_id !== (int) $reseller->id) {
            abort(404);
        }

        if ($payment->shop_id !== null && (int) $payment->shop_id !== (int) auth()->user()->shop_id) {
            abort(403, 'Ce paiement appartient à une autre boutique.');
        }
    }
}
