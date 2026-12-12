@extends('layouts.app')

@section('title', 'Catégories de Dépenses')

@section('sidebar')
    @include('cashier.partials.sidebar')
@endsection

@section('content')
<div class="container-fluid">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-0">Catégories de Dépenses</h1>
            <p class="text-muted mb-0">Gérer les catégories pour organiser vos dépenses</p>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('cashier.expenses.index') }}" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i> Retour
            </a>
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addCategoryModal">
                <i class="bi bi-plus-lg me-1"></i> Nouvelle Catégorie
            </button>
        </div>
    </div>

    <!-- Liste des catégories -->
    <div class="row">
        @forelse($categories as $category)
            <div class="col-md-6 col-lg-4 mb-4">
                <div class="card shadow-sm h-100">
                    <div class="card-header d-flex justify-content-between align-items-center" 
                         style="background-color: {{ $category->color }}20; border-left: 4px solid {{ $category->color }}">
                        <div class="d-flex align-items-center">
                            <div class="rounded-circle p-2 me-2" style="background-color: {{ $category->color }}">
                                <i class="bi {{ $category->icon ?? 'bi-tag' }} text-white"></i>
                            </div>
                            <h6 class="mb-0">{{ $category->name }}</h6>
                        </div>
                        <div class="dropdown">
                            <button class="btn btn-sm btn-link text-muted" data-bs-toggle="dropdown" title="Plus d'actions" aria-label="Plus d'actions">
                                <i class="bi bi-three-dots-vertical"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li>
                                    <button class="dropdown-item" data-bs-toggle="modal" 
                                            data-bs-target="#editCategoryModal{{ $category->id }}">
                                        <i class="bi bi-pencil me-2"></i>Modifier
                                    </button>
                                </li>
                                @if($category->expenses_count == 0)
                                    <li>
                                        <form action="{{ route('cashier.expenses.categories.destroy', $category) }}" method="POST"
                                              data-confirm="Supprimer cette catégorie de dépenses ? Cette suppression est définitive." data-confirm-ok="Supprimer la catégorie" data-confirm-cancel="Garder" data-confirm-danger>
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="dropdown-item text-danger">
                                                <i class="bi bi-trash me-2"></i>Supprimer
                                            </button>
                                        </form>
                                    </li>
                                @endif
                            </ul>
                        </div>
                    </div>
                    <div class="card-body">
                        @if($category->description)
                            <p class="text-muted small mb-3">{{ $category->description }}</p>
                        @endif

                        <div class="mb-3">
                            <div class="d-flex justify-content-between small text-muted mb-1">
                                <span>Dépenses ce mois</span>
                                <span class="fw-bold">{{ number_format($category->month_total, 0, ',', ' ') }} F</span>
                            </div>
                            @if($category->monthly_budget)
                                <div class="progress" style="height: 8px">
                                    @php
                                        // Pourcentage réel : un budget dépassé affiche 150 %, pas 100 %.
                                        $percentage = (float) $category->month_total / (float) $category->monthly_budget * 100;
                                        $color = $percentage >= 100 ? 'danger' : ($percentage >= 80 ? 'warning' : 'success');
                                    @endphp
                                    <div class="progress-bar bg-{{ $color }}" 
                                         style="width: {{ min(100, $percentage) }}%"></div>
                                </div>
                                <small class="text-muted">
                                    Budget: {{ number_format($category->monthly_budget, 0, ',', ' ') }} F
                                    ({{ number_format($percentage, 0) }}% utilisé)
                                </small>
                            @endif
                        </div>

                        <div class="d-flex justify-content-between align-items-center">
                            <span class="badge bg-secondary">
                                <i class="bi bi-receipt me-1"></i>{{ $category->expenses_count }} dépenses
                            </span>
                            <div>
                                @if(!$category->is_active)
                                    <span class="badge bg-danger">Inactive</span>
                                @endif
                                @if($category->requires_approval)
                                    <span class="badge bg-warning text-dark">
                                        <i class="bi bi-lock me-1"></i>Approbation
                                    </span>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Modal édition -->
            <div class="modal fade" id="editCategoryModal{{ $category->id }}" tabindex="-1">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form action="{{ route('cashier.expenses.categories.update', $category) }}" method="POST">
                            @csrf
                            @method('PUT')
                            <div class="modal-header">
                                <h5 class="modal-title">Modifier: {{ $category->name }}</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                            </div>
                            <div class="modal-body">
                                <div class="mb-3">
                                    <label class="form-label">Nom <span class="text-danger">*</span></label>
                                    <input aria-label="Nom" type="text" name="name" class="form-control" 
                                           value="{{ $category->name }}" required>
                                </div>
                                <div class="row mb-3">
                                <div class="col-md-6">
                                        <label class="form-label">Icône</label>
                                        <select aria-label="Icône" name="icon" class="form-select">
                                            @foreach(['bi-tag', 'bi-house', 'bi-lightning', 'bi-car-front', 'bi-wrench', 'bi-telephone', 'bi-cart', 'bi-person-badge', 'bi-building', 'bi-file-earmark-text', 'bi-truck', 'bi-tools'] as $icon)
                                                <option value="{{ $icon }}" {{ $category->icon == $icon ? 'selected' : '' }}>
                                                    {{ $icon }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Couleur</label>
                                        <input aria-label="Couleur" type="color" name="color" class="form-control form-control-color w-100" 
                                               value="{{ $category->color }}">
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Description</label>
                                    <textarea aria-label="Description" name="description" class="form-control" rows="2">{{ $category->description }}</textarea>
                                </div>
                                <p class="small text-muted mb-2">
                                    <i class="bi bi-lock me-1"></i>
                                    {{ $category->requires_approval ? 'Approbation admin requise' : 'Sans approbation' }}
                                    · Budget : {{ $category->monthly_budget ? number_format($category->monthly_budget, 0, ',', ' ') . ' F' : 'aucun' }}
                                    <br>Réglés par l'administrateur.
                                </p>
                                <div class="form-check">
                                    {{-- Une case décochée n'est pas envoyée : ce champ envoie 0 à la place --}}
                                    <input type="hidden" name="is_active" value="0">
                                    <input type="checkbox" name="is_active" value="1" class="form-check-input"
                                           id="is_active_{{ $category->id }}"
                                           {{ $category->is_active ? 'checked' : '' }}>
                                    <label class="form-check-label" for="is_active_{{ $category->id }}">
                                        Catégorie active
                                    </label>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                                <button type="submit" class="btn btn-primary">Enregistrer</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        @empty
            <div class="col-12">
                <div class="card shadow-sm">
                    <div class="card-body text-center py-5">
                        <i class="bi bi-tags  text-muted mb-3"></i>
                        <h5 class="text-muted">Aucune catégorie</h5>
                        <p class="text-muted mb-3">Créez votre première catégorie de dépenses</p>
                        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addCategoryModal">
                            <i class="bi bi-plus-lg me-1"></i> Créer une catégorie
                        </button>
                    </div>
                </div>
            </div>
        @endforelse
    </div>
</div>

<!-- Modal ajout catégorie -->
<div class="modal fade" id="addCategoryModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="{{ route('cashier.expenses.categories.store') }}" method="POST">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">Nouvelle Catégorie</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Nom <span class="text-danger">*</span></label>
                        <input aria-label="Nom" type="text" name="name" class="form-control" 
                               placeholder="Ex: Loyer, Électricité, Transport..." required>
                    </div>
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label class="form-label">Icône</label>
                            <select aria-label="Icône" name="icon" class="form-select">
                                <option value="bi-tag">🏷️ Tag (défaut)</option>
                                <option value="bi-house">🏠 Maison (Loyer)</option>
                                <option value="bi-lightning">⚡ Électricité</option>
                                <option value="bi-car-front">🚗 Transport</option>
                                <option value="bi-wrench">🔧 Maintenance</option>
                                <option value="bi-telephone">📞 Téléphone</option>
                                <option value="bi-cart">🛒 Achats</option>
                                <option value="bi-person-badge">👔 Salaires</option>
                                <option value="bi-building">🏢 Location</option>
                                <option value="bi-file-earmark-text">📄 Factures</option>
                                <option value="bi-truck">🚚 Livraison</option>
                                <option value="bi-tools">🛠️ Outils</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Couleur</label>
                            <input aria-label="Couleur" type="color" name="color" class="form-control form-control-color w-100" value="#6c757d">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Description</label>
                        <textarea aria-label="Description" name="description" class="form-control" rows="2" 
                                  placeholder="Description de cette catégorie..."></textarea>
                    </div>
                    <p class="small text-muted mb-0">
                        <i class="bi bi-info-circle me-1"></i>
                        Les dépenses d'une nouvelle catégorie devront être approuvées par l'administrateur,
                        qui peut ensuite lever l'approbation et fixer un budget.
                    </p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-primary">Créer la catégorie</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
