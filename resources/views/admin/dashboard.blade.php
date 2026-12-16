@extends('layouts.app')

@section('title', 'Tableau de bord Admin')

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-speedometer2"></i> Tableau de bord</h1>
    <div class="d-flex align-items-center gap-3">
        <form method="GET" action="{{ route('admin.dashboard') }}" class="d-flex align-items-center gap-2">
            <label for="shop_id" class="text-muted fw-semibold text-nowrap mb-0">
                <i class="bi bi-shop"></i> Boutique :
            </label>
            <select name="shop_id" id="shop_id" class="form-select form-select-sm" style="min-width: 200px;" onchange="this.form.submit()">
                <option value="">Toutes les boutiques</option>
                @foreach($shops as $shop)
                    <option value="{{ $shop->id }}" {{ $selectedShopId == $shop->id ? 'selected' : '' }}>
                        {{ $shop->name }} ({{ $shop->code }})
                    </option>
                @endforeach
            </select>
        </form>
        @if($selectedShop)
            <span class="badge bg-info fs-6">
                <i class="bi bi-shop me-1"></i>{{ $selectedShop->name }}
            </span>
        @else
            <span class="badge bg-primary">Admin - Toutes boutiques</span>
        @endif
    </div>
</div>

{{-- ═══ ALERTES ACTIVES ══════════════════════════════════════════════ --}}
@php
    $alerts = [];
    if (($stats['out_of_stock_products'] ?? 0) > 0)
        $alerts[] = ['level'=>'danger',  'icon'=>'bi-exclamation-octagon-fill', 'msg'=> $stats['out_of_stock_products'].' produit(s) en rupture de stock', 'url'=> route('admin.products.low-stock')];
    if (($stats['stale_repairs'] ?? 0) > 0)
        $alerts[] = ['level'=>'warning', 'icon'=>'bi-clock-history',            'msg'=> $stats['stale_repairs'].' réparation(s) sans activité depuis +7 jours', 'url'=> route('admin.reports.repairs')];
    if (($stats['sav_urgent_tickets'] ?? 0) > 0)
        $alerts[] = ['level'=>'danger',  'icon'=>'bi-shield-exclamation',       'msg'=> $stats['sav_urgent_tickets'].' ticket(s) SAV urgent(s) non résolus', 'url'=> route('sav.index')];
    if (($stats['pending_expenses'] ?? 0) > 0)
        $alerts[] = ['level'=>'warning', 'icon'=>'bi-receipt',                  'msg'=> $stats['pending_expenses'].' dépense(s) en attente d\'approbation', 'url'=> route('admin.expenses.index')];
    if (($stats['low_stock_products'] ?? 0) > 0)
        $alerts[] = ['level'=>'info',    'icon'=>'bi-box-seam',                 'msg'=> $stats['low_stock_products'].' produit(s) avec stock faible', 'url'=> route('admin.products.low-stock')];
@endphp
@if(count($alerts))
<div class="mb-4">
    @foreach($alerts as $alert)
    <a href="{{ $alert['url'] }}" class="alert alert-{{ $alert['level'] }} alert-dismissible d-flex align-items-center py-2 mb-2 text-decoration-none" style="border-radius:8px;" role="alert">
        <i class="bi {{ $alert['icon'] }} me-2 fs-5 flex-shrink-0"></i>
        <span class="flex-grow-1 fw-semibold">{{ $alert['msg'] }}</span>
        <i class="bi bi-arrow-right-circle ms-2"></i>
        <button type="button" class="btn-close ms-3" data-bs-dismiss="alert" aria-label="Fermer" onclick="event.preventDefault();event.stopPropagation();this.closest('.alert').remove();"></button>
    </a>
    @endforeach
</div>
@endif

