<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Factures fournisseurs</title>
<style>
@page { margin: 12mm; }
* { box-sizing: border-box; }
body, div, h1, h2, h3, p, table, th, td { margin: 0; padding: 0; }
body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #222; line-height: 1.4; }
.wrap { padding: 0; }
.header { display: table; width: 100%; border-bottom: 2px solid #198754; padding-bottom: 8px; margin-bottom: 12px; }
.header-left, .header-right { display: table-cell; vertical-align: middle; }
.header-right { text-align: right; }
.doc-title { font-size: 16px; font-weight: bold; color: #198754; }
.doc-subtitle { font-size: 9px; color: #555; margin-top: 2px; }
.badge { display: inline-block; background: #e8f5ee; border: 1px solid #a3cfbb; border-radius: 3px; padding: 2px 7px; font-size: 8.5px; color: #0f5132; margin-bottom: 2px; }
table { width: 100%; border-collapse: collapse; font-size: 8.5px; }
thead tr { background: #198754; color: #fff; }
thead th { padding: 4px 6px; text-align: left; }
thead th.num { text-align: right; }
tbody tr:nth-child(even) { background: #f4faf6; }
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
            <div class="doc-title">Factures fournisseurs</div>
            <div class="doc-subtitle">
                {{ $orders->count() }} facture(s)
                @if($totalCount > $orders->count()) — les {{ $orders->count() }} plus récentes sur {{ $totalCount }} : affinez les filtres pour tout voir @endif
            </div>
        </div>
        <div class="header-right">
            @if($dateFrom || $dateTo)
                <span class="badge">{{ $dateFrom ? \Carbon\Carbon::parse($dateFrom)->format('d/m/Y') : '…' }} — {{ $dateTo ? \Carbon\Carbon::parse($dateTo)->format('d/m/Y') : '…' }}</span><br>
            @endif
            @foreach($filterLabels as $label)
                <span class="badge">{{ $label }}</span><br>
            @endforeach
            <span class="badge">Généré le {{ now()->format('d/m/Y à H:i') }}</span>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th style="width:13%">Référence</th>
                <th style="width:9%">Date</th>
                @if($showShop)<th style="width:14%">Boutique</th>@endif
                <th>Fournisseur</th>
                <th class="num" style="width:8%">Articles</th>
                <th class="num" style="width:12%">Montant</th>
                <th style="width:11%">Statut</th>
                <th style="width:13%">Créé par</th>
            </tr>
        </thead>
        <tbody>
            @forelse($orders as $o)
                <tr>
                    <td><strong>{{ $o->reference }}</strong></td>
                    <td>{{ $o->order_date?->format('d/m/Y') }}</td>
                    @if($showShop)<td>{{ $o->shop?->name ?? '—' }}</td>@endif
                    <td>{{ $o->supplier?->company_name ?? '—' }}</td>
                    <td class="num">{{ $o->items_count }}</td>
                    <td class="num" style="{{ $o->status === 'cancelled' ? 'text-decoration:line-through;color:#888' : '' }}">{{ number_format((float) $o->total_amount, 0, ',', ' ') }} F</td>
                    <td>{{ $statusLabels[$o->status] ?? $o->status }}</td>
                    <td>{{ $o->user?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ $showShop ? 8 : 7 }}" style="text-align:center;color:#6c757d">Aucune facture avec ces filtres.</td></tr>
            @endforelse
        </tbody>
        @if($orders->isNotEmpty())
        <tfoot>
            <tr>
                <td colspan="{{ $showShop ? 5 : 4 }}">TOTAL (hors annulées)</td>
                <td class="num">{{ number_format($totalAmount, 0, ',', ' ') }} F</td>
                <td colspan="2"></td>
            </tr>
        </tfoot>
        @endif
    </table>

    <div class="footer">
        <div class="footer-left">EGREGORE BUSINESS — Factures fournisseurs</div>
        <div class="footer-right">Généré le {{ now()->format('d/m/Y à H:i') }}</div>
    </div>
</div>
</body>
</html>
