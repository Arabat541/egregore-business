@extends('layouts.pdf', [
    'title' => "Fiche d'inventaire",
    'subtitle' => $inventory->reference,
    'pdfShop' => $inventory->shop,
    'meta' => ['Créé le ' . $inventory->created_at->format('d/m/Y à H:i') . ' par ' . ($inventory->user->name ?? '—'), 'Statut : ' . $inventory->status_label, $items->count() . ' produit(s) · ' . $itemsByCategory->count() . ' catégorie(s)'],
])

@push('pdf-styles')
.count-table { margin-bottom: 0; }
.count-table td { height: 15px; }
@endpush

@section('content')
<div class="note">Comptez chaque produit et notez la quantité dans la colonne « Physique ». Colonne « Notes » : produit endommagé, mal placé, etc.</div>

{{-- Tableaux légers, par blocs de 25 lignes : DomPDF est lent sur les grands tableaux. --}}
@foreach($itemsByCategory as $categoryName => $categoryItems)
<div class="section-title">{{ $categoryName }} ({{ $categoryItems->count() }} produit{{ $categoryItems->count() > 1 ? 's' : '' }})</div>
@foreach($categoryItems->chunk(25) as $chunk)
<table class="count-table">
    @if($loop->first)
    <thead>
        <tr>
            <th style="width:44%">Produit</th>
            <th style="width:16%">Réf.</th>
            <th style="width:10%" class="num">Théorique</th>
            <th style="width:10%">Physique</th>
            <th style="width:20%">Notes</th>
        </tr>
    </thead>
    @endif
    <tbody>
        @foreach($chunk as $item)
        <tr>
            <td style="width:44%">{{ $item->product->name }}</td>
            <td style="width:16%" class="muted">{{ $item->product->sku }}</td>
            <td style="width:10%" class="num bold">{{ $item->theoretical_quantity }}</td>
            <td style="width:10%" class="fill"></td>
            <td style="width:20%" class="fill"></td>
        </tr>
        @endforeach
    </tbody>
</table>
@endforeach
@endforeach

<div class="signatures">
    <div class="sig">
        <strong>Effectué par</strong>
        <div class="sig-line"></div>
        <div class="muted">Nom et signature</div>
    </div>
    <div class="sig">
        <strong>Date et heure de fin</strong>
        <div class="sig-line"></div>
        <div class="muted">____/____/________ à ____:____</div>
    </div>
</div>
@endsection