{{-- ═══ STATISTIQUES PRINCIPALES ══════════════════════════════════ --}}
<div class="row g-4 mb-4">
    <div class="col-md-3">
        <a href="{{ route('admin.reports.sales', array_filter(['shop_id'=>$selectedShopId])) }}" class="text-decoration-none">
        <div class="card stat-card h-100 cursor-pointer" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform=''" style="transition:.15s;">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6 class="text-muted">Ventes du jour</h6>
                        <h3 class="mb-0">{{ number_format($stats['today_sales_amount'], 0, ',', ' ') }} <small>FCFA</small></h3>
                        <small class="text-muted">{{ $stats['today_sales_count'] }} ventes</small>
                    </div>
                    <div class="text-primary">
                        <i class="bi bi-cart-check" style="font-size: 2rem;"></i>
                    </div>
                </div>
            </div>
        </div>
        </a>
    </div>
    <div class="col-md-3">
        <a href="{{ route('admin.reports.sales', array_filter(['shop_id'=>$selectedShopId])) }}" class="text-decoration-none">
        <div class="card stat-card success h-100 cursor-pointer" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform=''" style="transition:.15s;">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6 class="text-muted">Ventes du mois</h6>
                        <h3 class="mb-0">{{ number_format($stats['month_sales_amount'], 0, ',', ' ') }} <small>FCFA</small></h3>
                        <small class="text-muted">{{ $stats['month_sales_count'] }} ventes</small>
                    </div>
                    <div class="text-success">
                        <i class="bi bi-graph-up-arrow" style="font-size: 2rem;"></i>
                    </div>
                </div>
            </div>
        </div>
        </a>
    </div>
    <div class="col-md-3">
        <a href="{{ route('admin.reports.repairs', array_filter(['shop_id'=>$selectedShopId])) }}" class="text-decoration-none">
        <div class="card stat-card warning h-100 cursor-pointer" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform=''" style="transition:.15s;">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6 class="text-muted">Réparations en cours</h6>
                        <h3 class="mb-0">{{ $stats['pending_repairs'] }}</h3>
                        <small class="text-muted">{{ $stats['today_repairs'] }} créées aujourd'hui
                            @if(($stats['stale_repairs']??0)>0)
                                · <span class="text-danger fw-semibold">{{ $stats['stale_repairs'] }} en retard</span>
                            @endif
                        </small>
                    </div>
                    <div class="text-warning">
                        <i class="bi bi-tools" style="font-size: 2rem;"></i>
                    </div>
                </div>
            </div>
        </div>
        </a>
    </div>
    <div class="col-md-3">
        <a href="{{ route('admin.resellers.index') }}" class="text-decoration-none">
        <div class="card stat-card danger h-100 cursor-pointer" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform=''" style="transition:.15s;">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6 class="text-muted">Créances revendeurs</h6>
                        <h3 class="mb-0">{{ number_format($stats['total_debt'], 0, ',', ' ') }} <small>FCFA</small></h3>
                        <small class="text-muted">{{ $stats['resellers_with_debt'] }} revendeurs</small>
                    </div>
                    <div class="text-danger">
                        <i class="bi bi-credit-card-2-back" style="font-size: 2rem;"></i>
                    </div>
                </div>
            </div>
        </div>
        </a>
    </div>
</div>

