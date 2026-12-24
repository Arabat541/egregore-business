@extends('layouts.app')

@section('title', 'Transferts de stock')

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-arrow-left-right"></i> Transferts de stock inter-boutiques</h1>
    <div>
        <a href="{{ route('admin.stock-transfers.pdf', request()->only(['from_shop_id', 'to_shop_id', 'status', 'date_from', 'date_to'])) }}" class="btn btn-danger" target="_blank">
            <i class="bi bi-file-pdf"></i> PDF
        </a>
        <a href="{{ route('admin.stock-transfers.create') }}" class="btn btn-primary ms-2">
            <i class="bi bi-plus-circle"></i> Nouveau transfert
        </a>
    </div>
</div>

<!-- Filtres -->
<div class="card mb-4">
    <div class="card-body">
        <form data-mobile-filters action="{{ route('admin.stock-transfers.index') }}" method="GET" class="row g-3">
            <div class="col-md-2">
                <label class="form-label">Boutique source</label>
                <select aria-label="Boutique source" name="from_shop_id" class="form-select">
                    <option value="">Toutes</option>
                    @foreach($shops as $shop)
                        <option value="{{ $shop->id }}" {{ request('from_shop_id') == $shop->id ? 'selected' : '' }}>
                            {{ $shop->name }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Boutique destination</label>
                <select aria-label="Boutique destination" name="to_shop_id" class="form-select">
                    <option value="">Toutes</option>
                    @foreach($shops as $shop)
                        <option value="{{ $shop->id }}" {{ request('to_shop_id') == $shop->id ? 'selected' : '' }}>
                            {{ $shop->name }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Statut</label>
                <select aria-label="Statut" name="status" class="form-select">
                    <option value="">Tous</option>
                    <option value="pending"    {{ request('status') == 'pending'    ? 'selected' : '' }}>En attente</option>
                    <option value="in_transit" {{ request('status') == 'in_transit' ? 'selected' : '' }}>En transit</option>
                    <option value="received"  {{ request('status') == 'received'  ? 'selected' : '' }}>Reçu</option>
                    <option value="completed" {{ request('status') == 'completed' ? 'selected' : '' }}>Validé (ancien)</option>
                    <option value="cancelled" {{ request('status') == 'cancelled' ? 'selected' : '' }}>Annulé</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Du</label>
                <input aria-label="Du" type="date" name="date_from" class="form-control" value="{{ request('date_from') }}">
            </div>
            <div class="col-md-2">
                <label class="form-label">Au</label>
                <input aria-label="Au" type="date" name="date_to" class="form-control" value="{{ request('date_to') }}">
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-primary me-2">
                    <i class="bi bi-search"></i> Filtrer
                </button>
                <a href="{{ route('admin.stock-transfers.index') }}" class="btn btn-outline-secondary" title="Retirer" aria-label="Retirer">
                    <i class="bi bi-x-lg"></i>
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Liste des transferts -->
<div class="card">
    <div class="card-body">
        @if($transfers->isEmpty())
            <div class="text-center text-muted py-5">
                <i class="bi bi-inbox display-1"></i>
                <p class="mt-3">Aucun transfert trouvé</p>
                <a href="{{ route('admin.stock-transfers.create') }}" class="btn btn-primary">
                    <i class="bi bi-plus-circle"></i> Créer un transfert
                </a>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>Référence</th>
                            <th>Date</th>
                            <th>De</th>
                            <th></th>
                            <th>Vers</th>
                            <th class="text-center">Articles</th>
                            <th class="text-end">Valeur</th>
                            <th>Statut</th>
                            <th>Créé par</th>
                            <th class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($transfers as $transfer)
                            <tr>
                                <td><strong>{{ $transfer->reference }}</strong></td>
                                <td>{{ $transfer->created_at->format('d/m/Y H:i') }}</td>
                                <td>
                                    <i class="bi bi-shop text-primary"></i>
                                    {{ $transfer->fromShop->name }}
                                </td>
                                <td class="text-center">
                                    <i class="bi bi-arrow-right text-muted"></i>
                                </td>
                                <td>
                                    <i class="bi bi-shop text-success"></i>
                                    {{ $transfer->toShop->name }}
                                </td>
                                <td class="text-center">{{ $transfer->total_items }}</td>
                                <td class="text-end">
                                    @if($transfer->status === \App\Models\StockTransfer::STATUS_CANCELLED)
                                        <del>{{ number_format($transfer->total_value, 0, ',', ' ') }} FCFA</del>
                                    @else
                                        {{ number_format($transfer->total_value, 0, ',', ' ') }} FCFA
                                    @endif
                                </td>
                                <td>
                                    <span class="badge bg-{{ $transfer->status_color }}">
                                        {{ $transfer->status_label }}
                                    </span>
                                    @if($transfer->has_discrepancy)
                                        <span class="badge bg-warning text-dark"><i class="bi bi-exclamation-triangle"></i> Écart</span>
                                    @endif
                                    @if($transfer->status === \App\Models\StockTransfer::STATUS_IN_TRANSIT && $transfer->in_transit_at)
                                        @php $days = (int) $transfer->in_transit_at->copy()->startOfDay()->diffInDays(today()); @endphp
                                        <small class="d-block {{ $days > 7 ? 'text-danger fw-bold' : 'text-muted' }}">
                                            {{ $days === 0 ? "depuis aujourd'hui" : ($days === 1 ? 'depuis hier' : "depuis $days jours") }}
                                        </small>
                                    @endif
                                </td>
                                <td>{{ $transfer->user->name ?? '-' }}</td>
                                <td class="text-center">
                                    <a href="{{ route('admin.stock-transfers.show', $transfer) }}" 
                                       class="btn btn-sm btn-outline-primary" title="Voir">
                                        <i class="bi bi-eye"></i>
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
@endsection
