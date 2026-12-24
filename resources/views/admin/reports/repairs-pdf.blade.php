@extends('layouts.pdf', [
    'title' => 'Rapport des réparations',
    'subtitle' => 'Synthèse · Performance des techniciens · Appareils',
    'pdfShop' => $shop,
    'meta' => array_merge([
        \Carbon\Carbon::parse($startDate)->format('d/m/Y') . ' — ' . \Carbon\Carbon::parse($endDate)->format('d/m/Y'),
        $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
    ], $filterLabels),
])

@section('content')
<div class="kpi-bar">
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ $totalRepairs }}</div>
        <div class="kpi-label">Réparations</div>
    </div>
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($totalRevenue, 0, ',', ' ') }} F</div>
        <div class="kpi-label">CA main-d'œuvre</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ $successRate }} %</div>
        <div class="kpi-label">Taux de succès</div>
    </div>
    <div class="kpi">
        <div class="kpi-value">{{ $deliveredCount }}</div>
        <div class="kpi-label">Livrées</div>
    </div>
    <div class="kpi">
        <div class="kpi-value">{{ $avgRepairTime ? round($avgRepairTime, 1).'h' : '—' }}</div>
        <div class="kpi-label">Délai moyen</div>
    </div>
</div>

@php $pf = fn ($v) => number_format((float) $v, 0, ',', ' '); @endphp
<div class="section-title">Bénéfice réparations — {{ $repairProfit['count'] }} réparations livrées dans la période</div>
<table>
    <tbody>
        <tr><td>Main d'œuvre</td><td class="num">{{ $pf($repairProfit['labor']) }} F</td></tr>
        <tr><td>Pièces au prix normal</td><td class="num">{{ $pf($repairProfit['parts']) }} F</td></tr>
        <tr><td>Pièces au prix d'achat</td><td class="num">{{ round((float) $repairProfit['parts_purchase']) != 0 ? '− ' : '' }}{{ $pf($repairProfit['parts_purchase']) }} F</td></tr>
        <tr><td>Marge sur les pièces</td><td class="num">{{ $pf($repairProfit['parts_margin']) }} F</td></tr>
        <tr><td><strong>Bénéfice réparations (main d'œuvre + marge sur les pièces)</strong></td><td class="num"><strong>{{ $pf($repairProfit['profit']) }} F</strong></td></tr>
        <tr><td><strong>Moyenne par réparation</strong></td><td class="num"><strong>{{ $pf($repairProfit['avg']) }} F</strong></td></tr>
        <tr><td>Part technicien ({{ $repairProfit['tech_share_percent'] }} %, moins SAV déduit)</td><td class="num">{{ round((float) $repairProfit['tech_payout']) != 0 ? '− ' : '' }}{{ $pf($repairProfit['tech_payout']) }} F</td></tr>
    </tbody>
    <tfoot>
        <tr><td>Après part technicien</td><td class="num">{{ $pf($repairProfit['after_tech']) }} F</td></tr>
    </tfoot>
</table>
<div class="note">Réparations livrées dans la période (date de livraison), selon la boutique et le technicien choisis ; le filtre de statut ne s'applique pas ici. Loyer, salaires et autres charges non inclus.</div>

<div class="cols">
<div class="col">
    <div class="section-title">Par statut</div>
    <table>
        <thead><tr><th>Statut</th><th class="num">Nb</th></tr></thead>
        <tbody>
        @foreach($repairsByStatus as $row)
        <tr><td>{{ $row->label }}</td><td class="num">{{ $row->count }}</td></tr>
        @endforeach
        </tbody>
    </table>
</div>
<div class="col">
    <div class="section-title">Par type d'appareil</div>
    <table>
        <thead><tr><th>Type</th><th class="num">Nb</th><th class="num">CA (F)</th></tr></thead>
        <tbody>
        @foreach($repairsByDevice as $row)
        <tr>
            <td>{{ ['phone' => 'Téléphone', 'tablet' => 'Tablette', 'laptop' => 'Laptop', 'other' => 'Autre'][$row->device_type] ?? $row->device_type ?? '—' }}</td>
            <td class="num">{{ $row->count }}</td>
            <td class="num">{{ number_format($row->total, 0, ',', ' ') }}</td>
        </tr>
        @endforeach
        </tbody>
    </table>
</div>
</div>

<div class="section-title">Performance des techniciens</div>
<table>
    <thead><tr><th>Technicien</th><th class="num">Total</th><th class="num">Complétées</th><th class="num">CA (F)</th></tr></thead>
    <tbody>
    @forelse($techPerformance as $tech)
    <tr>
        <td>{{ $tech->technician->name ?? '—' }}</td>
        <td class="num">{{ $tech->total_repairs }}</td>
        <td class="num">{{ $tech->completed }}</td>
        <td class="num">{{ number_format($tech->total_revenue, 0, ',', ' ') }}</td>
    </tr>
    @empty
    <tr><td colspan="4" class="empty">Aucun technicien</td></tr>
    @endforelse
    </tbody>
</table>

<div class="cols">
<div class="col">
    <div class="section-title">Top marques</div>
    <table>
        <thead><tr><th>Marque</th><th class="num">Nb</th></tr></thead>
        <tbody>
        @foreach($repairsByBrand as $row)
        <tr><td>{{ $row->device_brand }}</td><td class="num">{{ $row->count }}</td></tr>
        @endforeach
        </tbody>
    </table>
</div>
<div class="col">
    <div class="section-title">Évolution quotidienne</div>
    <table>
        <thead><tr><th>Date</th><th class="num">Nb</th><th class="num">CA (F)</th></tr></thead>
        <tbody>
        @foreach($repairsByDay as $day)
        <tr>
            <td>{{ \Carbon\Carbon::parse($day->date)->format('d/m/Y') }}</td>
            <td class="num">{{ $day->count }}</td>
            <td class="num">{{ number_format($day->total, 0, ',', ' ') }}</td>
        </tr>
        @endforeach
        </tbody>
    </table>
</div>
</div>
@endsection