{{-- ═══ STATS STOCK + S.A.V (cliquables) ═══════════════════════════ --}}
<div class="row g-4 mb-4">
    <div class="col-md-3">
        <a href="{{ route('admin.products.index', array_filter(['shop_id'=>$selectedShopId])) }}" class="text-decoration-none">
        <div class="card h-100 cursor-pointer" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform=''" style="transition:.15s;">
            <div class="card-body text-center">
                <h4 class="mb-0">{{ $stats['total_products'] }}</h4>
                <small class="text-muted">Produits total</small>
            </div>
        </div>
        </a>
    </div>
    <div class="col-md-3">
        <a href="{{ route('admin.products.low-stock', array_filter(['shop_id'=>$selectedShopId])) }}" class="text-decoration-none">
        <div class="card border-warning h-100 cursor-pointer" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform=''" style="transition:.15s;">
            <div class="card-body text-center">
                <h4 class="mb-0 text-warning">{{ $stats['low_stock_products'] }}</h4>
                <small class="text-muted">Stock faible</small>
            </div>
        </div>
        </a>
    </div>
    <div class="col-md-3">
        <a href="{{ route('admin.products.low-stock', array_filter(['shop_id'=>$selectedShopId, 'filter'=>'out'])) }}" class="text-decoration-none">
        <div class="card border-danger h-100 cursor-pointer" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform=''" style="transition:.15s;">
            <div class="card-body text-center">
                <h4 class="mb-0 text-danger">{{ $stats['out_of_stock_products'] }}</h4>
                <small class="text-muted">Rupture de stock</small>
            </div>
        </div>
        </a>
    </div>
    <div class="col-md-3">
        <a href="{{ route('sav.index') }}" class="text-decoration-none">
        <div class="card h-100 cursor-pointer" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform=''" style="border-color:#6f42c1; transition:.15s;">
            <div class="card-body text-center">
                <h4 class="mb-0" style="color:#6f42c1;">{{ $stats['sav_open_tickets'] }}</h4>
                <small class="text-muted">Tickets S.A.V ouverts</small>
                @if($stats['sav_urgent_tickets'] > 0)
                    <br><span class="badge bg-danger">{{ $stats['sav_urgent_tickets'] }} urgent(s)</span>
                @endif
            </div>
        </div>
        </a>
    </div>
</div>

<!-- CA Réparations du mois (split admin/technicien) -->
<div class="row g-4 mb-4">
    <div class="col-md-3">
        <div class="card" style="background: linear-gradient(135deg, var(--bs-indigo), #6f42c1);">
            <div class="card-body text-white">
                <h6 class="text-white-50">Main d'œuvre (mois)</h6>
                <h3>{{ number_format($stats['month_repair_labor'] ?? 0, 0, ',', ' ') }} <small>F</small></h3>
                <small class="text-white-50">Réparations livrées uniquement</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card" style="background: linear-gradient(135deg, var(--bs-success), var(--bs-teal));">
            <div class="card-body text-white">
                <h6 class="text-white-50">Part Admin <span class="badge bg-light text-success">{{ 100 - ($stats['tech_share_percent'] ?? 50) }}%</span></h6>
                <h3>{{ number_format($stats['month_repair_admin_share'] ?? 0, 0, ',', ' ') }} <small>F</small></h3>
                <small class="text-white-50">Ma part (livrées uniquement)</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card" style="background: linear-gradient(135deg, var(--bs-primary), var(--bs-info));">
            <div class="card-body text-white">
                <h6 class="text-white-50">Pièces (mois)</h6>
                <h3>{{ number_format($stats['month_repair_parts'] ?? 0, 0, ',', ' ') }} <small>F</small></h3>
                <small class="text-white-50">100% boutique (livrées)</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card" style="background: linear-gradient(135deg, var(--bs-danger), var(--bs-orange));">
            <div class="card-body text-white">
                <h6 class="text-white-50">SAV déduit technicien</h6>
                <h3>{{ number_format($stats['month_sav_repair_deductions'] ?? 0, 0, ',', ' ') }} <small>F</small></h3>
                <small class="text-white-50">Déductions SAV du mois</small>
            </div>
        </div>
    </div>
</div>

