<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Tickets SAV</title>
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
            <div class="doc-title">Tickets SAV</div>
            <div class="doc-subtitle">
                {{ $tickets->count() }} ticket(s)
                @if($totalCount > $tickets->count()) — les {{ $tickets->count() }} plus récents sur {{ $totalCount }} : affinez les filtres pour tout voir @endif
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
                <th style="width:10%">N° ticket</th>
                <th style="width:7%">Créé le</th>
                @if($showShop)<th style="width:9%">Boutique</th>@endif
                <th style="width:9%">Type</th>
                <th style="width:13%">Client</th>
                <th style="width:12%">Produit</th>
                <th>Problème</th>
                <th style="width:6%">Priorité</th>
                <th style="width:10%">Statut</th>
                <th style="width:9%">Assigné à</th>
            </tr>
        </thead>
        <tbody>
            @forelse($tickets as $t)
                @php
                    $client = $t->client();
                    $openDays = in_array($t->status, ['open', 'in_progress', 'waiting_customer', 'waiting_parts'], true)
                        ? (int) $t->created_at->copy()->startOfDay()->diffInDays(today()) : 0;
                @endphp
                <tr>
                    <td><strong>{{ $t->ticket_number }}</strong></td>
                    <td>{{ $t->created_at->format('d/m/Y') }}</td>
                    @if($showShop)<td>{{ $t->shop?->name ?? '—' }}</td>@endif
                    <td>{{ $t->type_name }}</td>
                    <td>
                        @if($client)
                            {{ $client['name'] }}@if($client['reseller']) (revendeur)@endif<br><span style="color:#666">{{ $client['phone'] }}</span>
                        @else — @endif
                    </td>
                    <td>{{ \Illuminate\Support\Str::limit((string) ($t->product?->name ?? $t->product_name ?? '—'), 40) }}</td>
                    <td>{{ \Illuminate\Support\Str::limit((string) $t->issue_description, 90) }}</td>
                    <td style="{{ in_array($t->priority, ['urgent', 'high'], true) ? 'color:#b02a37;font-weight:bold' : '' }}">{{ $t->priority_name }}</td>
                    <td>{{ $t->status_name }}@if($openDays > 0)<br><span style="color:{{ $openDays > 7 ? '#b02a37' : '#856404' }}">depuis {{ $openDays }} j</span>@endif</td>
                    <td>{{ $t->assignedUser?->name ?? 'Non assigné' }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ $showShop ? 10 : 9 }}" style="text-align:center;color:#6c757d">Aucun ticket avec ces filtres.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">
        <div class="footer-left">EGREGORE BUSINESS — Tickets SAV</div>
        <div class="footer-right">Généré le {{ now()->format('d/m/Y à H:i') }}</div>
    </div>
</div>
</body>
</html>
