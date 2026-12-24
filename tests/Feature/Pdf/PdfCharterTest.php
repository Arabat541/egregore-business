<?php

declare(strict_types=1);

namespace Tests\Feature\Pdf;

use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderItem;
use App\Models\User;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Charte unique des PDF : modèle commun, identité de la boutique, pied paginé, poids. */
final class PdfCharterTest extends TestCase
{
    private Shop $shop;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);
        $this->shop = Shop::create(['name' => 'Boutique Plateau', 'code' => 'PLT', 'is_active' => true,
            'address' => 'Rue 12, Plateau', 'phone' => '0700000001']);
        $this->admin = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->admin->assignRole('admin');
    }

    /** Génère le PDF par sa route et renvoie le HTML de la vue rendue avec les mêmes données. */
    private function renderPdf(string $view, string $route, array $params = [], ?User $as = null): string
    {
        $data = new \ArrayObject();
        View::composer($view, function ($v) use ($data) { $data->exchangeArray($v->getData()); });
        $res = $this->actingAs($as ?? $this->admin)->get(route($route, $params))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));

        return view($view, $data->getArrayCopy())->render();
    }

    private function userAs(string $role): User
    {
        if ($role === 'admin') {
            return $this->admin;
        }
        $user = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function financialHtml(array $params = []): string
    {
        return $this->renderPdf('admin.reports.financial-pdf', 'admin.reports.financial.pdf', $params);
    }

    public function test_financial_pdf_extends_the_shared_layout_with_logo_and_identity(): void
    {
        $html = $this->financialHtml(['shop_id' => $this->shop->id]);

        $this->assertStringContainsString('images/logo.png', $html);
        $this->assertStringContainsString('Boutique Plateau', $html);
        $this->assertStringContainsString('Rue 12, Plateau', $html);
        $this->assertStringContainsString('Document confidentiel', $html);
        $this->assertStringContainsString('#0d6efd', $html);
        $this->assertStringNotContainsString('#6f42c1', $html); // ancien violet du rapport financier
    }

    /** Texte réellement écrit dans le PDF (DomPDF l'encode en UTF-16BE dans des flux compressés). */
    private function pdfText(string $pdf): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        $text = '';
        foreach ($streams[1] as $raw) {
            $text .= (string) @gzuncompress($raw);
        }

        return str_replace("\0", '', $text);
    }

    /** DomPDF ignore counter(pages) (« Page 1 / 0 ») : on lit le vrai contenu du fichier. */
    public function test_footer_prints_the_real_page_count(): void
    {
        $res = $this->actingAs($this->admin)->get(route('admin.reports.financial.pdf'))->assertOk();

        $this->assertStringContainsString('Page 1 / 1', $this->pdfText((string) $res->getContent()));
    }

    public function test_all_shops_header_falls_back_to_company_settings(): void
    {
        Setting::set('company_name', 'Ma Société Test');

        $html = $this->financialHtml();

        $this->assertStringContainsString('Ma Société Test', $html);
        $this->assertStringNotContainsString('Rue 12, Plateau', $html);
    }

    public function test_admin_filtering_another_shop_sees_that_shop_in_the_header(): void
    {
        $other = Shop::create(['name' => 'Boutique Cocody', 'code' => 'COC', 'is_active' => true]);

        $html = $this->financialHtml(['shop_id' => $other->id]);

        $this->assertMatchesRegularExpression('/pdf-shop-name[^>]*>\s*Boutique Cocody/', $html);
    }

    public function test_shop_without_address_or_phone_prints_no_empty_contact_line(): void
    {
        $bare = Shop::create(['name' => 'Boutique Nue', 'code' => 'NUE', 'is_active' => true]);

        $html = $this->financialHtml(['shop_id' => $bare->id]);

        $this->assertStringContainsString('Boutique Nue', $html);
        $this->assertStringNotContainsString('class="pdf-contact"', $html);
    }

    /** DomPDF porte la marge @page sur <html> : la remettre à zéro (html ou étoile) colle le contenu aux bords. */
    public function test_page_margins_are_not_cancelled_by_a_universal_reset(): void
    {
        $html = $this->financialHtml();

        $this->assertMatchesRegularExpression('/@page\s*\{\s*margin:\s*\d+mm/', $html);
        $this->assertDoesNotMatchRegularExpression('/(^|[\s},])(\*|html)\s*(,[^{}]*)?\{[^}]*margin/', $html);
    }

    public function test_fonts_are_subset_so_a_one_page_report_stays_light(): void
    {
        $res = $this->actingAs($this->admin)->get(route('admin.reports.financial.pdf'))->assertOk();

        $this->assertLessThan(200_000, strlen((string) $res->getContent()));
    }

    public function test_zero_amounts_have_no_minus_sign(): void
    {
        $html = $this->financialHtml(['start_date' => '2001-01-01', 'end_date' => '2001-01-31']);

        $this->assertDoesNotMatchRegularExpression('/>\s*-0\s*</', $html);
    }
