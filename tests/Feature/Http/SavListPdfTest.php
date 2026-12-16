<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Customer;
use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\View;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SavListPdfTest extends TestCase
{
    private Shop $shop;
    private Shop $otherShop;
    private User $admin;
    private User $cashier;
    private Customer $customer;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shop      = Shop::create(['name' => 'Boutique Plateau', 'code' => 'PLT', 'is_active' => true]);
        $this->otherShop = Shop::create(['name' => 'Boutique Cocody', 'code' => 'COC', 'is_active' => true]);
        $this->admin     = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->cashier   = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $this->cashier->assignRole('caissiere');
        $this->customer  = Customer::factory()->create(['shop_id' => $this->shop->id, 'first_name' => 'Awa', 'last_name' => 'Koné']);
    }

    private function ticket(array $attrs, string $date = '2026-12-10 10:00:00'): SavTicket
    {
        $t = SavTicket::withoutGlobalScopes()->create(array_merge([
            'shop_id' => $this->shop->id, 'ticket_number' => 'SAV-P' . (++$this->n), 'customer_id' => $this->customer->id,
            'type' => 'warranty', 'issue_description' => 'Batterie gonflée ' . $this->n, 'product_name' => 'Batterie A' . $this->n,
            'priority' => 'high', 'status' => 'open', 'created_by' => $this->cashier->id,
        ], $attrs));
        $t->forceFill(['created_at' => $date])->save();

        return $t;
    }

    private function capture(): \ArrayObject
    {
        $data = new \ArrayObject();
        View::composer('sav.list-pdf', function ($v) use ($data) { $data->exchangeArray($v->getData()); });

        return $data;
    }

    public function test_admin_pdf_follows_every_filter_of_the_list(): void
    {
        $match = $this->ticket([]);
        $this->ticket(['status' => 'closed']);                       // autre statut
        $this->ticket(['type' => 'return']);                         // autre type
        $this->ticket(['priority' => 'low']);                        // autre priorité
        $this->ticket([], '2026-11-01 10:00:00');                    // hors période
        $this->ticket(['shop_id' => $this->otherShop->id]);          // autre boutique

        $filters = ['shop_id' => $this->shop->id, 'status' => 'open', 'type' => 'warranty', 'priority' => 'high',
                    'search' => 'Koné', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31'];

        $data = $this->capture();
        $res = $this->actingAs($this->admin)->get(route('sav.pdf', $filters))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $this->assertSame([$match->id], collect($data['tickets'])->pluck('id')->all());

        $html = view('sav.list-pdf', $data->getArrayCopy())->render();
        foreach (['SAV-P1', 'Awa Koné', 'Batterie gonflée 1', 'Garantie Produit', 'Haute', 'Ouvert', 'Boutique : Boutique Plateau', 'Statut : Ouvert', 'Recherche : « Koné »'] as $text) {
            $this->assertStringContainsString($text, $html);
        }

        $this->actingAs($this->admin)->get(route('sav.index', $filters))->assertOk()
            ->assertSee(route('sav.pdf', $filters));
    }

    public function test_cashier_pdf_only_lists_tickets_of_her_shop(): void
    {
        $mine = $this->ticket([]);
        $this->ticket(['shop_id' => $this->otherShop->id]);

        $data = $this->capture();
        // Le filtre boutique est ignoré pour la caisse : elle ne voit que la sienne.
        $this->actingAs($this->cashier)->get(route('sav.pdf', ['shop_id' => $this->otherShop->id]))->assertOk();
        $this->assertSame([$mine->id], collect($data['tickets'])->pluck('id')->all());
    }
}
