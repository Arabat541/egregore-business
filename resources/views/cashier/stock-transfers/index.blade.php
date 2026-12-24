@extends('layouts.app')

@section('title', 'Transferts')

@section('sidebar')
    @include('cashier.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3">
        <i class="bi bi-arrow-left-right text-primary me-2"></i>Transferts de stock
        @if($pendingCount > 0)
            <span class="badge bg-danger fs-6 ms-1">{{ $pendingCount }} à traiter</span>
        @endif
    </h1>
    <div class="btn-group">
        <a href="{{ route('cashier.stock-transfers.pdf', request()->only(['status', 'date_from', 'date_to'])) }}" class="btn btn-danger" target="_blank">
            <i class="bi bi-file-pdf me-1"></i> PDF
        </a>
        <a href="{{ route('cashier.stock-transfers.request') }}" class="btn btn-success">
            <i class="bi bi-box-arrow-in-down me-1"></i> Demander des pièces
        </a>
        <a href="{{ route('cashier.stock-transfers.create') }}" class="btn btn-primary">
            <i class="bi bi-box-arrow-right me-1"></i> Envoyer des pièces
        </a>
    </div>
</div>

{{-- ===== MES DEMANDES DE PIÈCES (à une autre boutique) ===== --}}
@if($myRequests->isNotEmpty())
<h4 class="mb-3"><i class="bi bi-box-arrow-in-down text-success me-2"></i>Mes demandes de pièces</h4>
<div class="card mb-4">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Référence</th>
                        <th>Date</th>
                        <th>Demandé à</th>
                        <th class="text-center">Articles</th>
                        <th>Statut</th>
                        <th class="text-center">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($myRequests as $req)
                        <tr>
                            <td><strong>{{ $req->reference }}</strong></td>
                            <td>{{ $req->created_at->format('d/m/Y H:i') }}</td>
                            <td><i class="bi bi-shop text-primary"></i> {{ $req->fromShop->name }}</td>
                            <td class="text-center">{{ $req->total_items }}</td>
                            <td><span class="badge bg-{{ $req->status_color }}">{{ $req->status_label }}</span></td>
                            <td class="text-center">
                                <a href="{{ route('cashier.stock-transfers.show', $req) }}" class="btn btn-sm btn-outline-primary">
                                    @if($req->status === 'in_transit')
                                        <i class="bi bi-box-arrow-in-down"></i> Confirmer
                                    @else
                                        <i class="bi bi-eye"></i> Voir
                                    @endif
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($myRequests->hasPages())
            <div class="d-flex justify-content-center mt-3">{{ $myRequests->links() }}</div>
        @endif
    </div>
</div>
@endif

<!-- Filtres -->
<div class="card mb-4" data-mobile-filters>
    <div class="card-body">
        <form action="{{ route('cashier.stock-transfers.index') }}" method="GET" class="row g-3">
            <div class="col-md-3">
                <label class="form-label">Statut</label>
                <select aria-label="Statut" name="status" class="form-select">
                    <option value="">En transit + Reçus</option>
                    <option value="in_transit" {{ request('status') == 'in_transit' ? 'selected' : '' }}>En transit (à confirmer)</option>
                    <option value="received"   {{ request('status') == 'received'   ? 'selected' : '' }}>Reçus</option>
                    <option value="completed"  {{ request('status') == 'completed'  ? 'selected' : '' }}>Validés (ancien)</option>
                    <option value="cancelled"  {{ request('status') == 'cancelled'  ? 'selected' : '' }}>Annulés</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Du</label>
                <input aria-label="Du" type="date" name="date_from" class="form-control" value="{{ request('date_from') }}">
            </div>
            <div class="col-md-3">
                <label class="form-label">Au</label>
                <input aria-label="Au" type="date" name="date_to" class="form-control" value="{{ request('date_to') }}">
            </div>
            <div class="col-md-3 d-flex align-items-end">
                <button type="submit" class="btn btn-primary me-2">
                    <i class="bi bi-search"></i> Filtrer
                </button>
                <a href="{{ route('cashier.stock-transfers.index') }}" class="btn btn-outline-secondary" title="Retirer" aria-label="Retirer">
                    <i class="bi bi-x-lg"></i>
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body">
        @if($transfers->isEmpty())
            <div class="text-center text-muted py-5">
                <i class="bi bi-inbox display-1"></i>
                <p class="mt-3">Aucun transfert entrant trouvé</p>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>Référence</th>
                            <th>Date</th>
                            <th>En provenance de</th>
                            <th class="text-center">Articles</th>
                            <th>Statut</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($transfers as $transfer)
                            <tr class="{{ $transfer->status === 'in_transit' ? 'table-warning' : '' }}">
                                <td><strong>{{ $transfer->reference }}</strong></td>
                                <td>{{ $transfer->created_at->format('d/m/Y H:i') }}</td>
                                <td>
                                    <i class="bi bi-shop text-primary"></i>
                                    {{ $transfer->fromShop->name }}
                                </td>
                                <td class="text-center">{{ $transfer->total_items }}</td>
                                <td>
                                    <span class="badge bg-{{ $transfer->status_color }}">
                                        {{ $transfer->status_label }}
                                    </span>
                                    @if($transfer->has_discrepancy)
                                        <span class="badge bg-warning text-dark ms-1">
                                            <i class="bi bi-exclamation-triangle"></i> Écart
                                        </span>
                                    @endif
                                </td>
                                <td class="text-center">
                                    <a href="{{ route('cashier.stock-transfers.show', $transfer) }}"
                                       class="btn btn-sm {{ $transfer->status === 'in_transit' ? 'btn-success' : 'btn-outline-primary' }}">
                                        @if($transfer->status === 'in_transit')
                                            <i class="bi bi-box-arrow-in-down"></i> Confirmer
                                        @else
                                            <i class="bi bi-eye"></i> Voir
                                        @endif
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-4">
                {{ $transfers->links() }}
            </div>
        @endif
    </div>
</div>

{{-- ===== TRANSFERTS SORTANTS (initiés par cette boutique) ===== --}}
<h4 class="mt-5 mb-3">
    <i class="bi bi-box-arrow-right text-warning me-2"></i>Envois depuis ma boutique
</h4>
<div class="card">
    <div class="card-body">
        @if($outgoingTransfers->isEmpty())
            <div class="text-center text-muted py-4">
                <i class="bi bi-inbox display-4"></i>
                <p class="mt-2">Aucun envoi depuis votre boutique.</p>
                <a href="{{ route('cashier.stock-transfers.create') }}" class="btn btn-primary mt-1">
                    <i class="bi bi-box-arrow-right me-1"></i> Envoyer des pièces
                </a>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>Référence</th>
                            <th>Date</th>
                            <th>Vers</th>
                            <th class="text-center">Articles</th>
                            <th>Statut</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($outgoingTransfers as $out)
                            <tr>
                                <td><strong>{{ $out->reference }}</strong></td>
                                <td>{{ $out->created_at->format('d/m/Y H:i') }}</td>
                                <td>
                                    <i class="bi bi-shop text-success"></i>
                                    {{ $out->toShop->name }}
                                </td>
                                <td class="text-center">{{ $out->total_items }}</td>
                                <td>
                                    <span class="badge bg-{{ $out->status_color }}">
                                        {{ $out->status_label }}
                                    </span>
                                </td>
                                <td class="text-center">
                                    <a href="{{ route('cashier.stock-transfers.show', $out) }}" class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-eye"></i> Voir
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($outgoingTransfers->hasPages())
                <div class="d-flex justify-content-center">{{ $outgoingTransfers->links() }}</div>
            @endif
        @endif
    </div>
</div>
@endsection
