@extends('layouts.pdf', [
    'title' => 'Rapport du stock',
    'subtitle' => 'Valorisation · Produits à commander · Rentabilité',
    'pdfShop' => $shop,
    'meta' => [
        'Au ' . now()->format('d/m/Y'),
        $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
        $category ? 'Catégorie : ' . $category->name : null,
    ],
])

@section('content')
<div class="kpi-bar">
    <div class="kpi">
        <div class="kpi-value">{{ $totalProducts }}</div>
        <div class="kpi-label">Produits</div>
    </div>
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($totalStockValue, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Valeur stock (achat)</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ number_format($totalSellingValue, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Valeur vente potentielle</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ $outOfStock }}</div>
        <div class="kpi-label">Ruptures</div>
    </div>
    <div class="kpi kpi-warn">
        <div class="kpi-value">{{ $lowStock }}</div>
        <div class="kpi-label">Stock faible</div>
    </div>
</div>

<div class="cols">
<div class="col">
    <div class="section-title">Stock par catégorie</div>
    <table>
        <thead><tr><th>Catégorie</th><th class="num">Produits</th><th class="num">Qtés</th><th class="num">Valeur (F)</th></tr></thead>
        <tbody>
        @foreach($stockByCategory as $row)
        <tr>
            <td>{{ $row->category->name ?? 'Sans catégorie' }}</td>
            <td class="num">{{ $row->count }}</td>
            <td class="num">{{ number_format($row->total_qty, 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($row->total_value, 0, ',', ' ') }}</td>
        </tr>
        @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td>TOTAL</td>
                <td class="num">{{ $stockByCategory->sum('count') }}</td>
                <td class="num">{{ number_format($stockByCategory->sum('total_qty'), 0, ',', ' ') }}</td>
                <td class="num">{{ number_format($stockByCategory->sum('total_value'), 0, ',', ' ') }}</td>
            </tr>
        </tfoot>
    </table>
</div>
<div class="col">
    <div class="section-title">Top 10 produits les plus rentables</div>
    <table>
        <thead><tr><th>Produit</th><th class="num">Stock</th><th class="num">Marge/u (F)</th></tr></thead>
        <tbody>
        @foreach($mostProfitable as $p)
        <tr>
            <td>{{ $p->name }}</td>
            <td class="num">{{ $p->quantity_in_stock }}</td>
            <td class="num pos bold">{{ number_format($p->unit_margin, 0, ',', ' ') }}</td>
        </tr>
        @endforeach
        </tbody>
    </table>
</div>
</div>

<div class="section-title">Produits à commander (stock faible ou épuisé)</div>
@if($productsToOrder->count() > 0)
<table>
    <thead>
        <tr>
            <th style="width:30%">Produit</th>
            <th style="width:15%">Catégorie</th>
            <th class="num" style="width:12%">En stock</th>
            <th class="num" style="width:12%">Seuil alerte</th>
            <th class="num" style="width:15%">Prix achat (F)</th>
            <th class="num" style="width:16%">Prix vente (F)</th>
        </tr>
    </thead>
    <tbody>
    @foreach($productsToOrder as $p)
    <tr>
        <td><strong>{{ $p->name }}</strong><br><span class="muted small">{{ $p->sku }}</span></td>
        <td>{{ $p->category->name ?? '—' }}</td>
        <td class="num {{ $p->quantity_in_stock == 0 ? 'neg bold' : '' }}">{{ $p->quantity_in_stock }}</td>
        <td class="num">{{ $p->stock_alert_threshold }}</td>
        <td class="num">{{ number_format($p->purchase_price, 0, ',', ' ') }}</td>
        <td class="num">{{ number_format($p->normal_price, 0, ',', ' ') }}</td>
    </tr>
    @endforeach
    </tbody>
</table>
@else
<p class="note" style="text-align:center">Aucun produit en rupture ou stock faible.</p>
@endif
@endsection
