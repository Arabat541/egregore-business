@extends('layouts.pdf', [
    'title' => 'Catalogue des produits',
    'subtitle' => $products->count() . ' produit(s)',
    'pdfShop' => $shop,
    'meta' => [implode(' · ', $filterLabels)],
])

@push('pdf-styles')
.catalogue { margin-bottom: 0; font-size: 7.5px; }
.catalogue td, .catalogue th { padding-left: 4px; padding-right: 4px; }
.catalogue .stock { text-align: center; }
@endpush

@section('content')
@php $money = fn ($value) => (float) $value > 0 ? number_format((float) $value, 0, ',', ' ') : '—'; @endphp
<div class="kpi-bar">
    <div class="kpi">
        <div class="kpi-value">{{ number_format($totals['pieces'], 0, ',', ' ') }}</div>
        <div class="kpi-label">Pièces en stock</div>
    </div>
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($totals['purchase'], 0, ',', ' ') }} F</div>
        <div class="kpi-label">Valeur du stock (achat)</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ number_format($totals['selling'], 0, ',', ' ') }} F</div>
        <div class="kpi-label">Valeur du stock (vente)</div>
    </div>
    <div class="kpi kpi-warn">
        <div class="kpi-value">{{ $totals['low'] }}</div>
        <div class="kpi-label">Stock faible</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ $totals['out'] }}</div>
        <div class="kpi-label">Ruptures</div>
    </div>
</div>

<p class="note">Montants en francs. Fournisseur : le moins cher enregistré. En rouge : rupture, ou prix de vente sous le prix d'achat. En orange : stock faible.</p>

{{-- Tableaux par blocs de 25 lignes, en-tête répété : DomPDF est lent sur les grands tableaux. --}}
@forelse($products->groupBy('shop_id') as $shopProducts)
<div class="section-title">{{ $shopProducts->first()->shop->name ?? 'Sans boutique' }} ({{ $shopProducts->count() }})</div>
@foreach($shopProducts->chunk(25) as $chunk)
<table class="catalogue">
    <thead>
        <tr>
            <th style="width:10%">Réf.</th>
            <th style="width:11%">Catégorie</th>
            <th>Produit</th>
            <th style="width:6%" class="stock">Stock</th>
            <th style="width:11%">Fournisseur</th>
            <th style="width:7%" class="num">Achat</th>
            <th style="width:7%" class="num">Vente</th>
            <th style="width:7%" class="num">Réparateur</th>
            <th style="width:7%" class="num">Demi-gros</th>
            <th style="width:7%" class="num">Gros</th>
            <th style="width:8%" class="num">Valeur achat</th>
        </tr>
    </thead>
    <tbody>
        @foreach($chunk as $product)
        <tr>
            <td class="muted">{{ $product->sku ?: '—' }}</td>
            <td>{{ $product->category->name ?? '—' }}</td>
            <td><strong>{{ $product->name }}</strong>@if($product->brand) <span class="muted">· {{ $product->brand }}</span>@endif @if(!$product->is_active) <span class="neg">(inactif)</span>@endif</td>
            <td class="stock bold {{ $product->quantity_in_stock <= 0 ? 'neg' : ($product->is_low_stock ? 'warn' : '') }}">{{ $product->quantity_in_stock <= 0 ? 'Rupture' : $product->quantity_in_stock }}</td>
            <td>{{ $product->cheapest_supplier?->supplier?->company_name ?? '—' }}</td>
            <td class="num">{{ $money($product->purchase_price) }}</td>
            <td class="num bold {{ (float) $product->normal_price < (float) $product->purchase_price ? 'neg' : '' }}">{{ $money($product->normal_price) }}</td>
            <td class="num">{{ $money($product->reseller_price) }}</td>
            <td class="num">{{ $money($product->semi_wholesale_price) }}</td>
            <td class="num">{{ $money($product->wholesale_price) }}</td>
            <td class="num">{{ $money($product->quantity_in_stock * (float) $product->purchase_price) }}</td>
        </tr>
        @endforeach
    </tbody>
    @if($loop->last)
    <tfoot>
        <tr>
            <td colspan="3">Total {{ $shopProducts->first()->shop->name ?? 'sans boutique' }}</td>
            <td class="stock">{{ number_format($shopProducts->sum('quantity_in_stock'), 0, ',', ' ') }}</td>
            <td colspan="6"></td>
            <td class="num">{{ number_format($shopProducts->sum(fn ($p) => $p->quantity_in_stock * (float) $p->purchase_price), 0, ',', ' ') }} F</td>
        </tr>
    </tfoot>
    @endif
</table>
@endforeach
@empty
<div class="note">Aucun produit avec ces filtres.</div>
@endforelse
@endsection
