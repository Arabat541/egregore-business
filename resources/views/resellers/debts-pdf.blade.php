<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>État des créances</title>
<style>
@page { margin: 15mm; }
* { box-sizing: border-box; }
body, div, h1, h2, h3, p, table, th, td { margin: 0; padding: 0; }
body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #222; line-height: 1.4; }
.wrap { padding: 0; }
.header { display: table; width: 100%; border-bottom: 2px solid #dc3545; padding-bottom: 8px; margin-bottom: 12px; }
.header-left, .header-right { display: table-cell; vertical-align: middle; }
.header-right { text-align: right; }
.doc-title { font-size: 16px; font-weight: bold; color: #dc3545; }
.doc-subtitle { font-size: 9px; color: #555; margin-top: 2px; }
.badge { display: inline-block; background: #fdecee; border: 1px solid #f1aeb5; border-radius: 3px; padding: 2px 7px; font-size: 8.5px; color: #842029; margin-bottom: 2px; }
.kpi-bar { display: table; width: 100%; margin-bottom: 12px; border-collapse: separate; border-spacing: 4px 0; }
.kpi { display: table-cell; width: 33%; background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 4px; padding: 6px 8px; text-align: center; }
.kpi-value { font-size: 13px; font-weight: bold; color: #dc3545; }
.kpi-label { font-size: 7.5px; color: #6c757d; margin-top: 1px; }
table { width: 100%; border-collapse: collapse; font-size: 8.5px; }
thead tr { background: #dc3545; color: #fff; }
thead th { padding: 4px 6px; text-align: left; }
thead th.num { text-align: right; }
tbody tr:nth-child(even) { background: #fff5f6; }
tbody td { padding: 4px 6px; border-bottom: 1px solid #e8e8e8; }
tbody td.num { text-align: right; }
.over { color: #dc3545; font-weight: bold; }
tfoot tr { background: #212529; color: #fff; font-weight: bold; }
tfoot td { padding: 4px 6px; }
tfoot td.num { text-align: right; }
.note { font-size: 7.5px; color: #777; margin-top: 6px; }
.footer { margin-top: 10px; border-top: 1px solid #ccc; padding-top: 5px; font-size: 7.5px; color: #888; display: table; width: 100%; }
.footer-left { display: table-cell; }
.footer-right { display: table-cell; text-align: right; }
</style>
</head>
<body>
<div class="wrap">
    <div class="header">
        <div class="header-left">
            <div class="doc-title">État des créances revendeurs</div>
            <div class="doc-subtitle">{{ $rows->count() }} revendeur(s)</div>
        </div>
        <div class="header-right">
            @foreach($filterLabels as $label)
                <span class="badge">{{ $label }}</span><br>
            @endforeach
            <span class="badge">Généré le {{ now()->format('d/m/Y à H:i') }}</span>
        </div>
    </div>

    <div class="kpi-bar">
        <div class="kpi">
            <div class="kpi-value">{{ number_format($rows->sum('debt'), 0, ',', ' ') }} F</div>
            <div class="kpi-label">Total dû{{ $shopId ? ' à la boutique' : '' }}</div>
        </div>
        <div class="kpi">
            <div class="kpi-value">{{ $rows->where('debt', '>', 0)->count() }}</div>
            <div class="kpi-label">Revendeurs avec dette</div>
        </div>
        <div class="kpi">
            <div class="kpi-value">{{ $rows->where('over_limit', true)->count() }}</div>
            <div class="kpi-label">Au-dessus de leur plafond</div>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>Revendeur</th>
                <th style="width:14%">Contact</th>
                <th style="width:12%">Téléphone</th>
                <th class="num" style="width:11%">Plafond</th>
                <th class="num" style="width:12%">Dette{{ $shopId ? ' (boutique)' : '' }}</th>
                <th style="width:14%">Plus ancienne facture due</th>
                <th style="width:11%">Dernier paiement</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $r)
                <tr>
                    <td><strong>{{ $r->company_name }}</strong>@if($r->over_limit) <span class="over">— plafond dépassé</span>@endif</td>
                    <td>{{ $r->contact_name }}</td>
                    <td>{{ $r->phone }}</td>
                    <td class="num">{{ $r->credit_limit > 0 ? number_format($r->credit_limit, 0, ',', ' ') . ' F' : '—' }}</td>
                    <td class="num {{ $r->debt > 0 ? 'over' : '' }}">{{ number_format($r->debt, 0, ',', ' ') }} F</td>
                    <td>
                        @if($r->oldest_due_at)
                            {{ $r->oldest_due_at->format('d/m/Y') }}
                            <span style="color:#777">({{ (int) $r->oldest_due_at->startOfDay()->diffInDays(now()->startOfDay()) }} j)</span>
                        @else — @endif
                    </td>
                    <td>{{ $r->last_payment_at?->format('d/m/Y') ?? 'Jamais' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" style="text-align:center;color:#6c757d">Aucun revendeur avec ces filtres.</td></tr>
            @endforelse
        </tbody>
        @if($rows->isNotEmpty())
        <tfoot>
            <tr>
                <td colspan="4">TOTAL</td>
                <td class="num">{{ number_format($rows->sum('debt'), 0, ',', ' ') }} F</td>
                <td colspan="2"></td>
            </tr>
        </tfoot>
        @endif
    </table>
    <p class="note">
        @if($shopId)
            Dette = factures non soldées dans cette boutique. « Plafond dépassé » compare la dette totale du revendeur (toutes boutiques) à son plafond.
        @else
            Dette = dette totale du revendeur, toutes boutiques.
        @endif
    </p>

    <div class="footer">
        <div class="footer-left">EGREGORE BUSINESS — État des créances</div>
        <div class="footer-right">Généré le {{ now()->format('d/m/Y à H:i') }}</div>
    </div>
</div>
</body>
</html>
