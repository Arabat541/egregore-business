<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Évolution du stock</title>
<style>
@page { margin: 12mm; }
* { box-sizing: border-box; }
body, div, h1, h2, h3, p, table, th, td { margin: 0; padding: 0; }
body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #222; line-height: 1.4; }
.wrap { padding: 0; }
.header { display: table; width: 100%; border-bottom: 2px solid #0d6efd; padding-bottom: 8px; margin-bottom: 12px; }
.header-left, .header-right { display: table-cell; vertical-align: middle; }
.header-right { text-align: right; }
.doc-title { font-size: 16px; font-weight: bold; color: #0d6efd; }
.doc-subtitle { font-size: 9px; color: #555; margin-top: 2px; }
.badge { display: inline-block; background: #e7f1ff; border: 1px solid #9ec5fe; border-radius: 3px; padding: 2px 7px; font-size: 8.5px; color: #084298; margin-bottom: 2px; }
table { width: 100%; border-collapse: collapse; font-size: 8.5px; }
thead tr { background: #0d6efd; color: #fff; }
thead th { padding: 4px 6px; text-align: left; }
thead th.num { text-align: right; }
tbody tr:nth-child(even) { background: #f5f9ff; }
tbody td { padding: 4px 6px; border-bottom: 1px solid #e8e8e8; vertical-align: top; }
tbody td.num { text-align: right; }
tfoot tr { background: #212529; color: #fff; font-weight: bold; }
tfoot td { padding: 4px 6px; }
tfoot td.num { text-align: right; }
.footer { margin-top: 10px; border-top: 1px solid #ccc; padding-top: 5px; font-size: 7.5px; color: #888; display: table; width: 100%; }
.footer-left { display: table-cell; }
.footer-right { display: table-cell; text-align: right; }
h2 { font-size: 11px; color: #0d6efd; margin: 14px 0 6px 0; }
.note { font-size: 7.5px; color: #666; margin-top: 4px; }
.est { color: #856404; font-size: 7px; }
.pos { color: #198754; } .neg { color: #b02a37; }
</style>
</head>
<body>
@php $f = fn ($v) => number_format((float) $v, 0, ',', ' '); @endphp
<div class="wrap">
    <div class="header">
        <div class="header-left">
            <div class="doc-title">Évolution du stock</div>
            <div class="doc-subtitle">Stock en fin de mois reconstruit depuis les mouvements de stock, valeur au prix d'achat en vigueur.</div>
        </div>
        <div class="header-right">
            @foreach($filterLabels as $label)
                <span class="badge">{{ $label }}</span><br>
            @endforeach
            <span class="badge">Généré le {{ now()->format('d/m/Y à H:i') }}</span>
        </div>
    </div>

    <h2>Mois par mois</h2>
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
                    <td class="num">{{ $f($m['stock_value']) }} F @if($m['estimated'])<span class="est">(estimée)</span>@endif</td>
                    <td class="num pos">{{ $m['purchases_qty'] > 0 ? '+' : '' }}{{ $f($m['purchases_qty']) }}</td>
                    <td class="num">{{ $f($m['purchases_amount']) }} F</td>
                    <td class="num neg">{{ $f($m['sales_qty']) }}</td>
                    <td class="num">{{ $f($m['repairs_qty']) }}</td>
                    <td class="num">{{ $m['transfers_qty'] > 0 ? '+' : '' }}{{ $f($m['transfers_qty']) }}</td>
                    <td class="num">{{ $m['losses_qty'] > 0 ? '+' : '' }}{{ $f($m['losses_qty']) }}</td>
                </tr>
            @empty
                <tr><td colspan="9" style="text-align:center;color:#6c757d">Aucun mois dans la période.</td></tr>
            @endforelse
        </tbody>
    </table>
    <div class="note">Valeurs « estimées » avant le {{ $liveSince->format('d/m/Y') }} : prix d'achat repris des réceptions fournisseurs.</div>

    <h2>Par produit</h2>
    <div class="note" style="margin-bottom:4px">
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
                    <td>{{ $p->name }}@unless($p->is_active) <span style="color:#888">(inactif)</span>@endunless @if($p->sku)<br><span style="color:#888">{{ $p->sku }}</span>@endif</td>
                    <td>{{ $p->category ?? '—' }}</td>
                    <td class="num">{{ $p->stock_start }}</td>
                    <td class="num">{{ $p->stock_end }}</td>
                    <td class="num">{{ number_format($p->avg_monthly_sales, 1, ',', ' ') }}</td>
                    <td class="num">
                        @if($p->coverage_months === null) —
                        @else <span class="{{ $p->coverage_months < 1 ? 'neg' : '' }}" style="{{ $p->coverage_months < 1 ? 'font-weight:bold' : '' }}">{{ number_format($p->coverage_months, 1, ',', ' ') }} mois</span>
                        @endif
                    </td>
                    <td class="num">{{ $p->last_paid_price !== null ? $f($p->last_paid_price) . ' F' : '—' }}</td>
                    <td class="num">
                        @if($p->price_change_pct === null || $p->price_change_pct == 0) stable
                        @else <span class="{{ $p->price_change_pct > 0 ? 'neg' : 'pos' }}">{{ $p->price_change_pct > 0 ? '+' : '' }}{{ number_format($p->price_change_pct, 1, ',', ' ') }} %</span>
                        @endif
                        @if($p->price_estimated)<span class="est">(estimé)</span>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" style="text-align:center;color:#6c757d">Aucun produit avec ces filtres.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">
        <div class="footer-left">EGREGORE BUSINESS — Évolution du stock</div>
        <div class="footer-right">Généré le {{ now()->format('d/m/Y à H:i') }}</div>
    </div>
</div>
</body>
</html>