<!-- Bénéfice réparations du mois : main d'œuvre + marge sur les pièces -->
@php $fmt = fn ($v) => number_format($v ?? 0, 0, ',', ' '); @endphp
<div class="row g-4 mb-4">
    <div class="col-12">
        <div class="card border-success">
            <div class="card-body">
                <div class="row align-items-center g-3">
                    <div class="col-md-4">
                        <h6 class="text-muted mb-1"><i class="bi bi-tools me-1"></i>Bénéfice réparations (mois)</h6>
                        <h2 class="text-success mb-1">{{ $fmt($stats['month_repair_profit'] ?? 0) }} <small>F</small></h2>
                        <small class="text-muted">{{ $stats['month_repair_count'] ?? 0 }} réparations livrées · main d'œuvre + marge sur les pièces</small>
                    </div>
                    <div class="col-md-8">
                        <table class="table table-sm mb-0">
                            <tbody>
                                <tr><td>Main d'œuvre</td><td class="text-end">{{ $fmt($stats['month_repair_labor'] ?? 0) }} F</td></tr>
                                <tr><td>Pièces au prix normal</td><td class="text-end">{{ $fmt($stats['month_repair_parts'] ?? 0) }} F</td></tr>
                                <tr><td>Pièces au prix d'achat</td><td class="text-end">− {{ $fmt($stats['month_repair_parts_purchase'] ?? 0) }} F</td></tr>
                                <tr><td>Marge sur les pièces</td><td class="text-end">{{ $fmt($stats['month_repair_parts_margin'] ?? 0) }} F</td></tr>
                                <tr class="fw-bold"><td>Moyenne par réparation</td><td class="text-end">{{ $fmt($stats['month_repair_profit_avg'] ?? 0) }} F</td></tr>
                                <tr><td>Part technicien ({{ $stats['tech_share_percent'] ?? 0 }} %, moins SAV déduit)</td><td class="text-end">− {{ $fmt($stats['month_repair_tech_payout'] ?? 0) }} F</td></tr>
                                <tr class="fw-bold text-success"><td>Après part technicien</td><td class="text-end">{{ $fmt($stats['month_repair_profit_after_tech'] ?? 0) }} F</td></tr>
                            </tbody>
                        </table>
                        <small class="text-muted">Loyer, salaires et autres charges non inclus : voir Dépenses.</small>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Statistiques Dépenses -->
<div class="row g-4 mb-4">
    <div class="col-md-3">
        <div class="card" style="background: linear-gradient(135deg, var(--bs-orange), var(--bs-warning));">
            <div class="card-body text-white">
                <h6 class="text-white-50">Dépenses aujourd'hui</h6>
                <h3>{{ number_format($stats['today_expenses'], 0, ',', ' ') }} <small>F</small></h3>
                @if($stats['pending_expenses'] > 0)
                    <span class="badge bg-light text-warning">{{ $stats['pending_expenses'] }} en attente</span>
                @endif
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card" style="background: linear-gradient(135deg, var(--bs-danger), var(--bs-orange));">
            <div class="card-body text-white">
                <h6 class="text-white-50">Dépenses du mois</h6>
                <h3>{{ number_format($stats['month_expenses'], 0, ',', ' ') }} <small>F</small></h3>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card" style="background: linear-gradient(135deg, var(--bs-success), var(--bs-teal));">
            <div class="card-body text-white">
                <h6 class="text-white-50">Bénéfice du jour</h6>
                <h3>{{ number_format($stats['today_profit'], 0, ',', ' ') }} <small>F</small></h3>
                <small class="text-white-50">CA ventes + MO répar. - (Achat + Dépenses + SAV)</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card" style="background: linear-gradient(135deg, var(--bs-info), var(--bs-success));">
            <div class="card-body text-white">
                <h6 class="text-white-50">Bénéfice du mois</h6>
                <h3>{{ number_format($stats['month_profit'], 0, ',', ' ') }} <small>F</small></h3>
                <small class="text-white-50">CA ventes + MO répar. - (Achat + Dépenses + SAV)</small>
            </div>
        </div>
    </div>
</div>

