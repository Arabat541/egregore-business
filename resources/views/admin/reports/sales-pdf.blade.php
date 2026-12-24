@extends('layouts.pdf', [
    'title' => 'Rapport des ventes',
    'subtitle' => 'Synthèse des ventes sur la période sélectionnée',
    'pdfShop' => $shop,
    'meta' => array_merge([
        \Carbon\Carbon::parse($startDate)->format('d/m/Y') . ' — ' . \Carbon\Carbon::parse($endDate)->format('d/m/Y'),
        $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
    ], $filterLabels ?? []),
])

@section('content')
{{-- KPIs --}}
<div class="kpi-bar">
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($totalSales, 0, ',', ' ') }}</div>
        <div class="kpi-label">Ventes</div>
    </div>
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($totalRevenue, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Chiffre d'affaires</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ number_format($totalPaid, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Montant encaissé</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($totalCredit, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Crédit revendeurs</div>
    </div>
    <div class="kpi kpi-warn">
        <div class="kpi-value">{{ number_format($totalDiscount, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Remises accordées</div>
    </div>
</div>

{{-- Achats du client choisi --}}
@if($clientName)
<div class="section-title">Achats de {{ $clientName }} ({{ $clientPurchases->count() }})</div>
<table>
    <thead>
        <tr>
            <th style="width:11%">Date</th>
            <th style="width:17%">N° Facture</th>
            <th style="width:12%">Boutique</th>
            <th>Produits</th>
            <th class="num" style="width:11%">Total (F)</th>
            <th class="num" style="width:11%">Payé (F)</th>
            <th class="num" style="width:11%">Reste (F)</th>
        </tr>
    </thead>
    <tbody>
    @forelse($clientPurchases as $sale)
    <tr>
        <td class="nowrap">{{ $sale->created_at->format('d/m/Y') }}</td>
        <td class="nowrap"><strong>{{ $sale->invoice_number }}</strong></td>
        <td>{{ $sale->shop?->name }}</td>
        <td class="small">{{ $sale->items->map(fn($i) => ($i->product?->name ?? 'Produit supprimé') . ' x' . $i->quantity)->implode(', ') }}</td>
        <td class="num">{{ number_format($sale->total_amount, 0, ',', ' ') }}</td>
        <td class="num">{{ number_format($sale->amount_paid, 0, ',', ' ') }}</td>
        <td class="num {{ $sale->amount_due > 0 ? 'neg bold' : '' }}">{{ number_format($sale->amount_due, 0, ',', ' ') }}</td>
    </tr>
    @empty
    <tr><td colspan="7" class="empty">Aucun achat sur cette période</td></tr>
    @endforelse
    </tbody>
    @if($clientPurchases->isNotEmpty())
    <tfoot>
        <tr>
            <td colspan="4">TOTAL</td>
            <td class="num">{{ number_format($clientPurchases->sum('total_amount'), 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($clientPurchases->sum('amount_paid'), 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($clientPurchases->sum('amount_due'), 0, ',', ' ') }}</td>
        </tr>
    </tfoot>
    @endif
</table>
@endif

{{-- Two columns: payment modes + client types --}}
<div class="cols">
<div class="col">
    <div class="section-title">Ventes par mode de paiement</div>
    <table>
        <thead><tr><th>Mode de paiement</th><th class="num">Ventes</th><th class="num">Montant (F)</th></tr></thead>
        <tbody>
        @foreach($salesByPayment as $row)
        <tr>
            <td>{{ (new \App\Models\Sale(['payment_method' => $row->payment_method]))->payment_method_label }}</td>
            <td class="num">{{ $row->count }}</td>
            <td class="num">{{ number_format($row->total, 0, ',', ' ') }}</td>
        </tr>
        @endforeach
        </tbody>
    </table>
</div>
<div class="col">
    <div class="section-title">Ventes par type de client</div>
    <table>
        <thead><tr><th>Type</th><th class="num">Ventes</th><th class="num">Montant (F)</th></tr></thead>
        <tbody>
        @foreach($salesByClientType as $row)
        <tr>
            <td>{{ $row->client_type === 'reseller' ? 'Réparateur/Revendeur' : ($row->client_type === 'customer' ? 'Client enregistré' : 'Comptoir') }}</td>
            <td class="num">{{ $row->count }}</td>
            <td class="num">{{ number_format($row->total, 0, ',', ' ') }}</td>
        </tr>
        @endforeach
        </tbody>
    </table>
</div>
</div>

{{-- Top products --}}
<div class="section-title">{{ $topProducts->isEmpty() ? 'Produits vendus' : 'Top ' . $topProducts->count() . ' produits vendus' }}</div>
<table>
    <thead>
        <tr>
            <th style="width:4%">#</th>
            <th style="width:50%">Produit</th>
            <th class="num" style="width:15%">Qté vendue</th>
            <th class="num" style="width:31%">CA (F)</th>
        </tr>
    </thead>
    <tbody>
    @forelse($topProducts as $i => $row)
    <tr>
        <td class="muted">{{ $i+1 }}</td>
        <td><strong>{{ $row->product->name ?? '—' }}</strong></td>
        <td class="num">{{ number_format($row->total_qty, 0, ',', ' ') }}</td>
        <td class="num">{{ number_format($row->total_revenue, 0, ',', ' ') }}</td>
    </tr>
    @empty
    <tr><td colspan="4" class="empty">Aucune vente sur la période</td></tr>
    @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td colspan="2">TOTAL</td>
            <td class="num">{{ number_format($topProducts->sum('total_qty'), 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($topProducts->sum('total_revenue'), 0, ',', ' ') }}</td>
        </tr>
    </tfoot>
</table>

{{-- Evolution par jour --}}
@if($salesByDay->count() > 0)
<div class="section-title">Évolution quotidienne</div>
<table>
    <thead><tr><th>Date</th><th class="num">Nb ventes</th><th class="num">CA (F)</th></tr></thead>
    <tbody>
    @foreach($salesByDay as $day)
    <tr>
        <td>{{ \Carbon\Carbon::parse($day->date)->format('d/m/Y') }}</td>
        <td class="num">{{ $day->count }}</td>
        <td class="num">{{ number_format($day->total, 0, ',', ' ') }}</td>
    </tr>
    @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td>TOTAL</td>
            <td class="num">{{ number_format($salesByDay->sum('count'), 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($salesByDay->sum('total'), 0, ',', ' ') }}</td>
        </tr>
    </tfoot>
</table>
@endif

{{-- Ventes annulées --}}
@if($cancelledSales->count() > 0)
<div class="section-title cancelled">
        Ventes annulées ({{ $cancelledSales->count() }}) — exclues des totaux ci-dessus
    </div>
    <table class="cancelled">
        <thead>
            <tr>
                <th style="width:16%">N° Facture</th>
                <th style="width:9%">Date</th>
                <th style="width:18%">Client</th>
                <th style="width:7%">Type</th>
                <th style="width:18%">Articles</th>
                <th class="num" style="width:10%">Montant (F)</th>
                <th style="width:10%">Mode</th>
                <th style="width:12%">Caissier</th>
            </tr>
        </thead>
        <tbody>
        @foreach($cancelledSales as $sale)
        <tr>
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
            <td class="num">{{ number_format($sale->total_amount, 0, ',', ' ') }}</td>
            <td>{{ $sale->payment_method_label }}</td>
            <td>{{ $sale->user->name ?? '—' }}</td>
        </tr>
        @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="5">TOTAL ANNULÉ</td>
                <td class="num">{{ number_format($cancelledSales->sum('total_amount'), 0, ',', ' ') }}</td>
                <td colspan="2"></td>
            </tr>
        </tfoot>
    </table>
@endif
@endsection
