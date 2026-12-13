@extends('layouts.app')

@section('title', 'Boutique ' . $shop->name)

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3"><i class="bi bi-shop me-2"></i>{{ $shop->name }}</h1>
        <span class="badge bg-dark">{{ $shop->code }}</span>
        @if($shop->is_active)
            <span class="badge bg-success">Active</span>
        @else
            <span class="badge bg-danger">Inactive</span>
        @endif
    </div>
    <div>
        <a href="{{ route('admin.shops.edit', $shop) }}" class="btn btn-warning">
            <i class="bi bi-pencil"></i> Modifier
        </a>
        <a href="{{ route('admin.shops.index') }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left"></i> Retour
        </a>
    </div>
</div>

<!-- Statistiques -->
<div class="row mb-4">
    <div class="col-md-3">
        <div class="card bg-primary text-white">
            <div class="card-body text-center">
                <h3 class="mb-0">{{ $stats['users_count'] }}</h3>
                <small>Utilisateurs</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-info text-white">
            <div class="card-body text-center">
                <h3 class="mb-0">{{ $stats['products_count'] }}</h3>
                <small>Produits</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-success text-white">
            <div class="card-body text-center">
                <h3 class="mb-0">{{ $stats['sales_today'] }}</h3>
                <small>Ventes aujourd'hui</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-warning text-dark">
            <div class="card-body text-center">
                <h3 class="mb-0">{{ $stats['repairs_pending'] }}</h3>
                <small>Réparations en cours</small>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <!-- Informations -->
    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-info-circle me-2"></i>Informations</h5>
            </div>
            <div class="card-body">
                <div class="table-responsive"><table class="table table-borderless mb-0">
                    <tr>
                        <th width="30%">Adresse:</th>
                        <td>{{ $shop->address ?? '-' }}</td>
                    </tr>
                    <tr>
                        <th>Téléphone:</th>
                        <td>{{ $shop->phone ?? '-' }}</td>
                    </tr>
                    <tr>
                        <th>Email:</th>
                        <td>{{ $shop->email ?? '-' }}</td>
                    </tr>
                    <tr>
                        <th>Description:</th>
                        <td>{{ $shop->description ?? '-' }}</td>
                    </tr>
                    <tr>
                        <th>Créée le:</th>
                        <td>{{ $shop->created_at->format('d/m/Y H:i') }}</td>
                    </tr>
                    <tr>
                        <th>CA du jour:</th>
                        <td class="text-success fw-bold">{{ number_format($stats['revenue_today'], 0, ',', ' ') }} F</td>
                    </tr>
                </table></div>
            </div>
        </div>
    </div>

    <!-- Utilisateurs assignés -->
    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0"><i class="bi bi-people me-2"></i>Utilisateurs assignés</h5>
            </div>
            <div class="card-body">
                <!-- Formulaire d'assignation -->
                @if($availableUsers->count() > 0)
                <form action="{{ route('admin.shops.assign-user', $shop) }}" method="POST" class="mb-3">
                    @csrf
                    <div class="input-group">
                        <select name="user_id" class="form-select" required>
                            <option value="">-- Déplacer ici un employé d'une autre boutique --</option>
                            @foreach($availableUsers as $user)
                                <option value="{{ $user->id }}">
                                    {{ $user->name }} ({{ $user->hasRole('technicien') ? 'Technicien' : 'Caissière' }}{{ $user->shop ? ', ' . $user->shop->name : '' }}{{ $user->is_active ? '' : ', inactif' }})
                                </option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-plus"></i> Assigner
                        </button>
                    </div>
                </form>
                    <p class="small text-muted mb-3">Pour arrêter un employé, désactivez son compte dans Utilisateurs.</p>
                @endif

                <!-- Liste des utilisateurs -->
                @if($shop->users->count() > 0)
                    <ul class="list-group">
                        @foreach($shop->users as $user)
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <div>
                                    <i class="bi bi-person me-2"></i>
                                    <strong>{{ $user->name }}</strong>
                                    <span class="badge bg-secondary ms-2">{{ ['caissiere' => 'Caissière', 'technicien' => 'Technicien', 'admin' => 'Admin'][$user->roles->first()?->name] ?? '-' }}</span>
                                    @unless($user->is_active)
                                        <span class="badge bg-danger ms-1">Inactif</span>
                                    @endunless
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="text-muted text-center mb-0">Aucun utilisateur assigné</p>
                @endif
            </div>
        </div>
    </div>
</div>

<!-- Actions dangereuses -->
<div class="card border-danger">
    <div class="card-header bg-danger text-white">
        <h5 class="mb-0"><i class="bi bi-exclamation-triangle me-2"></i>Zone dangereuse</h5>
    </div>
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <strong>Supprimer cette boutique</strong>
                @if($canDelete)
                    <p class="text-muted mb-0 small">Possible car la boutique n'a ni employé ni historique. Elle n'apparaîtra plus dans les listes.</p>
                @else
                    <p class="text-muted mb-0 small">Impossible : la boutique a des employés ou déjà un historique (produits, ventes, caisses…). Désactivez-la plutôt.</p>
                @endif
            </div>
            @if($canDelete)
            <form action="{{ route('admin.shops.destroy', $shop) }}" method="POST"
                  data-confirm="Supprimer cette boutique ? Elle n'apparaîtra plus dans les listes." data-confirm-ok="Supprimer la boutique" data-confirm-cancel="Garder" data-confirm-danger>
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-danger">
                    <i class="bi bi-trash"></i> Supprimer
                </button>
            </form>
            @endif
        </div>
    </div>
</div>
@endsection
