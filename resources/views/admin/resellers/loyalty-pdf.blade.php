<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Rapport de fidélité</title>
<style>
@page { margin: 15mm; }
* { box-sizing: border-box; }
body, div, h1, h2, h3, p, table, th, td { margin: 0; padding: 0; }
body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #222; line-height: 1.4; }
.wrap { padding: 0; }
.header { display: table; width: 100%; border-bottom: 2px solid #b8860b; padding-bottom: 8px; margin-bottom: 12px; }
.header-left, .header-right { display: table-cell; vertical-align: middle; }
.header-right { text-align: right; }
.doc-title { font-size: 16px; font-weight: bold; color: #b8860b; }
.doc-subtitle { font-size: 9px; color: #555; margin-top: 2px; }
.badge { display: inline-block; background: #fdf6e3; border: 1px solid #e6cf8b; border-radius: 3px; padding: 2px 7px; font-size: 8.5px; color: #6b4e00; margin-bottom: 2px; }
.kpi-bar { display: table; width: 100%; margin-bottom: 12px; border-collapse: separate; border-spacing: 4px 0; }
.kpi { display: table-cell; width: 25%; background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 4px; padding: 6px 8px; text-align: center; }
.kpi-value { font-size: 13px; font-weight: bold; color: #b8860b; }
.kpi-label { font-size: 7.5px; color: #6c757d; margin-top: 1px; }
table { width: 100%; border-collapse: collapse; font-size: 8.5px; }
thead tr { background: #b8860b; color: #fff; }
thead th { padding: 4px 6px; text-align: left; }
thead th.num { text-align: right; }
tbody tr:nth-child(even) { background: #fffbf0; }
tbody td { padding: 4px 6px; border-bottom: 1px solid #e8e8e8; }
tbody td.num { text-align: right; }
.over { color: #b8860b; font-weight: bold; }
tfoot tr { background: #212529; color: #fff; font-weight: bold; }
tfoot td { padding: 4px 6px; }
tfoot td.num { text-align: right; }
.note { font-size: 7.5px; color: #777; margin-top: 6px; }
.footer { margin-top: 10px; border-top: 1px solid #ccc; padding-top: 5px; font-size: 7.5px; color: #888; display: table; width: 100%; }
.footer-left { display: table-cell; }
.footer-right { display: table-cell; text-align: right; }
h2 { font-size: 11px; color: #b8860b; margin: 14px 0 6px 0; }
.paid { color: #198754; font-weight: bold; }
</style>
</head>
<body>
@php
    $f = fn ($v) => number_format((float) $v, 0, ',', ' ');
    $methods = ['cash' => 'Espèces', 'mobile_money' => 'Mobile Money', 'bank_transfer' => 'Virement', 'credit' => 'Déduit de la dette'];
    $tiers = ['bronze' => 'Bronze', 'silver' => 'Argent', 'gold' => 'Or', 'platinum' => 'Platine', 'diamond' => 'Diamant'];
@endphp
<div class="wrap">
    <div class="header">
        <div class="header-left">
            <div class="doc-title">Rapport de fidélité</div>
            <div class="doc-subtitle">Programme de fidélité réparateurs — {{ $rows->count() }} réparateur(s) actif(s)</div>
        </div>
        <div class="header-right">
            @foreach($filterLabels as $label)
                <span class="badge">{{ $label }}</span><br>
            @endforeach
            <span class="badge">Généré le {{ now()->format('d/m/Y à H:i') }}</span>
        </div>
    </div>

    <div class="kpi-bar">
        <div class="kpi"><div class="kpi-value">{{ $stats['active_resellers'] }}</div><div class="kpi-label">Réparateurs actifs</div></div>
        <div class="kpi"><div class="kpi-value">{{ $f($stats['total_revenue']) }} F</div><div class="kpi-label">CA de l'année</div></div>
        <div class="kpi"><div class="kpi-value">{{ $f($stats['total_bonus']) }} F</div><div class="kpi-label">Bonus calculés</div></div>
        <div class="kpi"><div class="kpi-value">{{ $f($stats['paid_bonus']) }} F</div><div class="kpi-label">Bonus déjà versés</div></div>
    </div>

    <table>
        <thead>
            <tr>
                <th>Réparateur</th>
                <th class="num" style="width:15%">CA annuel</th>
                <th class="num" style="width:15%">CA payé</th>
                <th style="width:10%">Niveau</th>
                <th class="num" style="width:7%">Taux</th>
                <th class="num" style="width:12%">Bonus</th>
                <th style="width:11%">Statut</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $r)
                <tr>
                    <td><strong>{{ $r['company_name'] }}</strong>@if($r['contact_name'])<br><span style="color:#666">{{ $r['contact_name'] }}</span>@endif</td>
                    <td class="num">{{ $f($r['total_purchases']) }} F</td>
                    <td class="num">{{ $f($r['total_paid']) }} F</td>
                    <td>{{ $r['tier_label'] }}</td>
                    <td class="num">{{ $r['rate'] }}%</td>
                    <td class="num"><strong>{{ $f($r['bonus']) }} F</strong></td>
                    <td>
                        @if($r['is_paid'])<span class="paid">Versé</span>
                        @elseif($r['bonus'] > 0) À verser
                        @else — @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" style="text-align:center;color:#6c757d">Aucun réparateur actif.</td></tr>
            @endforelse
        </tbody>
        @if($rows->isNotEmpty())
        <tfoot>
            <tr>
                <td>TOTAL</td>
                <td class="num">{{ $f($stats['total_revenue']) }} F</td>
                <td class="num">{{ $f($stats['total_paid_revenue']) }} F</td>
                <td colspan="2"></td>
                <td class="num">{{ $f($stats['total_bonus']) }} F</td>
                <td></td>
            </tr>
        </tfoot>
        @endif
    </table>
    <div class="note">
        Le niveau et le bonus portent sur le CA payé de l'année.
        @if($shopFiltered) Filtre boutique : seuls les réparateurs ayant acheté dans cette boutique sont listés, mais leurs achats, montants payés et bonus sont comptés toutes boutiques confondues. @endif
    </div>

    @if($bonusHistory->isNotEmpty())
        <h2>Bonus versés en {{ $year }}</h2>
        <table>
            <thead>
                <tr>
                    <th style="width:11%">Date</th>
                    <th>Réparateur</th>
                    <th class="num" style="width:14%">CA annuel</th>
                    <th style="width:9%">Niveau</th>
                    <th class="num" style="width:7%">Taux</th>
                    <th class="num" style="width:12%">Montant</th>
                    <th style="width:14%">Versé en</th>
                    <th style="width:13%">Par</th>
                </tr>
            </thead>
            <tbody>
                @foreach($bonusHistory as $b)
                    <tr>
                        <td>{{ $b->paid_at?->format('d/m/Y') ?? '—' }}</td>
                        <td>{{ $b->reseller->company_name ?? '—' }}</td>
                        <td class="num">{{ $f($b->yearly_purchases) }} F</td>
                        <td>{{ $tiers[$b->tier] ?? 'Bronze' }}</td>
                        <td class="num">{{ str_replace('.', ',', (string) ((float) $b->bonus_rate)) }}%</td>
                        <td class="num"><strong>{{ $f($b->bonus_amount) }} F</strong></td>
                        <td>{{ $methods[$b->payment_method] ?? ($b->payment_method ?: '—') }}</td>
                        <td>{{ $b->paidBy->name ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="footer">
        <div class="footer-left">EGREGORE BUSINESS — Rapport de fidélité {{ $year }}</div>
        <div class="footer-right">Généré le {{ now()->format('d/m/Y à H:i') }}</div>
    </div>
</div>
</body>
</html>
