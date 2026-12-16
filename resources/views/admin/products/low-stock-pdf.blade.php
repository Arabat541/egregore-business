<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Liste à commander</title>
<style>
@page { margin: 15mm; }
* { box-sizing: border-box; }
body, div, h1, h2, h3, p, table, th, td { margin: 0; padding: 0; }
body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #222; line-height: 1.4; }
.wrap { padding: 0; }
.header { display: table; width: 100%; border-bottom: 2px solid #fd7e14; padding-bottom: 8px; margin-bottom: 12px; }
.header-left, .header-right { display: table-cell; vertical-align: middle; }
.header-right { text-align: right; }
.doc-title { font-size: 16px; font-weight: bold; color: #fd7e14; }
.doc-subtitle { font-size: 9px; color: #555; margin-top: 2px; }
.badge { display: inline-block; background: #fff3cd; border: 1px solid #ffc107; border-radius: 3px; padding: 2px 7px; font-size: 8.5px; color: #856404; margin-bottom: 2px; }
.section-title { font-size: 10px; font-weight: bold; color: #fd7e14; border-bottom: 1px solid #dee2e6; padding-bottom: 3px; margin: 10px 0 6px 0; }
table { width: 100%; border-collapse: collapse; font-size: 8.5px; margin-bottom: 8px; }
thead tr { background: #fd7e14; color: #fff; }
thead th { padding: 4px 6px; font-weight: bold; text-align: left; }
thead th.num { text-align: right; }
tbody tr:nth-child(even) { background: #fff8f0; }
tbody td { padding: 4px 6px; border-bottom: 1px solid #e8e8e8; }
tbody td.num { text-align: right; }
td.out { color: #dc3545; font-weight: bold; }
td.fill { border: 1px solid #bbb; background: #fff; }
.footer { margin-top: 10px; border-top: 1px solid #ccc; padding-top: 5px; font-size: 7.5px; color: #888; display: table; width: 100%; }
.footer-left { display: table-cell; }
.footer-right { display: table-cell; text-align: right; }
</style>
</head>
<body>
<div class="wrap">
    <div class="header">
        <div class="header-left">
            <div class="doc-title">Liste à commander</div>
            <div class="doc-subtitle">Produits en rupture ou sous leur seuil d'alerte — {{ $products->count() }} produit(s)</div>
        </div>
        <div class="header-right">
            @foreach($filterLabels as $label)
                <span class="badge">{{ $label }}</span><br>
            @endforeach
            <span class="badge">Généré le {{ now()->format('d/m/Y à H:i') }}</span>
        </div>
    </div>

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
                        <td class="num {{ $p->quantity_in_stock <= 0 ? 'out' : '' }}">{{ $p->quantity_in_stock }}</td>
                        <td class="num">{{ $p->stock_alert_threshold }}</td>
                        <td class="num">{{ max(0, $p->stock_alert_threshold - $p->quantity_in_stock) }}</td>
                        <td class="num">{{ number_format((float) $p->purchase_price, 0, ',', ' ') }} F</td>
                        <td class="fill"></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @empty
        <p style="text-align:center;color:#6c757d;margin-top:20px">Aucun produit en alerte avec ces filtres.</p>
    @endforelse

    <div class="footer">
        <div class="footer-left">EGREGORE BUSINESS — Liste à commander</div>
        <div class="footer-right">Généré le {{ now()->format('d/m/Y à H:i') }}</div>
    </div>
</div>
</body>
</html>
