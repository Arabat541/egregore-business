<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Product;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use Illuminate\Support\Facades\View;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StockTransferPdfTest extends TestCase
{
    private Shop $shopA;
    private Shop $shopB;
    private Shop $shopC;
    private User $admin;
    private User $cashierA;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);

        $this->shopA = Shop::create(['name' => 'Boutique Plateau', 'code' => 'PLT', 'is_active' => true]);
        $this->shopB = Shop::create(['name' => 'Boutique Cocody', 'code' => 'COC', 'is_active' => true]);
        $this->shopC = Shop::create(['name' => 'Boutique Yopougon', 'code' => 'YOP', 'is_active' => true]);
        $this->admin = User::factory()->create(['shop_id' => $this->shopA->id, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->cashierA = User::factory()->create(['shop_id' => $this->shopA->id, 'is_active' => true]);
        $this->cashierA->assignRole('caissiere');
    }

    private function transfer(Shop $from, Shop $to, string $status, string $date = null): StockTransfer
    {
        $t = StockTransfer::withoutGlobalScopes()->create([
            'reference' => 'TR-TEST-' . (++$this->n), 'from_shop_id' => $from->id, 'to_shop_id' => $to->id,
            'user_id' => $this->admin->id, 'status' => $status,
        ]);
        $t->forceFill(['created_at' => $date ?? now()])->save();
        $product = Product::factory()->create(['shop_id' => $from->id, 'name' => 'Écran ' . $this->n, 'quantity_in_stock' => 10]);
        StockTransferItem::create(['stock_transfer_id' => $t->id, 'product_id' => $product->id, 'quantity' => 3, 'quantity_received' => null, 'purchase_price' => 1_000]);

        return $t;
    }

    private function capture(string $view): \Closure
    {
        $data = new \ArrayObject();
        View::composer($view, function ($v) use ($data) { $data->exchangeArray($v->getData()); });

        return fn() => $data;
    }

    public function test_admin_list_pdf_follows_every_filter_of_the_list(): void
    {
        $match = $this->transfer($this->shopA, $this->shopB, 'in_transit', '2026-12-10 10:00:00');
        $this->transfer($this->shopA, $this->shopB, 'received', '2026-12-10 10:00:00');   // autre statut
        $this->transfer($this->shopA, $this->shopC, 'in_transit', '2026-12-10 10:00:00'); // autre destination
        $this->transfer($this->shopB, $this->shopB, 'in_transit', '2026-12-10 10:00:00'); // autre source
        $this->transfer($this->shopA, $this->shopB, 'in_transit', '2026-11-01 10:00:00'); // hors période

        $filters = ['from_shop_id' => $this->shopA->id, 'to_shop_id' => $this->shopB->id, 'status' => 'in_transit',
                    'date_from' => '2026-12-01', 'date_to' => '2026-12-31'];

        $data = $this->capture('stock-transfers.list-pdf');
        $res = $this->actingAs($this->admin)->get(route('admin.stock-transfers.pdf', $filters))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $this->assertSame([$match->id], collect($data()['transfers'])->pluck('id')->all());

        $this->actingAs($this->admin)->get(route('admin.stock-transfers.index', $filters))->assertOk()
            ->assertSee(route('admin.stock-transfers.pdf', $filters));
    }

    public function test_transfer_slip_lists_products_and_signature_boxes(): void
    {
        $t = $this->transfer($this->shopA, $this->shopB, 'in_transit');

        $data = $this->capture('stock-transfers.slip-pdf');
        $res = $this->actingAs($this->admin)->get(route('admin.stock-transfers.slip', $t))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $html = view('stock-transfers.slip-pdf', $data()->getArrayCopy())->render();
        $this->assertStringContainsString('TR-TEST-1', $html);
        $this->assertStringContainsString('Écran 1', $html);
        $this->assertStringContainsString('Boutique Plateau', $html);
        $this->assertStringContainsString('Boutique Cocody', $html);
        $this->assertStringContainsString('Reçu par', $html);

        $this->actingAs($this->admin)->get(route('admin.stock-transfers.show', $t))->assertOk()
            ->assertSee(route('admin.stock-transfers.slip', $t));
    }

    public function test_cashier_gets_the_slip_of_her_shops_transfers_only(): void
    {
        $outgoing = $this->transfer($this->shopA, $this->shopB, 'in_transit');
        $incoming = $this->transfer($this->shopB, $this->shopA, 'in_transit');
        $foreign  = $this->transfer($this->shopB, $this->shopC, 'in_transit');

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.slip', $outgoing))->assertOk();
        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.slip', $incoming))->assertOk();
        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.slip', $foreign))->assertForbidden();

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.show', $incoming))->assertOk()
            ->assertSee(route('cashier.stock-transfers.slip', $incoming));
    }

    public function test_cashier_list_pdf_has_only_her_shops_transfers_with_the_list_filters(): void
    {
        $in    = $this->transfer($this->shopB, $this->shopA, 'received', '2026-12-10 10:00:00');
        $out   = $this->transfer($this->shopA, $this->shopC, 'received', '2026-12-11 10:00:00');
        $this->transfer($this->shopB, $this->shopC, 'received', '2026-12-10 10:00:00');   // pas sa boutique
        $this->transfer($this->shopB, $this->shopA, 'in_transit', '2026-12-10 10:00:00'); // autre statut
        $this->transfer($this->shopB, $this->shopA, 'received', '2026-11-01 10:00:00');   // hors période

        $filters = ['status' => 'received', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31'];

        $data = $this->capture('stock-transfers.list-pdf');
        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.pdf', $filters))->assertOk();
        $this->assertEqualsCanonicalizing([$in->id, $out->id], collect($data()['transfers'])->pluck('id')->all());

        $this->actingAs($this->cashierA)->get(route('cashier.stock-transfers.index', $filters))->assertOk()
            ->assertSee(route('cashier.stock-transfers.pdf', $filters));
    }
}
