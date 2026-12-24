<?php

declare(strict_types=1);

namespace Tests\Feature\Pdf;

use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\StockMovement;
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
            'admin.products.low-stock-pdf', 'admin.products.prices-pdf',
        ];

        return array_combine($views, array_map(fn ($v) => [$v], $views));
    }

    #[DataProvider('convertedViews')]
    public function test_pdf_view_extends_the_shared_layout(string $view): void
    {
        $src = (string) file_get_contents(resource_path('views/' . str_replace('.', '/', $view) . '.blade.php'));

        $this->assertStringContainsString("@extends('layouts.pdf'", $src);
        $this->assertStringNotContainsString('<html', $src);
    }


    /** @return array<string, array{string}> */
    public static function listRoutes(): array
    {
        $routes = [
            'admin.reports.sales.pdf', 'admin.reports.sales.products-pdf', 'admin.reports.repairs.pdf',
            'admin.reports.sav.pdf', 'admin.reports.stock.pdf', 'admin.reports.stock-evolution.pdf',
            'admin.reports.customers.pdf', 'admin.stock-movements.export-pdf', 'admin.cash-registers.export-pdf',
            'admin.expenses.pdf', 'admin.products.low-stock-pdf', 'admin.products.prices-pdf',
        ];

        return array_combine($routes, array_map(fn ($r) => [$r], $routes));
    }

    #[DataProvider('listRoutes')]
    public function test_pdf_generates_even_without_data_and_carries_the_page_count(string $route): void
    {
        $res = $this->actingAs($this->admin)->get(route($route))->assertOk();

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
}