/** @return array<string, array{string}> */
    public static function convertedViews(): array
    {
        $views = [
            'admin.reports.financial-pdf', 'admin.reports.sales-pdf', 'admin.reports.sales-products-pdf',
            'admin.reports.repairs-pdf', 'admin.reports.sav-pdf', 'admin.reports.stock-pdf',
            'admin.reports.stock-evolution-pdf', 'admin.reports.customers-pdf', 'admin.stock-movements.pdf',
            'admin.cash-registers.pdf', 'admin.cash-registers.show-pdf', 'admin.expenses.pdf',
            'admin.products.low-stock-pdf', 'admin.products.prices-pdf', 'admin.products.catalogue-pdf',
            'admin.customers.statement-pdf', 'admin.resellers.statement-pdf', 'admin.resellers.loyalty-pdf',
            'resellers.debts-pdf', 'admin.suppliers.order-pdf', 'admin.suppliers.order-pdf-detail',
            'admin.suppliers.orders-pdf', 'admin.inventory.print-list', 'stock-transfers.list-pdf',
            'stock-transfers.slip-pdf', 'repairs.list-pdf', 'sav.list-pdf', 'cashier.sales.pdf',
        ];

        return array_combine($views, array_map(fn ($v) => [$v], $views));
    }

    #[DataProvider('convertedViews')]
    public function test_pdf_view_extends_the_shared_layout(string $view): void
    {
        $src = (string) file_get_contents(resource_path('views/' . str_replace('.', '/', $view) . '.blade.php'));

        $this->assertStringContainsString("@extends('layouts.pdf'", $src);
        $this->assertStringNotContainsString('<html', $src);
        $this->assertDoesNotMatchRegularExpression('/display:\s*(flex|grid)/', $src); // DomPDF ne les gère pas
    }


    /** @return array<string, array{string, string}> route et rôle */
    public static function listRoutes(): array
    {
        $routes = [
            'admin.reports.sales.pdf', 'admin.reports.sales.products-pdf', 'admin.reports.repairs.pdf',
            'admin.reports.sav.pdf', 'admin.reports.stock.pdf', 'admin.reports.stock-evolution.pdf',
            'admin.reports.customers.pdf', 'admin.stock-movements.export-pdf', 'admin.cash-registers.export-pdf',
            'admin.expenses.pdf', 'admin.products.low-stock-pdf', 'admin.products.prices-pdf', 'admin.products.pdf',
        ];

        $admin = array_merge($routes, ['admin.resellers.debts-pdf', 'admin.resellers.loyalty-pdf',
            'admin.suppliers.orders.list-pdf', 'admin.stock-transfers.pdf', 'sav.pdf']);
        $cashier = ['cashier.reseller-payments.debts-pdf', 'cashier.stock-transfers.pdf', 'cashier.repairs.pdf',
            'cashier.sales.export-pdf'];

        return array_combine($admin, array_map(fn ($r) => [$r, 'admin'], $admin))
            + array_combine($cashier, array_map(fn ($r) => [$r, 'caissiere'], $cashier))
            + ['technician.repairs.pdf' => ['technician.repairs.pdf', 'technicien']];
    }

    #[DataProvider('listRoutes')]
    public function test_pdf_generates_even_without_data_and_carries_the_page_count(string $route, string $role): void
    {
        $res = $this->actingAs($this->userAs($role))->get(route($route))->assertOk();

        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $this->assertStringContainsString('Page 1 / ', $this->pdfText((string) $res->getContent()));
    }

    public function test_long_movement_journal_repeats_its_columns_and_translates_reason_codes(): void
    {
        $product = Product::factory()->create(['shop_id' => $this->shop->id]);
        foreach (range(1, 60) as $i) {
            StockMovement::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'product_id' => $product->id,
                'user_id' => $this->admin->id, 'type' => 'sale_cancel', 'quantity' => 1, 'quantity_before' => $i,
                'quantity_after' => $i + 1, 'reason' => 'sale_cancelled']);
        }

        $html = $this->renderPdf('admin.stock-movements.pdf', 'admin.stock-movements.export-pdf');
        $this->assertSame(3, substr_count($html, '<thead')); // 60 lignes = 3 tableaux de 25 au plus
        $this->assertStringContainsString('Annulation de vente', $html);
        $this->assertStringNotContainsString('sale_cancelled', $html);

        $text = $this->pdfText((string) $this->actingAs($this->admin)->get(route('admin.stock-movements.export-pdf'))->getContent());
        $this->assertMatchesRegularExpression('/Page 2 \/ [2-9]/', $text);
    }

    public function test_sales_report_without_products_does_not_say_top_zero(): void
    {
        $html = $this->renderPdf('admin.reports.sales-pdf', 'admin.reports.sales.pdf');

        $this->assertStringNotContainsString('Top 0', $html);
        $this->assertStringContainsString('Produits vendus', $html);
    }

    public function test_cash_register_detail_uses_the_transaction_type_and_balances(): void
    {
        $register = CashRegister::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'user_id' => $this->admin->id,
            'date' => now()->toDateString(), 'opening_balance' => 10_000, 'status' => 'open', 'opened_at' => now()]);
        foreach ([['income', 'sale'], ['expense', 'adjustment']] as [$type, $category]) {
            CashTransaction::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'cash_register_id' => $register->id,
                'user_id' => $this->admin->id, 'type' => $type, 'category' => $category, 'amount' => 900_000,
                'payment_method' => 'cash', 'description' => 'Opération ' . $type]);
        }

        $html = $this->renderPdf('admin.cash-registers.show-pdf', 'admin.cash-registers.show-pdf', ['cashRegister' => $register->id]);

        $this->assertMatchesRegularExpression('/Sortie.*Ajustement.*Opération expense.*Espèces.*−900 000/s', $html);
        $this->assertStringNotContainsString('adjustment', $html);
        $this->assertStringNotContainsString('1 800 000', $html);
        $this->assertMatchesRegularExpression('/Mouvement net \(entrées − sorties\)[^<]*<\/td>\s*<td[^>]*>\s*0 F/', $html);
        // Fond 10 000 + mouvement net 0 = solde attendu
        $this->assertSame(10_000.0, (float) $register->fresh()->calculated_balance);
        $this->assertStringContainsString('10 000 F', $html);
        $this->assertStringContainsString('Rue 12, Plateau', $html);
    }

    /** L'accesseur Product::profit_margin (un %) masquait la marge en francs calculée par la requête. */
    public function test_most_profitable_products_show_the_margin_in_francs(): void
    {
        Product::factory()->create(['shop_id' => $this->shop->id, 'name' => 'iPhone 14', 'quantity_in_stock' => 5,
            'purchase_price' => 750000, 'normal_price' => 900000]);

        $pdf = $this->renderPdf('admin.reports.stock-pdf', 'admin.reports.stock.pdf');
        $this->assertStringContainsString('<td class="num pos bold">150 000</td>', $pdf);

        $this->actingAs($this->admin)->get(route('admin.reports.stock'))->assertOk()
            ->assertSee('<td class="text-end text-success fw-bold">150 000</td>', false);
    }

    /** Le total des dépenses inclut les rejetées : le document doit le dire. */
    public function test_expenses_total_says_it_includes_rejected_ones(): void
    {
        $html = $this->renderPdf('admin.expenses.pdf', 'admin.expenses.pdf');

        $this->assertStringContainsString('Total, rejetées comprises', $html);
    }

    private function reseller(): Reseller
    {
        return Reseller::create(['company_name' => 'Ets Bamba', 'contact_name' => 'Bamba', 'phone' => '0701020304',
            'credit_limit' => 50_000, 'current_debt' => 15_000, 'is_active' => true]);
    }

    public function test_reseller_statements_show_payment_methods_in_french(): void
    {
        $reseller = $this->reseller();
        ResellerPayment::create(['reseller_id' => $reseller->id, 'user_id' => $this->admin->id, 'shop_id' => $this->shop->id,
            'amount' => 3_000, 'cash_amount' => 3_000, 'debt_before' => 18_000, 'debt_after' => 15_000, 'payment_method' => 'mobile_money']);

        foreach (['admin.customers.statement-pdf' => 'admin.resellers.report-statement.pdf',
            'admin.resellers.statement-pdf' => 'admin.resellers.export-statement'] as $view => $route) {
            $html = $this->renderPdf($view, $route, ['reseller' => $reseller->id, 'shop_id' => $this->shop->id]);

            $this->assertStringContainsString('class="kpi-bar"', $html);
            $this->assertStringContainsString('Mobile Money', $html);
            $this->assertStringNotContainsString('mobile_money', $html);
            $this->assertMatchesRegularExpression('/pdf-shop-name[^>]*>\s*Boutique Plateau/', $html);
            $this->assertStringNotContainsString('Document confidentiel', $html); // remis au réparateur
        }
    }

    public function test_cashier_sales_list_shows_her_shop_and_french_payment_methods(): void
    {
        $cashier = $this->userAs('caissiere');
        Sale::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'user_id' => $cashier->id, 'invoice_number' => 'FAC-1',
            'client_type' => 'walk-in', 'subtotal' => 5_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 5_000,
            'amount_paid' => 5_000, 'amount_given' => 5_000, 'amount_due' => 0, 'payment_status' => 'paid', 'payment_method' => 'cash']);

        $html = $this->renderPdf('cashier.sales.pdf', 'cashier.sales.export-pdf', [], $cashier);

        $this->assertMatchesRegularExpression('/pdf-shop-name[^>]*>\s*Boutique Plateau/', $html);
        $this->assertStringContainsString('<td>Espèces</td>', $html);
        $this->assertStringNotContainsString('Cash', $html);
    }

    public function test_transfer_slip_header_shows_the_origin_shop(): void
    {
        $to = Shop::create(['name' => 'Boutique Cocody', 'code' => 'COC', 'is_active' => true]);
        $transfer = StockTransfer::withoutGlobalScopes()->create(['reference' => 'TR-1', 'from_shop_id' => $this->shop->id,
            'to_shop_id' => $to->id, 'user_id' => $this->admin->id, 'status' => 'pending']);
        $product = Product::factory()->create(['shop_id' => $this->shop->id]);
        StockTransferItem::create(['stock_transfer_id' => $transfer->id, 'product_id' => $product->id, 'quantity' => 3, 'purchase_price' => 1_000]);

        $html = $this->renderPdf('stock-transfers.slip-pdf', 'admin.stock-transfers.slip', ['stockTransfer' => $transfer->id]);

        $this->assertMatchesRegularExpression('/pdf-shop-name[^>]*>\s*Boutique Plateau/', $html);
        $this->assertStringContainsString('Boutique Cocody', $html);
    }

    public function test_inventory_sheet_keeps_its_blank_columns_and_signatures(): void
    {
        $inventory = Inventory::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'user_id' => $this->admin->id,
            'reference' => 'INV-1', 'status' => 'in_progress']);
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'name' => 'Batterie A52']);
        InventoryItem::create(['inventory_id' => $inventory->id, 'product_id' => $product->id, 'theoretical_quantity' => 7]);

        $html = $this->renderPdf('admin.inventory.print-list', 'admin.inventory.print-list', ['inventory' => $inventory->id]);

        foreach (['Batterie A52', 'Physique', 'Notes', 'Effectué par', 'Boutique Plateau'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertSame(2, substr_count($html, 'class="fill"'));

        // Les cases vides restent titrées sur chaque bloc de 25 lignes.
        foreach (Product::factory()->count(30)->create(['shop_id' => $this->shop->id, 'category_id' => $product->category_id]) as $extra) {
            InventoryItem::create(['inventory_id' => $inventory->id, 'product_id' => $extra->id, 'theoretical_quantity' => 1]);
        }
        $html = $this->renderPdf('admin.inventory.print-list', 'admin.inventory.print-list', ['inventory' => $inventory->id]);
        $this->assertSame(2, substr_count($html, '>Physique<'));
    }

    /** Le bon part chez le fournisseur : « urgent » seulement s'il y a une rupture, et pas « confidentiel ». */
    public function test_purchase_order_is_urgent_only_when_a_product_is_out_of_stock(): void
    {
        $supplier = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        $order = SupplierOrder::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'supplier_id' => $supplier->id,
            'user_id' => $this->admin->id, 'reference' => 'BC-1', 'status' => 'draft', 'order_date' => today(), 'total_amount' => 5_000]);
        $product = Product::factory()->create(['shop_id' => $this->shop->id, 'quantity_in_stock' => 4]);
        SupplierOrderItem::create(['supplier_order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'quantity_ordered' => 5, 'unit_price' => 1_000, 'total_price' => 5_000]);
        $render = fn () => $this->renderPdf('admin.suppliers.order-pdf', 'admin.suppliers.orders.purchase-pdf', ['order' => $order->id]);

        $html = $render();
        $this->assertStringNotContainsStringIgnoringCase('urgent', $html);
        $this->assertStringNotContainsString('Document confidentiel', $html);
        $this->assertMatchesRegularExpression('/pdf-shop-name[^>]*>\s*Boutique Plateau/', $html);

        $product->update(['quantity_in_stock' => 0]);
        $html = $render();
        $this->assertStringContainsStringIgnoringCase('commande urgente', $html);
        // Le fournisseur ne voit pas les niveaux de stock.
        $this->assertStringNotContainsString('Stock actuel', $html);
        $this->assertStringNotContainsStringIgnoringCase('rupture', $html);

        $this->shop->update(['email' => 'plateau@example.test']);
        $detail = $this->renderPdf('admin.suppliers.order-pdf-detail', 'admin.suppliers.orders.pdf', ['order' => $order->id]);
        $this->assertStringContainsString('5 000 F', $detail);
        $this->assertStringNotContainsString('FCFA', $detail);
        $this->assertStringContainsString('plateau@example.test', $detail);
    }

    /** Document signé : ouverture, mouvements du plus ancien au plus récent, clôture. L'écran reste du plus récent au plus ancien. */
    public function test_reseller_statement_pdf_is_chronological_while_the_screen_is_newest_first(): void
    {
        $reseller = $this->reseller();
        foreach (['FAC-ANCIENNE' => 3, 'FAC-RECENTE' => 1] as $number => $daysAgo) {
            Sale::create(['shop_id' => $this->shop->id, 'invoice_number' => $number, 'user_id' => $this->admin->id,
                'reseller_id' => $reseller->id, 'client_type' => 'reseller', 'subtotal' => 5_000, 'total_amount' => 5_000,
                'amount_paid' => 2_000, 'amount_due' => 3_000, 'payment_status' => 'credit', 'payment_method' => 'cash',
            ])->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        }
        foreach ([3 => 1_111, 1 => 1_222] as $daysAgo => $amount) {
            ResellerPayment::create(['reseller_id' => $reseller->id, 'user_id' => $this->admin->id, 'shop_id' => $this->shop->id,
                'amount' => $amount, 'cash_amount' => $amount, 'debt_before' => 9_000, 'debt_after' => 5_000, 'payment_method' => 'cash',
            ])->forceFill(['created_at' => now()->subDays($daysAgo)->addHour()])->save();
        }
        $params = ['reseller' => $reseller->id, 'start_date' => now()->subDays(10)->toDateString(), 'end_date' => today()->toDateString()];

        $pdf = $this->renderPdf('admin.resellers.statement-pdf', 'admin.resellers.export-statement', $params);
        $this->assertMatchesRegularExpression('/ouverture.*FAC-ANCIENNE.*FAC-RECENTE.*clôture/su', $pdf);
        $this->assertSame(2, substr_count($pdf, 'acompte versé à la vente'), 'chaque acompte reste sur la ligne de sa facture');
        $history = substr($pdf, (int) strpos($pdf, 'Historique des paiements'));
        $this->assertMatchesRegularExpression('/1 111 F.*1 222 F/s', $history);

        $screen = (string) $this->actingAs($this->admin)->get(route('admin.resellers.statement', $params))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/FAC-RECENTE.*FAC-ANCIENNE/s', $screen);
    }

    /** Un paiement annulé reste visible (barré) mais ne compte ni dans le total ni dans le nombre de versements. */
    public function test_reseller_statement_excludes_cancelled_payments_on_screen_and_in_the_pdf(): void
    {
        $reseller = $this->reseller();
        $base = ['reseller_id' => $reseller->id, 'user_id' => $this->admin->id, 'shop_id' => $this->shop->id,
            'debt_before' => 20_000, 'debt_after' => 15_000, 'payment_method' => 'cash'];
        ResellerPayment::create($base + ['amount' => 5_000, 'cash_amount' => 5_000]);
        ResellerPayment::create($base + ['amount' => 7_000, 'cash_amount' => 7_000, 'cancelled_at' => now(), 'cancelled_by' => $this->admin->id]);

        $pages = [
            $this->renderPdf('admin.resellers.statement-pdf', 'admin.resellers.export-statement', ['reseller' => $reseller->id]),
            (string) $this->actingAs($this->admin)->get(route('admin.resellers.statement', $reseller))->assertOk()->getContent(),
        ];
        foreach ($pages as $html) {
            $this->assertStringNotContainsString('12 000 F', $html);
            $this->assertStringNotContainsString('2 versement(s)', $html);
            $this->assertStringContainsString('<del>7 000 F</del>', $html);
            $this->assertStringContainsString('Annulé', $html);
        }
    }
}
