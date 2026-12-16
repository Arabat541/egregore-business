<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Réparations</title>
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
</style>
</head>
<body>
<div class="wrap">
    <div class="header">
        <div class="header-left">
            <div class="doc-title">{{ $showMoney ? 'Réparations' : 'Ma liste de travail' }}</div>
            <div class="doc-subtitle">
                {{ $repairs->count() }} réparation(s)
                @if($totalCount > $repairs->count()) — les {{ $repairs->count() }} plus récentes sur {{ $totalCount }} : affinez les filtres pour tout voir @endif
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
                <th style="width:12%">N° ticket</th>
                <th style="width:8%">Date</th>
                <th style="width:14%">Client</th>
                <th style="width:13%">Appareil</th>
                <th>Panne déclarée</th>
                @if($showMoney)<th style="width:10%">Technicien</th>@endif
                <th style="width:11%">Statut</th>
                @if($showMoney)
                    <th class="num" style="width:7%">Coût</th>
                    <th class="num" style="width:7%">Payé</th>
                    <th class="num" style="width:7%">Reste</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($repairs as $r)
                <tr>
                    <td><strong>{{ $r->repair_number }}</strong></td>
                    <td>{{ $r->created_at->format('d/m/Y') }}</td>
                    <td>{{ $r->customer?->full_name ?? '—' }}<br><span style="color:#666">{{ $r->customer?->phone }}</span></td>
                    <td>{{ trim($r->device_brand . ' ' . $r->device_model) }}</td>
                    <td>{{ \Illuminate\Support\Str::limit((string) $r->reported_issue, 90) }}</td>
                    @if($showMoney)<td>{{ $r->technician?->name ?? '—' }}</td>@endif
                    <td>{{ $r->status_label }}</td>
                    @if($showMoney)
                        <td class="num">{{ number_format((float) ($r->final_cost ?? $r->estimated_cost ?? 0), 0, ',', ' ') }}</td>
                        <td class="num">{{ number_format((float) $r->amount_paid, 0, ',', ' ') }}</td>
                        <td class="num">{{ $r->status === \App\Models\Repair::STATUS_CANCELLED ? '—' : number_format($r->remaining_amount, 0, ',', ' ') }}</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $showMoney ? 10 : 6 }}" style="text-align:center;color:#6c757d">Aucune réparation avec ces filtres.</td></tr>
            @endforelse
        </tbody>
        @if($showMoney && $repairs->isNotEmpty())
        <tfoot>
            <tr>
                <td colspan="9">RESTE À ENCAISSER (hors annulées)</td>
                <td class="num">{{ number_format($totalRemaining, 0, ',', ' ') }} F</td>
            </tr>
        </tfoot>
        @endif
    </table>

    <div class="footer">
        <div class="footer-left">EGREGORE BUSINESS — Réparations</div>
        <div class="footer-right">Généré le {{ now()->format('d/m/Y à H:i') }}</div>
    </div>
</div>
</body>
</html>
