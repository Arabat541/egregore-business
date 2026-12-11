<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Shop;
use App\Services\ResellerLoyaltyService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ResellerPortalController extends Controller
{
    public function __construct(
        private readonly ResellerLoyaltyService $loyaltyService,
    ) {}

    public function index(Request $request)
    {
        if ($request->session()->has('reseller_portal_id')) {
            return redirect()->route('reseller-portal.dashboard');
        }

        return view('public.reseller-portal.login');
    }

    /**
     * Connexion par lien secret (envoyé par la boutique). Le numéro de téléphone
     * seul n'est plus accepté : il est connu de tous et ne prouve rien.
     */
    public function access(Request $request, string $token)
    {
        $reseller = strlen($token) === 48
            ? Reseller::where('is_active', true)->where('portal_token', $token)->first()
            : null;

        if (! $reseller) {
            return redirect()->route('reseller-portal.index')
                ->withErrors(['link' => 'Ce lien n\'est pas valide ou a été remplacé. Demandez un nouveau lien à votre boutique.']);
        }

        $request->session()->regenerate(); // prevent session fixation
        $request->session()->put('reseller_portal_id', $reseller->id);
        $request->session()->put('reseller_portal_name', $reseller->company_name);
        $request->session()->put('reseller_portal_token', $reseller->portal_token);

        return redirect()->route('reseller-portal.dashboard');
    }

    public function dashboard(Request $request)
    {
        $resellerId = $request->session()->get('reseller_portal_id');
        if (! $resellerId) {
            return redirect()->route('reseller-portal.index')
                ->with('info', 'Veuillez vous connecter pour accéder à votre espace.');
        }

        $reseller = Reseller::find($resellerId);
        if (! $reseller || ! $reseller->is_active) {
            $request->session()->forget(['reseller_portal_id', 'reseller_portal_name', 'reseller_portal_token']);
            return redirect()->route('reseller-portal.index')
                ->withErrors(['link' => 'Ce compte n\'est plus actif.']);
        }

        // Lien régénéré par la boutique : les sessions ouvertes avec l'ancien lien tombent.
        if (! $reseller->portal_token || ! hash_equals($reseller->portal_token, (string) $request->session()->get('reseller_portal_token'))) {
            $request->session()->forget(['reseller_portal_id', 'reseller_portal_name', 'reseller_portal_token']);
            return redirect()->route('reseller-portal.index')
                ->withErrors(['link' => 'Ce lien a été remplacé. Demandez un nouveau lien à votre boutique.']);
        }

        try {
            $startDate = $request->filled('start_date')
                ? Carbon::parse($request->get('start_date'))->format('Y-m-d')
                : Carbon::now()->subMonths(3)->format('Y-m-d');
            $endDate = $request->filled('end_date')
                ? Carbon::parse($request->get('end_date'))->format('Y-m-d')
                : Carbon::now()->format('Y-m-d');
        } catch (\Exception) {
            $startDate = Carbon::now()->subMonths(3)->format('Y-m-d');
            $endDate   = Carbon::now()->format('Y-m-d');
        }

        // Boutiques où le revendeur a acheté : relevé complet par défaut, filtrable par boutique.
        $shops = Shop::whereIn('id', Sale::withoutGlobalScope('shop')
                ->where('reseller_id', $reseller->id)
                ->select('shop_id'))
            ->orderBy('name')
            ->get(['id', 'name']);
        $shopId = $shops->contains('id', $request->integer('shop_id')) ? $request->integer('shop_id') : null;

        [
            'openingBalance' => $openingBalance,
            'movements'      => $movements,
            'payments'       => $payments,
            'summary'        => $summary,
        ] = $this->loyaltyService->buildStatement($reseller, $startDate, $endDate, $shopId);
        // Le solde vient de buildStatement : acomptes versés à la vente + règlements,
        // chacun à sa date (la somme des seuls ResellerPayments surévaluerait la dette).

        // Ventes à crédit non soldées
        $unpaidSales = Sale::withoutGlobalScope('shop')
            ->where('reseller_id', $reseller->id)
            ->where('payment_status', 'credit')
            ->where('amount_due', '>', 0)
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->with(['items.product', 'shop'])
            ->orderBy('created_at', 'desc')
            ->get();

        return view('public.reseller-portal.dashboard', compact(
            'reseller', 'movements', 'payments', 'unpaidSales',
            'openingBalance', 'summary', 'startDate', 'endDate', 'shops', 'shopId'
        ));
    }

    public function logout(Request $request)
    {
        $request->session()->forget(['reseller_portal_id', 'reseller_portal_name', 'reseller_portal_token']);
        return redirect()->route('reseller-portal.index')
            ->with('success', 'Vous avez été déconnecté.');
    }
}
