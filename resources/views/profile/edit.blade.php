@extends('layouts.app')

@section('title', 'Mon Profil')

@section('sidebar')
    @if(auth()->user()->hasRole('admin'))
        @include('admin.partials.sidebar')
    @elseif(auth()->user()->hasRole('caissiere'))
        @include('cashier.partials.sidebar')
    @elseif(auth()->user()->hasRole('technicien'))
        @include('technician.partials.sidebar')
    @endif
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-person-circle"></i> Mon Profil</h1>
</div>

<div class="row">
    <div class="col-md-6">
        <!-- Informations personnelles -->
        <div class="card mb-4">
            <div class="card-header">
                <i class="bi bi-person"></i> Informations personnelles
            </div>
            <div class="card-body">
                <form action="{{ route('profile.update') }}" method="POST">
                    @csrf
                    @method('PUT')

                    <div class="mb-3">
                        <label class="form-label">Nom complet <span class="text-danger">*</span></label>
                        <input aria-label="Nom complet" type="text" class="form-control @error('name') is-invalid @enderror" 
                               name="name" value="{{ old('name', $user->name) }}" required>
                        @error('name')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Email <span class="text-danger">*</span></label>
                        <input aria-label="Email" type="email" class="form-control @error('email') is-invalid @enderror" 
                               name="email" value="{{ old('email', $user->email) }}" required>
                        @error('email')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Téléphone</label>
                        <input aria-label="Téléphone" type="tel" class="form-control @error('phone') is-invalid @enderror" 
                               name="phone" value="{{ old('phone', $user->phone) }}">
                        @error('phone')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Rôle</label>
                        <input aria-label="Rôle" type="text" class="form-control" value="{{ $user->roles->pluck('name')->join(', ') }}" disabled>
                        <small class="text-muted">Le rôle ne peut être modifié que par un administrateur.</small>
                    </div>

                    <div class="d-flex justify-content-end">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg"></i> Enregistrer
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <!-- Changer le mot de passe -->
        <div class="card mb-4">
            <div class="card-header">
                <i class="bi bi-lock"></i> Changer le mot de passe
            </div>
            <div class="card-body">
                <form action="{{ route('profile.password') }}" method="POST">
                    @csrf
                    @method('PUT')

                    <div class="mb-3">
                        <label class="form-label">Mot de passe actuel <span class="text-danger">*</span></label>
                        <input aria-label="Mot de passe actuel" type="password" class="form-control @error('current_password') is-invalid @enderror" 
                               name="current_password" required>
                        @error('current_password')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Nouveau mot de passe <span class="text-danger">*</span></label>
                        <input aria-label="Nouveau mot de passe" type="password" class="form-control @error('password') is-invalid @enderror" 
                               name="password" required>
                        @error('password')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <small class="text-muted">Minimum 8 caractères</small>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Confirmer le nouveau mot de passe <span class="text-danger">*</span></label>
                        <input aria-label="Confirmer le nouveau mot de passe" type="password" class="form-control" name="password_confirmation" required>
                    </div>

                    <div class="d-flex justify-content-end">
                        <button type="submit" class="btn btn-warning">
                            <i class="bi bi-key"></i> Changer le mot de passe
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Double authentification Google Authenticator -->
        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-shield-lock"></i> Double authentification (Google Authenticator)</span>
                @if($user->two_factor_enabled)
                    <span class="badge bg-success"><i class="bi bi-check-circle"></i> Activée</span>
                @else
                    <span class="badge bg-secondary">Désactivée</span>
                @endif
            </div>
            <div class="card-body">
                @if($user->two_factor_enabled)
                    <p class="text-muted small mb-3">
                        <i class="bi bi-check-circle-fill text-success me-1"></i>
                        Votre compte est protégé par Google Authenticator. Un code TOTP est requis à chaque connexion.
                    </p>
                    {{-- Désactivation avec confirmation du mot de passe --}}
                    <button class="btn btn-sm btn-outline-danger" data-bs-toggle="collapse" data-bs-target="#disable2fa">
                        <i class="bi bi-shield-x"></i> Désactiver la 2FA
                    </button>
                    <div class="collapse mt-3" id="disable2fa">
                        <div class="card card-body bg-light border-danger border-opacity-25">
                            <p class="small text-danger mb-2"><i class="bi bi-exclamation-triangle me-1"></i>Confirmez votre mot de passe pour désactiver.</p>
                            <form action="{{ route('profile.2fa.disable') }}" method="POST" class="d-flex gap-2">
                                @csrf
                                <input type="password" name="password" class="form-control form-control-sm @error('password') is-invalid @enderror"
                                       placeholder="Mot de passe actuel" required>
                                @error('password')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <button type="submit" class="btn btn-sm btn-danger text-nowrap">Confirmer</button>
                            </form>
                        </div>
                    </div>
                @else
                    <p class="text-muted small mb-3">
                        Protégez votre compte avec l'application <strong>Google Authenticator</strong>.
                        À chaque connexion, un code à 6 chiffres sera demandé depuis votre téléphone.
                    </p>
                    <a href="{{ route('profile.2fa.setup') }}" class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-shield-check"></i> Configurer Google Authenticator
                    </a>
                @endif
            </div>
        </div>

        <!-- Informations du compte -->
        <div class="card">
            <div class="card-header">
                <i class="bi bi-info-circle"></i> Informations du compte
            </div>
            <div class="card-body">
                <div class="table-responsive"><table class="table table-sm mb-0">
                    <tr>
                        <td class="text-muted">Compte créé le</td>
                        <td>{{ $user->created_at->format('d/m/Y à H:i') }}</td>
                    </tr>
                    <tr>
                        <td class="text-muted">Dernière connexion</td>
                        <td>{{ $user->last_login_at ? $user->last_login_at->format('d/m/Y à H:i') : 'Jamais' }}</td>
                    </tr>
                    <tr>
                        <td class="text-muted">Statut</td>
                        <td>
                            @if($user->is_active)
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
</div>
@endsection
