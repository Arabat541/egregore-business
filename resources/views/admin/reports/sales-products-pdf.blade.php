@extends('layouts.pdf', [
    'title' => 'Ventes par produit',
    'subtitle' => 'Quantités vendues · CA brut · Remises · CA net · Marge brute',
    'pdfShop' => $shop,
    'meta' => [
        \Carbon\Carbon::parse($startDate)->format('d/m/Y') . ' — ' . \Carbon\Carbon::parse($endDate)->format('d/m/Y'),
        $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
    ],
])

@push('pdf-styles')
.margin-bar-pct { text-align: right; font-weight: bold; white-space: nowrap; }
.margin-bar-outer { background: #e9ecef; height: 3px; margin-top: 1px; }
.margin-bar-inner { background: #198754; height: 3px; }
.margin-bar-inner.low { background: #dc3545; }
.margin-bar-inner.mid { background: #fd7e14; }
@endpush

@section('content')
{{-- ── KPIs ── --}}
<div class="kpi-bar">
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ $rows->count() }}</div>
        <div class="kpi-label">Produits vendus</div>
    </div>
    <div class="kpi">
        <div class="kpi-value">{{ number_format($totals['qty'], 0, ',', ' ') }}</div>
        <div class="kpi-label">Unités vendues</div>
    </div>
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($totals['revenue'], 0, ',', ' ') }} F</div>
        <div class="kpi-label">CA brut</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($totals['discount'], 0, ',', ' ') }} F</div>
        <div class="kpi-label">Remises accordées</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ number_format($totals['margin'], 0, ',', ' ') }} F</div>
        <div class="kpi-label">Marge brute ({{ $totals['margin_pct'] }} %)</div>
    </div>
</div>

{{-- ── Tableau ── --}}
<table>
    <thead>
        <tr>
            <th style="width:3%">#</th>
            <th style="width:22%">Produit</th>
            <th style="width:8%">SKU</th>
            <th class="num" style="width:6%">Qté</th>
            <th class="num" style="width:12%">CA brut (F)</th>
            <th class="num" style="width:10%">Remise (F)</th>
            <th class="num" style="width:12%">CA net (F)</th>
            <th class="num" style="width:11%">Coût d'achat</th>
            <th class="num" style="width:10%">Marge (F)</th>
            <th style="width:6%" class="num">% Marge</th>
        </tr>
    </thead>
    <tbody>
        @forelse($rows as $i => $row)
        @php
            $barWidth   = min((int) abs($row->margin_pct), 100);
            $barClass   = $row->margin_pct < 0 ? 'low' : ($row->margin_pct < 15 ? 'mid' : '');
        @endphp
        <tr>
            <td class="muted">{{ $i + 1 }}</td>
            <td><strong>{{ $row->product_name }}</strong></td>
            <td class="muted">{{ $row->sku ?? '—' }}</td>
            <td class="num">{{ number_format($row->total_qty, 0, ',', ' ') }}</td>
            <td class="num muted">{{ number_format($row->total_revenue, 0, ',', ' ') }}</td>
            <td class="num neg">
                @if($row->total_discount > 0)
                    −{{ number_format($row->total_discount, 0, ',', ' ') }}
                @else
                    —
                @endif
            </td>
            <td class="num"><strong>{{ number_format($row->net_revenue, 0, ',', ' ') }}</strong></td>
            <td class="num muted">{{ number_format($row->total_cost, 0, ',', ' ') }}</td>
            <td class="num bold {{ $row->margin >= 0 ? 'pos' : 'neg' }}">
                {{ $row->margin >= 0 ? '+' : '' }}{{ number_format($row->margin, 0, ',', ' ') }}
            </td>
            <td>
                <div class="margin-bar-wrap">
                    <div class="margin-bar-pct {{ $row->margin_pct < 0 ? 'neg' : ($row->margin_pct < 15 ? 'warn' : 'pos') }}">
                        {{ $row->margin_pct }} %
                    </div>
                    <div class="margin-bar-outer">
                        <div class="margin-bar-inner {{ $barClass }}" style="width: {{ $barWidth }}%"></div>
                    </div>
                </div>
            </td>
        </tr>
        @empty
        <tr>
            <td colspan="10" class="empty">
                Aucune vente sur cette période.
            </td>
        </tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td colspan="3"><strong>TOTAL ({{ $rows->count() }} produits)</strong></td>
            <td class="num">{{ number_format($totals['qty'], 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($totals['revenue'], 0, ',', ' ') }}</td>
            <td class="num">{{ round($totals['discount']) != 0 ? '−' : '' }}{{ number_format($totals['discount'], 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($totals['net_revenue'], 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($totals['cost'], 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($totals['margin'], 0, ',', ' ') }}</td>
            <td class="num">{{ $totals['margin_pct'] }} %</td>
        </tr>
    </tfoot>
</table>
<div class="note">CA net = CA brut − Remises · Marge = CA net − Coût d'achat · % Marge = Marge / CA net × 100</div>

{{-- ── Ventes annulées ── --}}
@if($cancelledSales->count() > 0)
<div class="section-title cancelled">
    Ventes annulées ({{ $cancelledSales->count() }}) — exclues des totaux ci-dessus
</div>
<table class="cancelled">
    <thead>
        <tr>
            <th style="width:16%">N° Facture</th>
            <th style="width:9%">Date</th>
            <th style="width:35%">Articles annulés</th>
            <th class="num" style="width:10%">Qté</th>
            <th class="num" style="width:14%">Montant (F)</th>
            <th style="width:10%">Caissier</th>
        </tr>
    </thead>
    <tbody>
    @foreach($cancelledSales as $sale)
    <tr>
        <td class="nowrap"><strong>{{ $sale->invoice_number }}</strong></td>
        <td class="nowrap">{{ $sale->created_at->format('d/m/Y') }}</td>
        <td class="small">
            @foreach($sale->items as $item)
                {{ $item->product->name ?? '?' }} ({{ number_format($item->unit_price, 0, ',', ' ') }} F)@if(!$loop->last), @endif
            @endforeach
        </td>
        <td class="num">{{ $sale->items->sum('quantity') }}</td>
        <td class="num">{{ number_format($sale->total_amount, 0, ',', ' ') }}</td>
        <td>{{ $sale->user->name ?? '—' }}</td>
    </tr>
    @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="3">TOTAL ANNULÉ</td>
            <td class="num">{{ number_format($cancelledSales->sum(fn($s) => $s->items->sum('quantity')), 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($cancelledSales->sum('total_amount'), 0, ',', ' ') }}</td>
            <td></td>
        </tr>
    </tfoot>
</table>
@endif
@endsection
