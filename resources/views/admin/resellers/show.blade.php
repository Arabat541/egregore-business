@extends('layouts.app')

@section('title', $reseller->company_name)

@section('sidebar')
    @if(auth()->user()->hasRole('admin'))
        @include('admin.partials.sidebar')
    @else
        @include('cashier.partials.sidebar')
    @endif
@endsection

@php $routePrefix = $routePrefix ?? 'admin'; @endphp

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-person-badge"></i> {{ $reseller->company_name }}</h1>
    <div>
        @if(auth()->user()->hasRole('admin'))
        <a href="{{ route('admin.resellers.statement', $reseller) }}" class="btn btn-info">
            <i class="bi bi-file-text"></i> Relevé de compte
        </a>
        @endif
        @if($routePrefix === 'cashier')
        <a href="{{ route('cashier.reseller-payments.show', $reseller) }}" class="btn btn-info">
            <i class="bi bi-cash-stack"></i> Paiements et créances
        </a>
        @endif
        <a href="{{ route($routePrefix . '.resellers.edit', $reseller) }}" class="btn btn-primary">
            <i class="bi bi-pencil"></i> Modifier
        </a>
        <a href="{{ route($routePrefix . '.resellers.index') }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left"></i> Retour
        </a>
    </div>
</div>

<div class="row g-4">
    <div class="col-md-4">
        <div class="card">
            <div class="card-header">
                <i class="bi bi-info-circle"></i> Informations
            </div>
            <div class="card-body">
                <div class="table-responsive"><table class="table table-sm">

                    <tr>
                        <th>Contact</th>
                        <td>{{ $reseller->contact_name }}</td>
                    </tr>
                    <tr>
                        <th>Téléphone</th>
                        <td>{{ $reseller->phone }}</td>
                    </tr>
                    <tr>
                        <th>Email</th>
                        <td>{{ $reseller->email ?: '-' }}</td>
                    </tr>
                    <tr>
                        <th>Adresse</th>
                        <td>{{ $reseller->address ?: '-' }}</td>
                    </tr>
                    <tr>
                        <th>Statut</th>
                        <td>
                            @if($reseller->is_active)
                                <span class="badge bg-success">Actif</span>
                            @else
                                <span class="badge bg-danger">Inactif</span>
                            @endif
                        </td>
                    </tr>
                </table></div>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card">
            <div class="card-header">
                <i class="bi bi-credit-card"></i> Conditions commerciales
            </div>
            <div class="card-body">
                <div class="table-responsive"><table class="table table-sm">
                    <tr>
                        <th>Limite crédit</th>
                        <td>{{ number_format($reseller->credit_limit, 0, ',', ' ') }} FCFA</td>
                    </tr>
                    <tr>
                        <th>Crédit disponible</th>
                        <td class="text-success">{{ number_format($reseller->available_credit, 0, ',', ' ') }} FCFA</td>
                    </tr>
                </table></div>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card {{ $reseller->current_debt > 0 ? 'border-danger' : 'border-success' }}">
            <div class="card-header {{ $reseller->current_debt > 0 ? 'bg-danger text-white' : 'bg-success text-white' }}">
                <i class="bi bi-wallet2"></i> Situation financière
            </div>
            <div class="card-body text-center">
                <h2 class="{{ $reseller->current_debt > 0 ? 'text-danger' : 'text-success' }}">
                    {{ number_format($reseller->current_debt, 0, ',', ' ') }} FCFA
                </h2>
                <p class="text-muted mb-0">Dette actuelle</p>
                <hr>
                <p class="mb-0">
                    <small>
                        @if($reseller->credit_allowed)
                            Crédit disponible :
                            <strong>{{ number_format($reseller->available_credit, 0, ',', ' ') }} FCFA</strong>
                        @else
                            Crédit non autorisé
                        @endif
                    </small>
                </p>
            </div>
        </div>
    </div>
</div>

