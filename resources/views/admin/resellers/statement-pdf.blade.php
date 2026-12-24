@extends('layouts.pdf', [
    'title' => 'Relevé de compte réparateur',
    'subtitle' => $reseller->company_name,
    'pdfShop' => \App\Models\Shop::find($shopId),
    'meta' => ['Du ' . \Carbon\Carbon::parse($startDate)->format('d/m/Y') . ' au ' . \Carbon\Carbon::parse($endDate)->format('d/m/Y'), $shopId ? null : 'Toutes boutiques'],
    'footerNote' => 'Ce relevé fait foi en cas de litige',
])

@push('pdf-styles')
.kpi-sub { font-size: 7px; color: #6c757d; }
.movements-table { margin-bottom: 0; }
tbody tr.opening td { background: #e9ecef; font-weight: bold; }
tbody tr.closing td { background: #212529; color: #fff; font-weight: bold; }
.product-lines { color: #495057; font-size: 7.5px; padding-left: 8px; }
.bilan-table { width: 60%; }
@endpush

@section('content')
@php
    $itemDiscounts   = $sales->flatMap->items->sum('discount');
    $globalDiscounts = $summary['total_discount'];
    $totalDiscounts  = $itemDiscounts + $globalDiscounts;
    $grossTotal      = $sales->flatMap->items->sum(fn($i) => $i->unit_price * $i->quantity);
@endphp
<div class="boxes">
    <div class="box">
        <div class="box-label">Réparateur</div>
        <div class="box-value">{{ $reseller->company_name }}</div>
        <div>Contact : {{ $reseller->contact_name }} · Tél : {{ $reseller->phone }}</div>
        @if($reseller->email || $reseller->address)<div>{{ collect([$reseller->email, $reseller->address])->filter()->implode(' · ') }}</div>@endif
    </div>
    <div class="box">
        <div class="box-label">Créance actuelle</div>
        <div class="box-value {{ $reseller->current_debt > 0 ? 'neg' : 'pos' }}">{{ number_format($reseller->current_debt, 0, ',', ' ') }} F</div>
        <div>Plafond de crédit : {{ number_format($reseller->credit_limit, 0, ',', ' ') }} F</div>
        @if(isset($loyalty) && $loyalty['label'] !== 'Nouveau')<div>Fidélité : {{ $loyalty['label'] }}@if($loyalty['rate'] > 0) (+{{ $loyalty['rate'] }} %)@endif</div>@endif
    </div>
</div>

<div class="kpi-bar">
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($summary['total_purchases'], 0, ',', ' ') }} F</div>
        <div class="kpi-label">Total achats</div>
        @if($grossTotal > $summary['total_purchases'])<div class="kpi-sub">Brut : {{ number_format($grossTotal, 0, ',', ' ') }} F</div>@endif
    </div>
    <div class="kpi">
        <div class="kpi-value">{{ number_format($totalDiscounts, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Total remises</div>
        @if($itemDiscounts > 0)<div class="kpi-sub">Produits : {{ number_format($itemDiscounts, 0, ',', ' ') }} F</div>@endif
        @if($globalDiscounts > 0)<div class="kpi-sub">Globales : {{ number_format($globalDiscounts, 0, ',', ' ') }} F</div>@endif
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ number_format($summary['total_payments'], 0, ',', ' ') }} F</div>
        <div class="kpi-label">Total payé</div>
        @if($payments->isNotEmpty())<div class="kpi-sub">{{ $payments->whereNull('cancelled_at')->count() }} versement(s)</div>@endif
    </div>
    <div class="kpi {{ $summary['balance'] > 0 ? 'kpi-neg' : 'kpi-pos' }}">
        <div class="kpi-value">{{ number_format($summary['balance'], 0, ',', ' ') }} F</div>
        <div class="kpi-label">Reste à payer</div>
        @if($openingBalance > 0)<div class="kpi-sub">Ouverture : {{ number_format($openingBalance, 0, ',', ' ') }} F</div>@endif
    </div>
</div>

<div class="section-title">Mouvements de la période</div>
{{-- DomPDF ralentit fortement avec le nombre de cellules (37 s pour 240 factures quand
     chaque produit avait sa ligne) : les produits sont listés dans la cellule de la facture,
     et le tableau est découpé en blocs de 25 mouvements, en-tête répété. --}}
@php
    // Acompte versé à la vente : sur la même ligne que sa facture (débit et crédit côte à côte,
    // créance après les deux), au lieu d'une ligne à part. Mêmes montants, moitié moins de lignes.
    $pdfMovements = [];
    // Du plus ancien au plus récent, pour lire de l'ouverture à la clôture (l'écran garde le plus récent d'abord).
    foreach ($movements->sortBy('date') as $m) {
        $last = array_key_last($pdfMovements);
        if ($last !== null && $m['type'] === 'payment' && isset($pdfMovements[$last]['sale_id'])
            && ($m['reference'] ?? null) === 'ACP-' . $pdfMovements[$last]['sale_id']
            && empty($pdfMovements[$last]['deposit_merged'])) {
            $pdfMovements[$last]['credit']          = (float) $m['credit'];
            $pdfMovements[$last]['running_balance'] = $m['running_balance'];
            $pdfMovements[$last]['deposit_merged']  = true;
            continue;
        }
        $pdfMovements[] = $m;
    }
    $pdfMovements   = collect($pdfMovements);
    $movementChunks = $pdfMovements->isEmpty() ? collect([collect()]) : $pdfMovements->chunk(25);
    $lastChunkIndex = $movementChunks->count() - 1;
@endphp
@foreach($movementChunks as $chunkIndex => $movementChunk)
<table class="movements-table">
    <thead>
        <tr>
            <th style="width:10%">Date</th>
            <th style="width:9%">Type</th>
            <th>Référence / Produits</th>
            @if(!$shopId)<th style="width:12%">Boutique</th>@endif
            <th style="width:11%" class="num">Débit</th>
            <th style="width:11%" class="num">Crédit</th>
            <th style="width:11%" class="num">Créance</th>
        </tr>
    </thead>
    <tbody>
        @if($chunkIndex === 0)
        <tr class="opening">
            <td class="nowrap">{{ \Carbon\Carbon::parse($startDate)->format('d/m/Y') }}</td>
            <td>Ouverture</td>
            <td>Créance d'ouverture</td>
            @if(!$shopId)<td></td>@endif
            <td class="num">—</td>
            <td class="num">—</td>
            <td class="num">{{ number_format($openingBalance, 0, ',', ' ') }} F</td>
        </tr>
        @endif

        @forelse($movementChunk as $movement)
        <tr>
            <td class="nowrap">{{ \Carbon\Carbon::parse($movement['date'])->format('d/m/Y') }}</td>
            <td>{{ $movement['type'] === 'sale' ? 'Achat' : 'Paiement' }}</td>
            <td>
                <strong>{{ $movement['reference'] }}</strong>
                <span class="muted"> — {{ $movement['description'] }}@if(!empty($movement['deposit_merged'])), {{ $movement['credit'] >= $movement['debit'] ? 'payé à la vente' : 'acompte versé à la vente' }}@endif</span>
                @if($movement['type'] === 'sale' && !empty($movement['products']))
                    <div class="product-lines">
                        @foreach($movement['products'] as $product)
                            {{ $product['quantity'] }} × {{ $product['name'] }} à <span class="nowrap">{{ number_format($product['unit_price'], 0, ',', ' ') }} F</span>
                            @if(isset($product['discount']) && $product['discount'] > 0)<span class="warn">(−{{ number_format($product['discount'], 0, ',', ' ') }} F)</span>@endif
                            <span class="nowrap">= {{ number_format($product['total'], 0, ',', ' ') }} F</span><br>
                        @endforeach
                    </div>
                @endif
            </td>
            @if(!$shopId)<td>{{ $movement['shop'] ?? '—' }}</td>@endif
            <td class="num">{{ $movement['debit'] > 0 ? number_format($movement['debit'], 0, ',', ' ') . ' F' : '—' }}</td>
            <td class="num pos">{{ $movement['credit'] > 0 ? number_format($movement['credit'], 0, ',', ' ') . ' F' : '—' }}</td>
            <td class="num bold">{{ number_format($movement['running_balance'], 0, ',', ' ') }} F</td>
        </tr>
        @empty
        <tr><td colspan="{{ $shopId ? 6 : 7 }}" class="empty">Aucun mouvement sur cette période</td></tr>
        @endforelse

        @if($chunkIndex === $lastChunkIndex)
        <tr class="closing">
            <td class="nowrap">{{ \Carbon\Carbon::parse($endDate)->format('d/m/Y') }}</td>
            <td>Clôture</td>
            <td>Créance de clôture</td>
            @if(!$shopId)<td></td>@endif
            <td class="num">{{ number_format($summary['total_purchases'], 0, ',', ' ') }} F</td>
            <td class="num">{{ number_format($summary['total_payments'], 0, ',', ' ') }} F</td>
            <td class="num">{{ number_format($summary['balance'], 0, ',', ' ') }} F</td>
        </tr>
        @endif
    </tbody>
</table>
@endforeach

@if($payments->isNotEmpty())
<div class="section-title">Historique des paiements</div>
<table>
    <thead>
        <tr>
            <th style="width:12%">Date</th>
            <th style="width:18%">Référence</th>
            <th style="width:18%">Mode</th>
            <th style="width:18%" class="num">Montant</th>
            <th>Note</th>
        </tr>
    </thead>
    <tbody>
        @foreach($payments->sortBy('created_at') as $p)
        @php $isAdvance = (float) ($p->debt_before ?? 0) <= 0; @endphp
        <tr class="{{ $isAdvance || $p->cancelled_at ? 'muted' : '' }}">
            <td class="nowrap">{{ $p->created_at->format('d/m/Y') }}</td>
            <td class="nowrap">{{ $p->reference ?? 'PAY-' . str_pad($p->id, 5, '0', STR_PAD_LEFT) }}</td>
            <td>{{ $p->payment_method ? $p->payment_method_label : 'Espèces' }}</td>
            <td class="num">@if($p->cancelled_at)<del>{{ number_format($p->amount, 0, ',', ' ') }} F</del>@else{{ number_format($p->amount, 0, ',', ' ') }} F @endif</td>
            <td class="small">{{ $p->cancelled_at ? 'Annulé, hors total' : ($isAdvance ? 'Avance (aucune dette)' : ($p->notes ?? '')) }}</td>
        </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="3">Total versements reçus</td>
            <td class="num">{{ number_format($payments->whereNull('cancelled_at')->sum('amount'), 0, ',', ' ') }} F</td>
            <td></td>
        </tr>
    </tfoot>
</table>
@endif

<div class="section-title">Bilan de la période</div>
<table class="bilan-table">
    <tbody>
        <tr>
            <td>Dette d'ouverture</td>
            <td class="num">{{ number_format($openingBalance, 0, ',', ' ') }} F</td>
        </tr>
        <tr>
            <td>+ Achats de la période @if($totalDiscounts > 0)<br><span class="muted small">Remises déjà déduites : {{ number_format($totalDiscounts, 0, ',', ' ') }} F</span>@endif</td>
            <td class="num neg">{{ $summary['total_purchases'] > 0 ? '+' : '' }}{{ number_format($summary['total_purchases'], 0, ',', ' ') }} F</td>
        </tr>
        <tr>
            <td>− Paiements reçus</td>
            <td class="num pos">{{ $summary['total_payments'] > 0 ? '−' : '' }}{{ number_format($summary['total_payments'], 0, ',', ' ') }} F</td>
        </tr>
    </tbody>
    <tfoot>
        <tr>
            <td>Solde restant dû</td>
            <td class="num">{{ number_format($summary['balance'], 0, ',', ' ') }} F</td>
        </tr>
    </tfoot>
</table>

<div class="signatures">
    <div class="sig">
        <strong>Signature du réparateur</strong>
        <div class="sig-line"></div>
        <div class="muted">{{ $reseller->contact_name }}</div>
    </div>
    <div class="sig">
        <strong>Signature de la boutique</strong>
        <div class="sig-line"></div>
        <div class="muted">{{ $shopId ? $shopName : 'EGREGORE BUSINESS' }}</div>
    </div>
</div>
@endsection
