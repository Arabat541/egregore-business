@extends('layouts.app')

@section('title', 'Réparations')

@section('sidebar')
    @include('cashier.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-tools"></i> Réparations</h1>
    <div class="d-flex gap-2">
        <a href="{{ route('cashier.repairs.pdf', request()->only(['search', 'status', 'technician', 'date_from', 'date_to'])) }}" class="btn btn-outline-danger" target="_blank">
            <i class="bi bi-file-earmark-pdf"></i> Liste PDF
        </a>
        <a href="{{ route('cashier.repairs.create') }}" class="btn btn-primary">
            <i class="bi bi-plus-circle"></i> Nouvelle réparation
        </a>
    </div>
</div>

<!-- Statistiques rapides -->
<div class="row mb-4">
    <div class="col-md-2">
        <div class="card bg-warning text-dark">
            <div class="card-body text-center py-2">
                <h4 class="mb-0">{{ $stats['in_repair'] ?? 0 }}</h4>
                <small>En cours</small>
            </div>
        </div>
    </div>
    <div class="col-md-2">
        <div class="card bg-success text-white">
            <div class="card-body text-center py-2">
                <h4 class="mb-0">{{ $stats['ready'] ?? 0 }}</h4>
                <small>À livrer</small>
            </div>
        </div>
    </div>
    <div class="col-md-2">
        <div class="card bg-info text-white">
            <div class="card-body text-center py-2">
                <h4 class="mb-0">{{ $stats['today'] ?? 0 }}</h4>
                <small>Aujourd'hui</small>
            </div>
        </div>
    </div>
    <div class="col-md-2">
        <div class="card bg-secondary text-white">
            <div class="card-body text-center py-2">
                <h4 class="mb-0">{{ $stats['delivered_today'] ?? 0 }}</h4>
                <small>Livrées (j)</small>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card bg-primary text-white">
            <div class="card-body text-center py-2">
                <h4 class="mb-0">{{ number_format($stats['revenue_today'] ?? 0, 0, ',', ' ') }} F</h4>
                <small>CA du jour</small>
            </div>
        </div>
    </div>
</div>

<!-- Filtres rapides par statut -->
<div class="mb-4">
    <div class="btn-group flex-wrap">
        <a href="{{ route('cashier.repairs.index') }}" class="btn btn-outline-secondary {{ !request('status') ? 'active' : '' }}">Toutes</a>
        <a href="{{ route('cashier.repairs.index', ['status' => 'pending_payment']) }}" class="btn btn-outline-warning {{ request('status') === 'pending_payment' ? 'active' : '' }}">En attente paiement</a>
        <a href="{{ route('cashier.repairs.index', ['status' => 'in_diagnosis']) }}" class="btn btn-outline-info {{ request('status') === 'in_diagnosis' ? 'active' : '' }}">En diagnostic</a>
        <a href="{{ route('cashier.repairs.index', ['status' => 'in_repair']) }}" class="btn btn-outline-primary {{ request('status') === 'in_repair' ? 'active' : '' }}">En réparation</a>
        <a href="{{ route('cashier.repairs.index', ['status' => 'repaired']) }}" class="btn btn-outline-success {{ request('status') === 'repaired' ? 'active' : '' }}">Réparé</a>
        <a href="{{ route('cashier.repairs.index', ['status' => 'ready_for_pickup']) }}" class="btn btn-outline-success {{ request('status') === 'ready_for_pickup' ? 'active' : '' }}">À livrer</a>
        <a href="{{ route('cashier.repairs.index', ['status' => 'delivered']) }}" class="btn btn-outline-secondary {{ request('status') === 'delivered' ? 'active' : '' }}">Livrées</a>
    </div>
</div>

<!-- Formulaire de recherche -->
<div class="card mb-4">
    <div class="card-body py-2">
        <form data-mobile-filters action="{{ route('cashier.repairs.index') }}" method="GET" class="row g-2 align-items-center">
            <div class="col-md-3">
                <input type="text" name="search" class="form-control" placeholder="N° ticket, client, téléphone..." value="{{ request('search') }}">
            </div>
            <div class="col-md-2">
                <select name="status" class="form-select">
                    <option value="">Tous les statuts</option>
                    <option value="pending_payment" {{ request('status') === 'pending_payment' ? 'selected' : '' }}>En attente paiement</option>
                    <option value="paid_pending_diagnosis" {{ request('status') === 'paid_pending_diagnosis' ? 'selected' : '' }}>Payé - En attente diag.</option>
                    <option value="in_diagnosis" {{ request('status') === 'in_diagnosis' ? 'selected' : '' }}>En diagnostic</option>
                    <option value="waiting_parts" {{ request('status') === 'waiting_parts' ? 'selected' : '' }}>En attente pièces</option>
                    <option value="in_repair" {{ request('status') === 'in_repair' ? 'selected' : '' }}>En réparation</option>
                    <option value="repaired" {{ request('status') === 'repaired' ? 'selected' : '' }}>Réparé</option>
                    <option value="unrepairable" {{ request('status') === 'unrepairable' ? 'selected' : '' }}>Irréparable</option>
                    <option value="ready_for_pickup" {{ request('status') === 'ready_for_pickup' ? 'selected' : '' }}>Prêt pour retrait</option>
                    <option value="delivered" {{ request('status') === 'delivered' ? 'selected' : '' }}>Livré</option>
                    <option value="cancelled" {{ request('status') === 'cancelled' ? 'selected' : '' }}>Annulé</option>
                </select>
            </div>
            <div class="col-md-2">
                <input type="date" name="date_from" class="form-control" value="{{ request('date_from') }}">
            </div>
            <div class="col-md-2">
                <input type="date" name="date_to" class="form-control" value="{{ request('date_to') }}">
            </div>
            <div class="col-md-2">
                <select name="technician" class="form-select">
                    <option value="">Tous techniciens</option>
                    @foreach($technicians ?? [] as $tech)
                        <option value="{{ $tech->id }}" {{ request('technician') == $tech->id ? 'selected' : '' }}>{{ $tech->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-1">
                <button type="submit" class="btn btn-primary w-100" title="Rechercher" aria-label="Rechercher"><i class="bi bi-search"></i></button>
            </div>
        </form>
    </div>
</div>

<!-- Tableau des réparations -->
<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover table-striped mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>N° Ticket</th>
                        <th>Date</th>
                        <th>Client</th>
                        <th>Appareil</th>
                        <th>Problème</th>
                        <th>Technicien</th>
                        <th>Statut</th>
                        <th class="text-end">Coût</th>
                        <th class="text-center">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($repairs as $repair)
                        <tr>
                            <td>
                                <a href="{{ route('cashier.repairs.show', $repair) }}" class="text-decoration-none fw-bold">
                                    {{ $repair->repair_number }}
                                </a>
                            </td>
                            <td>{{ $repair->created_at->format('d/m/Y H:i') }}</td>
                            <td>
                                <strong>{{ $repair->customer->full_name }}</strong>
                                <br><small class="text-muted">{{ $repair->customer->phone }}</small>
                            </td>
                            <td>
                                {{ $repair->device_type }} {{ $repair->device_brand }}
                                <br><small class="text-muted">{{ $repair->device_model }}</small>
                            </td>
                            <td>
                                <small>{{ Str::limit($repair->reported_issue, 40) }}</small>
                            </td>
                            <td>
                                @if($repair->technician)
                                    {{ $repair->technician->name }}
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td>
                                @php
                                    $statusColors = [
                                        'pending_payment' => 'warning',
                                        'paid_pending_diagnosis' => 'info',
                                        'in_diagnosis' => 'info',
                                        'waiting_parts' => 'secondary',
                                        'in_repair' => 'primary',
                                        'repaired' => 'success',
                                        'unrepairable' => 'danger',
                                        'ready_for_pickup' => 'success',
                                        'delivered' => 'dark',
                                        'cancelled' => 'danger'
                                    ];
                                    $statusLabels = [
                                        'pending_payment' => 'En attente paiement',
                                        'paid_pending_diagnosis' => 'Payé - Attente diag.',
                                        'in_diagnosis' => 'En diagnostic',
                                        'waiting_parts' => 'Attente pièces',
                                        'in_repair' => 'En réparation',
                                        'repaired' => 'Réparé',
                                        'unrepairable' => 'Irréparable',
                                        'ready_for_pickup' => 'Prêt retrait',
                                        'delivered' => 'Livré',
                                        'cancelled' => 'Annulé'
                                    ];
                                @endphp
                                <span class="badge bg-{{ $statusColors[$repair->status] ?? 'secondary' }}">
                                    {{ $statusLabels[$repair->status] ?? $repair->status }}
                                </span>
                            </td>
                            <td class="text-end">
                                <strong>{{ number_format($repair->total_cost, 0, ',', ' ') }} F</strong>
                                @if($repair->amount_paid > 0 && $repair->status !== 'cancelled')
                                    <br><small class="text-success">Avance: {{ number_format($repair->amount_paid, 0, ',', ' ') }} F</small>
                                @endif
                                @php $remaining = in_array($repair->status, ['delivered', 'cancelled']) ? 0 : $repair->remaining_amount; @endphp
                                @if($remaining > 0)
                                    <br><small class="text-danger">Reste: {{ number_format($remaining, 0, ',', ' ') }} F</small>
                                @endif
                            </td>
                            <td class="text-center">
                                <div class="btn-group btn-group-sm">
                                    <a href="{{ route('cashier.repairs.show', $repair) }}" class="btn btn-outline-info" title="Voir">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                    @if($repair->canBeEdited())
                                    <a href="{{ route('cashier.repairs.edit', $repair) }}" class="btn btn-outline-warning" title="Modifier">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    @endif
                                    <a href="{{ route('cashier.repairs.ticket', $repair) }}" class="btn btn-outline-secondary" title="Imprimer" target="_blank">
                                        <i class="bi bi-printer"></i>
                                    </a>
                                    @if(in_array($repair->status, ['repaired', 'ready_for_pickup', 'unrepairable']))
                                        <button type="button" class="btn btn-outline-success" title="{{ $repair->status === 'unrepairable' ? "Rendre l'appareil" : 'Livrer' }}" 
                                                data-bs-toggle="modal" data-bs-target="#deliverModal{{ $repair->id }}">
                                            <i class="bi bi-check-circle"></i>
                                        </button>
                                    @endif
                                    @if(!in_array($repair->status, ['delivered', 'cancelled']))
                                        <button type="button" class="btn btn-outline-danger" title="Annuler"
                                                data-bs-toggle="modal" data-bs-target="#cancelModal{{ $repair->id }}">
                                            <i class="bi bi-x-circle"></i>
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="p-0">
                                <x-empty-state
                                    icon="bi-tools"
                                    title="Aucune réparation trouvée"
                                    :message="request()->hasAny(['search','status','technician','date_from','date_to'])
                                        ? 'Aucun résultat pour ces filtres. Modifiez ou supprimez les critères.'
                                        : 'Il n\'y a pas encore de réparation enregistrée.'"
                                    :action-url="route('cashier.repairs.create')"
                                    action-label="Nouvelle réparation"
                                />
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="text-muted small">
            {{ $repairs->firstItem() }}–{{ $repairs->lastItem() }} sur {{ $repairs->total() }} réparations
        </div>
        <div class="d-flex align-items-center gap-3">
            <x-per-page-selector :current="$perPage ?? 20" />
            {{ $repairs->links() }}
        </div>
    </div>
</div>

<!-- Modals de livraison -->
@foreach($repairs as $repair)
    @if(in_array($repair->status, ['repaired', 'ready_for_pickup', 'unrepairable']))
    @php $isReturn = $repair->status === 'unrepairable'; @endphp
    <div class="modal fade" id="deliverModal{{ $repair->id }}" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">
                        <i class="bi bi-check-circle"></i> {{ $isReturn ? "Rendre l'appareil (non réparable)" : 'Livraison' }} - {{ $repair->repair_number }}
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <form action="{{ route('cashier.repairs.deliver', $repair) }}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <div class="mb-3">
                            <strong>Client:</strong> {{ $repair->customer->full_name }}<br>
                            <strong>Téléphone:</strong> {{ $repair->customer->phone }}<br>
                            <strong>Appareil:</strong> {{ $repair->device_type }} {{ $repair->device_brand }} {{ $repair->device_model }}
                        </div>
                        <hr>
                        <div class="row">
                            <div class="col-6">
                                <p><strong>Coût total:</strong></p>
                                <h4>{{ number_format($repair->final_cost ?? $repair->estimated_cost ?? 0, 0, ',', ' ') }} F</h4>
                            </div>
                            <div class="col-6">
                                <p><strong>Avance payée (pièces):</strong></p>
                                <h4 class="text-success">{{ number_format($repair->amount_paid ?? 0, 0, ',', ' ') }} F</h4>
                            </div>
                        </div>
                        @php $remainingAmount = $repair->remaining_amount; @endphp
                        @if($remainingAmount > 0)
                            <div class="alert alert-warning">
                                <strong>Reste à payer (main d'œuvre):</strong> 
                                <span class="fs-4">{{ number_format($remainingAmount, 0, ',', ' ') }} F</span>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Mode de paiement</label>
                                <select aria-label="Mode de paiement" name="payment_method_id" class="form-select" required>
                                    @foreach($paymentMethods ?? [] as $method)
                                        <option value="{{ $method->id }}">{{ $method->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">{{ $isReturn ? 'Montant reçu (facultatif, ex. diagnostic)' : 'Montant reçu' }}</label>
                                <input aria-label="Montant reçu" type="number" name="paid_amount" class="form-control" 
                                       value="{{ $isReturn ? 0 : $remainingAmount }}" min="0" max="{{ $remainingAmount }}" required>
                            </div>
                        @else
                            <div class="alert alert-success">
                                <i class="bi bi-check-circle"></i> Entièrement payé
                            </div>
                            <input type="hidden" name="paid_amount" value="0">
                        @endif
                        <div class="mb-3">
                            <label class="form-label">Notes de livraison (optionnel)</label>
                            <textarea aria-label="Notes de livraison (optionnel)" name="delivery_notes" class="form-control" rows="2"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                        <button type="submit" class="btn btn-success">
                            <i class="bi bi-check-circle"></i> Confirmer la livraison
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif
@endforeach

<!-- Modals d'annulation -->
@foreach($repairs as $repair)
    @if(!in_array($repair->status, ['delivered', 'cancelled']))
    <div class="modal fade" id="cancelModal{{ $repair->id }}" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-danger">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title">
                        <i class="bi bi-x-circle me-2"></i>Annuler — {{ $repair->repair_number }}
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <form action="{{ route('cashier.repairs.cancel', $repair) }}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <div class="alert alert-warning d-flex gap-2 mb-3">
                            <i class="bi bi-exclamation-triangle-fill flex-shrink-0 mt-1"></i>
                            <div>
                                <strong>Attention !</strong> Cette action est irréversible.
                                @if($repair->parts->count() > 0)
                                    <br><strong>{{ $repair->parts->count() }} pièce(s)</strong> seront remise(s) en stock.
                                @endif
                                @if($repair->amount_paid > 0)
                                    <br>L'acompte de <strong>{{ number_format($repair->amount_paid, 0, ',', ' ') }} F</strong> sera remboursé : il sortira de votre caisse.
                                @endif
                            </div>
                        </div>
                        <div class="mb-2 small text-muted">
                            {{ $repair->device_brand }} {{ $repair->device_model }} — {{ $repair->customer->full_name ?? '' }}
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Raison de l'annulation <span class="text-danger">*</span></label>
                            <textarea aria-label="Raison de l&#039;annulation" class="form-control" name="cancel_reason" rows="3"
                                      placeholder="Ex: Client a annulé, pièce introuvable..."
                                      required maxlength="500"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Retour</button>
                        <button type="submit" class="btn btn-danger">
                            <i class="bi bi-x-circle me-1"></i>Confirmer l'annulation
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif
@endforeach

@endsection
