<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Shop;
use App\Services\Reports\StockEvolutionService;
use Carbon\Carbon;
use Illuminate\Http\Request;

/** Rapports → Évolution du stock : vue mensuelle, vue par produit, détail d'un produit. */
final class StockEvolutionController extends Controller
{
    public function __construct(private readonly StockEvolutionService $service) {}

    public function index(Request $request)
    {
        $shopId     = $request->integer('shop_id') ?: null;
        $categoryId = $request->integer('category_id') ?: null;
        [$from, $to] = $this->period($request);

        return view('admin.reports.stock-evolution', [
            'monthly'    => $this->service->monthly($shopId, $categoryId, $from, $to),
            'products'   => $this->service->products($shopId, $categoryId, $from, $to),
            'shops'      => Shop::active()->orderBy('name')->get(),
            'categories' => Category::where('is_active', true)->orderBy('name')->get(),
            'shopId'     => $shopId,
            'categoryId' => $categoryId,
            'start'      => $from->format('Y-m'),
            'end'        => $to->format('Y-m'),
            'liveSince'  => Carbon::parse(StockEvolutionService::LIVE_HISTORY_SINCE),
        ]);
    }

    public function product(Request $request, int $product)
    {
        [$from, $to] = $this->period($request);

        return view('admin.reports.stock-evolution-product', $this->service->product($product, $from, $to) + [
            'start' => $from->format('Y-m'),
            'end'   => $to->format('Y-m'),
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} mois de début et de fin ; 12 derniers mois par défaut */
    private function period(Request $request): array
    {
        $from = $this->month($request, 'start') ?? Carbon::now()->subMonths(11)->startOfMonth();
        $to   = $this->month($request, 'end') ?? Carbon::now()->startOfMonth();

        return $from->gt($to) ? [$to, $from] : [$from, $to];
    }

    private function month(Request $request, string $key): ?Carbon
    {
        $value = (string) $request->get($key, '');

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? Carbon::createFromFormat('!Y-m', $value) : null;
    }
}
