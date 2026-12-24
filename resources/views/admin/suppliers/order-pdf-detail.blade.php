@extends('layouts.pdf', [
    'title' => 'Facture fournisseur',
    'subtitle' => $order->reference,
    'pdfShop' => $order->shop,
    'meta' => ['Date : ' . $order->order_date->format('d/m/Y'), 'Statut : ' . (['draft' => 'Brouillon', 'sent' => 'Envoyée', 'confirmed' => 'Confirmée', 'received' => 'Réceptionnée', 'cancelled' => 'Annulée'][$order->status] ?? $order->status)],
])

@section('content')
@php $received = $order->status === 'received'; @endphp
@if($order->status === 'cancelled')<div class="notice notice-neg"><strong>Facture annulée.</strong></div>@endif
<div class="boxes">
    <div class="box">
        <div class="box-label">Fournisseur</div>
        <div class="box-value">{{ $order->supplier->company_name }}</div>
        @if($order->supplier->contact_name)<div>Contact : {{ $order->supplier->contact_name }}</div>@endif
        @if($order->supplier->address)<div>{{ $order->supplier->address }}</div>@endif
        @if($order->supplier->city)<div>{{ collect([$order->supplier->city, $order->supplier->country])->filter()->implode(', ') }}</div>@endif
        @if($order->supplier->phone)<div>Tél : {{ $order->supplier->phone }}</div>@endif
        @if($order->supplier->email)<div>{{ $order->supplier->email }}</div>@endif
    </div>
    <div class="box">
        <div class="box-label">Facture</div>
        <div class="box-value">{{ number_format($order->total_amount, 0, ',', ' ') }} F</div>
        <div>Créée par : {{ $order->user->name ?? '—' }}</div>
        @if($order->shop?->email)<div>E-mail boutique : {{ $order->shop->email }}</div>@endif
        @if($order->received_date)<div>Réceptionnée le {{ $order->received_date->format('d/m/Y') }}</div>@endif
    </div>
</div>

<table>
    <thead>
        <tr>
            <th>Produit</th>
            <th class="num" style="width:14%">Qté commandée</th>
            @if($received)<th class="num" style="width:12%">Qté reçue</th>@endif
            <th class="num" style="width:16%">Prix unitaire</th>
            <th class="num" style="width:16%">Total</th>
        </tr>
    </thead>
    <tbody>
        @foreach($order->items as $item)
        <tr>
            <td><strong>{{ $item->product->name ?? $item->product_name }}</strong>@if($item->product?->sku)<br><span class="muted small">Réf : {{ $item->product->sku }}</span>@endif</td>
            <td class="num">{{ $item->quantity_ordered }}</td>
            @if($received)<td class="num {{ $item->quantity_received != $item->quantity_ordered ? 'warn bold' : '' }}">{{ $item->quantity_received }}</td>@endif
            <td class="num">{{ number_format($item->unit_price, 0, ',', ' ') }} F</td>
            <td class="num">{{ number_format($item->total_price, 0, ',', ' ') }} F</td>
        </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td>TOTAL ({{ $order->items->count() }} référence(s))</td>
            <td class="num">{{ $order->items->sum('quantity_ordered') }}</td>
            @if($received)<td class="num">{{ $order->items->sum('quantity_received') }}</td>@endif
            <td></td>
            <td class="num">{{ number_format($order->total_amount, 0, ',', ' ') }} F</td>
        </tr>
    </tfoot>
</table>

@if($order->notes)
<div class="notice"><strong>Notes :</strong> {{ $order->notes }}</div>
@endif
@endsection
