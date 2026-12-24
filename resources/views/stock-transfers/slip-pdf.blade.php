@extends('layouts.pdf', [
    'title' => 'Bon de transfert',
    'subtitle' => $transfer->reference,
    'pdfShop' => $transfer->fromShop,
    'meta' => ['Créé le ' . $transfer->created_at->format('d/m/Y à H:i') . ' par ' . ($transfer->user?->name ?? '—'), 'Statut : ' . $transfer->status_label],
])

@section('content')
<div class="boxes">
    <div class="box">
        <div class="box-label">Boutique de départ</div>
        <div class="box-value">{{ $transfer->fromShop?->name ?? '—' }}</div>
        @if($transfer->in_transit_at)<div class="muted">Expédié le {{ $transfer->in_transit_at->format('d/m/Y à H:i') }}{{ $transfer->sentBy ? ' par ' . $transfer->sentBy->name : '' }}</div>@endif
    </div>
    <div class="box">
        <div class="box-label">Boutique d'arrivée</div>
        <div class="box-value">{{ $transfer->toShop?->name ?? '—' }}</div>
        @if($transfer->received_at)<div class="muted">Reçu le {{ $transfer->received_at->format('d/m/Y à H:i') }}{{ $transfer->receivedBy ? ' par ' . $transfer->receivedBy->name : '' }}</div>@endif
    </div>
</div>

<table>
    <thead>
        <tr>
            <th style="width:5%">#</th>
            <th style="width:17%">Réf.</th>
            <th>Produit</th>
            <th class="num" style="width:12%">Qté envoyée</th>
            <th class="num" style="width:12%">Qté reçue</th>
            <th style="width:20%">Observations</th>
        </tr>
    </thead>
    <tbody>
        @foreach($transfer->items as $i => $item)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td class="nowrap">{{ $item->product?->sku ?? '—' }}</td>
                <td>{{ $item->product?->name ?? 'Produit supprimé' }}</td>
                <td class="num">{{ $item->quantity }}</td>
                @if($item->quantity_received !== null)
                    <td class="num">{{ $item->quantity_received }}</td>
                @else
                    <td class="fill"></td>
                @endif
                <td class="fill">{{ $item->notes }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="3">TOTAL ({{ $transfer->items->count() }} référence(s))</td>
            <td class="num">{{ $transfer->items->sum('quantity') }}</td>
            <td class="num">{{ $transfer->items->whereNotNull('quantity_received')->isNotEmpty() ? $transfer->items->sum('quantity_received') : '' }}</td>
            <td></td>
        </tr>
    </tfoot>
</table>

@if($transfer->notes)
<div class="notice"><strong>Notes :</strong> {{ $transfer->notes }}</div>
@endif
@if($transfer->reception_notes)
<div class="notice"><strong>Notes de réception :</strong> {{ $transfer->reception_notes }}</div>
@endif

<div class="signatures">
    <div class="sig">
        <strong>Expédié par</strong>
        <div class="muted">{{ $transfer->fromShop?->name }}</div>
        <div class="sig-line"></div>
        <div class="muted">Nom, date et signature</div>
    </div>
    <div class="sig">
        <strong>Reçu par</strong>
        <div class="muted">{{ $transfer->toShop?->name }}</div>
        <div class="sig-line"></div>
        <div class="muted">Nom, date et signature</div>
    </div>
</div>
@endsection
