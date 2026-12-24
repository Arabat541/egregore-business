@extends('layouts.pdf', [
    'title' => 'Évolution du stock',
    'subtitle' => 'Stock en fin de mois reconstruit depuis les mouvements, valeur au prix d\'achat en vigueur',
    'pdfShop' => \App\Models\Shop::find(request()->integer('shop_id')),
    'meta' => $filterLabels,
])

@section('content')
@php $f = fn ($v) => number_format((float) $v, 0, ',', ' '); @endphp
<div class="section-title">Mois par mois</div>
    <table>
        <thead>
            <tr>
                <th>Mois</th>
                <th class="num">Stock fin de mois</th>
                <th class="num">Valeur du stock</th>
                <th class="num">Achats</th>
                <th class="num">Montant des achats</th>
                <th class="num">Ventes nettes</th>
                <th class="num">Réparations</th>
                <th class="num">Transferts</th>
                <th class="num">Pertes, ajustements, inventaires</th>
            </tr>
        </thead>
        <tbody>
            @forelse($monthly as $m)
                <tr>
                    <td>{{ $m['label'] }}</td>
                    <td class="num">{{ $f($m['stock_qty']) }}</td>
                    <td class="num">{{ $f($m['stock_value']) }} F @if($m['estimated'])<span class="warn small">(estimée)</span>@endif</td>
                    <td class="num pos">{{ $m['purchases_qty'] > 0 ? '+' : '' }}{{ $f($m['purchases_qty']) }}</td>
                    <td class="num">{{ $f($m['purchases_amount']) }} F</td>
                    <td class="num neg">{{ $f($m['sales_qty']) }}</td>
                    <td class="num">{{ $f($m['repairs_qty']) }}</td>
                    <td class="num">{{ $m['transfers_qty'] > 0 ? '+' : '' }}{{ $f($m['transfers_qty']) }}</td>
                    <td class="num">{{ $m['losses_qty'] > 0 ? '+' : '' }}{{ $f($m['losses_qty']) }}</td>
                </tr>
            @empty
                <tr><td colspan="9" class="empty">Aucun mois dans la période.</td></tr>
            @endforelse
        </tbody>
    </table>
    <div class="note">Valeurs « estimées » avant le {{ $liveSince->format('d/m/Y') }} : prix d'achat repris des réceptions fournisseurs.</div>

    <div class="section-title">Par produit</div>
    <div class="note">
        Du plus urgent (stock qui tient le moins longtemps) au moins urgent ; produits inactifs à la fin.
        @if($productsTotal > $products->count()) Les {{ $products->count() }} premiers sur {{ $productsTotal }} : affinez les filtres pour voir les autres. @endif
    </div>
    <table>
        <thead>
            <tr>
                <th>Produit</th>
                <th style="width:13%">Catégorie</th>
                <th class="num" style="width:7%">Stock début</th>
                <th class="num" style="width:7%">Stock fin</th>
                <th class="num" style="width:8%">Ventes / mois</th>
                <th class="num" style="width:10%">Le stock actuel tient</th>
                <th class="num" style="width:10%">Dernier prix payé</th>
                <th class="num" style="width:11%">Prix d'achat sur la période</th>
            </tr>
        </thead>
        <tbody>
            @forelse($products as $p)
                <tr>
                    <td>{{ $p->name }}@unless($p->is_active) <span class="muted">(inactif)</span>@endunless @if($p->sku)<br><span class="muted">{{ $p->sku }}</span>@endif</td>
                    <td>{{ $p->category ?? '—' }}</td>
                    <td class="num">{{ $p->stock_start }}</td>
                    <td class="num">{{ $p->stock_end }}</td>
                    <td class="num">{{ number_format($p->avg_monthly_sales, 1, ',', ' ') }}</td>
                    <td class="num">
                        @if($p->coverage_months === null) —
                        @else <span class="{{ $p->coverage_months < 1 ? 'neg bold' : '' }}">{{ number_format($p->coverage_months, 1, ',', ' ') }} mois</span>
                        @endif
                    </td>
                    <td class="num">{{ $p->last_paid_price !== null ? $f($p->last_paid_price) . ' F' : '—' }}</td>
                    <td class="num">
                        @if($p->price_change_pct === null || $p->price_change_pct == 0) stable
                        @else <span class="{{ $p->price_change_pct > 0 ? 'neg' : 'pos' }}">{{ $p->price_change_pct > 0 ? '+' : '' }}{{ number_format($p->price_change_pct, 1, ',', ' ') }} %</span>
                        @endif
                        @if($p->price_estimated)<span class="warn small">(estimé)</span>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty">Aucun produit avec ces filtres.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
