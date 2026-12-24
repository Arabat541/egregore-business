@extends('layouts.pdf', [
    'title' => 'Journal des mouvements de stock',
    'subtitle' => 'Entrées · Sorties · Ajustements',
    'pdfShop' => $shop,
    'meta' => [
        ($dateFrom || $dateTo) ? ($dateFrom ? \Carbon\Carbon::parse($dateFrom)->format('d/m/Y') : '…') . ' — ' . ($dateTo ? \Carbon\Carbon::parse($dateTo)->format('d/m/Y') : '…') : 'Toutes les dates',
        $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
        $typeLabel ? 'Type : ' . $typeLabel : null,
        !empty($userName) ? 'Utilisateur : ' . $userName : null,
        $total . ' mouvement(s)',
    ],
])

@section('content')
@if($total > $movements->count())
<p class="notice">
    Ce PDF contient les {{ $movements->count() }} mouvements les plus récents sur {{ $total }}. Les totaux portent sur les {{ $total }}. Affinez les filtres (dates, boutique, type) pour tout voir, ou utilisez l'export CSV.
</p>
@endif

{{-- KPIs --}}
<div class="kpi-bar">
    <div class="kpi">
        <div class="kpi-value">{{ $total }}</div>
        <div class="kpi-label">Total mouvements</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ $totalIn > 0 ? '+' : '' }}{{ number_format($totalIn, 0, ',', ' ') }}</div>
        <div class="kpi-label">Total entrées (unités)</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($totalOut, 0, ',', ' ') }}</div>
        <div class="kpi-label">Total sorties (unités)</div>
    </div>
    <div class="kpi {{ ($totalIn + $totalOut) >= 0 ? '' : 'kpi-neg' }}">
        <div class="kpi-value">{{ number_format($totalIn + $totalOut, 0, ',', ' ') }}</div>
        <div class="kpi-label">Net (entrées − sorties)</div>
    </div>
</div>

{{-- Tableaux de 25 lignes, cellules réduites au minimum : DomPDF ralentit fortement sur un seul grand tableau. En-têtes répétés à chaque tableau pour rester lisibles sur chaque page. --}}
@php $chunks = $movements->isEmpty() ? collect([collect()]) : $movements->chunk(25); @endphp
@foreach($chunks as $chunk)
<table style="{{ $loop->last ? '' : 'margin-bottom:0' }}">
    <thead>
        <tr>
            <th style="width:9%">Date</th>
            @if(!$shop)<th style="width:10%">Boutique</th>@endif
            <th style="width:24%">Produit</th>
            <th style="width:12%">Type</th>
            <th class="num" style="width:6%">Qté</th>
            <th class="num" style="width:9%">Avant → après</th>
            <th style="width:10%">Opérateur</th>
            <th style="width:{{ $shop ? '30%' : '20%' }}">Référence / notes</th>
        </tr>
    </thead>
    <tbody>
    @forelse($chunk as $mv)
    <tr>
        <td class="nowrap">{{ $mv->created_at->format('d/m/Y H:i') }}</td>
        @if(!$shop)<td>{{ $mv->shop?->name ?? '—' }}</td>@endif
        <td>{{ $mv->product?->name ?? '—' }}{{ $mv->product?->trashed() ? ' (supprimé)' : '' }}{{ $mv->product?->sku ? ' · ' . $mv->product->sku : '' }}</td>
        <td>{{ $mv->type_label }}</td>
        <td class="num">{{ $mv->quantity > 0 ? '+' : '' }}{{ $mv->quantity }}</td>
        <td class="num">{{ $mv->quantity_before ?? '—' }} → {{ $mv->quantity_after ?? '—' }}</td>
        <td>{{ $mv->user?->name ?? '—' }}</td>
        <td>{{ trim(($mv->reference ?? '') . ' ' . \Illuminate\Support\Str::limit($mv->reason_label, 40)) ?: '—' }}</td>
    </tr>
    @empty
    <tr>
        <td colspan="{{ $shop ? 7 : 8 }}" class="empty">Aucun mouvement trouvé.</td>
    </tr>
    @endforelse
    </tbody>
    @if($loop->last)
    <tfoot>
        <tr>
            <td colspan="{{ $shop ? 3 : 4 }}">TOTAL ({{ $total }})</td>
            <td class="num" colspan="2">{{ $totalIn > 0 ? '+' : '' }}{{ number_format($totalIn, 0, ',', ' ') }} / {{ number_format($totalOut, 0, ',', ' ') }}</td>
            <td colspan="2"></td>
        </tr>
    </tfoot>
    @endif
</table>
@endforeach
@endsection
