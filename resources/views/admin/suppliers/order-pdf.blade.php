@extends('layouts.pdf', [
    'title' => 'Bon de commande',
    'subtitle' => $reference,
    'pdfShop' => $shop,
    'meta' => ['Date : ' . $orderDate->format('d/m/Y')],
    'footerNote' => $reference,
])

@section('content')
@php $outOfStock = collect($orderItems)->contains(fn ($item) => $item['current_stock'] == 0); @endphp
<div class="boxes">
    <div class="box">
        <div class="box-label">Fournisseur</div>
        <div class="box-value">{{ $supplier->company_name }}</div>
        @if($supplier->contact_name)<div>À l'attention de : {{ $supplier->contact_name }}</div>@endif
        @if($supplier->address)<div>{{ $supplier->address }}</div>@endif
        @if($supplier->city)<div>{{ collect([$supplier->city, $supplier->country])->filter()->implode(', ') }}</div>@endif
        @if($supplier->phone)<div>Tél : {{ $supplier->phone }}</div>@endif
        @if($supplier->email)<div>{{ $supplier->email }}</div>@endif
    </div>
    <div class="box">
        <div class="box-label">Commande</div>
        <div class="box-value">{{ count($orderItems) }} référence(s) · {{ collect($orderItems)->sum('quantity') }} pièce(s)</div>
        <div>Émise par : {{ auth()->user()->name }}</div>
        @if($shopEmail)<div>Répondre à : {{ $shopEmail }}</div>@endif
        @if($outOfStock)<div class="neg bold">Commande urgente : rupture de stock</div>@endif
    </div>
</div>

@if($notes)
<div class="notice"><strong>Notes / instructions :</strong> {{ $notes }}</div>
@endif

<table>
    <thead>
        <tr>
            <th style="width:5%">#</th>
            <th>Désignation</th>
            <th class="num" style="width:14%">Stock actuel</th>
            <th class="num" style="width:16%">Qté commandée</th>
            <th style="width:22%">Observations</th>
        </tr>
    </thead>
    <tbody>
        @foreach($orderItems as $index => $item)
        <tr>
            <td class="muted">{{ $index + 1 }}</td>
            <td><strong>{{ $item['product']->name }}</strong>@if($item['product']->sku)<br><span class="muted small">Réf : {{ $item['product']->sku }}</span>@endif</td>
            <td class="num {{ $item['current_stock'] == 0 ? 'neg bold' : '' }}">{{ $item['current_stock'] == 0 ? 'Rupture' : $item['current_stock'] }}</td>
            <td class="num bold">{{ $item['quantity'] }}</td>
            <td class="fill"></td>
        </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="3">TOTAL ({{ count($orderItems) }} référence(s))</td>
            <td class="num">{{ collect($orderItems)->sum('quantity') }}</td>
            <td></td>
        </tr>
    </tfoot>
</table>
<div class="note">Merci de confirmer la réception de cette commande et de nous indiquer les délais de livraison.</div>

<div class="signatures">
    <div class="sig">
        <strong>Signature et cachet du fournisseur</strong>
        <div class="sig-line"></div>
        <div class="muted">{{ $supplier->company_name }}</div>
    </div>
    <div class="sig">
        <strong>Signature de l'acheteur</strong>
        <div class="sig-line"></div>
        <div class="muted">{{ $shopName }}</div>
    </div>
</div>
@endsection
