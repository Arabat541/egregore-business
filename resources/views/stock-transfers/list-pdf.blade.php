@extends('layouts.pdf', [
    'title' => 'Transferts de stock',
    'subtitle' => $transfers->count() . ' transfert(s)',
    'pdfShop' => \App\Models\Shop::find($shopId),
    'meta' => $filterLabels,
])

@section('content')
<table>
        <thead>
            <tr>
                <th style="width:12%">Référence</th>
                <th style="width:10%">Date</th>
                @if($shopId)<th style="width:7%">Sens</th>@endif
                <th style="width:14%">Départ</th>
                <th style="width:14%">Arrivée</th>
                <th>Produits</th>
                <th class="num" style="width:6%">Qté</th>
                <th style="width:9%">Statut</th>
                <th style="width:10%">Créé par</th>
            </tr>
        </thead>
        <tbody>
            @forelse($transfers as $t)
                <tr>
                    <td class="nowrap"><strong>{{ $t->reference }}</strong></td>
                    <td class="nowrap">{{ $t->created_at->format('d/m/Y H:i') }}</td>
                    @if($shopId)<td>{{ $t->to_shop_id === $shopId ? 'Entrant' : 'Sortant' }}</td>@endif
                    <td>{{ $t->fromShop?->name ?? '—' }}</td>
                    <td>{{ $t->toShop?->name ?? '—' }}</td>
                    <td class="small">{{ $t->items->map(fn($i) => ($i->product?->name ?? 'Produit supprimé') . ' ×' . $i->quantity)->implode(', ') }}</td>
                    <td class="num">{{ $t->items->sum('quantity') }}</td>
                    <td>{{ $t->status_label }}</td>
                    <td>{{ $t->user?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ $shopId ? 9 : 8 }}" class="empty">Aucun transfert avec ces filtres.</td></tr>
            @endforelse
        </tbody>
        @if($transfers->isNotEmpty())
        <tfoot>
            <tr>
                <td colspan="{{ $shopId ? 6 : 5 }}">TOTAL</td>
                <td class="num">{{ $transfers->sum(fn($t) => $t->items->sum('quantity')) }}</td>
                <td colspan="2"></td>
            </tr>
        </tfoot>
        @endif
    </table>
@endsection