<!-- Lien secret de l'espace revendeur -->
@php($portalUrl = route('reseller-portal.access', $reseller->portalToken()))
<div class="card mt-4">
    <div class="card-header">
        <i class="bi bi-link-45deg"></i> Lien de l'espace revendeur
    </div>
    <div class="card-body">
        <p class="text-muted small mb-2">
            Envoyez ce lien personnel au revendeur (WhatsApp, SMS). Il lui donne accès à son compte :
            ne le partagez avec personne d'autre.
        </p>
        <div class="input-group">
            <input type="text" class="form-control font-monospace" id="portalLink" value="{{ $portalUrl }}" readonly>
            <button type="button" class="btn btn-outline-primary"
                    onclick="navigator.clipboard.writeText(document.getElementById('portalLink').value); this.innerHTML='<i class=&quot;bi bi-check2&quot;></i> Copié';">
                <i class="bi bi-clipboard"></i> Copier
            </button>
            <form method="POST" action="{{ route($routePrefix . '.resellers.portal-link', $reseller) }}"
                  data-confirm="Créer un nouveau lien d'accès ? L'ancien lien ne fonctionnera plus." data-confirm-ok="Créer un nouveau lien" data-confirm-cancel="Garder l'ancien">
                @csrf
                <button type="submit" class="btn btn-outline-danger rounded-start-0">
                    <i class="bi bi-arrow-repeat"></i> Nouveau lien
                </button>
            </form>
        </div>
    </div>
</div>

