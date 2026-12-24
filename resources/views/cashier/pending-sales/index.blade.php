@extends('layouts.app')

@section('title', 'Ventes en attente - Réparateurs')

@section('sidebar')
    @include('cashier.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-clock-history"></i> Ventes en attente - Réparateurs</h1>
    <a href="{{ route('cashier.pending-sales.create') }}" class="btn btn-primary">
        <i class="bi bi-plus-lg"></i> Ajouter des articles
    </a>
</div>

<!-- Filtres -->
<div class="card mb-4" data-mobile-filters>
    <div class="card-body">
        <form method="GET" class="row g-3">
            <div class="col-md-4">
                <label class="form-label">Réparateur</label>
                <select aria-label="Réparateur" name="reseller_id" class="form-select">
                    <option value="">Tous les réparateurs</option>
                    @foreach($resellers as $reseller)
                        <option value="{{ $reseller->id }}" {{ request('reseller_id') == $reseller->id ? 'selected' : '' }}>
                            {{ $reseller->company_name }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Date</label>
                <input aria-label="Date" type="date" name="date" class="form-control" value="{{ request('date') }}">
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-secondary w-100">
                    <i class="bi bi-search"></i> Filtrer
                </button>
            </div>
        </form>
    </div>
</div>

@if($pendingSales->isEmpty())
    <div class="alert alert-info">
        <i class="bi bi-info-circle"></i>
        {{ request()->filled('date') || request()->filled('reseller_id') ? 'Aucune vente en attente pour ces filtres.' : 'Aucune vente en attente.' }}
    </div>
@else
    <div class="row">
        @foreach($pendingSales as $pendingSale)
            <div class="col-md-6 col-lg-4 mb-4">
                <div class="card h-100">
                    <div class="card-header bg-warning text-dark">
                        <div class="d-flex justify-content-between align-items-center">
                            <strong>{{ $pendingSale->reseller->company_name }}</strong>
                            <span class="badge bg-dark">{{ $pendingSale->items->count() }} article(s)</span>
                        </div>
                    </div>
                    <div class="card-body">
                        <p class="mb-2">
                            <i class="bi bi-calendar"></i> {{ $pendingSale->sale_date->format('d/m/Y') }}
                            @php $pendingDays = (int) abs($pendingSale->sale_date->copy()->startOfDay()->diffInDays(today())); @endphp
                            @if($pendingDays > 0)
                                <span class="badge bg-danger ms-1">En attente depuis {{ $pendingDays }} {{ $pendingDays > 1 ? 'jours' : 'jour' }}</span>
                            @endif
                        </p>
                        <p class="mb-2">
                            <i class="bi bi-person"></i> {{ $pendingSale->user->name }}
                        </p>
                        
                        <!-- Liste des articles -->
                        <div class="small mb-3" style="max-height: 150px; overflow-y: auto;">
                            <div class="table-responsive"><table class="table table-sm table-borderless mb-0">
                                @foreach($pendingSale->items as $item)
                                    <tr>
                                        <td>
                                            {{ $item->product->name }}
                                            @if($item->product->category)
                                                <span class="badge bg-secondary ms-1" style="font-size:.75rem;">{{ $item->product->category->name }}</span>
                                            @endif
                                        </td>
                                        <td class="text-end">x{{ $item->quantity }}</td>
                                        <td class="text-end">{{ number_format($item->total_price, 0, ',', ' ') }}</td>
                                    </tr>
                                @endforeach
                            </table></div>
                        </div>
                        
                        <div class="border-top pt-2">
                            <h5 class="text-end mb-0">
                                Total: <strong>{{ number_format($pendingSale->total_amount, 0, ',', ' ') }} FCFA</strong>
                            </h5>
                        </div>
                    </div>
                    <div class="card-footer">
                        <div class="btn-group w-100">
                            @if($pendingSale->sale_date->isToday())
                            <a href="{{ route('cashier.pending-sales.create', ['reseller_id' => $pendingSale->reseller_id]) }}" 
                               class="btn btn-outline-primary btn-sm">
                                <i class="bi bi-plus"></i> Ajouter
                            </a>
                            @endif
                            <a href="{{ route('cashier.pending-sales.show', $pendingSale) }}" 
                               class="btn btn-outline-success btn-sm">
                                <i class="bi bi-check-lg"></i> Valider
                            </a>
                            <button type="submit" form="cancel-pending-{{ $pendingSale->id }}" class="btn btn-outline-danger btn-sm"
                                    title="Annuler la vente en attente" aria-label="Annuler la vente en attente">
                                <i class="bi bi-x-lg"></i>
                            </button>
                        </div>
                        <form id="cancel-pending-{{ $pendingSale->id }}" action="{{ route('cashier.pending-sales.cancel', $pendingSale) }}" method="POST" class="d-none"
                              data-confirm="Annuler cette vente en attente ? Les articles ne seront pas vendus." data-confirm-ok="Annuler la vente" data-confirm-cancel="Garder la vente" data-confirm-danger>
                            @csrf
                            @method('DELETE')
                        </form>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
@endif
@endsection