<!-- Valeur du stock par boutique -->
<div class="row g-4 mb-4">
    <div class="col-12">
        <div class="card">
            <div class="card-header bg-white d-flex justify-content-between align-items-center">
                <h5 class="mb-0">
                    <i class="bi bi-box-seam me-2"></i>Valeur du Stock
                    @if($selectedShop)
                        - {{ $selectedShop->name }}
                    @else
                        par Boutique
                    @endif
                </h5>
                <span class="badge bg-success fs-6">Total: {{ number_format($totalStockValue ?? 0, 0, ',', ' ') }} FCFA</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Boutique</th>
                                <th class="text-center">Quantité en stock</th>
                                <th class="text-end">Valeur du stock (Prix d'achat)</th>
                                <th class="text-center">% du total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($stockValueByShop ?? [] as $item)
                                @php
                                    $percentage = ($totalStockValue ?? 0) > 0 
                                        ? ($item['stock_value'] / $totalStockValue) * 100 
                                        : 0;
                                @endphp
                                <tr>
                                    <td>
                                        <strong>{{ $item['shop']->name }}</strong>
                                        <span class="badge bg-dark ms-2">{{ $item['shop']->code }}</span>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-info">{{ number_format($item['product_count'], 0, ',', ' ') }} pcs</span>
                                    </td>
                                    <td class="text-end">
                                        <span class="fw-bold text-success">{{ number_format($item['stock_value'], 0, ',', ' ') }} FCFA</span>
                                    </td>
                                    <td class="text-center">
                                        <div class="progress" style="height: 20px; min-width: 80px;">
                                            <div class="progress-bar bg-primary" role="progressbar" 
                                                 style="width: {{ $percentage }}%">
                                                {{ number_format($percentage, 1) }}%
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="table-secondary">
                            <tr>
                                <th>TOTAL</th>
                                <th class="text-center">{{ number_format(collect($stockValueByShop ?? [])->sum('product_count'), 0, ',', ' ') }} pcs</th>
                                <th class="text-end text-success">{{ number_format($totalStockValue ?? 0, 0, ',', ' ') }} FCFA</th>
                                <th class="text-center">100%</th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- S.A.V Alertes -->
@if($urgentSavTickets->count() > 0)
<div class="row mb-4">
    <div class="col-12">
        <div class="card border-danger">
            <div class="card-header bg-danger text-white d-flex justify-content-between align-items-center">
                <span><i class="bi bi-exclamation-triangle-fill me-2"></i>Tickets S.A.V Urgents</span>
                <a href="{{ route('sav.index') }}?priority=urgent" class="btn btn-sm btn-light">Voir tous</a>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Ticket</th>
                                @unless($selectedShopId)<th>Boutique</th>@endunless
                                <th>Type</th>
                                <th>Client</th>
                                <th>Créé</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($urgentSavTickets as $ticket)
                            <tr>
                                <td><span class="badge bg-danger">{{ $ticket->ticket_number }}</span></td>
                                @unless($selectedShopId)
                                <td><span class="badge bg-dark">{{ $ticket->shop->code ?? '-' }}</span></td>
                                @endunless
                                <td>{{ $ticket->type_name }}</td>
                                <td>{{ $ticket->customer->full_name ?? 'N/A' }}</td>
                                <td>{{ $ticket->created_at->diffForHumans() }}</td>
                                <td>
                                    <a href="{{ route('sav.show', $ticket) }}" class="btn btn-sm btn-outline-danger" title="Voir" aria-label="Voir">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endif

<!-- S.A.V Stats du mois -->
<div class="row g-4 mb-4">
    <div class="col-md-6">
        <div class="card" style="background: linear-gradient(135deg, #6f42c1, #9461d6);">
            <div class="card-body text-white">
                <div class="row">
                    <div class="col-6 border-end">
                        <h6 class="text-white-50">Tickets S.A.V ce mois</h6>
                        <h3>{{ $stats['sav_month_tickets'] }}</h3>
                    </div>
                    <div class="col-6">
                        <h6 class="text-white-50">Remboursements</h6>
                        <h3>{{ number_format($stats['sav_month_refunds'], 0, ',', ' ') }} <small>F</small></h3>
                    </div>
                </div>
                <a href="{{ route('admin.reports.sav') }}" class="btn btn-light btn-sm mt-2">
                    <i class="bi bi-graph-up me-1"></i>Voir rapport S.A.V
                </a>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card bg-light">
            <div class="card-body">
                <h6 class="text-muted mb-3"><i class="bi bi-shield-check me-2"></i>Indicateurs Anti-Fraude</h6>
                <div class="d-flex justify-content-between mb-2">
                    <span>Taux de S.A.V / Ventes</span>
                    @php
                        $savRate = $stats['month_sales_count'] > 0 
                            ? round(($stats['sav_month_tickets'] / $stats['month_sales_count']) * 100, 2) 
                            : 0;
                    @endphp
                    <span class="badge bg-{{ $savRate <= 2 ? 'success' : ($savRate <= 5 ? 'warning' : 'danger') }}">
                        {{ $savRate }}%
                    </span>
                </div>
                <div class="d-flex justify-content-between">
                    <span>Remboursements / CA</span>
                    @php
                        $refundRate = $stats['month_sales_amount'] > 0 
                            ? round(($stats['sav_month_refunds'] / $stats['month_sales_amount']) * 100, 2) 
                            : 0;
                    @endphp
                    <span class="badge bg-{{ $refundRate <= 1 ? 'success' : ($refundRate <= 3 ? 'warning' : 'danger') }}">
                        {{ $refundRate }}%
                    </span>
                </div>
                @if($savRate > 5 || $refundRate > 3)
                <div class="alert alert-warning border-0 small mt-3 mb-0">
                    <i class="bi bi-exclamation-triangle me-1"></i>
                    Taux anormalement élevé - Vérification recommandée
                </div>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    <!-- Dernières ventes -->
    <div class="col-md-6">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-cart"></i> Dernières ventes</span>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>N° Facture</th>
                                <th>Date</th>
                                @unless($selectedShopId)<th>Boutique</th>@endunless
                                <th>Client</th>
                                <th class="text-end">Montant</th>
                                <th>Statut</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($recentSales as $sale)
                            <tr>
                                <td><a href="{{ route('admin.sales.show', $sale) }}"><code>{{ $sale->invoice_number }}</code></a></td>
                                <td class="text-nowrap small">{{ $sale->created_at->format('d/m H:i') }}</td>
                                @unless($selectedShopId)
                                <td><span class="badge bg-dark">{{ $sale->shop->code ?? '-' }}</span></td>
                                @endunless
                                <td>{{ $sale->client_name }}</td>
                                <td class="text-end text-nowrap">
                                    @if($sale->payment_status === 'cancelled')
                                        {{-- Vente annulée : montant barré, il ne compte plus --}}
                                        <del class="text-muted">{{ number_format($sale->total_amount, 0, ',', ' ') }} F</del>
                                    @else
                                        {{ number_format($sale->total_amount, 0, ',', ' ') }} F
                                    @endif
                                </td>
                                <td>
                                    @if($sale->payment_status === 'paid')
                                        <span class="badge bg-success">Payé</span>
                                    @elseif($sale->payment_status === 'credit')
                                        <span class="badge bg-warning text-dark">Crédit</span>
                                        <small class="d-block text-muted text-nowrap">reste {{ number_format((float) $sale->amount_due, 0, ',', ' ') }} F</small>
                                    @elseif($sale->payment_status === 'cancelled')
                                        <span class="badge bg-secondary">Annulée</span>
                                    @else
                                        <span class="badge bg-secondary">{{ $sale->payment_status }}</span>
                                    @endif
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="{{ $selectedShopId ? 5 : 6 }}"><x-empty-state compact title="Aucune vente" /></td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Dernières réparations -->
    <div class="col-md-6">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-tools"></i> Dernières réparations</span>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>N° Réparation</th>
                                <th>Date</th>
                                @unless($selectedShopId)<th>Boutique</th>@endunless
                                <th>Client</th>
                                <th>Appareil</th>
                                <th>Statut</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($recentRepairs as $repair)
                            <tr>
                                <td><code>{{ $repair->repair_number }}</code></td>
                                <td class="text-nowrap small">{{ $repair->created_at->format('d/m H:i') }}</td>
                                @unless($selectedShopId)
                                <td><span class="badge bg-dark">{{ $repair->shop->code ?? '-' }}</span></td>
                                @endunless
                                <td>{{ $repair->customer->full_name ?? '-' }}</td>
                                <td>{{ $repair->device_full_name }}</td>
                                <td>
                                    <span class="badge bg-{{ $repair->status_color }}">
                                        {{ $repair->status_label }}
                                    </span>
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="{{ $selectedShopId ? 5 : 6 }}"><x-empty-state compact title="Aucune réparation" /></td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Dépenses récentes et Top catégories -->
<div class="row g-4 mt-2 mb-4">
    <!-- Réparations terminées & livrées -->
    <div class="col-md-6">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center" style="background: linear-gradient(135deg, var(--bs-indigo), #6f42c1); color: white;">
                <span><i class="bi bi-check2-circle"></i> Réparations terminées & livrées</span>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>N° Réparation</th>
                                <th>Date</th>
                                @unless($selectedShopId)<th>Boutique</th>@endunless
                                <th>Client</th>
                                <th>Technicien</th>
                                <th>Main d'œuvre</th>
                                <th>Pièces</th>
                                <th>Statut</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($deliveredRepairs as $repair)
                            <tr>
                                <td><code>{{ $repair->repair_number }}</code></td>
                                <td class="text-nowrap small">
                                    @if($repair->delivered_at)
                                        Livrée {{ $repair->delivered_at->format('d/m H:i') }}
                                    @elseif($repair->repaired_at)
                                        Réparée {{ $repair->repaired_at->format('d/m H:i') }}
                                    @else
                                        -
                                    @endif
                                </td>
                                @unless($selectedShopId)
                                <td><span class="badge bg-dark">{{ $repair->shop->code ?? '-' }}</span></td>
                                @endunless
                                <td>{{ $repair->customer->full_name ?? '-' }}</td>
                                <td>{{ $repair->technician->name ?? '-' }}</td>
                                <td>{{ number_format($repair->labor_cost, 0, ',', ' ') }} F</td>
                                <td>{{ number_format($repair->parts_cost, 0, ',', ' ') }} F</td>
                                <td>
                                    <span class="badge bg-{{ $repair->status_color }}">
                                        {{ $repair->status_label }}
                                    </span>
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="{{ $selectedShopId ? 7 : 8 }}"><x-empty-state compact title="Aucune réparation terminée" /></td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center" style="background: linear-gradient(135deg, var(--bs-orange), var(--bs-warning)); color: white;">
                <span><i class="bi bi-wallet2"></i> Dernières dépenses</span>
                <a href="{{ route('admin.expenses.index', array_filter(['shop_id' => $selectedShopId])) }}" class="btn btn-sm btn-light">Voir tout</a>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Référence</th>
                                <th>Date</th>
                                @unless($selectedShopId)<th>Boutique</th>@endunless
                                <th>Catégorie</th>
                                <th class="text-end">Montant</th>
                                <th>Statut</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($recentExpenses as $expense)
                            <tr>
                                <td><a href="{{ route('admin.expenses.show', $expense) }}" class="text-decoration-none"><code>{{ $expense->reference }}</code></a></td>
                                <td class="text-nowrap small">{{ $expense->expense_date->format('d/m') }}</td>
                                @unless($selectedShopId)
                                <td><span class="badge bg-dark">{{ $expense->shop->code ?? '-' }}</span></td>
                                @endunless
                                <td>
                                    {{ $expense->category->name ?? '-' }}
                                    <small class="d-block text-muted">{{ \Illuminate\Support\Str::limit($expense->description, 30) }}</small>
                                </td>
                                <td class="text-end text-nowrap">
                                    @if($expense->status === 'rejected')
                                        {{-- Dépense rejetée : rien n'est sorti --}}
                                        <del class="text-muted">{{ number_format($expense->amount, 0, ',', ' ') }} F</del>
                                    @else
                                        {{ number_format($expense->amount, 0, ',', ' ') }} F
                                    @endif
                                </td>
                                <td>
                                    <span class="badge bg-{{ $expense->status_color }}{{ $expense->status === 'pending' ? ' text-dark' : '' }}">{{ $expense->status_label }}</span>
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="{{ $selectedShopId ? 5 : 6 }}"><x-empty-state compact title="Aucune dépense" /></td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="card">
            <div class="card-header" style="background: linear-gradient(135deg, var(--bs-danger), var(--bs-orange)); color: white;">
                <i class="bi bi-pie-chart"></i> Top 5 catégories de dépenses (mois)
            </div>
            <div class="card-body">
                @if($topExpenseCategories->count() > 0)
                    @foreach($topExpenseCategories as $expenseCat)
                        @php
                            $percentage = $stats['month_expenses'] > 0 ? ($expenseCat->total / $stats['month_expenses']) * 100 : 0;
                        @endphp
                        <div class="mb-3">
                            <div class="d-flex justify-content-between mb-1">
                                <span>{{ $expenseCat->category->name ?? 'Non catégorisé' }}</span>
                                <span class="text-muted">{{ number_format($expenseCat->total, 0, ',', ' ') }} F</span>
                            </div>
                            <div class="progress" style="height: 8px;">
                                <div class="progress-bar bg-warning" role="progressbar" style="width: {{ $percentage }}%" 
                                     aria-valuenow="{{ $percentage }}" aria-valuemin="0" aria-valuemax="100"></div>
                            </div>
                        </div>
                    @endforeach
                @else
                    <p class="text-muted text-center">Aucune dépense ce mois</p>
                @endif
            </div>
        </div>
    </div>
</div>

<!-- Produits en stock faible -->
@if($lowStockProducts->count() > 0)
<div class="card mt-4">
    <div class="card-header bg-warning text-dark d-flex justify-content-between align-items-center">
        <span>
            <i class="bi bi-exclamation-triangle"></i> Produits en stock faible
            <small class="ms-2">{{ $lowStockCount['total'] }} produits, dont {{ $lowStockCount['out'] }} en rupture
                @if($lowStockCount['total'] > $lowStockProducts->count()) · les {{ $lowStockProducts->count() }} plus critiques ci-dessous @endif
            </small>
        </span>
        <a href="{{ route('admin.suppliers.low-stock', array_filter(['shop_id' => $selectedShopId])) }}" class="btn btn-sm btn-dark">Voir tout / commander</a>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-sm">
                <thead>
                    <tr>
                        <th>Produit</th>
                        @unless($selectedShopId)<th>Boutique</th>@endunless
                        <th>Catégorie</th>
                        <th>Stock actuel</th>
                        <th>Seuil alerte</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($lowStockProducts as $product)
                    <tr>
                        <td>{{ $product->name }}</td>
                        @unless($selectedShopId)
                        <td><span class="badge bg-dark">{{ $product->shop->code ?? '-' }}</span></td>
                        @endunless
                        <td>{{ $product->category->name ?? '-' }}</td>
                        <td>
                            <span class="badge bg-{{ $product->quantity_in_stock <= 0 ? 'danger' : 'warning' }}">
                                {{ $product->quantity_in_stock }}
                            </span>
                        </td>
                        <td>{{ $product->stock_alert_threshold }}</td>
                        <td>
                            <a href="{{ route('admin.products.stock-entry', $product) }}" class="btn btn-sm btn-primary">
                                <i class="bi bi-plus-circle"></i> Réapprovisionner
                            </a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endif
@endsection
