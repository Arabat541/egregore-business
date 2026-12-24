<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Repair;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Shop;
use App\Support\QrSvg;

/**
 * Service pour la gestion des impressions thermiques
 * Format optimisé pour imprimantes 80mm (ESC/POS)
 */
class ThermalPrinterService
{
    // Largeur standard pour imprimante 80mm (48 caractères)
    const PAPER_WIDTH_80MM = 48;
    const PAPER_WIDTH_58MM = 32;

    protected int $paperWidth;
    protected array $settings;

    public function __construct()
    {
        $this->paperWidth = self::PAPER_WIDTH_80MM;
        $this->loadSettings();
    }

    /**
     * Charger les paramètres d'impression depuis la configuration
     */
    protected function loadSettings(): void
    {
        $this->settings = [
            'shop_name' => Setting::get('shop_name', Setting::get('company_name', 'EGREGORE BUSINESS')),
            'shop_address' => Setting::get('shop_address') ?: Setting::get('company_address', ''),
            'shop_phone' => Setting::get('shop_phone') ?: Setting::get('company_phone', ''),
            'shop_email' => Setting::get('shop_email', ''),
            'footer_message' => Setting::get('receipt_footer', 'Merci de votre confiance !'),
            'print_logo' => (string) Setting::get('print_logo', '1'),
            'show_qr_code' => Setting::get('receipt_show_qr', true),
            'warranty_days' => (int) Setting::get('repair_warranty_days', 7),
        ];
    }

    /**
     * Générer un QR Code en base64 pour inclusion dans le ticket
     */
    public function generateQrCode(string $data, int $size = 150): string
    {
        try {
            return 'data:image/svg+xml;base64,' . base64_encode(QrSvg::make($data, $size, 1));
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * Générer l'URL de suivi pour une réparation
     */
    public function getRepairTrackingUrl(Repair $repair): string
    {
        return route('track.repair-token', $repair->publicToken());
    }

    /**
     * Générer les données du ticket de réparation
     */
    public function getRepairTicketData(Repair $repair, array $options = []): array
    {
        $trackingUrl = $this->getRepairTrackingUrl($repair);
        $shop = Shop::find($repair->shop_id);

        return [
            // Coordonnées de la boutique d'abord, réglages de la société à défaut.
            'shop' => array_merge($this->settings, array_filter([
                'shop_name' => $shop?->name,
                'shop_address' => $shop?->address,
                'shop_phone' => $shop?->phone,
            ])),
            'repair' => $repair,
            'customer' => $repair->customer,
            'parts' => $repair->parts()->with('product')->get(),
            'qr_code' => $this->settings['show_qr_code'] ? $this->generateQrCode($trackingUrl) : null,
            'tracking_url' => $trackingUrl,
            'amount_given' => $options['amount_given'] ?? $repair->amount_paid,
            'change' => $options['change'] ?? 0,
            'print_date' => now(),
            'warranty_until' => $repair->delivered_at 
                ? $repair->delivered_at->addDays($this->settings['warranty_days']) 
                : now()->addDays($this->settings['warranty_days']),
        ];
    }

    /**
     * Générer les données du ticket de vente
     */
    public function getSaleTicketData(Sale $sale, array $options = []): array
    {
        $trackingUrl = route('track.receipt', $sale->publicToken());
        
        return [
            'shop' => $this->settings,
            'sale' => $sale,
            'customer' => $sale->customer,
            'items' => $sale->items()->with('product')->get(),
            'qr_code' => $this->settings['show_qr_code'] 
                ? $this->generateQrCode($trackingUrl) 
                : null,
            'tracking_url' => $trackingUrl,
            'amount_given' => $options['amount_given'] ?? $sale->total_amount,
            'change' => $options['change'] ?? 0,
            'print_date' => now(),
        ];
    }

    /**
     * Créer une ligne de séparation
     */
    public function separator(string $char = '-'): string
    {
        return str_repeat($char, $this->paperWidth);
    }

}
