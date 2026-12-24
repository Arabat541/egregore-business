@extends('layouts.pdf', [
    'title' => 'Rapport clients et réparateurs',
    'subtitle' => 'Meilleurs clients · Fidélité · Revendeurs et réparateurs',
    'pdfShop' => $shop,
    'meta' => [
        \Carbon\Carbon::parse($startDate)->format('d/m/Y') . ' — ' . \Carbon\Carbon::parse($endDate)->format('d/m/Y'),
        $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
        $customerType ? 'Filtre : ' . ($customerType === 'reseller' ? 'Réparateurs / Revendeurs uniquement' : 'Clients particuliers uniquement') : null,
    ],
])

@section('content')
<div class="kpi-bar">
    @if(!$customerType || $customerType === 'customer')
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($totalCustomers, 0, ',', ' ') }}</div>
        <div class="kpi-label">Clients enregistrés</div>
    </div>
    @endif
    @if(!$customerType || $customerType === 'reseller')
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($totalResellers, 0, ',', ' ') }}</div>
        <div class="kpi-label">Réparateurs</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($totalResellerDebt, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Créances réparateurs</div>
    </div>
    @endif
</div>

@if(!$customerType || $customerType === 'customer')
<div class="section-title">Top 20 clients par chiffre d'affaires</div>
<table>
    <thead>
        <tr>
            <th style="width:4%">#</th>
            <th style="width:42%">Client</th>
            <th class="num" style="width:14%">Achats</th>
            <th class="num" style="width:20%">CA total (F)</th>
            <th class="num" style="width:20%">Moy. par achat (F)</th>
        </tr>
    </thead>
    <tbody>
    @forelse($topCustomersByRevenue->filter(fn($c) => ($c->sales_sum_total_amount ?? 0) > 0)->take(20) as $i => $c)
    <tr>
        <td class="muted">{{ $i+1 }}</td>
        <td><strong>{{ $c->full_name }}</strong><br><span class="muted small">{{ $c->phone }}</span></td>
        <td class="num">{{ $c->sales_count }}</td>
        <td class="num">{{ number_format($c->sales_sum_total_amount ?? 0, 0, ',', ' ') }}</td>
        <td class="num">{{ $c->sales_count > 0 ? number_format(($c->sales_sum_total_amount ?? 0) / $c->sales_count, 0, ',', ' ') : '—' }}</td>
    </tr>
    @empty
    <tr><td colspan="5" class="empty">Aucun client avec des achats sur la période</td></tr>
    @endforelse
    </tbody>
</table>
@endif

@if(!$customerType || $customerType === 'reseller')
<div class="section-title">Top réparateurs / revendeurs</div>
<table>
    <thead>
        <tr>
            <th style="width:4%">#</th>
            <th style="width:38%">Réparateur / Revendeur</th>
            <th class="num" style="width:14%">Commandes</th>
            <th class="num" style="width:20%">CA (F)</th>
            <th class="num" style="width:24%">Crédit en cours (F)</th>
        </tr>
    </thead>
    <tbody>
    @forelse($topResellers->filter(fn($r) => ($r->sales_sum_total_amount ?? 0) > 0) as $i => $r)
    <tr>
        <td class="muted">{{ $i+1 }}</td>
        <td><strong>{{ $r->company_name }}</strong><br><span class="muted small">{{ $r->contact_name }}</span></td>
        <td class="num">{{ $r->sales_count }}</td>
        <td class="num">{{ number_format($r->sales_sum_total_amount ?? 0, 0, ',', ' ') }}</td>
        <td class="num {{ $r->current_debt > 0 ? 'neg' : '' }}">{{ number_format($r->current_debt, 0, ',', ' ') }}</td>
    </tr>
    @empty
    <tr><td colspan="5" class="empty">Aucun réparateur avec des achats sur la période</td></tr>
    @endforelse
    </tbody>
</table>
@endif
@endsection
