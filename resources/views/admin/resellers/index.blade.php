@extends('layouts.app')

@section('title', 'Gestion des réparateurs')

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
    <h1 class="h3"><i class="bi bi-person-badge"></i> Gestion des réparateurs</h1>
    <div class="d-flex gap-2">
        @if(auth()->user()->hasRole('admin'))
        <a href="{{ route('admin.resellers.debts-pdf', request()->only(['search', 'status', 'shop_id'])) }}" class="btn btn-danger" target="_blank">
            <i class="bi bi-file-pdf"></i> État des créances
        </a>
        <a href="{{ route('admin.resellers.merge') }}" class="btn btn-outline-warning">
            <i class="bi bi-scissors"></i> Fusionner des doublons
        </a>
        @endif
        <a href="{{ route($routePrefix . '.resellers.create') }}" class="btn btn-primary">
            <i class="bi bi-plus-circle"></i> Nouveau réparateur
        </a>
    </div>
</div>

<!-- Filtres -->
<div class="card mb-4" data-mobile-filters>
    <div class="card-body">
        <form action="{{ route($routePrefix . '.resellers.index') }}" method="GET" class="row g-3">
            <div class="col-md-3">
                <input type="text" class="form-control" name="search" aria-label="Rechercher un réparateur"
                       placeholder="Nom, contact ou téléphone" value="{{ request('search') }}">
            </div>
            <div class="col-md-2">
                <select class="form-select" name="status">
                    <option value="">Tous les statuts</option>
                    <option value="active" {{ request('status') == 'active' ? 'selected' : '' }}>Actifs</option>
                    <option value="inactive" {{ request('status') == 'inactive' ? 'selected' : '' }}>Inactifs</option>
                    <option value="with_debt" {{ request('status') == 'with_debt' ? 'selected' : '' }}>Avec dette</option>
                    <option value="over_limit" {{ request('status') == 'over_limit' ? 'selected' : '' }}>Au-dessus du plafond</option>
                </select>
            </div>
            @if($shops->isNotEmpty())
            <div class="col-md-3">
                <select class="form-select" name="shop_id" aria-label="Boutique">
                    <option value="">Toutes les boutiques</option>
                    @foreach($shops as $shop)
                        <option value="{{ $shop->id }}" @selected(request('shop_id') == $shop->id)>{{ $shop->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary w-100">
                    <i class="bi bi-search"></i> Filtrer
                </button>
            </div>
            <div class="col-md-2">
                <a href="{{ route($routePrefix . '.resellers.index') }}" class="btn btn-outline-secondary w-100">
                    <i class="bi bi-x-circle"></i> Reset
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>Entreprise</th>
                        <th>Contact</th>
                        <th>Téléphone</th>
                        <th>Limite crédit</th>
                        <th>Dette actuelle</th>
                        <th>Statut</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($resellers as $reseller)
                    <tr class="{{ !$reseller->is_active ? 'table-secondary opacity-75' : '' }}">
                        <td>
                            <strong>{{ $reseller->company_name }}</strong>
                            @if(!$reseller->is_active)
                                <span class="badge bg-danger ms-1">Inactif</span>
                            @endif

                        </td>
                        <td>{{ $reseller->contact_name }}</td>
                        <td>{{ $reseller->phone }}</td>
                        <td>{{ number_format($reseller->credit_limit, 0, ',', ' ') }} FCFA</td>
                        <td>
                            @if($reseller->current_debt > 0)
                                <span class="text-danger fw-bold">{{ number_format($reseller->current_debt, 0, ',', ' ') }} FCFA</span>
                            @else
                                <span class="text-success">0 FCFA</span>
                            @endif
                        </td>
                        <td>
                            @if($reseller->is_active)
                                <span class="badge bg-success">Actif</span>
                            @else
                                <span class="badge bg-danger">Inactif</span>
                            @endif
                        </td>
                        <td>
                            <a href="{{ route($routePrefix . '.resellers.show', $reseller) }}" class="btn btn-sm btn-outline-info" title="Voir" aria-label="Voir">
                                <i class="bi bi-eye"></i>
                            </a>
                            <a href="{{ route($routePrefix . '.resellers.edit', $reseller) }}" class="btn btn-sm btn-outline-primary" title="Modifier" aria-label="Modifier">
                                <i class="bi bi-pencil"></i>
                            </a>
                            {{-- Suppression refusée dès qu'il y a des ventes : bouton seulement sans vente --}}
                            @if(auth()->user()->hasRole('admin') && !$reseller->sales_count)
                            <form action="{{ route('admin.resellers.destroy', $reseller) }}" method="POST" class="d-inline">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger" 
                                        data-confirm="Supprimer ce réparateur ? Il n'a aucune vente enregistrée." data-confirm-ok="Supprimer le réparateur" data-confirm-cancel="Garder" data-confirm-danger title="Supprimer" aria-label="Supprimer">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="7"><x-empty-state compact title="Aucun réparateur" /></td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $resellers->links() }}
    </div>
</div>
@endsection
