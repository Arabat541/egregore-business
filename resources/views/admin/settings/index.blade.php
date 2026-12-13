@extends('layouts.app')

@section('title', 'Paramètres')

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@section('content')
<div class="container-fluid">

    <!-- En-tête -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0"><i class="bi bi-gear"></i> Paramètres</h1>
        @if($shops->count() > 0)
        <div class="d-flex align-items-center gap-2">
            <select id="shop_selector" class="form-select form-select-sm" style="min-width: 220px;" onchange="changeShop(this.value)">
                <option value="">Paramètres Globaux</option>
                @foreach($shops as $shop)
                    <option value="{{ $shop->id }}" {{ $selectedShopId == $shop->id ? 'selected' : '' }}>
                        {{ $shop->name }} ({{ $shop->code }})
                    </option>
                @endforeach
            </select>
            @if($selectedShopId)
                <span class="badge bg-info fs-6"><i class="bi bi-shop me-1"></i>{{ $shops->find($selectedShopId)->name ?? '' }}</span>
                <form action="{{ route('admin.settings.reset-to-global', $selectedShopId) }}" method="POST" class="d-inline"
                      data-confirm="Revenir aux réglages généraux pour cette boutique ? Ses réglages propres seront effacés." data-confirm-ok="Réinitialiser" data-confirm-cancel="Revenir" data-confirm-danger>
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-warning btn-sm" title="Réinitialiser" aria-label="Réinitialiser">
                        <i class="bi bi-arrow-counterclockwise"></i>
                    </button>
                </form>
            @else
                <span class="badge bg-secondary"><i class="bi bi-globe me-1"></i>Global</span>
            @endif
        </div>
        @endif
    </div>

    <div class="row">
        <!-- Colonne principale avec onglets -->
        <div class="col-lg-8">
            <form action="{{ route('admin.settings.update') }}" method="POST" id="settingsForm">
                @csrf
                @method('PUT')
                <input type="hidden" name="shop_id" value="{{ $selectedShopId }}">

                <!-- Navigation par onglets -->
                <ul class="nav nav-pills mb-4" id="settingsTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="tab-entreprise" data-bs-toggle="pill" data-bs-target="#pane-entreprise" type="button" role="tab">
                            <i class="bi bi-building me-1"></i>Entreprise
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="tab-reparations" data-bs-toggle="pill" data-bs-target="#pane-reparations" type="button" role="tab">
                            <i class="bi bi-tools me-1"></i>Réparations
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="tab-ventes" data-bs-toggle="pill" data-bs-target="#pane-ventes" type="button" role="tab">
                            <i class="bi bi-cart-check me-1"></i>Ventes & SAV
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="tab-impression" data-bs-toggle="pill" data-bs-target="#pane-impression" type="button" role="tab">
                            <i class="bi bi-printer me-1"></i>Impression
                        </button>
                    </li>
                </ul>

                <!-- Contenu des onglets -->
                <div class="tab-content" id="settingsTabContent">

                    <!-- ═══════ ENTREPRISE ═══════ -->
                    <div class="tab-pane fade show active" id="pane-entreprise" role="tabpanel">
                        <div class="card border-0 shadow-sm">
                            <div class="card-body">
                                <h5 class="card-title mb-1"><i class="bi bi-building me-2 text-primary"></i>Informations entreprise</h5>
                                <p class="text-muted small mb-3">Utilisées sur les tickets de réparation, les relevés PDF des rapports et la boutique en ligne. Le reçu de vente utilise la fiche de la boutique (Boutiques, puis Modifier) : nom, téléphone et adresse.</p>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="company_name" class="form-label fw-semibold">Nom</label>
                                        <input type="text" class="form-control" id="company_name" name="company_name"
                                               value="{{ $settings['company_name'] ?? '' }}" placeholder="EGREGORE BUSINESS">
                                    </div>
                                    <div class="col-md-6">
                                        <label for="company_phone" class="form-label fw-semibold">Téléphone</label>
                                        <div class="input-group">
                                            <span class="input-group-text"><i class="bi bi-telephone"></i></span>
                                            <input type="text" class="form-control" id="company_phone" name="company_phone"
                                                   value="{{ $settings['company_phone'] ?? '' }}" placeholder="+225 XX XX XX XX">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="company_email" class="form-label fw-semibold">Email</label>
                                        <div class="input-group">
                                            <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                                            <input type="email" class="form-control" id="company_email" name="company_email"
                                                   value="{{ $settings['company_email'] ?? '' }}" placeholder="contact@entreprise.com">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="company_whatsapp" class="form-label fw-semibold">WhatsApp</label>
                                        <div class="input-group">
                                            <span class="input-group-text"><i class="bi bi-whatsapp text-success"></i></span>
                                            <input type="text" class="form-control" id="company_whatsapp" name="company_whatsapp"
                                                   value="{{ $settings['company_whatsapp'] ?? '' }}" placeholder="+225 XX XX XX XX">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="company_facebook" class="form-label fw-semibold">Page Facebook</label>
                                        <div class="input-group">
                                            <span class="input-group-text"><i class="bi bi-facebook text-primary"></i></span>
                                            <input type="text" class="form-control" id="company_facebook" name="company_facebook"
                                                   value="{{ $settings['company_facebook'] ?? '' }}" placeholder="https://facebook.com/votrepage">
                                        </div>
                                    </div>
                                    <div class="col-12">
                                        <label for="company_address" class="form-label fw-semibold">Adresse</label>
                                        <textarea class="form-control" id="company_address" name="company_address" rows="2" placeholder="Adresse complète">{{ $settings['company_address'] ?? '' }}</textarea>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="company_siret" class="form-label fw-semibold">SIRET / RCCM</label>
                                        <input type="text" class="form-control" id="company_siret" name="company_siret"
                                               value="{{ $settings['company_siret'] ?? '' }}">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ═══════ RÉPARATIONS ═══════ -->
                    <div class="tab-pane fade" id="pane-reparations" role="tabpanel">
                        <div class="card border-0 shadow-sm mb-3">
                            <div class="card-body">
                                <h5 class="card-title mb-3"><i class="bi bi-tools me-2 text-primary"></i>Réparations</h5>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="repair_warranty_days" class="form-label fw-semibold">Garantie réparation (jours)</label>
                                        <div class="input-group">
                                            <input type="number" class="form-control" id="repair_warranty_days" name="repair_warranty_days"
                                                   value="{{ $settings['repair_warranty_days'] ?? '30' }}">
                                            <span class="input-group-text">jours</span>
                                        </div>
                                        <small class="text-muted">Durée de garantie après livraison</small>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="card border-0 shadow-sm" style="border-left: 4px solid var(--bs-indigo) !important;">
                            <div class="card-body">
                                <h5 class="card-title mb-1"><i class="bi bi-percent me-2" style="color: var(--bs-indigo);"></i>Partage main d'oeuvre — par boutique</h5>
                                <p class="text-muted small mb-3">Définissez la part du technicien pour chaque boutique. Laissez vide pour utiliser la valeur par défaut.</p>

                                <div class="table-responsive"><table class="table table-bordered table-sm align-middle mb-3">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Boutique</th>
                                            <th class="text-center" style="width:160px">Part technicien (%)</th>
                                            <th class="text-center" style="width:110px">Part boutique (%)</th>
                                            <th class="text-center" style="width:90px">Statut</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {{-- Ligne valeur par défaut (globale) --}}
                                        <tr class="table-secondary">
                                            <td><strong><i class="bi bi-globe me-1"></i>Valeur par défaut</strong> <small class="text-muted">(appliquée si aucune boutique n'est définie)</small></td>
                                            <td>
                                                <div class="input-group input-group-sm">
                                                    <input type="number" class="form-control text-center fw-bold labor-input"
                                                           name="global_share" form="laborSharesForm"
                                                           value="{{ $globalLaborShare }}"
                                                           min="0" max="100" data-target="global-shop-pct">
                                                    <span class="input-group-text">%</span>
                                                </div>
                                            </td>
                                            <td class="text-center fw-bold text-success" id="global-shop-pct">{{ 100 - $globalLaborShare }}%</td>
                                            <td class="text-center"><span class="badge bg-secondary">Global</span></td>
                                        </tr>
                                        {{-- Une ligne par boutique --}}
                                        @foreach($shopLaborShares as $shopId => $data)
                                        <tr>
                                            <td><i class="bi bi-shop me-1 text-muted"></i>{{ $data['shop']->name }}</td>
                                            <td>
                                                <div class="input-group input-group-sm">
                                                    <input type="number" class="form-control text-center labor-input"
                                                           name="shop_shares[{{ $shopId }}]" form="laborSharesForm"
                                                           value="{{ $data['is_custom'] ? $data['percent'] : '' }}"
                                                           placeholder="{{ $globalLaborShare }}"
                                                           min="0" max="100"
                                                           data-target="shop-pct-{{ $shopId }}">
                                                    <span class="input-group-text">%</span>
                                                </div>
                                            </td>
                                            <td class="text-center text-success fw-semibold" id="shop-pct-{{ $shopId }}">
                                                {{ 100 - $data['effective'] }}%
                                            </td>
                                            <td class="text-center">
                                                @if($data['is_custom'])
                                                    <span class="badge bg-primary">Personnalisé</span>
                                                @else
                                                    <span class="badge bg-light text-muted border">Défaut</span>
                                                @endif
                                            </td>
                                        </tr>
                                        @endforeach
                                    </tbody>
                                </table></div>

                                <div class="d-flex justify-content-between align-items-center">
                                    <small class="text-muted">
                                        <i class="bi bi-info-circle me-1"></i>
                                        Pièces = 100% boutique. Calculé sur les réparations <strong>livrées</strong> uniquement. SAV = charge du technicien.
                                    </small>
                                    <button type="submit" form="laborSharesForm" class="btn btn-primary btn-sm">
                                        <i class="bi bi-check-lg me-1"></i>Enregistrer les parts
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ═══════ VENTES & SAV ═══════ -->
                    <div class="tab-pane fade" id="pane-ventes" role="tabpanel">
                        <div class="card border-0 shadow-sm">
                            <div class="card-body">
                                <h5 class="card-title mb-3"><i class="bi bi-cart-check me-2 text-primary"></i>Ventes & S.A.V</h5>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="sale_warranty_days" class="form-label fw-semibold">Garantie vente (jours)</label>
                                        <div class="input-group">
                                            <input type="number" class="form-control" id="sale_warranty_days" name="sale_warranty_days"
                                                   value="{{ $settings['sale_warranty_days'] ?? '7' }}">
                                            <span class="input-group-text">jours</span>
                                        </div>
                                        <small class="text-muted">Durée pour retour/échange après une vente</small>
                                    </div>
                                </div>
                                <div class="alert alert-info mt-3 mb-0 d-flex align-items-center">
                                    <i class="bi bi-info-circle-fill me-2 fs-5"></i>
                                    <span>Après ce délai de garantie, aucun ticket S.A.V (retour, échange, remboursement) ne pourra être créé.</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ═══════ IMPRESSION ═══════ -->
                    <div class="tab-pane fade" id="pane-impression" role="tabpanel">
                        <div class="card border-0 shadow-sm">
                            <div class="card-body">
                                <h5 class="card-title mb-3"><i class="bi bi-printer me-2 text-primary"></i>Impression</h5>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <div class="border rounded p-3">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" id="print_logo" name="print_logo" value="1"
                                                       {{ ($settings['print_logo'] ?? '1') == '1' ? 'checked' : '' }}>
                                                <label class="form-check-label fw-semibold" for="print_logo">Logo sur tickets</label>
                                            </div>
                                            <small class="text-muted">Afficher le logo en haut du ticket</small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>

                <!-- Bouton enregistrer (fixe en bas) -->
                <div class="d-flex justify-content-end mt-4 mb-4">
                    <button type="submit" class="btn btn-primary btn-lg px-5 shadow-sm">
                        <i class="bi bi-check-lg me-1"></i>Enregistrer
                    </button>
                </div>
            </form>

            {{-- Form dédié parts techniciens (hors du settingsForm principal, inputs liés via form="laborSharesForm") --}}
            <form id="laborSharesForm" action="{{ route('admin.settings.labor-shares') }}" method="POST" style="display:none">
                @csrf
            </form>
        </div>

        <!-- Colonne latérale -->
        <div class="col-lg-4">
            <!-- Modes de paiement -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white d-flex justify-content-between align-items-center border-bottom">
                    <h6 class="mb-0"><i class="bi bi-credit-card me-2 text-primary"></i>Modes de paiement</h6>
                    <button type="button" class="btn btn-sm btn-primary rounded-circle" data-bs-toggle="modal" data-bs-target="#paymentMethodModal" style="width:30px;height:30px;padding:0;" title="Ajouter" aria-label="Ajouter">
                        <i class="bi bi-plus"></i>
                    </button>
                </div>
                <div class="card-body p-0">
                    <ul class="list-group list-group-flush">
                        @forelse($paymentMethods as $method)
                            <li class="list-group-item d-flex justify-content-between align-items-center py-2">
                                <div>
                                    <i class="bi bi-{{ $method->icon ?? 'credit-card' }} me-2 text-muted"></i>
                                    <span class="fw-medium">{{ $method->name }}</span>
                                    <small class="text-muted ms-1">{{ ['cash' => 'espèces', 'mobile_money' => 'mobile money', 'card' => 'carte', 'bank' => 'virement'][$method->type] ?? $method->type }}</small>
                                </div>
                                <div class="d-flex align-items-center gap-1">
                                    @if($method->is_active)
                                        <span class="badge bg-success rounded-pill">Actif</span>
                                    @else
                                        <span class="badge bg-secondary rounded-pill">Inactif</span>
                                    @endif
                                    @unless($method->code === 'cash' && $method->is_active)
                                    <form action="{{ route('admin.payment-methods.toggle', $method) }}" method="POST" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-{{ $method->is_active ? 'warning' : 'success' }} border-0"
                                                title="{{ $method->is_active ? 'Désactiver' : 'Activer' }}" aria-label="{{ $method->is_active ? 'Désactiver' : 'Activer' }}">
                                            <i class="bi bi-{{ $method->is_active ? 'pause-circle' : 'play-circle' }}"></i>
                                        </button>
                                    </form>
                                    @endunless
                                </div>
                            </li>
                        @empty
                            <li class="list-group-item text-muted text-center py-3">Aucun mode configuré</li>
                        @endforelse
                    </ul>
                </div>
            </div>

            <!-- Logo (utilisé automatiquement depuis images/logo.png) -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom">
                    <h6 class="mb-0"><i class="bi bi-image me-2 text-primary"></i>Logo</h6>
                </div>
                <div class="card-body text-center">
                    <img src="{{ asset('images/logo.png') }}" alt="Logo" class="img-fluid mb-2 rounded" style="max-height: 80px;">
                    <p class="text-muted small mb-0">Logo utilisé automatiquement sur les reçus et la boutique en ligne.</p>
                </div>
            </div>

            <!-- Sauvegarde -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom">
                    <h6 class="mb-0"><i class="bi bi-database me-2 text-primary"></i>Sauvegarde</h6>
                </div>
                <div class="card-body">
                    <form action="{{ route('admin.settings.backup') }}" method="POST">
                        @csrf
                        <button type="submit" class="btn btn-warning w-100">
                            <i class="bi bi-download me-1"></i>Créer sauvegarde
                        </button>
                    </form>
                </div>
            </div>

            <!-- Système -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white border-bottom">
                    <h6 class="mb-0"><i class="bi bi-info-circle me-2 text-primary"></i>Système</h6>
                </div>
                <div class="card-body py-2">
                    <div class="table-responsive"><table class="table table-sm table-borderless mb-0">
                        <tr><td class="text-muted">PHP</td><td class="text-end fw-medium">{{ phpversion() }}</td></tr>
                        <tr><td class="text-muted">Laravel</td><td class="text-end fw-medium">{{ app()->version() }}</td></tr>
                    </table></div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal ajout mode de paiement -->
<div class="modal fade" id="paymentMethodModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="{{ route('admin.payment-methods.store') }}" method="POST">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">Ajouter mode de paiement</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="pm_name" class="form-label">Nom</label>
                        <input type="text" class="form-control" id="pm_name" name="name" required>
                    </div>
                    <div class="mb-3">
                        <label for="pm_code" class="form-label">Code</label>
                        <input type="text" class="form-control" id="pm_code" name="code" required>
                    </div>
                    <div class="mb-3">
                        <label for="pm_type" class="form-label">Type</label>
                        <select class="form-select" id="pm_type" name="type" required>
                            <option value="">-- Choisir --</option>
                            @foreach(\App\Http\Controllers\Admin\SettingController::PAYMENT_TYPES as $value => $label)
                                <option value="{{ $value }}" @selected(old('type') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <small class="text-muted">Seules les espèces comptent dans le solde du tiroir-caisse.</small>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="pm_active" name="is_active" value="1" checked>
                        <label class="form-check-label" for="pm_active">Actif</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-primary">Ajouter</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
function changeShop(shopId) {
    const url = new URL(window.location.href);
    if (shopId) {
        url.searchParams.set('shop_id', shopId);
    } else {
        url.searchParams.delete('shop_id');
    }
    window.location.href = url.toString();
}

// Persist active tab
document.addEventListener('DOMContentLoaded', function() {
    const hash = window.location.hash;
    if (hash) {
        const tab = document.querySelector('[data-bs-target="' + hash + '"]');
        if (tab) new bootstrap.Tab(tab).show();
    }
    document.querySelectorAll('#settingsTabs button').forEach(btn => {
        btn.addEventListener('shown.bs.tab', function(e) {
            history.replaceState(null, null, e.target.dataset.bsTarget);
        });
    });
});

// Mise à jour temps réel colonne "Part boutique" dans le tableau des parts techniciens
document.querySelectorAll('.labor-input').forEach(input => {
    const targetId = input.dataset.target;
    const updateShop = () => {
        const val = input.value !== '' ? parseInt(input.value, 10) : parseInt(input.placeholder || 50, 10);
        const shopPct = isNaN(val) ? '—' : (100 - Math.max(0, Math.min(100, val))) + '%';
        const el = document.getElementById(targetId);
        if (el) el.textContent = shopPct;
    };
    input.addEventListener('input', updateShop);
});
</script>
@endpush
