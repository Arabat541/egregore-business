<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Category;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\ResellerLoyaltyBonus;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\User;
use App\Services\ResellerLoyaltyService;
use App\Services\ResellerMergeService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Écrans « Réparateurs » : fiche, liste, formulaire, fidélité, relevé PDF, fusion. */
final class ResellerScreensTest extends TestCase
{
    private User $admin;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->shop  = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
    }

    private function reseller(string $name = 'ACME', array $extra = []): Reseller
    {
        static $n = 0;
        $n++;

        return Reseller::create(array_merge([
            'company_name' => $name, 'contact_name' => 'Jean', 'phone' => '07000000' . str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'credit_limit' => 1_000_000, 'credit_allowed' => true, 'is_active' => true,
        ], $extra));
    }

    private function sale(Reseller $reseller, float $total, float $paid, string $at, int $items = 0): Sale
    {
        static $num = 0;
        $sale = Sale::create([
            'invoice_number' => 'FAC-TEST-' . (++$num),
            'shop_id' => $this->shop->id, 'user_id' => $this->admin->id, 'reseller_id' => $reseller->id,
            'client_type' => 'reseller', 'subtotal' => $total, 'discount_amount' => 0, 'tax_amount' => 0,
            'total_amount' => $total, 'amount_paid' => $paid, 'amount_given' => $paid,
            'amount_due' => $total - $paid, 'payment_status' => $paid < $total ? 'credit' : 'paid', 'payment_method' => 'cash',
        ]);
        $sale->forceFill(['created_at' => $at])->save();

        if ($items > 0) {
            $category = Category::firstOrCreate(['slug' => 'ecrans'], ['name' => 'Écrans', 'is_active' => true]);
            $product  = Product::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $category->id, 'name' => 'Écran A12']);
            SaleItem::create([
                'sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => 2,
                'unit_price' => $total / 2, 'discount' => 0, 'total_price' => $total,
            ]);
        }

        return $sale;
    }

    // 1. Relevé PDF : produits dans la cellule de la facture, acompte sur la même ligne, tableau découpé
    public function test_statement_pdf_lists_products_inline_merges_deposit_and_splits_the_table(): void
    {
        $reseller = $this->reseller();
        for ($i = 1; $i <= 30; $i++) {
            $this->sale($reseller, 10_000, 10_000, sprintf('2026-03-%02d 10:00:00', min($i, 28)), 1);
        }

        $st = app(ResellerLoyaltyService::class)->buildStatement($reseller, '2026-03-01', '2026-03-31');
        $html = view('admin.resellers.statement-pdf', $st + [
            'reseller' => $reseller, 'startDate' => '2026-03-01', 'endDate' => '2026-03-31',
            'shopName' => 'Boutique', 'shopAddress' => '', 'shopPhone' => '', 'shopId' => null,
        ])->render();

        $this->assertStringNotContainsString('>Qté<', $html, 'Plus de colonne Qté : les produits sont dans la cellule de la facture');
        $this->assertStringContainsString('2 × Écran A12', $html);
        $this->assertStringContainsString('payé à la vente', $html, 'Acompte fusionné avec sa facture');
        $this->assertStringNotContainsString('ACP-', $html, 'Plus de ligne d\'acompte séparée');
        $this->assertSame(2, substr_count($html, 'class="movements-table"'), '30 mouvements → 2 tableaux de 25 au plus');
        $this->assertSame(1, substr_count($html, '<td>Créance de clôture</td>'));
    }

    // 2. « Verser tous les bonus » : la fenêtre existe et verse les bonus dus
    public function test_pay_all_bonuses_pays_every_due_bonus_of_the_year(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $gold   = $this->reseller('Or SARL');
        $bronze = $this->reseller('Petit SARL');
        $this->sale($gold, 1_200_000, 1_200_000, '2026-05-10 10:00:00');
        $this->sale($bronze, 100_000, 100_000, '2026-05-10 10:00:00');

        $this->actingAs($this->admin)->get(route('admin.resellers.loyalty', ['year' => 2026]))
            ->assertOk()->assertSee('id="payAllBonusModal"', false);

        $this->actingAs($this->admin)->post(route('admin.resellers.pay-all-bonuses'), ['year' => 2026, 'payment_method' => 'cash'])
            ->assertSessionHas('success', fn($m) => str_contains($m, '1 bonus') && str_contains($m, '36 000'));

        $this->assertSame('paid', ResellerLoyaltyBonus::where('reseller_id', $gold->id)->value('status'));
        $this->assertSame(0, ResellerLoyaltyBonus::where('reseller_id', $bronze->id)->count());
        $this->travelBack();
    }

    // 3. Champs sans colonne retirés du formulaire et de l'affichage
    public function test_form_no_longer_offers_fields_that_are_never_saved(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.resellers.create'))->assertOk()->getContent();

        foreach (['reseller_code', 'default_discount', 'payment_terms_days'] as $field) {
            $this->assertStringNotContainsString('name="' . $field . '"', $html);
        }
        $show = $this->actingAs($this->admin)->get(route('admin.resellers.show', $this->reseller()))->getContent();
        $this->assertStringNotContainsString('<th>Code</th>', $show);
    }

    // 4. Fidélité de la fiche : mêmes chiffres que la page Fidélité (montants payés de l'année)
    public function test_show_page_loyalty_uses_the_real_figures_of_the_year(): void
    {
        $reseller = $this->reseller('ACME', ['total_purchases_year' => 0, 'loyalty_bonus_rate' => 0]); // compteurs périmés
        $this->sale($reseller, 1_500_000, 1_200_000, now()->startOfYear()->addMonth()->toDateTimeString());

        $html = $this->actingAs($this->admin)->get(route('admin.resellers.show', $reseller))->assertOk()->getContent();

        $this->assertStringContainsString('1 500 000 F', $html, 'Achats de l\'année');
        $this->assertStringContainsString('1 200 000 F', $html, 'Payé dans l\'année (base du bonus)');
        $this->assertStringContainsString('>Or<', $html);
        $this->assertStringContainsString('3%', $html);
        $this->assertStringContainsString('36 000 F', $html, 'Bonus = 3 % de 1 200 000');
    }

    // 5. « Crédit disponible » : une seule valeur, jamais négative
    public function test_available_credit_is_never_negative_on_show_page(): void
    {
        $reseller = $this->reseller('ACME', ['credit_limit' => 1_500, 'current_debt' => 54_500]);

        $html = $this->actingAs($this->admin)->get(route('admin.resellers.show', $reseller))->assertOk()->getContent();

        $this->assertStringNotContainsString('-53 000', $html);
    }

    // 6. Suppression : bouton seulement sans vente, message juste
    public function test_delete_button_only_for_resellers_without_sales_with_honest_message(): void
    {
        $withSales = $this->reseller('Avec Ventes');
        $this->sale($withSales, 5_000, 5_000, now()->toDateTimeString());
        $empty = $this->reseller('Sans Vente');

        $html = $this->actingAs($this->admin)->get(route('admin.resellers.index'))->assertOk()->getContent();

        $this->assertStringContainsString('action="' . route('admin.resellers.destroy', $empty) . '"', $html);
        $this->assertStringNotContainsString('action="' . route('admin.resellers.destroy', $withSales) . '"', $html);
        $this->assertStringNotContainsString('Son historique de ventes est conservé', $html);
    }

    // 7. Bonus imputé sur la dette : refusé s'il dépasse la dette (rien ne se perd)
    public function test_bonus_on_credit_larger_than_debt_is_refused(): void
    {
        $reseller = $this->reseller('ACME', ['current_debt' => 10_000]);
        $this->sale($reseller, 10_000, 0, '2025-03-01 10:00:00');
        $this->sale($reseller, 1_000_000, 1_000_000, '2025-06-15 10:00:00'); // bonus 2025 : 30 000

        $this->actingAs($this->admin)->post(route('admin.resellers.pay-bonus'), [
            'reseller_id' => $reseller->id, 'year' => 2025, 'payment_method' => 'credit',
        ])->assertSessionHas('error', fn($m) => str_contains($m, 'dépasse'));

        $this->assertSame(10_000.0, (float) $reseller->fresh()->current_debt);
        $this->assertSame(0, ResellerLoyaltyBonus::where('status', 'paid')->count());
    }

    // 9. Doublons : même téléphone écrit autrement
    public function test_duplicates_suggest_same_phone_written_differently(): void
    {
        $a = $this->reseller('Atelier Kone', ['phone' => '07 08 09 10 11']);
        $b = $this->reseller('Kone Réparation', ['phone' => '0708091011']);
        $this->reseller('Autre', ['phone' => '0101010101']);

        $groups = app(ResellerMergeService::class)->suggestedDuplicates();

        $this->assertTrue($groups->contains(fn($g) => $g->resellers->pluck('id')->sort()->values()->all() === collect([$a->id, $b->id])->sort()->values()->all()));
    }

    // 10. Recherche explicite ; page Fidélité filtrée : totaux toutes boutiques signalés
    public function test_search_placeholder_and_loyalty_shop_filter_note(): void
    {
        $this->actingAs($this->admin)->get(route('admin.resellers.index'))
            ->assertSee('placeholder="Nom, contact ou téléphone"', false);

        $this->actingAs($this->admin)->get(route('admin.resellers.loyalty', ['shop_id' => $this->shop->id]))
            ->assertOk()->assertSee('toutes boutiques confondues');
    }

    // 5-6. Relevé de créance (Rapports) : paiements annulés hors total, factures soldées signalées
    public function test_report_statement_excludes_cancelled_payments_and_says_paid_invoices_are_not_listed(): void
    {
        $reseller = $this->reseller();
        $this->sale($reseller, 20_000, 0, now()->toDateTimeString());
        $base = ['reseller_id' => $reseller->id, 'user_id' => $this->admin->id, 'shop_id' => $this->shop->id,
                 'debt_before' => 20_000, 'debt_after' => 15_000, 'payment_method' => 'cash'];
        \App\Models\ResellerPayment::create($base + ['amount' => 5_000, 'cash_amount' => 5_000]);
        \App\Models\ResellerPayment::create($base + ['amount' => 7_000, 'cash_amount' => 7_000,
            'cancelled_at' => now(), 'cancelled_by' => $this->admin->id, 'cancellation_reason' => 'Erreur de saisie']);

        $html = $this->actingAs($this->admin)->get(route('admin.resellers.report-statement', $reseller))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#text-end text-success">5 000 F</td>#', $html, 'Total versements sans le paiement annulé');
        $this->assertStringNotContainsString('12 000 F', $html);
        $this->assertStringContainsString('Annulé', $html);
        $this->assertStringContainsString('factures soldées', $html);
    }
    // Page Fidélité : même nombre de requêtes quel que soit le nombre de réparateurs
    public function test_loyalty_page_query_count_does_not_grow_with_resellers(): void
    {
        $count = function (): int {
            $queries = 0;
            \Illuminate\Support\Facades\DB::listen(function () use (&$queries) { $queries++; });
            $this->actingAs($this->admin)->get(route('admin.resellers.loyalty', ['year' => 2026]))->assertOk();
            return $queries;
        };

        $a = $this->reseller('Alpha');
        $this->sale($a, 1_200_000, 1_200_000, '2026-05-10 10:00:00');
        $few = $count();

        foreach (['Beta', 'Gamma', 'Delta', 'Epsilon', 'Zeta'] as $name) {
            $this->sale($this->reseller($name), 100_000, 50_000, '2026-05-10 10:00:00');
        }
        $many = $count();

        $this->assertLessThanOrEqual($few + 2, $many, "Requêtes : {$few} pour 1 réparateur, {$many} pour 6");
    }

    // Page Fidélité : chiffres par réparateur inchangés après le calcul groupé
    public function test_loyalty_page_figures_per_reseller(): void
    {
        $gold   = $this->reseller('Orfèvre');
        $bronze = $this->reseller('Cuivre');
        $this->sale($gold, 1_500_000, 1_200_000, '2026-05-10 10:00:00');
        $this->sale($bronze, 100_000, 80_000, '2026-03-01 10:00:00');
        $this->sale($bronze, 999_000, 999_000, '2025-12-31 10:00:00'); // autre année : ignorée

        $service = app(ResellerLoyaltyService::class);
        $batch   = $service->getLoyaltyDataForMany(collect([$gold, $bronze]), 2026);

        $this->assertSame($service->getLoyaltyData($gold, 2026), $batch[$gold->id]);
        $this->assertSame(1_500_000.0, $batch[$gold->id]['total_purchases']);
        $this->assertSame(36_000.0, $batch[$gold->id]['bonus']);
        $this->assertSame(80_000.0, $batch[$bronze->id]['total_paid']);
    }

    public function test_loyalty_pdf_follows_year_and_shop_like_the_page(): void
    {
        $gold   = $this->reseller('Orfèvre');
        $bronze = $this->reseller('Cuivre');
        $this->sale($gold, 1_500_000, 1_200_000, '2026-05-10 10:00:00');
        $this->sale($bronze, 100_000, 80_000, '2026-03-01 10:00:00');
        $ailleurs = $this->reseller('Ailleurs SARL');
        $other = Shop::create(['name' => 'Boutique Cocody', 'code' => 'B2', 'is_active' => true]);
        Sale::create([
            'invoice_number' => 'FAC-AILLEURS', 'shop_id' => $other->id, 'user_id' => $this->admin->id, 'reseller_id' => $ailleurs->id,
            'client_type' => 'reseller', 'subtotal' => 50_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 50_000,
            'amount_paid' => 50_000, 'amount_given' => 50_000, 'amount_due' => 0, 'payment_status' => 'paid', 'payment_method' => 'cash',
            'created_at' => '2026-04-01 10:00:00',
        ]);
        $filters = ['year' => 2026, 'shop_id' => $this->shop->id];

        $data = new \ArrayObject();
        \Illuminate\Support\Facades\View::composer('admin.resellers.loyalty-pdf', function ($v) use ($data) { $data->exchangeArray($v->getData()); });

        $res = $this->actingAs($this->admin)->get(route('admin.resellers.loyalty-pdf', $filters))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        // Rangés du plus gros CA payé au plus petit ; le revendeur de l'autre boutique est exclu.
        $this->assertSame(['Orfèvre', 'Cuivre'], collect($data['rows'])->pluck('company_name')->all());
        $this->assertEquals(36_000, $data['stats']['total_bonus'] - collect($data['rows'])->last()['bonus']);

        $html = view('admin.resellers.loyalty-pdf', $data->getArrayCopy())->render();
        foreach (['Rapport de fidélité', 'Année 2026', 'Boutique : Boutique', 'Orfèvre', 'Or', '3%', '36 000', 'toutes boutiques confondues'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Ailleurs SARL', $html);

        // La page propose le choix de la boutique et le lien PDF avec les filtres.
        $this->get(route('admin.resellers.loyalty', $filters))->assertOk()
            ->assertSee('<option value="' . $this->shop->id . '" selected', false)
            ->assertSee(route('admin.resellers.loyalty-pdf', $filters));
    }
}
