<?php

declare(strict_types=1);

namespace Tests\Feature\Pdf;

use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\Repair;
use App\Models\Reseller;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Tickets imprimés depuis le navigateur : logo selon le réglage, libellés français, contenu complet. */
final class TicketCharterTest extends TestCase
{
    private Shop $shop;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $this->shop = Shop::create(['name' => 'Boutique Plateau', 'code' => 'PLT', 'is_active' => true]);
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
        CashRegister::create(['shop_id' => $this->shop->id, 'user_id' => $this->cashier->id, 'date' => today(),
            'opening_balance' => 0, 'status' => 'open', 'opened_at' => now()]);
    }

    private function repair(array $attributes = []): Repair
    {
        return Repair::create($attributes + ['shop_id' => $this->shop->id, 'repair_number' => 'REP-T-1',
            'customer_id' => Customer::factory()->create(['shop_id' => $this->shop->id])->id, 'created_by' => $this->cashier->id,
            'device_type' => 'phone', 'device_brand' => 'Samsung', 'device_model' => 'A10', 'reported_issue' => 'Écran cassé',
            'status' => Repair::STATUS_IN_REPAIR, 'final_cost' => 15_000, 'amount_paid' => 10_000]);
    }

    private function paymentUrl(array $attributes = []): string
    {
        $reseller = Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'Bamba', 'phone' => '0701020304',
            'credit_limit' => 50_000, 'current_debt' => 15_000, 'is_active' => true]);
        $payment = ResellerPayment::create($attributes + ['reseller_id' => $reseller->id, 'user_id' => $this->cashier->id,
            'shop_id' => $this->shop->id, 'amount' => 3_000, 'cash_amount' => 3_000, 'debt_before' => 18_000,
            'debt_after' => 15_000, 'payment_method' => 'cash']);

        return route('cashier.reseller-payments.receipt', [$reseller, $payment]);
    }

    private function url(string $ticket): string
    {
        return match ($ticket) {
            'vente' => route('cashier.sales.receipt', Sale::create(['shop_id' => $this->shop->id, 'invoice_number' => 'FAC-T-1',
                'user_id' => $this->cashier->id, 'client_type' => 'customer', 'subtotal' => 5_000, 'total_amount' => 5_000,
                'amount_paid' => 5_000, 'amount_due' => 0, 'payment_status' => 'paid', 'payment_method' => 'cash'])),
            'fiche réparation' => route('cashier.repairs.ticket', $this->repair()),
            'ticket réparation' => route('cashier.repairs.ticket', ['repair' => $this->repair(), 'format' => 'thermal']),
            default => $this->paymentUrl(),
        };
    }

    private function html(string $url): string
    {
        return (string) $this->actingAs($this->cashier)->get($url)->assertOk()->getContent();
    }

    public static function tickets(): array
    {
        return [['vente'], ['fiche réparation'], ['ticket réparation'], ['reçu de créance']];
    }

    #[DataProvider('tickets')]
    public function test_logo_follows_the_print_logo_setting(string $ticket): void
    {
        $url = $this->url($ticket);
        $this->assertStringContainsString('images/logo.png', $this->html($url));

        Setting::set('print_logo', '0');
        $this->assertStringNotContainsString('images/logo.png', $this->html($url));
    }

    #[DataProvider('tickets')]
    public function test_ticket_shows_the_shop_identity_then_the_company_settings(string $ticket): void
    {
        Setting::set('company_name', 'Société Mère');
        Setting::set('company_phone', '0100000000');
        $url = $this->url($ticket);
        $this->shop->update(['address' => 'Rue 12, Plateau', 'phone' => '0700000001']);
        $html = $this->html($url);

        $this->assertStringContainsString('Boutique Plateau', $html);
        $this->assertStringContainsString('Rue 12, Plateau', $html);
        $this->assertStringContainsString('0700000001', $html);
        $this->assertStringNotContainsString('Société Mère', $html);
        $this->assertStringNotContainsString('0100000000', $html);
    }

    /** Boutique sans coordonnées, et anciens réglages shop_* vides : le client garde un numéro à appeler. */
    #[DataProvider('tickets')]
    public function test_ticket_falls_back_to_the_company_contact(string $ticket): void
    {
        Setting::set('shop_phone', '');
        Setting::set('shop_address', '');
        Setting::set('company_phone', '0100000000');
        Setting::set('company_address', 'Avenue Mère');
        $html = $this->html($this->url($ticket));

        $this->assertStringContainsString('0100000000', $html);
        $this->assertStringContainsString('Avenue Mère', $html);
    }

    public function test_sale_ticket_shows_the_payment_method_in_french(): void
    {
        $html = $this->html($this->url('vente'));

        $this->assertStringContainsString('Espèces', $html);
        $this->assertStringNotContainsString('Cash<', $html);
    }

    /** La fiche lisait des champs qui n'existent pas : l'IMEI et les accessoires n'étaient jamais imprimés. */
    public function test_repair_sheet_prints_type_imei_and_accessories(): void
    {
        $html = $this->html(route('cashier.repairs.ticket', $this->repair([
            'device_imei' => '356789012345678', 'accessories_received' => ['Chargeur', 'Coque']])));

        $this->assertStringContainsString('Téléphone', $html);
        $this->assertStringNotContainsString('Phone<', $html);
        $this->assertStringContainsString('356789012345678', $html);
        $this->assertStringContainsString('Chargeur, Coque', $html);
    }

    #[DataProvider('statuses')]
    public function test_repair_ticket_prints_the_real_status(string $status, string $label): void
    {
        $html = $this->html(route('cashier.repairs.ticket', ['repair' => $this->repair(['status' => $status]), 'format' => 'thermal']));

        $this->assertStringContainsString($label, $html);
        $this->assertStringNotContainsString('EN ATTENTE', $html);
    }

    public static function statuses(): array
    {
        return [[Repair::STATUS_CANCELLED, 'ANNULÉ'], [Repair::STATUS_UNREPAIRABLE, 'NON RÉPARABLE'], [Repair::STATUS_IN_DIAGNOSIS, 'EN COURS DE DIAGNOSTIC']];
    }

    /** Le style force tout le texte en noir : un bandeau à fond noir était illisible. */
    public function test_cancelled_payment_banner_is_readable(): void
    {
        $html = $this->html($this->paymentUrl(['cancelled_at' => now(), 'cancelled_by' => $this->cashier->id]));

        $this->assertStringContainsString('PAIEMENT ANNULÉ', $html);
        $this->assertStringNotContainsString('background:#000', $html);
    }
}
