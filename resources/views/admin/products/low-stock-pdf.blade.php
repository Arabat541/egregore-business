@extends('layouts.pdf', [
    'title' => 'Liste à commander',
    'subtitle' => 'Rupture ou sous le seuil d\'alerte — ' . $products->count() . ' produit(s)',
    'pdfShop' => \App\Models\Shop::find(request()->integer('shop_id')),
    'meta' => $filterLabels,
])

@section('content')
@forelse($productsByShop as $shopName => $rows)
        <div class="section-title">{{ $shopName }} ({{ $rows->count() }})</div>
        <table>
            <thead>
                <tr>
                    <th style="width:13%">Réf.</th>
                    <th>Produit</th>
                    <th style="width:14%">Catégorie</th>
                    <th class="num" style="width:7%">Stock</th>
                    <th class="num" style="width:7%">Seuil</th>
                    <th class="num" style="width:10%">Pour revenir au seuil</th>
                    <th class="num" style="width:10%">Prix d'achat</th>
                    <th style="width:11%">Qté commandée</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $p)
                    <tr>
                        <td>{{ $p->sku }}</td>
                        <td>{{ $p->name }}</td>
                        <td>{{ $p->category?->name ?? '—' }}</td>
                        <td class="num {{ $p->quantity_in_stock <= 0 ? 'neg bold' : '' }}">{{ $p->quantity_in_stock }}</td>
                        <td class="num">{{ $p->stock_alert_threshold }}</td>
                        <td class="num">{{ max(0, $p->stock_alert_threshold - $p->quantity_in_stock) }}</td>
                        <td class="num">{{ number_format((float) $p->purchase_price, 0, ',', ' ') }} F</td>
                        <td style="border:1px solid #adb5bd"></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @empty
        <p class="note" style="text-align:center">Aucun produit en alerte avec ces filtres.</p>
    @endforelse
@endsection
