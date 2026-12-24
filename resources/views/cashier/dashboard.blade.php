@extends('layouts.app')

@section('title', 'Tableau de bord Caissière')

@section('sidebar')
    @include('cashier.partials.sidebar')
@endsection

@section('navbar-actions')
    @if($cashRegister)
        <span class="badge bg-success me-2">
            <i class="bi bi-unlock" title="Caisse ouverte"></i><span class="d-none d-sm-inline"> Caisse ouverte</span>
        </span>
    @else
        <span class="badge bg-danger me-2">
            <i class="bi bi-lock" title="Caisse fermée"></i><span class="d-none d-sm-inline"> Caisse fermée</span>
        </span>
    @endif
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-speedometer2"></i> Tableau de bord</h1>
    <div>
        @if(!$cashRegister)
            <a href="{{ route('cashier.cash-register.open-form') }}" class="btn btn-success">
                <i class="bi bi-unlock"></i> Ouvrir la caisse
            </a>
        @else
            <a href="{{ route('cashier.sales.create') }}" class="btn btn-primary me-2">
                <i class="bi bi-cart-plus"></i> Nouvelle vente
            </a>
            <a href="{{ route('cashier.repairs.create') }}" class="btn btn-warning">
                <i class="bi bi-wrench"></i> Nouvelle réparation
            </a>
        @endif
    </div>
</div>

<!-- CA Total du jour -->
<div class="row g-4 mb-4">
    <div class="col-12">
        <div class="card border-0 shadow-sm" style="background: linear-gradient(135deg, var(--bs-primary), var(--bs-indigo));">
            <div class="card-body py-4">
                <div class="row align-items-center">
                    <div class="col-md-4 text-center text-white border-end border-white border-opacity-25 py-2 py-md-0">
                        <i class="bi bi-graph-up-arrow d-none d-md-inline-block" style="font-size: 2.5rem;"></i>
                        <h6 class="text-white-50 mt-2 mb-1">CA Total du jour</h6>
                        <h2 class="mb-0 fw-bold">{{ number_format($stats['today_total_ca'], 0, ',', ' ') }} <small class="fs-6">F</small></h2>
                    </div>
                    <div class="col-md-4 text-center text-white border-end border-white border-opacity-25 py-2 py-md-0">
                        <i class="bi bi-cart-check d-none d-md-inline-block" style="font-size: 1.8rem;"></i>
                        <h6 class="text-white-50 mt-1 mb-1">Ventes</h6>
                        <h3 class="mb-0">{{ number_format($stats['today_sales_amount'], 0, ',', ' ') }} <small class="fs-6">F</small></h3>
                        <small class="text-white-50">
                            {{ $stats['today_sales_count'] }} vente(s){{ ($stats['today_repairs_with_parts'] ?? 0) > 0 ? ' + ' . $stats['today_repairs_with_parts'] . ' pièce(s) de rechange' : '' }}
                        </small>
                    </div>
                    <div class="col-md-4 text-center text-white py-2 py-md-0">
                        <i class="bi bi-tools d-none d-md-inline-block" style="font-size: 1.8rem;"></i>
                        <h6 class="text-white-50 mt-1 mb-1">Réparations</h6>
                        <h3 class="mb-0">{{ number_format($stats['today_repairs_amount'], 0, ',', ' ') }} <small class="fs-6">F</small></h3>
                        <small class="text-white-50">{{ $stats['today_repairs_delivered_count'] }} livrée(s) · {{ $stats['today_repairs_count'] }} enregistrée(s)</small>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Détail par moyen de paiement -->
<div class="row g-4 mb-4">
    <div class="col-6 col-md-3">
        <div class="card stat-card success">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6 class="text-muted">Espèces</h6>
                        <h3 class="mb-0">{{ number_format($stats['today_cash_sales'], 0, ',', ' ') }}</h3>
                    </div>
                    <div class="text-success">
                        <i class="bi bi-cash" style="font-size: 2rem;"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card stat-card info">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6 class="text-muted">Mobile Money</h6>
                        <h3 class="mb-0">{{ number_format($stats['today_mobile_money_sales'], 0, ',', ' ') }}</h3>
                    </div>
                    <div class="text-info">
                        <i class="bi bi-phone" style="font-size: 2rem;"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card stat-card">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6 class="text-muted">Carte bancaire</h6>
                        <h3 class="mb-0">{{ number_format($stats['today_card_sales'], 0, ',', ' ') }}</h3>
                    </div>
                    <div class="text-primary">
                        <i class="bi bi-credit-card" style="font-size: 2rem;"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card stat-card warning">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6 class="text-muted">Crédit (reste dû)</h6>
                        <h3 class="mb-0">{{ number_format($stats['today_credit_sales'], 0, ',', ' ') }}</h3>
                    </div>
                    <div class="text-warning">
                        <i class="bi bi-clock-history" style="font-size: 2rem;"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Statistiques Dépenses -->
