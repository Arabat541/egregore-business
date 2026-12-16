<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SupplierOrdersListTest extends TestCase
{
    public function test_summary_cards_cover_every_filtered_invoice_not_only_the_current_page(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $shop  = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $acme  = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        $other = Supplier::create(['company_name' => 'Autre', 'phone' => '0700000002', 'is_active' => true]);

        $n = 0;
        $make = function (Supplier $supplier, string $status, float $total) use ($shop, $admin, &$n) {
            SupplierOrder::withoutGlobalScopes()->create([
                'shop_id' => $shop->id, 'supplier_id' => $supplier->id, 'user_id' => $admin->id,
                'reference' => sprintf('FF-%04d', ++$n), 'status' => $status,
                'order_date' => today()->subDays($n)->toDateString(), 'total_amount' => $total,
            ]);
        };
        // ACME : 25 factures réceptionnées de 1 000 (2 pages de 20) + 2 brouillons. Un autre fournisseur à côté.
        for ($i = 0; $i < 25; $i++) {
            $make($acme, 'received', 1_000);
        }
        $make($acme, 'draft', 500);
        $make($acme, 'draft', 500);
        $make($other, 'received', 99_000);

        $cards = function (array $query) use ($admin) {
            $html = $this->actingAs($admin)->get(route('admin.suppliers.orders', $query))->assertOk()->getContent();
            preg_match_all('#<h3 class="mb-0">([^<]*)</h3>#', $html, $m);

            return array_map(fn($v) => trim(html_entity_decode($v)), $m[1]);
        };

        $expected = ['2', '0', '25', number_format(25_000, 0, ',', ' ')];
        $this->assertSame($expected, $cards(['supplier_id' => $acme->id]));
        $this->assertSame($expected, $cards(['supplier_id' => $acme->id, 'page' => 2]), 'Mêmes totaux sur chaque page');
    }

    public function test_supplier_page_statistics_count_every_invoice_not_only_the_last_ten(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $acme = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        foreach (array_merge(array_fill(0, 12, 'received'), ['draft', 'sent', 'cancelled']) as $i => $status) {
            SupplierOrder::withoutGlobalScopes()->create([
                'shop_id' => $shop->id, 'supplier_id' => $acme->id, 'user_id' => $admin->id,
                'reference' => sprintf('FF-%04d', $i + 1), 'status' => $status,
                'order_date' => today()->subDays($i)->toDateString(), 'total_amount' => 1_000,
            ]);
        }

        $html = $this->actingAs($admin)->get(route('admin.suppliers.show', $acme))->assertOk()->getContent();
        preg_match_all('#<h3 class="text-\w+ mb-0">([^<]*)</h3>#', $html, $m);

        $this->assertSame(['15', '12', '2'], array_map('trim', $m[1]), 'Commandes, reçues, en cours : toutes les factures du fournisseur');
    }

    private function lowStockSetup(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $admin->assignRole('admin');
        $shopA = Shop::create(['name' => 'Boutique A', 'code' => 'BA', 'is_active' => true]);
        $shopB = Shop::create(['name' => 'Boutique B', 'code' => 'BB', 'is_active' => true]);
        $supplier = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        $cat = \App\Models\Category::withoutGlobalScopes()->create(['name' => 'Écrans', 'slug' => 'ecrans', 'is_active' => true]);
        $mk = fn(Shop $s, string $name) => \App\Models\Product::withoutGlobalScopes()->create([
            'shop_id' => $s->id, 'category_id' => $cat->id, 'name' => $name, 'sku' => 'SKU-' . $name,
            'purchase_price' => 1_000, 'normal_price' => 2_000, 'quantity_in_stock' => 0, 'stock_alert_threshold' => 2, 'is_active' => true,
        ]);

        return [$admin, $shopA, $shopB, $supplier, $mk($shopA, 'EcranA'), $mk($shopA, 'BatterieA'), $mk($shopB, 'EcranB')];
    }

    public function test_products_to_order_can_be_filtered_by_shop(): void
    {
        [$admin, $shopA] = $this->lowStockSetup();

        $this->actingAs($admin)->get(route('admin.suppliers.low-stock', ['shop_id' => $shopA->id]))->assertOk()
            ->assertSee('EcranA')->assertDontSee('EcranB')
            ->assertSee('<option value="' . $shopA->id . '" selected', false);
    }

    public function test_saved_order_belongs_to_the_shop_of_its_products(): void
    {
        [$admin, $shopA, , $supplier, $a1, $a2] = $this->lowStockSetup();

        $response = $this->actingAs($admin)->post(route('admin.suppliers.generate-order'), [
            'supplier_id' => $supplier->id, 'save_order' => 1,
            'products' => [['id' => $a1->id, 'quantity' => 5], ['id' => $a2->id, 'quantity' => 3]],
        ]);

        $order = SupplierOrder::withoutGlobalScopes()->latest('id')->first();
        $this->assertNotNull($order);
        // Plus de PDF renvoyé en restant sur la page : on arrive sur la commande, avec un message.
        // Un second clic ne peut donc plus enregistrer une seconde commande.
        $response->assertRedirect(route('admin.suppliers.orders.show', $order))->assertSessionHas('success');
        $this->assertSame($shopA->id, (int) $order->shop_id, 'La commande appartient à la boutique des produits, pas à celle de l\'admin');
        $this->assertSame('draft', $order->status);
        $this->assertEquals(8_000, (float) $order->total_amount);
    }

    public function test_saving_one_order_for_products_of_two_shops_is_refused(): void
    {
        [$admin, , , $supplier, $a1, , $b1] = $this->lowStockSetup();

        $this->actingAs($admin)->from(route('admin.suppliers.low-stock'))->post(route('admin.suppliers.generate-order'), [
            'supplier_id' => $supplier->id, 'save_order' => 1,
            'products' => [['id' => $a1->id, 'quantity' => 5], ['id' => $b1->id, 'quantity' => 3]],
        ])->assertRedirect(route('admin.suppliers.low-stock'))->assertSessionHas('error');

        $this->assertSame(0, SupplierOrder::withoutGlobalScopes()->count());
    }

    public function test_saved_order_page_offers_the_purchase_order_pdf(): void
    {
        [$admin, , , $supplier, $a1] = $this->lowStockSetup();
        $this->actingAs($admin)->post(route('admin.suppliers.generate-order'), [
            'supplier_id' => $supplier->id, 'save_order' => 1, 'notes' => 'Livrer vite',
            'products' => [['id' => $a1->id, 'quantity' => 5]],
        ]);
        $order = SupplierOrder::withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->actingAs($admin)->get(route('admin.suppliers.orders.show', $order))->assertOk()
            ->assertSee(route('admin.suppliers.orders.purchase-pdf', $order), false);

        $pdf = $this->actingAs($admin)->get(route('admin.suppliers.orders.purchase-pdf', $order))->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $this->assertStringContainsString('Commande_' . $order->reference, (string) $pdf->headers->get('content-disposition'));
    }

    public function test_pdf_without_saving_is_still_downloaded_directly(): void
    {
        [$admin, , , $supplier, $a1] = $this->lowStockSetup();
        $r = $this->actingAs($admin)->post(route('admin.suppliers.generate-order'), [
            'supplier_id' => $supplier->id, 'products' => [['id' => $a1->id, 'quantity' => 5]],
        ])->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('content-type'));
        $this->assertSame(0, SupplierOrder::withoutGlobalScopes()->count());
    }

    public function test_suggested_quantity_tops_stock_up_to_twice_the_alert_threshold(): void
    {
        [$admin, $shopA] = $this->lowStockSetup(); // seuil 2, stock 0 => 4 (avant : toujours au moins 10)
        \App\Models\Product::withoutGlobalScopes()->create([
            'shop_id' => $shopA->id, 'name' => 'ConnecteurA', 'sku' => 'SKU-CONN', 'category_id' => \App\Models\Product::withoutGlobalScopes()->value('category_id'),
            'purchase_price' => 1_000, 'normal_price' => 2_000, 'quantity_in_stock' => 3, 'stock_alert_threshold' => 5, 'is_active' => true,
        ]); // seuil 5, stock 3 => 7

        $html = $this->actingAs($admin)->get(route('admin.suppliers.low-stock', ['shop_id' => $shopA->id]))->assertOk()->getContent();
        preg_match_all('/name="products\[\d+\]\[quantity\]"[^>]*value="(\d+)"/s', $html, $m);
        $this->assertSame(['4', '4', '7'], $m[1], 'BatterieA et EcranA (rupture, seuil 2), puis ConnecteurA (stock 3, seuil 5)');
    }

    public function test_products_to_order_can_be_searched_by_name_or_reference(): void
    {
        [$admin] = $this->lowStockSetup();
        $this->actingAs($admin)->get(route('admin.suppliers.low-stock'))->assertOk()
            ->assertSee('id="productSearch"', false)
            ->assertSee('data-search="ecrana sku-ecrana"', false);
    }

    private function ordersSetup(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $admin->assignRole('admin');
        $shopA = Shop::create(['name' => 'Boutique Plateau', 'code' => 'BP', 'is_active' => true]);
        $shopB = Shop::create(['name' => 'Boutique Yopougon', 'code' => 'BY', 'is_active' => true]);
        $acme  = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        $mk = fn(Shop $s, string $ref, string $status, float $total, string $date) => SupplierOrder::withoutGlobalScopes()->create([
            'shop_id' => $s->id, 'supplier_id' => $acme->id, 'user_id' => $admin->id, 'reference' => $ref,
            'status' => $status, 'order_date' => $date, 'total_amount' => $total,
        ]);

        return [$admin, $shopA, $shopB, $mk];
    }

    public function test_orders_list_shows_the_shop_and_can_be_filtered_by_shop(): void
    {
        [$admin, $shopA, $shopB, $mk] = $this->ordersSetup();
        $mk($shopA, 'FF-PLAT', 'received', 10_000, '2026-12-01');
        $mk($shopB, 'FF-YOP', 'received', 3_000, '2026-12-02');

        $this->actingAs($admin)->get(route('admin.suppliers.orders'))->assertOk()
            ->assertSee('Boutique Plateau')->assertSee('Boutique Yopougon');

        $html = $this->actingAs($admin)->get(route('admin.suppliers.orders', ['shop_id' => $shopA->id]))->assertOk()
            ->assertSee('FF-PLAT')->assertDontSee('FF-YOP')
            ->assertSee('<option value="' . $shopA->id . '" selected', false)->getContent();
        preg_match_all('#<h3 class="mb-0">([^<]*)</h3>#', $html, $m);
        $this->assertSame(number_format(10_000, 0, ',', ' '), trim(html_entity_decode(end($m[1]))), 'Le total suit la boutique choisie');
    }

    public function test_total_card_says_it_counts_received_invoices_only(): void
    {
        [$admin, $shopA, , $mk] = $this->ordersSetup();
        $mk($shopA, 'FF-1', 'draft', 7_000, '2026-12-01');

        $this->actingAs($admin)->get(route('admin.suppliers.orders'))->assertOk()
            ->assertSee('Total réceptionné (FCFA)');
    }

    public function test_orders_of_the_same_day_list_the_latest_first(): void
    {
        [$admin, $shopA, , $mk] = $this->ordersSetup();
        $mk($shopA, 'FF-MATIN', 'received', 1_000, '2026-12-05');
        $mk($shopA, 'FF-SOIR', 'received', 1_000, '2026-12-05');

        $this->actingAs($admin)->get(route('admin.suppliers.orders'))->assertOk()
            ->assertSeeInOrder(['FF-SOIR', 'FF-MATIN']);
    }

    public function test_receive_shortcut_of_the_list_opens_the_receive_window(): void
    {
        [$admin, $shopA, , $mk] = $this->ordersSetup();
        $order = $mk($shopA, 'FF-ENV', 'sent', 1_000, '2026-12-05');

        $this->actingAs($admin)->get(route('admin.suppliers.orders'))->assertOk()
            ->assertSee(route('admin.suppliers.orders.show', $order) . '#receive', false);
        // La fiche ouvre la fenêtre de réception quand on arrive avec #receive (avant : rien ne s'ouvrait).
        $this->actingAs($admin)->get(route('admin.suppliers.orders.show', $order))->assertOk()
            ->assertSee("location.hash === '#receive'", false);
    }

    public function test_summary_cards_query_does_not_mix_the_per_invoice_item_count(): void
    {
        // MySQL refuse une requête d'agrégats (SUM) qui contient aussi le sous-comptage des articles
        // par facture : la liste plantait en production (erreur 1140) alors que SQLite l'accepte.
        [$admin, $shopA, , $mk] = $this->ordersSetup();
        $mk($shopA, 'FF-1', 'received', 1_000, '2026-12-01');

        $statsSql = [];
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$statsSql) {
            if (str_contains($q->sql, 'draft_count')) {
                $statsSql[] = $q->sql;
            }
        });
        $this->actingAs($admin)->get(route('admin.suppliers.orders'))->assertOk();

        $this->assertCount(1, $statsSql);
        $this->assertStringNotContainsString('items_count', $statsSql[0]);
    }

    public function test_invoice_page_shows_each_message_once(): void
    {
        [$admin, $shopA, , $mk] = $this->ordersSetup();
        $order = $mk($shopA, 'FF-BROU', 'draft', 1_000, '2026-12-05');

        $html = $this->actingAs($admin)->followingRedirects()
            ->from(route('admin.suppliers.orders.show', $order))
            ->post(route('admin.suppliers.orders.mark-sent', $order))
            ->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Commande marquée comme envoyée.'), 'Le message était affiché par la mise en page ET par la fiche');

        $html = $this->actingAs($admin)->followingRedirects()
            ->from(route('admin.suppliers.orders.show', $order))
            ->delete(route('admin.suppliers.orders.destroy', $order))
            ->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Seules les commandes en brouillon peuvent être supprimées.'));
    }

    public function test_new_invoice_page_goes_through_quantity_after_choosing_a_product_like_new_sale(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);

        $html = $this->actingAs($admin)->get(route('admin.suppliers.orders.create'))->assertOk()->getContent();

        $this->assertStringContainsString('id="qtyAddBtn"', $html, 'Bouton « Ajouter » à côté de la quantité');
        $this->assertStringContainsString('function choosePendingProduct(', $html, 'Le choix passe par la quantité');
        $this->assertStringContainsString('function addPendingProduct(', $html, 'Entrée sur la quantité ajoute l\'article');
        $this->assertStringContainsString("e.key === 'Escape'", $html, 'Échap annule le choix');
        $this->assertStringNotContainsString('addProductRow(pid, qty)', $html, 'Plus d\'ajout direct au clic dans la liste');
    }

    public function test_new_invoice_page_asks_unit_price_right_after_the_quantity(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);

        $html = $this->actingAs($admin)->get(route('admin.suppliers.orders.create'))->assertOk()->getContent();

        $this->assertStringContainsString('id="priceInput"', $html, 'Champ « Prix unitaire » à côté de la quantité');
        $this->assertStringContainsString('function goToPrice(', $html, 'Entrée sur la quantité passe au prix');
        $this->assertStringContainsString('addProductRow(pendingProduct.id, qty, price)', $html, 'Le prix saisi est celui de la ligne ajoutée');
    }

    public function test_quick_product_from_new_invoice_saves_the_repairer_price(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $shop     = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $category = \App\Models\Category::create(['name' => 'Écrans', 'slug' => 'ecrans', 'is_active' => true]);

        $post = fn(array $extra) => $this->actingAs($admin)->postJson(route('admin.suppliers.orders.quick-product'), array_merge([
            'name' => 'Écran test', 'category_id' => $category->id, 'shop_id' => $shop->id, 'type' => 'spare_part',
            'purchase_price' => 5000, 'normal_price' => 9000, 'quantity_in_stock' => 0,
        ], $extra))->assertOk()->json('product.id');

        $withPrice = $post(['reseller_price' => 7500]);
        $this->assertSame('7500.00', (string) \App\Models\Product::withoutGlobalScopes()->find($withPrice)->reseller_price);

        $withZero = $post(['name' => 'Écran sans prix réparateur', 'reseller_price' => 0]);
        $this->assertNull(\App\Models\Product::withoutGlobalScopes()->find($withZero)->reseller_price, '0 ou vide = pas de prix réparateur');

        $this->actingAs($admin)->postJson(route('admin.suppliers.orders.quick-product'), [
            'name' => 'Écran négatif', 'category_id' => $category->id, 'shop_id' => $shop->id, 'type' => 'spare_part',
            'purchase_price' => 5000, 'normal_price' => 9000, 'quantity_in_stock' => 0, 'reseller_price' => -1,
        ])->assertStatus(422)->assertJsonValidationErrors('reseller_price');
    }

    public function test_list_and_cards_filter_invoices_by_order_date(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $acme = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        foreach (['FF-DEC' => '2026-12-05', 'FF-NOV' => '2026-11-20'] as $ref => $date) {
            SupplierOrder::withoutGlobalScopes()->create([
                'shop_id' => $shop->id, 'supplier_id' => $acme->id, 'user_id' => $admin->id,
                'reference' => $ref, 'status' => 'received', 'order_date' => $date, 'total_amount' => 7_000,
            ]);
        }

        $page = $this->actingAs($admin)->get(route('admin.suppliers.orders', ['date_from' => '2026-12-01', 'date_to' => '2026-12-31']))->assertOk()
            ->assertSee('FF-DEC')->assertDontSee('FF-NOV')
            ->assertSee('value="2026-12-31"', false);
        $this->assertEquals(1, $page->viewData('stats')->received_count);
    }

    public function test_pdf_follows_every_filter_of_the_list(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $shop  = Shop::create(['name' => 'Boutique Plateau', 'code' => 'B1', 'is_active' => true]);
        $other = Shop::create(['name' => 'Boutique Cocody', 'code' => 'B2', 'is_active' => true]);
        $acme  = Supplier::create(['company_name' => 'ACME Pièces', 'phone' => '0700000001', 'is_active' => true]);
        $autre = Supplier::create(['company_name' => 'Autre Fournisseur', 'phone' => '0700000002', 'is_active' => true]);

        $make = fn(string $ref, array $extra = []) => SupplierOrder::withoutGlobalScopes()->create(array_merge([
            'shop_id' => $shop->id, 'supplier_id' => $acme->id, 'user_id' => $admin->id, 'reference' => $ref,
            'status' => 'received', 'order_date' => '2026-12-05', 'total_amount' => 7_250,
        ], $extra));
        $match = $make('FF-OK');
        $make('FF-AUTRE-STATUT', ['status' => 'draft']);
        $make('FF-AUTRE-FOURNISSEUR', ['supplier_id' => $autre->id]);
        $make('FF-AUTRE-BOUTIQUE', ['shop_id' => $other->id]);
        $make('FF-NOVEMBRE', ['order_date' => '2026-11-20']);

        $filters = ['shop_id' => $shop->id, 'supplier_id' => $acme->id, 'status' => 'received', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31'];

        $data = new \ArrayObject();
        \Illuminate\Support\Facades\View::composer('admin.suppliers.orders-pdf', function ($v) use ($data) { $data->exchangeArray($v->getData()); });

        $res = $this->actingAs($admin)->get(route('admin.suppliers.orders.list-pdf', $filters))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $this->assertSame([$match->id], collect($data['orders'])->pluck('id')->all());
        $this->assertEquals(7_250, $data['totalAmount']);

        $html = view('admin.suppliers.orders-pdf', $data->getArrayCopy())->render();
        foreach (['FF-OK', 'ACME Pièces', 'Réceptionnée', '7 250', 'Boutique : Boutique Plateau', 'Fournisseur : ACME Pièces', 'Statut : Réceptionnée'] as $text) {
            $this->assertStringContainsString($text, $html);
        }

        $this->actingAs($admin)->get(route('admin.suppliers.orders', $filters))->assertOk()
            ->assertSee(route('admin.suppliers.orders.list-pdf', $filters));
    }
}
