@extends('layouts.pdf', [
    'title' => 'Relevé de créance',
    'subtitle' => $reseller->company_name,
    'pdfShop' => \App\Models\Shop::find($shopId),
    'meta' => ['Du ' . \Carbon\Carbon::parse($startDate)->format('d/m/Y') . ' au ' . \Carbon\Carbon::parse($endDate)->format('d/m/Y'), $shopId ? null : 'Toutes boutiques'],
    'footerNote' => $reseller->company_name,
])

@section('content')
<div class="boxes">
    <div class="box">
        <div class="box-label">Revendeur</div>
        <div class="box-value">{{ $reseller->company_name }}</div>
        <div>Contact : {{ $reseller->contact_name }} · Tél : {{ $reseller->phone }}@if($reseller->email) · {{ $reseller->email }}@endif</div>
    </div>
    <div class="box">
        <div class="box-label">Compte</div>
        <div class="box-value neg">{{ number_format($reseller->current_debt, 0, ',', ' ') }} F</div>
        <div>Dette actuelle totale · Plafond de crédit : {{ number_format($reseller->credit_limit, 0, ',', ' ') }} F</div>
    </div>
</div>

<div class="kpi-bar">
    <div class="kpi">
        <div class="kpi-value">{{ $sales->count() }}</div>
        <div class="kpi-label">Commande(s)</div>
    </div>
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($totalAmount, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Crédit accordé</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ number_format($totalPaid, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Déjà payé</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($totalOutstanding, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Restant dû (période)</div>
    </div>
</div>

@if($sales->count() > 0)
<div class="section-title">Commandes à crédit ({{ $sales->count() }})</div>
<table>
    <thead>
        <tr>
            <th>Date</th>
            <th>N° Facture</th>
            <th>Boutique</th>
            <th>Vendeur</th>
            <th>Produit(s)</th>
            <th class="num">Montant</th>
            <th class="num">Payé</th>
            <th class="num">Restant</th>
        </tr>
    </thead>
    <tbody>
        @foreach($sales as $sale)
        <tr>
            <td class="nowrap">{{ $sale->created_at->format('d/m/Y') }}</td>
            <td class="nowrap"><strong>{{ $sale->invoice_number }}</strong></td>
            <td>{{ $sale->shop->name ?? '—' }}</td>
            <td>{{ $sale->user->name ?? '—' }}</td>
            <td class="small">
                @foreach($sale->items as $item)
                    {{ $item->product->name ?? '—' }} ×{{ $item->quantity }}@if(!$loop->last), @endif
                @endforeach
            </td>
            <td class="num">{{ number_format($sale->total_amount, 0, ',', ' ') }} F</td>
            <td class="num pos">{{ number_format($sale->amount_paid, 0, ',', ' ') }} F</td>
            <td class="num neg bold">{{ number_format($sale->amount_due, 0, ',', ' ') }} F</td>
        </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="5">Sous-total ventes</td>
            <td class="num">{{ number_format($totalAmount, 0, ',', ' ') }} F</td>
            <td class="num">{{ number_format($totalPaid, 0, ',', ' ') }} F</td>
            <td class="num">{{ number_format($totalOutstanding, 0, ',', ' ') }} F</td>
        </tr>
    </tfoot>
</table>
@endif

    @if($payments->count() > 0)
<div class="section-title">Paiements reçus ({{ $payments->count() }})</div>
<p class="note">Les factures soldées ne sont pas listées dans « Commandes à crédit ». Les paiements annulés sont barrés et exclus du total.</p>
<table>
    <thead>
        <tr>
            <th>Date</th>
            <th>Facture liée</th>
            <th>Encaissé par</th>
            <th>Mode</th>
            <th class="num">Montant</th>
            <th class="num">Dette avant</th>
            <th class="num">Dette après</th>
        </tr>
    </thead>
    <tbody>
        @foreach($payments as $payment)
        <tr>
            <td class="nowrap">{{ $payment->created_at->format('d/m/Y') }}</td>
            <td class="nowrap">{{ $payment->sale->invoice_number ?? '—' }}</td>
            <td>{{ $payment->user->name ?? '—' }}</td>
            <td>{{ $payment->payment_method ? $payment->payment_method_label : 'Espèces' }}@if($payment->cancelled_at) — ANNULÉ @endif</td>
            <td class="num pos">@if($payment->cancelled_at)<del>{{ number_format($payment->amount, 0, ',', ' ') }} F</del>@else<strong>{{ number_format($payment->amount, 0, ',', ' ') }} F</strong>@endif</td>
            <td class="num">{{ number_format($payment->debt_before, 0, ',', ' ') }} F</td>
            <td class="num pos">{{ number_format($payment->debt_after, 0, ',', ' ') }} F</td>
        </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="4">Total paiements reçus</td>
            <td class="num">{{ number_format($totalPaymentsAmount, 0, ',', ' ') }} F</td>
            <td colspan="2"></td>
        </tr>
    </tfoot>
</table>
@endif

@if($sales->count() === 0)
    <div class="note">Aucune créance sur cette période.</div>
@endif
@endsection