<div class="row g-4 mb-4">
    <div class="col-md-4">
        <div class="card" style="background: linear-gradient(135deg, #c2410c, #b45309);">
            <div class="card-body text-white">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="text-white-50">Dépenses du jour</h6>
                        <h3 class="mb-0">{{ number_format($stats['today_expenses_amount'], 0, ',', ' ') }} <small>F</small></h3>
                        <small>{{ $stats['today_expenses_count'] }} dépense(s)</small>
                    </div>
                    <div>
                        <i class="bi bi-wallet2" style="font-size: 2rem;"></i>
                    </div>
                </div>
                @if($stats['today_pending_expenses'] > 0)
                    <span class="badge bg-light text-warning mt-2">{{ $stats['today_pending_expenses'] }} en attente</span>
                @endif
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card" style="background: linear-gradient(135deg, var(--bs-success), #0f766e);">
            <div class="card-body text-white">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="text-white-50">Ventes du jour</h6>
                        <h3 class="mb-0">{{ $stats['today_sales_count'] ?? 0 }}</h3>
                        <small>Transaction(s) effectuée(s)</small>
                    </div>
                    <div>
                        <i class="bi bi-receipt" style="font-size: 2rem;"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="d-grid gap-2">
            <a href="{{ route('cashier.expenses.create') }}" class="btn btn-lg btn-warning">
                <i class="bi bi-plus-circle me-2"></i>Nouvelle dépense
            </a>
            <a href="{{ route('cashier.expenses.index') }}" class="btn btn-lg btn-outline-warning">
                <i class="bi bi-list-ul me-2"></i>Voir toutes les dépenses
            </a>
        </div>
    </div>
</div>

<div class="row g-4">
    <!-- Réparations prêtes pour retrait -->
    <div class="col-md-6">
        <div class="card">
            <div class="card-header bg-success text-white">
                <i class="bi bi-check-circle"></i> Réparations prêtes pour retrait
            </div>
            <div class="card-body">
                @if($readyRepairs->count() > 0)
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th>N°</th>
                                    <th>Client</th>
                                    <th>Téléphone</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($readyRepairs as $repair)
                                <tr>
                                    <td><code>{{ $repair->repair_number }}</code></td>
                                    <td>{{ $repair->customer?->full_name ?? '-' }}@if($repair->customer?->trashed()) <span class="badge bg-secondary">Client supprimé</span>@endif</td>
                                    <td>{{ $repair->customer?->phone ?? '-' }}</td>
                                    <td>
                                        <a href="{{ route('cashier.repairs.show', $repair) }}" class="btn btn-sm btn-primary" title="Voir" aria-label="Voir">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="text-muted text-center mb-0">Aucune réparation prête</p>
                @endif
            </div>
        </div>
    </div>

    <!-- Réparateurs avec créances -->
    <div class="col-md-6">
        <div class="card">
            <div class="card-header bg-danger text-white">
                <i class="bi bi-credit-card"></i> Créances réparateurs
            </div>
            <div class="card-body">
                @if($resellersWithDebt->count() > 0)
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th>Réparateur</th>
                                    <th>Dette</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($resellersWithDebt as $reseller)
                                <tr>
                                    <td>{{ $reseller->company_name }}</td>
                                    <td class="text-danger fw-bold">{{ number_format($reseller->shop_debt, 0, ',', ' ') }} FCFA</td>
                                    <td>
                                        <a href="{{ route('cashier.reseller-payments.show', $reseller) }}" class="btn btn-sm btn-outline-primary" title="Voir" aria-label="Voir">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="text-muted text-center mb-0">Aucune créance</p>
                @endif
            </div>
        </div>
    </div>
</div>

<!-- Réparations terminées & livrées -->
<div class="card mt-4">
    <div class="card-header bg-info text-white">
        <i class="bi bi-tools"></i> Réparations terminées & livrées
    </div>
    <div class="card-body">
        @if($deliveredRepairs->count() > 0)
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th>N°</th>
                            <th>Client</th>
                            <th>Appareil</th>
                            <th>Technicien</th>
                            <th>Main d'œuvre</th>
                            <th>Pièces</th>
                            <th>Statut</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($deliveredRepairs as $repair)
                        <tr>
                            <td><a href="{{ route('cashier.repairs.show', $repair) }}"><code>{{ $repair->repair_number }}</code></a></td>
                            <td>{{ $repair->customer->full_name ?? '-' }}</td>
                            <td>{{ $repair->device_brand }} {{ $repair->device_model }}</td>
                            <td>{{ $repair->technician->name ?? '-' }}</td>
                            <td>{{ number_format($repair->labor_cost, 0, ',', ' ') }} F</td>
                            <td>{{ number_format($repair->parts_cost ?? 0, 0, ',', ' ') }} F</td>
                            <td><span class="badge bg-{{ $repair->status_color }}">{{ $repair->status_label }}</span></td>
                            <td>{{ $repair->delivered_at ? $repair->delivered_at->format('d/m/Y') : ($repair->repaired_at ? $repair->repaired_at->format('d/m/Y') : '-') }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-muted text-center mb-0">Aucune réparation terminée</p>
        @endif
    </div>
</div>

{{-- Widget : Transferts entrants en attente --}}
@if($pendingTransfers->isNotEmpty())
<div class="card mt-4 border-warning">
    <div class="card-header bg-warning text-dark d-flex justify-content-between align-items-center">
        <span><i class="bi bi-truck me-2"></i><strong>Transferts en attente de réception</strong></span>
        <span class="badge bg-danger">{{ $pendingTransfers->count() }} à confirmer</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Référence</th>
                        <th>En provenance de</th>
                        <th class="text-center">Articles</th>
                        <th>Expédié le</th>
                        <th class="text-center">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($pendingTransfers as $transfer)
                    <tr>
                        <td><strong>{{ $transfer->reference }}</strong></td>
                        <td><i class="bi bi-shop text-primary"></i> {{ $transfer->fromShop->name }}</td>
                        <td class="text-center">{{ $transfer->total_items }} article(s)</td>
                        <td>{{ $transfer->in_transit_at?->format('d/m/Y H:i') ?? $transfer->created_at->format('d/m/Y') }}</td>
                        <td class="text-center">
                            <a href="{{ route('cashier.stock-transfers.show', $transfer) }}"
                               class="btn btn-sm btn-success">
                                <i class="bi bi-box-arrow-in-down me-1"></i>Confirmer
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

<!-- Dernières ventes -->
<div class="card mt-4">
    <div class="card-header">
        <i class="bi bi-receipt"></i> Dernières ventes
    </div>
    <div class="card-body">
        @if($recentSales->count() > 0)
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>N° Facture</th>
                            <th>Date</th>
                            <th>Client</th>
                            <th>Articles</th>
                            <th>Total</th>
                            <th>Paiement</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($recentSales as $sale)
                        <tr>
                            <td><code>{{ $sale->invoice_number }}</code></td>
                            <td>{{ $sale->created_at->format('H:i') }}</td>
                            <td>
                                {{ $sale->client_name }}
                                @if($sale->client_type === 'reseller')
                                    <span class="badge bg-info">Réparateur</span>
                                @endif
                            </td>
                            <td>{{ $sale->item_count }} articles</td>
                            <td class="fw-bold">{{ number_format($sale->total_amount, 0, ',', ' ') }} FCFA</td>
                            <td>
                                @if($sale->payment_status === 'paid')
                                    <span class="badge bg-success">Payé</span>
                                @elseif($sale->payment_status === 'credit')
                                    <span class="badge bg-warning">Crédit</span>
                                @elseif($sale->payment_status === 'cancelled')
                                    <span class="badge bg-danger">Annulée</span>
                                @endif
                            </td>
                            <td>
                                <a href="{{ route('cashier.sales.show', $sale) }}" class="btn btn-sm btn-outline-primary" title="Voir" aria-label="Voir">
                                    <i class="bi bi-eye"></i>
                                </a>
                                <a href="{{ route('cashier.sales.receipt', $sale) }}" class="btn btn-sm btn-outline-secondary" target="_blank" title="Imprimer" aria-label="Imprimer">
                                    <i class="bi bi-printer"></i>
                                </a>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-muted text-center mb-0">Aucune vente</p>
        @endif
    </div>
</div>

<!-- Dernières dépenses -->
<div class="card mt-4">
    <div class="card-header" style="background: linear-gradient(135deg, #c2410c, #b45309); color: white;">
        <i class="bi bi-wallet2"></i> Dernières dépenses
    </div>
    <div class="card-body">
        @if($recentExpenses->count() > 0)
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Référence</th>
                            <th>Date</th>
                            <th>Catégorie</th>
                            <th>Description</th>
                            <th>Montant</th>
                            <th>Statut</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($recentExpenses as $expense)
                        <tr>
                            <td><code>{{ $expense->reference }}</code></td>
                            <td>{{ $expense->expense_date->format('d/m H:i') }}</td>
                            <td>
                                @if($expense->category)
                                    <span class="badge" style="background-color: {{ $expense->category->color ?? 'var(--bs-secondary)' }}">
                                        {{ $expense->category->icon ?? '📋' }} {{ $expense->category->name }}
                                    </span>
                                @else
                                    <span class="text-muted">Non catégorisé</span>
                                @endif
                            </td>
                            <td>{{ Str::limit($expense->description, 30) }}</td>
                            <td class="fw-bold">{{ number_format($expense->amount, 0, ',', ' ') }} F</td>
                            <td>
                                @if($expense->status === 'approved')
                                    <span class="badge bg-success">Approuvé</span>
                                @elseif($expense->status === 'pending')
                                    <span class="badge bg-warning">En attente</span>
                                @else
                                    <span class="badge bg-danger">Rejeté</span>
                                @endif
                            </td>
                            <td>
                                <a href="{{ route('cashier.expenses.show', $expense) }}" class="btn btn-sm btn-outline-primary" title="Voir" aria-label="Voir">
                                    <i class="bi bi-eye"></i>
                                </a>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-muted text-center mb-0">Aucune dépense récente</p>
        @endif
    </div>
</div>
@endsection
