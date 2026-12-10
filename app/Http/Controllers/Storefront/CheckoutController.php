<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Exceptions\HasHttpStatus;
use App\Http\Controllers\Controller;
use App\Models\OnlineOrder;
use App\Models\Setting;
use App\Services\CheckoutService;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly CheckoutService $checkoutService,
    ) {}

    public function index()
    {
        $cart = session()->get('cart', []);

        if (empty($cart)) {
            return redirect()->route('storefront.cart')->with('error', 'Votre panier est vide.');
        }

        ['items' => $cartItems, 'total' => $total, 'shops' => $shops] = $this->checkoutService->buildCartSummary($cart);

        if (empty($cartItems)) {
            session()->forget('cart');
            return redirect()->route('storefront.cart')->with('error', 'Les produits ne sont plus disponibles.');
        }

        $companyName = Setting::get('company_name', 'EGREGORE BUSINESS');

        return view('storefront.checkout', compact('cartItems', 'total', 'shops', 'companyName'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'customer_name' => 'required|string|max:255',
            'customer_phone' => ['required', 'string', 'max:50', 'regex:/^(?:\D*\d){8,}\D*$/'], // le suivi exige 8 chiffres
            'customer_email' => 'nullable|email|max:255',
            'customer_address' => 'nullable|string|max:500',
            'customer_city' => 'nullable|string|max:255',
            'payment_method' => 'required|in:cash_on_delivery,mobile_money,bank_transfer',
            'delivery_method' => 'required|in:pickup,delivery',
            'notes' => 'nullable|string|max:1000',
        ], [
            'customer_phone.regex' => 'Indiquez un numéro de téléphone complet (au moins 8 chiffres) : il servira à suivre votre commande.',
        ]);

        $cart = session()->get('cart', []);

        if (empty($cart)) {
            return redirect()->route('storefront.cart')->with('error', 'Votre panier est vide.');
        }

        try {
            $orderTokens = $this->checkoutService->placeOrder($cart, $validated);

            session()->forget('cart');

            return redirect()->route('storefront.order.confirmation', ['token' => $orderTokens[0]])
                ->with('success', 'Votre commande a été enregistrée avec succès !');

        } catch (HasHttpStatus $e) {
            return redirect()->route('storefront.cart')->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', $this->handleException($e, 'checkout.store'));
        }
    }

    public function confirmation(string $token)
    {
        $order = OnlineOrder::with('items.product', 'shop')
            ->where('confirmation_token', $token)
            ->firstOrFail();

        $companyName = Setting::get('company_name', 'EGREGORE BUSINESS');

        return view('storefront.confirmation', compact('order', 'companyName'));
    }

    public function track()
    {
        return view('storefront.track');
    }

    public function trackOrder(Request $request)
    {
        $request->validate([
            'order_number'   => 'required|string',
            'customer_phone' => 'required|string|max:50',
        ]);

        $order = OnlineOrder::with('items.product', 'shop')
            ->where('order_number', $request->order_number)
            ->first();

        // Les numéros de commande se suivent et se devinent : on exige aussi le téléphone
        // de la commande, et la même réponse pour « inconnue » et « mauvais téléphone ».
        if (!$order || !$this->samePhone($order->customer_phone, $request->customer_phone)) {
            return back()->withInput()->with('error', 'Aucune commande ne correspond à ce numéro et ce téléphone.');
        }

        $companyName = Setting::get('company_name', 'EGREGORE BUSINESS');

        return view('storefront.track-result', compact('order', 'companyName'));
    }

    /** « +225 07 00 00 00 01 » et « 0700000001 » désignent le même numéro. */
    private function samePhone(?string $stored, string $typed): bool
    {
        $a = preg_replace('/\D/', '', (string) $stored);
        $b = preg_replace('/\D/', '', $typed);
        if (strlen($a) < 8 || strlen($b) < 8) {
            return false;
        }

        return str_ends_with($a, $b) || str_ends_with($b, $a);
    }
}
