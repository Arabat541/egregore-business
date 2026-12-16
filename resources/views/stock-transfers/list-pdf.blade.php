<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Transferts de stock</title>
<style>
@page { margin: 12mm; }
* { box-sizing: border-box; }
body, div, h1, h2, h3, p, table, th, td { margin: 0; padding: 0; }
body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #222; line-height: 1.4; }
.wrap { padding: 0; }
.header { display: table; width: 100%; border-bottom: 2px solid #6f42c1; padding-bottom: 8px; margin-bottom: 12px; }
.header-left, .header-right { display: table-cell; vertical-align: middle; }
.header-right { text-align: right; }
.doc-title { font-size: 16px; font-weight: bold; color: #6f42c1; }
.doc-subtitle { font-size: 9px; color: #555; margin-top: 2px; }
.badge { display: inline-block; background: #f3ecff; border: 1px solid #c5a8f0; border-radius: 3px; padding: 2px 7px; font-size: 8.5px; color: #4a2a85; margin-bottom: 2px; }
table { width: 100%; border-collapse: collapse; font-size: 8.5px; }
thead tr { background: #6f42c1; color: #fff; }
thead th { padding: 4px 6px; text-align: left; }
thead th.num { text-align: right; }
tbody tr:nth-child(even) { background: #f8f5ff; }
tbody td { padding: 4px 6px; border-bottom: 1px solid #e8e8e8; vertical-align: top; }
tbody td.num { text-align: right; }
tfoot tr { background: #212529; color: #fff; font-weight: bold; }
tfoot td { padding: 4px 6px; }
tfoot td.num { text-align: right; }
.footer { margin-top: 10px; border-top: 1px solid #ccc; padding-top: 5px; font-size: 7.5px; color: #888; display: table; width: 100%; }
.footer-left { display: table-cell; }
.footer-right { display: table-cell; text-align: right; }
</style>
</head>
<body>
<div class="wrap">
    <div class="header">
        <div class="header-left">
            <div class="doc-title">Transferts de stock</div>
            <div class="doc-subtitle">{{ $transfers->count() }} transfert(s)</div>
        </div>
        <div class="header-right">
            @foreach($filterLabels as $label)
                <span class="badge">{{ $label }}</span><br>
            @endforeach
            <span class="badge">Généré le {{ now()->format('d/m/Y à H:i') }}</span>
        </div>
    </div>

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
                    <td><strong>{{ $t->reference }}</strong></td>
                    <td>{{ $t->created_at->format('d/m/Y H:i') }}</td>
                    @if($shopId)<td>{{ $t->to_shop_id === $shopId ? 'Entrant' : 'Sortant' }}</td>@endif
                    <td>{{ $t->fromShop?->name ?? '—' }}</td>
                    <td>{{ $t->toShop?->name ?? '—' }}</td>
                    <td style="font-size:7.5px">{{ $t->items->map(fn($i) => ($i->product?->name ?? 'Produit supprimé') . ' ×' . $i->quantity)->implode(', ') }}</td>
                    <td class="num">{{ $t->items->sum('quantity') }}</td>
                    <td>{{ $t->status_label }}</td>
                    <td>{{ $t->user?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ $shopId ? 9 : 8 }}" style="text-align:center;color:#6c757d">Aucun transfert avec ces filtres.</td></tr>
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

    <div class="footer">
        <div class="footer-left">EGREGORE BUSINESS — Transferts de stock</div>
        <div class="footer-right">Généré le {{ now()->format('d/m/Y à H:i') }}</div>
    </div>
</div>
</body>
</html>
