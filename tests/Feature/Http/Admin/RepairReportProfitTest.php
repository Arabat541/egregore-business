<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Repair;
use App\Models\RepairPart;
use App\Models\SavReplacedPart;
use App\Models\SavTicket;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\User;
use App\Services\DashboardService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Rapport des réparations : même carte « Bénéfice réparations » que le tableau de bord, sur la période choisie. */
final class RepairReportProfitTest extends TestCase
{
    private User $admin;
    private Shop $shop;
    private Shop $otherShop;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['is_active' => true, 'shop_id' => null]);
        $this->admin->assignRole('admin');
        $this->shop      = Shop::create(['name' => 'Atelier', 'code' => 'AT', 'is_active' => true]);
        $this->otherShop = Shop::create(['name' => 'Autre', 'code' => 'AU', 'is_active' => true]);
        Setting::set('technician_labor_share', 40, 'integer', 'repairs');
    }

    /** @param array<int, array{int, float, float}> $parts [quantité, prix normal, prix d'achat] */
    private function repair(Shop $shop, string $status, float $labor, array $parts = [], $deliveredAt = null): Repair
    {
        $customer = Customer::factory()->create(['shop_id' => $shop->id]);
        $repair   = Repair::create([
            'shop_id' => $shop->id, 'customer_id' => $customer->id, 'created_by' => $this->admin->id,
            'device_type' => 'smartphone', 'device_brand' => 'Samsung', 'device_model' => 'A10',
            'reported_issue' => 'Écran', 'status' => $status, 'labor_cost' => $labor,
            'parts_cost' => array_sum(array_map(fn ($p) => $p[0] * $p[1], $parts)),
            'delivered_at' => $status === Repair::STATUS_DELIVERED ? ($deliveredAt ?? now()) : null,
        ]);
        foreach ($parts as [$qty, $price, $purchase]) {
            $product = Product::factory()->create(['shop_id' => $shop->id, 'purchase_price' => $purchase, 'normal_price' => $price]);
            RepairPart::create([
                'repair_id' => $repair->id, 'product_id' => $product->id, 'quantity' => $qty,
                'unit_cost' => $price, 'total_cost' => $qty * $price, 'purchase_cost' => $purchase,
            ]);
        }

        return $repair;
    }

    private function savDeduction(Repair $repair, float $cost): void
    {
        $product = Product::factory()->create(['shop_id' => $repair->shop_id]);
        $ticket  = SavTicket::create([
            'shop_id' => $repair->shop_id, 'ticket_number' => 'SAV-' . uniqid(), 'type' => 'repair_warranty',
            'repair_id' => $repair->id, 'issue_description' => 'Pièce défectueuse', 'priority' => 'medium',
            'status' => 'open', 'created_by' => $this->admin->id,
        ]);
        SavReplacedPart::create([
            'sav_ticket_id' => $ticket->id, 'repair_id' => $repair->id, 'defective_product_id' => $product->id,
            'replacement_product_id' => $product->id, 'technician_id' => $this->admin->id, 'quantity' => 1,
            'defective_part_cost' => $cost, 'replacement_part_cost' => $cost,
            'ca_deducted' => true, 'deducted_at' => now(), 'deducted_by' => $this->admin->id,
        ]);
    }

    private function scenario(): void
    {
        // Comptées : livrées ce mois-ci dans l'atelier.
        $first = $this->repair($this->shop, Repair::STATUS_DELIVERED, 10_000, [[2, 5_000, 3_000]]);
        $this->repair($this->shop, Repair::STATUS_DELIVERED, 6_000);
        $this->savDeduction($first, 1_000);
        // Non comptées : pas livrée, livrée le mois dernier, autre boutique.
        $this->repair($this->shop, Repair::STATUS_IN_REPAIR, 9_000, [[1, 4_000, 1_000]]);
        $this->repair($this->shop, Repair::STATUS_DELIVERED, 7_000, [], now()->subMonthNoOverflow()->startOfMonth());
        $this->repair($this->otherShop, Repair::STATUS_DELIVERED, 50_000, [[1, 20_000, 5_000]]);
    }

    private function monthFilters(array $extra = []): array
    {
        return ['start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->toDateString(), 'shop_id' => $this->shop->id] + $extra;
    }

    public function test_report_card_shows_the_same_figures_as_the_dashboard_for_the_month(): void
    {
        $this->scenario();
        $dash = app(DashboardService::class)->getRepairStats($this->shop->id);

        $page = $this->actingAs($this->admin)->get(route('admin.reports.repairs', $this->monthFilters()))->assertOk();
        $p = $page->viewData('repairProfit');
        $this->assertSame($dash['month_repair_profit_card']['count'], $p['count']);
        $this->assertSame($dash['month_repair_profit_card']['profit'], $p['profit']);
        $this->assertSame($dash['month_repair_profit_card']['avg'], $p['avg']);
        $this->assertSame($dash['month_repair_profit_card']['tech_payout'], $p['tech_payout']);
        $this->assertSame($dash['month_repair_profit_card']['after_tech'], $p['after_tech']);

        $page->assertSeeInOrder([
            'Bénéfice réparations', '20 000',
            '2 réparations livrées',
            "Main d'œuvre", '16 000',
            'Pièces au prix normal', '10 000',
            "Pièces au prix d'achat", '6 000',
            'Marge sur les pièces', '4 000',
            'Moyenne par réparation', '10 000',
            'Part technicien (40 %, moins SAV déduit)', '5 400',
            'Après part technicien', '14 600',
        ]);
    }

    public function test_card_follows_the_period_and_the_technician_filter(): void
    {
        $this->scenario();

        // Mois dernier seulement : la réparation de 7 000 livrée le 1er, sans pièce ni SAV.
        $last = now()->subMonthNoOverflow();
        $page = $this->actingAs($this->admin)->get(route('admin.reports.repairs', [
            'start_date' => $last->copy()->startOfMonth()->toDateString(), 'end_date' => $last->copy()->endOfMonth()->toDateString(), 'shop_id' => $this->shop->id,
        ]))->assertOk();
        $this->assertSame(1, $page->viewData('repairProfit')['count']);
        $this->assertSame(7_000.0, $page->viewData('repairProfit')['profit']);

        // Technicien : seulement ses réparations et ses déductions SAV.
        $tech = User::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true]);
        $mine = $this->repair($this->shop, Repair::STATUS_DELIVERED, 3_000);
        $mine->update(['technician_id' => $tech->id]);
        $p = $this->get(route('admin.reports.repairs', $this->monthFilters(['technician_id' => $tech->id])))->assertOk()->viewData('repairProfit');
        $this->assertSame(1, $p['count']);
        $this->assertSame(3_000.0, $p['profit']);
        $this->assertSame(1_200.0, $p['tech_payout'], '3 000 × 40 %, sans le SAV d\'un autre technicien');
    }

    public function test_pdf_contains_the_same_card(): void
    {
        $this->scenario();
        $data = new \ArrayObject();
        \Illuminate\Support\Facades\View::composer('admin.reports.repairs-pdf', function ($v) use ($data) { $data->exchangeArray($v->getData()); });

        $this->actingAs($this->admin)->get(route('admin.reports.repairs.pdf', $this->monthFilters()))->assertOk();
        $this->assertSame(20_000.0, $data['repairProfit']['profit']);

        $html = view('admin.reports.repairs-pdf', $data->getArrayCopy())->render();
        foreach (['Bénéfice réparations', '20 000', 'Marge sur les pièces', '4 000', 'Moyenne par réparation', '10 000', 'Après part technicien', '14 600'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }
}
