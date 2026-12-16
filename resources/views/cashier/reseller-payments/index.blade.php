@extends('layouts.app')

@section('title', 'Créances réparateurs')

@section('sidebar')
    @include('cashier.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-credit-card"></i> Créances réparateurs</h1>
    <a href="{{ route('cashier.reseller-payments.debts-pdf', request()->only(['search'])) }}" class="btn btn-danger" target="_blank">
        <i class="bi bi-file-pdf"></i> État des créances (PDF)
    </a>
</div>

<div class="row g-4 mb-4">
    <div class="col-md-3">
        <div class="card bg-danger text-white">
            <div class="card-body text-center">
                <h4 class="mb-0">{{ number_format($totalDebt, 0, ',', ' ') }} FCFA</h4>
                <small>Total des créances</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-warning">
            <div class="card-body text-center">
                <h4 class="mb-0">{{ $resellersWithDebt->total() }}</h4>
                <small>Réparateurs avec créances</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-success text-white">
            <div class="card-body text-center">
                <h4 class="mb-0">{{ number_format($todayPayments, 0, ',', ' ') }} FCFA</h4>
                <small>Paiements du jour</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        @php
            $todayReturns = \App\Models\ProductReturn::whereDate('created_at', today())->sum('total_value');
        @endphp
        <div class="card bg-info text-white">
            <div class="card-body text-center">
                <h4 class="mb-0">{{ number_format($todayReturns, 0, ',', ' ') }} FCFA</h4>
                <small>Retours produits (jour)</small>
            </div>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-body py-2">
        <form method="GET" action="{{ route('cashier.reseller-payments.index') }}" class="d-flex gap-2">
            <input type="text" name="search" class="form-control"
                   placeholder="Rechercher par nom, contact ou téléphone…"
                   value="{{ request('search') }}" autofocus>
            <button class="btn btn-primary px-4" type="submit" title="Rechercher" aria-label="Rechercher">
                <i class="bi bi-search"></i>
            </button>
            @if(request('search'))
            <a href="{{ route('cashier.reseller-payments.index') }}" class="btn btn-outline-secondary" title="Retirer" aria-label="Retirer">
                <i class="bi bi-x-lg"></i>
            </a>
            @endif
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-building"></i> Réparateurs avec créances</span>
        @if(request('search'))
            <small class="text-muted">Résultats pour « {{ request('search') }} »</small>
        @endif
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>Réparateur</th>
                        <th>Contact</th>
                        <th>Téléphone</th>
                        <th>Limite crédit</th>
                        <th>Dette boutique</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($resellersWithDebt as $reseller)
                    <tr>
                        <td>
                            <strong>{{ $reseller->company_name }}</strong>
                        </td>
                        <td>{{ $reseller->contact_name }}</td>
                        <td>{{ $reseller->phone }}</td>
                        <td>{{ number_format($reseller->credit_limit, 0, ',', ' ') }} FCFA</td>
                        <td>
                            @if((float) $reseller->shop_debt > 0)
                                <span class="badge bg-danger fs-6">{{ number_format((float) $reseller->shop_debt, 0, ',', ' ') }} FCFA</span>
                            @else
                                <span class="badge bg-success">Ne doit rien</span>
                            @endif
                        </td>
                        <td>
                            <a href="{{ route('cashier.reseller-payments.show', $reseller) }}" class="btn btn-sm btn-outline-info">
                                <i class="bi bi-eye"></i> Détails
                            </a>
                            @if((float) $reseller->shop_debt > 0)
                            <button type="button" class="btn btn-sm btn-success" 
                                    data-bs-toggle="modal" data-bs-target="#paymentModal{{ $reseller->id }}">
                                <i class="bi bi-cash"></i> Paiement
                            </button>
                            @endif
                        </td>
                    </tr>
                    
                    <!-- Modal Paiement -->
                    <div class="modal fade" id="paymentModal{{ $reseller->id }}" tabindex="-1">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <form action="{{ route('cashier.reseller-payments.store', $reseller) }}" method="POST">
                                    @csrf
                                    <div class="modal-header">
                                        <h5 class="modal-title">
                                            <i class="bi bi-cash"></i> Paiement - {{ $reseller->company_name }}
                                        </h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                                    </div>
                                    <div class="modal-body">
                                        <div class="alert alert-info">
                                            <strong>Dette actuelle:</strong> {{ number_format($reseller->shop_debt, 0, ',', ' ') }} FCFA
                                        </div>
                                        
                                        <div class="mb-3">
                                            <label class="form-label">Montant du paiement (FCFA) <span class="text-danger">*</span></label>
                                            <input aria-label="Montant du paiement (FCFA)" type="number" class="form-control form-control-lg" name="cash_amount" 
                                                   min="1" max="{{ $reseller->shop_debt }}" required>
                                        </div>
                                        
                                        <div class="mb-3">
                                            <label class="form-label">Mode de paiement <span class="text-danger">*</span></label>
                                            <select aria-label="Mode de paiement" class="form-select" name="payment_method_id" required>
                                                @foreach($paymentMethods as $method)
                                                    <option value="{{ $method->id }}">{{ $method->name }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        
                                        <div class="mb-3">
                                            <label class="form-label">Notes</label>
                                            <textarea aria-label="Notes" class="form-control" name="notes" rows="2" placeholder="Notes optionnelles..."></textarea>
                                        </div>
                                        
                                        <div class="alert alert-warning small">
                                            <i class="bi bi-info-circle"></i> Pour un paiement avec retour de produits, utilisez 
                                            <a href="{{ route('cashier.reseller-payments.create', $reseller) }}">le formulaire complet</a>.
                                        </div>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annuler</button>
                                        <button type="submit" class="btn btn-success">
                                            <i class="bi bi-check-lg"></i> Enregistrer le paiement
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                    @empty
                    <tr>
                        <td colspan="6"><x-empty-state compact title="Aucune créance en cours" /></td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($resellersWithDebt->hasPages())
        <div class="mt-3">
            {{ $resellersWithDebt->withQueryString()->links() }}
        </div>
        @endif
    </div>
</div>
@endsection