<!-- Programme de fidélité -->
<div class="card mt-4">
    <div class="card-header bg-primary text-white">
        <i class="bi bi-award"></i> Programme de Fidélité
    </div>
    <div class="card-body">
        <div class="row text-center">
            <div class="col-md-3 border-end">
                {{-- Mêmes chiffres que la page Fidélité : palier et bonus calculés sur les montants payés de l'année --}}
                <span class="badge bg-{{ $loyalty['color'] }} fs-5 px-4 py-2">{{ $loyalty['label'] }}</span>
                <p class="text-muted mb-0 mt-2">Niveau {{ now()->year }}</p>
            </div>
            <div class="col-md-3 border-end">
                <h4 class="mb-0">{{ number_format($loyalty['total_purchases'], 0, ',', ' ') }} F</h4>
                <p class="text-muted mb-0">Achats {{ now()->year }}</p>
            </div>
            <div class="col-md-3 border-end">
                <h4 class="mb-0">{{ number_format($loyalty['total_paid'], 0, ',', ' ') }} F</h4>
                <p class="text-muted mb-0">Payé en {{ now()->year }} (base du bonus)</p>
            </div>
            <div class="col-md-3">
                <h4 class="mb-0 text-success">{{ $loyalty['rate'] }}%</h4>
                <p class="text-muted mb-0">Taux bonus</p>
                <small class="text-success fw-bold">
                    @if($loyalty['is_paid'])
                        Bonus {{ now()->year }} déjà versé
                    @else
                        ≈ {{ number_format($loyalty['bonus'], 0, ',', ' ') }} F
                    @endif
                </small>
            </div>
        </div>
    </div>
    <div class="card-footer text-center">
        <a href="{{ route('admin.resellers.loyalty') }}" class="btn btn-sm btn-outline-primary">
            <i class="bi bi-trophy"></i> Voir le classement fidélité
        </a>
    </div>
</div>

<!-- Historique des ventes -->
<div class="card mt-4">
    <div class="card-header">
        <i class="bi bi-receipt"></i> Historique des ventes
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-sm">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>N° Facture</th>
                        <th>Boutique</th>
                        <th>Montant</th>
                        <th>Payé</th>
                        <th>Reste</th>
                        <th>Statut</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($reseller->sales as $sale)
                    @php($cancelled = $sale->payment_status === 'cancelled')
                    <tr class="{{ $cancelled ? 'text-muted' : '' }}">
                        <td>{{ $sale->created_at->format('d/m/Y') }}</td>
                        <td><a href="{{ route('admin.sales.show', $sale) }}"><code>{{ $sale->invoice_number }}</code></a></td>
                        <td><small>{{ $sale->shop->name ?? '-' }}</small></td>
                        <td class="{{ $cancelled ? 'text-decoration-line-through' : '' }}">{{ number_format($sale->total_amount, 0, ',', ' ') }} FCFA</td>
                        <td class="{{ $cancelled ? 'text-decoration-line-through' : '' }}">{{ number_format($sale->amount_paid, 0, ',', ' ') }} FCFA</td>
                        <td>
                            @if($cancelled)
                                —
                            @elseif($sale->amount_due > 0)
                                <span class="text-danger">{{ number_format($sale->amount_due, 0, ',', ' ') }} FCFA</span>
                            @else
                                <span class="text-success">0</span>
                            @endif
                        </td>
                        <td>
                            @if($cancelled)
                                <span class="badge bg-secondary">Annulée</span>
                            @elseif($sale->payment_status === 'paid')
                                <span class="badge bg-success">Payé</span>
                            @else
                                <span class="badge bg-warning">Crédit</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="7"><x-empty-state compact title="Aucune vente" /></td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @if($reseller->sales->count() >= 10)
    <div class="card-footer small">
        Les 10 dernières ventes.
        @if($routePrefix === 'admin')
            <a href="{{ route('admin.resellers.statement', $reseller) }}">Voir toutes ses ventes dans le relevé de compte</a>
        @else
            <a href="{{ route('cashier.sales.index', ['search' => $reseller->phone, 'client_type' => 'reseller']) }}">Voir toutes ses ventes de la boutique</a>
        @endif
    </div>
    @endif
</div>

<!-- Historique des paiements -->
<div class="card mt-4">
    <div class="card-header">
        <i class="bi bi-cash"></i> Historique des paiements
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-sm">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Référence</th>
                        <th>Boutique</th>
                        <th>Montant</th>
                        <th>Mode</th>
                        <th>Reçu par</th>
                        <th>Notes</th>
                        <th>Statut</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($reseller->payments as $payment)
                    <tr class="{{ $payment->cancelled_at ? 'table-danger text-decoration-line-through' : '' }}">
                        <td>{{ $payment->created_at->format('d/m/Y H:i') }}</td>
                        <td><code>PAY-{{ str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT) }}</code></td>
                        <td><small>{{ $payment->shop->name ?? '-' }}</small></td>
                        <td class="{{ $payment->cancelled_at ? 'text-danger' : 'text-success' }} fw-bold">{{ number_format($payment->amount, 0, ',', ' ') }} FCFA</td>
                        <td>
                            @if($payment->has_product_return)
                                <small>Espèces {{ number_format($payment->cash_amount, 0, ',', ' ') }} + retours {{ number_format($payment->return_amount, 0, ',', ' ') }}</small>
                            @else
                                {{ $payment->payment_method_label }}
                            @endif
                        </td>
                        <td>{{ $payment->user->name ?? '-' }}</td>
                        <td>{{ $payment->notes ?: '-' }}</td>
                        <td>
                            @if($payment->cancelled_at)
                                <span class="badge bg-danger">ANNULÉ</span>
                            @else
                                <span class="badge bg-success">Validé</span>
                            @endif
                        </td>
                    </tr>
                    @if($payment->cancelled_at)
                    <tr class="table-danger">
                        <td colspan="8" class="small text-muted ps-4">
                            Annulé le {{ $payment->cancelled_at->format('d/m/Y H:i') }}
                            @if($payment->cancelledBy) par {{ $payment->cancelledBy->name }} @endif
                            @if($payment->cancellation_reason) — {{ $payment->cancellation_reason }} @endif
                        </td>
                    </tr>
                    @endif
                    @empty
                    <tr>
                        <td colspan="8"><x-empty-state compact title="Aucun paiement" /></td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
