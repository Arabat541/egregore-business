@extends('layouts.pdf', [
    'title' => 'Historique des ventes',
    'subtitle' => 'Liste des ventes enregistrées',
    'pdfShop' => auth()->user()?->shop,
    'meta' => [
        ($dateFrom || $dateTo) ? ($dateFrom ? \Carbon\Carbon::parse($dateFrom)->format('d/m/Y') : '…') . ' — ' . ($dateTo ? \Carbon\Carbon::parse($dateTo)->format('d/m/Y') : '…') : 'Toutes les dates',
        (($pm = ['cash' => 'Espèces', 'mobile_money' => 'Mobile Money', 'card' => 'Carte'][request('payment_method')] ?? null) ? 'Paiement : ' . $pm : null),
        $activeCount . ' vente(s) active(s)' . ($cancelledCount > 0 ? ' · ' . $cancelledCount . ' annulée(s)' : ''),
    ],
])

@section('content')
@if($totalCount > $sales->count())
<div class="notice">Liste limitée aux {{ $sales->count() }} ventes les plus récentes sur {{ $totalCount }}. Les totaux portent sur les {{ $totalCount }} ventes. Réduisez la période pour tout voir.</div>
@endif

<div class="kpi-bar">
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ $activeCount }}</div>
        <div class="kpi-label">Ventes actives</div>
    </div>
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($totalRevenue, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Chiffre d'affaires</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ number_format($totalPaid, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Encaissé</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($totalCredit, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Reste dû (crédit)</div>
    </div>
    <div class="kpi kpi-warn">
        <div class="kpi-value">{{ number_format($totalDiscount, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Remises accordées</div>
    </div>
</div>

<table>
    <thead>
        <tr>
            <th style="width:9%">N° Facture</th>
            <th style="width:7%">Date</th>
            <th style="width:12%">Client</th>
            <th style="width:7%">Type</th>
            <th style="width:19%">Articles</th>
            <th class="num" style="width:8%">Brut (F)</th>
            <th class="num" style="width:7%">Remise (F)</th>
            <th class="num" style="width:8%">Total (F)</th>
            <th class="num" style="width:7%">Payé (F)</th>
            <th style="width:9%">Mode</th>
            <th style="width:7%">Statut</th>
            <th style="width:6%">Caissier</th>
        </tr>
    </thead>
    <tbody>
    @forelse($sales as $sale)
    @php
        $isCancelled = $sale->payment_status === 'cancelled';
        $grossAmount = $sale->subtotal ?? ($sale->total_amount + ($sale->discount_amount ?? 0));
        $discount    = (float) ($sale->discount_amount ?? 0);
    @endphp
    <tr class="{{ $isCancelled ? 'muted' : '' }}">
        <td class="nowrap"><strong>{{ $sale->invoice_number }}</strong></td>
        <td class="nowrap">{{ $sale->created_at->format('d/m/Y') }}</td>
        <td>
            @if($sale->client_type === 'customer' && $sale->customer)
                {{ $sale->customer->full_name }}
            @elseif($sale->client_type === 'reseller' && $sale->reseller)
                {{ $sale->reseller->company_name }}
            @else
                Comptoir
            @endif
        </td>
        <td>{{ $sale->client_type === 'reseller' ? 'Réparateur' : ($sale->client_type === 'customer' ? 'Client' : 'Comptoir') }}</td>
        <td class="small">
            @foreach($sale->items->take(3) as $item)
                {{ $item->product->name ?? '?' }} x{{ $item->quantity }}@if(!$loop->last), @endif
            @endforeach
            @if($sale->items->count() > 3) <em>+{{ $sale->items->count() - 3 }} autre(s)</em>@endif
        </td>
        <td class="num">{{ number_format($grossAmount, 0, ',', ' ') }}</td>
        <td class="num">{{ $discount > 0 ? number_format($discount, 0, ',', ' ') : '—' }}</td>
        <td class="num">{{ number_format($sale->total_amount, 0, ',', ' ') }}</td>
        <td class="num">{{ number_format($sale->amount_paid, 0, ',', ' ') }}</td>
        <td>{{ $sale->payment_method_label }}</td>
        <td class="{{ $isCancelled ? 'neg bold' : ($sale->payment_status === 'paid' ? 'pos bold' : 'warn bold') }}">
            @if($isCancelled) Annulé
            @elseif($sale->payment_status === 'paid') Payé
            @else Crédit
            @endif
        </td>
        <td>{{ $sale->user->name ?? '—' }}</td>
    </tr>
    @empty
    <tr><td colspan="12" class="empty">Aucune vente trouvée.</td></tr>
    @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td colspan="5">TOTAL — {{ $activeCount }} ventes actives{{ $totalCount > $sales->count() ? ' (toutes les ventes filtrées)' : '' }}</td>
            <td class="num">{{ number_format($totalRevenue + $totalDiscount, 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($totalDiscount, 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($totalRevenue, 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($totalPaid, 0, ',', ' ') }}</td>
            <td colspan="3"></td>
        </tr>
    </tfoot>
</table>
@endsection
