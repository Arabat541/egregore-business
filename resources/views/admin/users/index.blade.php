@extends('layouts.app')

@section('title', 'Gestion des utilisateurs')

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-people"></i> Gestion des utilisateurs</h1>
    <a href="{{ route('admin.users.create') }}" class="btn btn-primary">
        <i class="bi bi-plus-circle"></i> Nouvel utilisateur
    </a>
</div>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>Nom</th>
                        <th>Email</th>
                        <th>Rôle</th>
                        <th>Boutique</th>
                        <th>Statut</th>
                        <th>Créé le</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($users as $user)
                    <tr>
                        <td>{{ $user->name }}</td>
                        <td>{{ $user->email }}</td>
                        <td>
                            @foreach($user->roles as $role)
                                @if($role->name === 'admin')
                                    <span class="badge bg-danger">Admin</span>
                                @elseif($role->name === 'caissiere')
                                    <span class="badge bg-success">Caissière</span>
                                @elseif($role->name === 'technicien')
                                    <span class="badge bg-info">Technicien</span>
                                @else
                                    <span class="badge bg-secondary">{{ $role->name }}</span>
                                @endif
                            @endforeach
                        </td>
                        <td>
                            @if($user->shop)
                                <a href="{{ route('admin.shops.show', $user->shop) }}" class="badge bg-dark text-decoration-none">
                                    {{ $user->shop->code }}
                                </a>
                            @else
                                <span class="text-muted">-</span>
                            @endif
                        </td>
                        <td>
                            @if($user->is_active)
                                <span class="badge bg-success"><i class="bi bi-check-circle"></i> Actif</span>
                            @else
                                <span class="badge bg-danger"><i class="bi bi-x-circle"></i> Inactif</span>
                            @endif
                        </td>
                        <td>{{ $user->created_at->format('d/m/Y') }}</td>
                        <td>
                            <a href="{{ route('admin.users.edit', $user) }}" class="btn btn-sm btn-outline-primary" title="Modifier" aria-label="Modifier">
                                <i class="bi bi-pencil"></i>
                            </a>
                            @if($user->id !== auth()->id())
                                <form action="{{ route('admin.users.toggle-status', $user) }}" method="POST" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-{{ $user->is_active ? 'warning' : 'success' }}" 
                                            data-confirm="{{ $user->is_active ? 'Désactiver ce compte ? La personne sera déconnectée, y compris sur l’application mobile.' : 'Réactiver ce compte ? La personne devra se reconnecter.' }}" data-confirm-ok="{{ $user->is_active ? 'Désactiver le compte' : 'Réactiver le compte' }}" data-confirm-cancel="Revenir" @if($user->is_active) data-confirm-danger @endif>
                                        <i class="bi bi-{{ $user->is_active ? 'pause-circle' : 'play-circle' }}"></i>
                                    </button>
                                </form>
                                <form action="{{ route('admin.users.destroy', $user) }}" method="POST" class="d-inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" 
                                            data-confirm="Supprimer ce compte ? La personne ne pourra plus se connecter." data-confirm-ok="Supprimer le compte" data-confirm-cancel="Garder" data-confirm-danger title="Supprimer" aria-label="Supprimer">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="6"><x-empty-state compact title="Aucun utilisateur" /></td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $users->links() }}
    </div>
</div>
@endsection
