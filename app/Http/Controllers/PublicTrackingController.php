<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Repair;
use App\Models\Sale;
use App\Models\Setting;
use Illuminate\Http\Request;

/**
 * Contrôleur pour les pages publiques de suivi
 * Accessibles via QR code sans authentification.
 *
 * SÉCURITÉ : Ces pages sont publiques — ne jamais exposer :
 *   - L'IMEI complet de l'appareil (masqué partiellement)
 *   - Le mot de passe de l'appareil (exclu du chargement)
 *   - Le numéro de téléphone complet du client (masqué partiellement)
 *   - Les prix d'achat ou marges
 *   - L'identité interne des employés
 */
class PublicTrackingController extends Controller
{
    /**
     * Masque partiellement un numéro de téléphone.
     * Ex: "0612345678" → "06****5678"
     */
    private function maskPhone(?string $phone): string
    {
        if (!$phone || strlen($phone) < 6) {
            return $phone ?? '';
        }
        $visible = 2;
        return substr($phone, 0, $visible)
            . str_repeat('*', max(0, strlen($phone) - $visible * 2))
            . substr($phone, -$visible);
    }

    /**
     * Masque un IMEI : affiche seulement les 4 derniers chiffres.
     * Ex: "356938035643809" → "***********3809"
     */
    private function maskImei(?string $imei): string
    {
        if (!$imei || strlen($imei) < 4) {
            return '****';
        }
        return str_repeat('*', strlen($imei) - 4) . substr($imei, -4);
    }

    /**
     * Afficher le suivi d'une réparation (vue publique via QR code)
     */
    /**
     * Suivi par numéro, tel que le client le saisit : les numéros se suivent et se
     * devinent, donc on n'affiche que l'avancement (ni nom, ni IMEI).
     */
    public function repair(string $ticket)
    {
        $repair = Repair::withoutGlobalScope('shop')->where('repair_number', $ticket)->firstOrFail();

        return $this->renderRepair($repair, identified: false);
    }

    /**
     * Suivi complet via le jeton secret du QR code (ticket / étiquette).
     */
    public function repairByToken(string $token)
    {
        $repair = Repair::withoutGlobalScope('shop')->where('public_token', $token)->firstOrFail();

        return $this->renderRepair($repair, identified: true);
    }

    private function renderRepair(Repair $repair, bool $identified)
    {
        // device_password est exclu (hidden). On ne charge pas 'technician' pour ne
        // pas exposer les noms d'employés.
        $repair->load(['customer' => fn ($q) => $q->withoutGlobalScope('shop')->select('id', 'first_name', 'last_name')]);

        $publicRepair = [
            'repair_number'     => $repair->repair_number,
            'status'            => $repair->status,
            'status_label'      => $repair->status_label,
            'status_color'      => $repair->status_color,
            'device_type'       => $repair->device_type,
            'device_brand'      => $repair->device_brand,
            'device_model'      => $repair->device_model,
            'device_imei_masked' => $identified ? $this->maskImei($repair->device_imei) : null,
            'customer_name'     => match (true) {
                !$identified       => null,
                (bool) $repair->customer => $repair->customer->first_name . ' ' . mb_substr((string) $repair->customer->last_name, 0, 1) . '.',
                default            => 'Client',
            },
            'estimated_completion_date' => $repair->estimated_completion_date,
        ];

        $settings = [
            'company_name'    => Setting::get('shop_name', 'EGREGORE BUSINESS'),
            'company_phone'   => Setting::get('shop_phone', ''),
            'company_address' => Setting::get('shop_address', ''),
            'company_email'   => Setting::get('shop_email', ''),
        ];

        return view('public.repair-tracking', compact('publicRepair', 'settings'));
    }

    /**
     * Reçu complet, via le jeton secret du QR code (reçus imprimés depuis le 10/12/2026).
     */
    public function receipt(string $token)
    {
        $sale = $this->publicSaleQuery()->where('public_token', $token)->firstOrFail();

        return $this->renderSale($sale, identified: true);
    }

    /**
     * Reçu par numéro de facture (anciens QR codes). Le numéro se devine :
     * l'identité du client est masquée.
     */
    public function sale(string $invoice)
    {
        $sale = $this->publicSaleQuery()->where('invoice_number', $invoice)->firstOrFail();

        return $this->renderSale($sale, identified: false);
    }

    private function publicSaleQuery()
    {
        // Ne pas charger 'user' pour ne pas exposer le nom de l'employé.
        // Pages publiques : le filtre « ma boutique » d'un employé connecté ne s'y
        // applique pas (sinon le QR d'une autre boutique répond « introuvable »).
        return Sale::withoutGlobalScope('shop')->with([
            'customer'      => fn ($q) => $q->withoutGlobalScope('shop')->select('id', 'first_name', 'last_name', 'phone'),
            'reseller:id,company_name,phone',
            'items.product' => fn ($q) => $q->withoutGlobalScope('shop')->select('id', 'name'),
        ]);
    }

    /**
     * "Kouamé Konan" → "Kouamé K." ; "Phone City" → "Phone C."
     */
    private function maskName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        if (count($parts) < 2) {
            return $name;
        }

        return $parts[0] . ' ' . mb_substr($parts[1], 0, 1) . '.';
    }

    private function renderSale(Sale $sale, bool $identified)
    {
        // Données publiques limitées (pas les prix d'achat)
        $publicSale = [
            'invoice_number'  => $sale->invoice_number,
            'created_at'      => $sale->created_at,
            'total_amount'    => $sale->total_amount,
            'payment_status'  => $sale->payment_status,
            'customer_name'   => $identified ? $sale->client_name : $this->maskName($sale->client_name),
            'customer_phone_masked' => $identified
                ? $this->maskPhone($sale->customer->phone ?? $sale->reseller->phone ?? null)
                : '',
            'items' => $sale->items->map(fn($i) => [
                'name'       => $i->product->name ?? 'Article',
                'quantity'   => $i->quantity,
                'unit_price' => $i->unit_price,
                'total'      => $i->total_price,
            ]),
        ];

        $settings = [
            'company_name'    => Setting::get('shop_name', 'EGREGORE BUSINESS'),
            'company_phone'   => Setting::get('shop_phone', ''),
            'company_address' => Setting::get('shop_address', ''),
            'company_email'   => Setting::get('shop_email', ''),
            'company_siret'   => Setting::get('shop_siret', ''),
        ];

        return view('public.sale-tracking', compact('publicSale', 'settings'));
    }
}
