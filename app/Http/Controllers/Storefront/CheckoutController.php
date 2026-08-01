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
            'customer_phone' => 'required|string|max:50',
            'customer_email' => 'nullable|email|max:255',
            'customer_address' => 'nullable|string|max:500',
            'customer_city' => 'nullable|string|max:255',
            'payment_method' => 'required|in:cash_on_delivery,mobile_money,bank_transfer',
            'delivery_method' => 'required|in:pickup,delivery',
            'notes' => 'nullable|string|max:1000',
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
            'order_number' => 'required|string',
        ]);

        $order = OnlineOrder::with('items.product', 'shop')
            ->where('order_number', $request->order_number)
            ->first();

        if (!$order) {
            return back()->with('error', 'Aucune commande trouvée avec ce numéro.');
        }

        $companyName = Setting::get('company_name', 'EGREGORE BUSINESS');

        return view('storefront.track-result', compact('order', 'companyName'));
    }
}
