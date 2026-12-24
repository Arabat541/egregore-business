@extends('layouts.app')

@section('title', 'Gestion des Caisses')

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-0">
                <i class="bi bi-cash-stack me-2"></i>Gestion des Caisses
            </h1>
            <p class="text-muted mb-0">Superviser et gérer les caisses des caissières</p>
        </div>
        <div class="btn-group">
            <a href="{{ route('admin.cash-registers.export', request()->query()) }}" class="btn btn-success">
                <i class="bi bi-download me-1"></i>CSV
            </a>
            <a href="{{ route('admin.cash-registers.export-pdf', request()->query()) }}" class="btn btn-danger" target="_blank">
                <i class="bi bi-file-earmark-pdf me-1"></i>PDF
            </a>
        </div>
    </div>

    <!-- Filtres -->
    <div class="card mb-4">
        <div class="card-body">
            <form data-mobile-filters method="GET" class="row g-3 align-items-end">
                @if(isset($shops) && $shops->count() > 0)
                <div class="col-md-2">
                    <label class="form-label">Boutique</label>
                    <select aria-label="Boutique" name="shop_id" class="form-select">
                        <option value="">Toutes</option>
                        @foreach($shops as $shop)
                            <option value="{{ $shop->id }}" {{ request('shop_id') == $shop->id ? 'selected' : '' }}>
                                {{ $shop->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                @endif
                <div class="col-md-2">
                    <label class="form-label">Caissière</label>
                    <select aria-label="Caissière" name="user_id" class="form-select">
                        <option value="">Toutes</option>
                        @foreach($cashiers as $cashier)
                            <option value="{{ $cashier->id }}" {{ request('user_id') == $cashier->id ? 'selected' : '' }}>
                                {{ $cashier->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Statut</label>
                    <select aria-label="Statut" name="status" class="form-select">
                        <option value="">Tous</option>
                        <option value="open" {{ request('status') === 'open' ? 'selected' : '' }}>Ouvertes</option>
                        <option value="closed" {{ request('status') === 'closed' ? 'selected' : '' }}>Fermées</option>
                    </select>
                    <div class="form-check mt-1">
                        <input class="form-check-input" type="checkbox" name="with_gap" value="1" id="with_gap" {{ request()->boolean('with_gap') ? 'checked' : '' }}>
                        <label class="form-check-label small" for="with_gap">Avec écart seulement</label>
                    </div>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Période</label>
                    <select aria-label="Période" name="period" class="form-select" onchange="this.form.date_from.value=''; this.form.date_to.value=''; this.form.submit();">
                        <option value="">Personnalisée</option>
                        <option value="today" {{ request('period') === 'today' ? 'selected' : '' }}>Aujourd'hui</option>
                        <option value="week" {{ request('period') === 'week' ? 'selected' : '' }}>Cette semaine</option>
                        <option value="month" {{ request('period') === 'month' ? 'selected' : '' }}>Ce mois</option>
                        <option value="last_month" {{ request('period') === 'last_month' ? 'selected' : '' }}>Mois dernier</option>
                        <option value="year" {{ request('period') === 'year' ? 'selected' : '' }}>Cette année</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Date début</label>
                    <input aria-label="Date début" type="date" name="date_from" class="form-control" value="{{ request('date_from') }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Date fin</label>
                    <input aria-label="Date fin" type="date" name="date_to" class="form-control" value="{{ request('date_to') }}">
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-funnel me-1"></i>Filtrer
                    </button>
                    <a href="{{ route('admin.cash-registers.index') }}" class="btn btn-outline-secondary">
                        <i class="bi bi-x-circle me-1"></i>Reset
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Totaux du périmètre filtré (période + boutique + caissière) -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card border-0 bg-success text-white h-100">
                <div class="card-body">
                    <h6 class="text-uppercase opacity-75">Total entrées</h6>
                    <h3 class="mb-0">{{ number_format($stats['total_income'], 0, ',', ' ') }} F</h3>
                    <small class="opacity-75">
                        Espèces : {{ number_format($stats['cash_income'], 0, ',', ' ') }} F
                        @if($stats['mobile_money_income'] > 0)
                            · MM : {{ number_format($stats['mobile_money_income'], 0, ',', ' ') }} F
                        @endif
                        @if($stats['card_income'] > 0)
                            · Carte : {{ number_format($stats['card_income'], 0, ',', ' ') }} F
                        @endif
                    </small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 bg-danger text-white h-100">
                <div class="card-body">
                    <h6 class="text-uppercase opacity-75">Total sorties</h6>
                    <h3 class="mb-0">{{ number_format($stats['total_expense'], 0, ',', ' ') }} F</h3>
                    <small class="opacity-75">Net : {{ number_format($stats['net'], 0, ',', ' ') }} F</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 bg-warning h-100">
                <div class="card-body">
                    <h6 class="text-uppercase opacity-75">Écarts de clôture</h6>
                    <h3 class="mb-0">{{ number_format($stats['total_difference'], 0, ',', ' ') }} F</h3>
                    <small class="opacity-75">{{ $stats['closed_count'] }} caisse(s) fermée(s)</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 bg-info text-white h-100">
                <div class="card-body">
                    <h6 class="text-uppercase opacity-75">Caisses sur la période</h6>
                    <h3 class="mb-0">{{ $stats['registers_count'] }}</h3>
                    <small class="opacity-75">dont {{ $stats['open_count'] }} ouverte(s)</small>
                </div>
            </div>
        </div>
    </div>

    <!-- Répartition par boutique -->
    @if(!request('shop_id') && $byShop->count() > 1)
    <div class="card mb-4">
        <div class="card-header bg-white">
            <h6 class="mb-0"><i class="bi bi-shop me-2"></i>Montants par boutique (période filtrée)</h6>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Boutique</th>
                            <th class="text-end">Caisses</th>
                            <th class="text-end">Entrées</th>
                            <th class="text-end">Sorties</th>
                            <th class="text-end">Net</th>
                            <th class="text-end">Écarts de clôture</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($byShop as $row)
                        <tr>
                            <td>
                                @if($row->shop_id)
                                    <a href="{{ route('admin.cash-registers.index', array_merge(request()->query(), ['shop_id' => $row->shop_id])) }}">
                                        {{ $row->shop_name }}
                                    </a>
                                @else
                                    {{ $row->shop_name }}
                                @endif
                            </td>
                            <td class="text-end">{{ $row->registers_count }}</td>
                            <td class="text-end text-success">{{ number_format($row->total_income, 0, ',', ' ') }} F</td>
                            <td class="text-end text-danger">{{ number_format($row->total_expense, 0, ',', ' ') }} F</td>
                            <td class="text-end fw-bold">{{ number_format($row->total_income - $row->total_expense, 0, ',', ' ') }} F</td>
                            @php $diff = (float) ($differencesByShop[$row->shop_id] ?? 0); @endphp
                            <td class="text-end {{ $diff < 0 ? 'text-danger' : ($diff > 0 ? 'text-success' : '') }}">
                                {{ $diff > 0 ? '+' : '' }}{{ number_format($diff, 0, ',', ' ') }} F
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="table-light fw-bold">
                        <tr>
                            <td>Total</td>
                            <td class="text-end">{{ $stats['registers_count'] }}</td>
                            <td class="text-end text-success">{{ number_format($stats['total_income'], 0, ',', ' ') }} F</td>
                            <td class="text-end text-danger">{{ number_format($stats['total_expense'], 0, ',', ' ') }} F</td>
                            <td class="text-end">{{ number_format($stats['net'], 0, ',', ' ') }} F</td>
                            <td class="text-end">{{ number_format($stats['total_difference'], 0, ',', ' ') }} F</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
    @endif

    <!-- Liste des caisses -->
    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Date</th>
                            @if(isset($shops) && $shops->count() > 1)
                                <th>Boutique</th>
                            @endif
                            <th>Caissière</th>
                            <th>Ouverture</th>
                            <th>Fermeture</th>
                            <th class="text-end">Solde ouverture</th>
                            <th class="text-end">Solde attendu</th>
                            <th class="text-end">Solde fermeture</th>
                            <th class="text-end">Écart</th>
                            <th>Statut</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($cashRegisters as $cr)
                        <tr class="{{ $cr->status === 'open' ? 'table-success' : '' }}">
                            <td>
                                <strong>{{ $cr->date->format('d/m/Y') }}</strong>
                                @if($cr->date->isToday())
                                    <span class="badge bg-primary ms-1">Aujourd'hui</span>
                                @endif
                            </td>
                            @if(isset($shops) && $shops->count() > 1)
                                <td>{{ $cr->shop?->name ?? '—' }}</td>
                            @endif
                            <td>
                                <div class="d-flex align-items-center">
                                    <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center me-2" 
                                         style="width: 30px; height: 30px; font-size: 0.8rem;">
                                        {{ strtoupper(substr($cr->user?->name ?? 'N', 0, 1)) }}
                                    </div>
                                    {{ $cr->user?->name ?? 'N/A' }}
                                </div>
                            </td>
                            <td>
                                @if($cr->opened_at)
                                    <i class="bi bi-clock text-success me-1"></i>
                                    {{ $cr->opened_at->format('H:i') }}
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td>
                                @if($cr->closed_at)
                                    <i class="bi bi-clock text-danger me-1"></i>
                                    {{ $cr->closed_at->format('H:i') }}
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td class="text-end">
                                {{ number_format($cr->opening_balance, 0, ',', ' ') }} F
                            </td>
                            <td class="text-end">
                                @if($cr->expected_balance !== null)
                                    {{ number_format($cr->expected_balance, 0, ',', ' ') }} F
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td class="text-end">
                                @if($cr->closing_balance !== null)
                                    {{ number_format($cr->closing_balance, 0, ',', ' ') }} F
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td class="text-end">
                                @if($cr->difference !== null)
                                    @if($cr->difference > 0)
                                        <span class="text-success">+{{ number_format($cr->difference, 0, ',', ' ') }} F</span>
                                    @elseif($cr->difference < 0)
                                        <span class="text-danger">{{ number_format($cr->difference, 0, ',', ' ') }} F</span>
                                    @else
                                        <span class="text-success">0 F</span>
                                    @endif
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td>
                                @if($cr->status === 'open')
                                    <span class="badge bg-success">
                                        <i class="bi bi-unlock me-1"></i>Ouverte
                                    </span>
                                @else
                                    <span class="badge bg-secondary">
                                        <i class="bi bi-lock me-1"></i>Fermée
                                    </span>
                                @endif
                            </td>
                            <td class="text-end">
                                <div class="btn-group">
                                    <a href="{{ route('admin.cash-registers.show', $cr) }}" 
                                       class="btn btn-outline-info btn-sm" title="Voir détails">
                                        <i class="bi bi-eye"></i>
                                    </a>

                                    @if($cr->status === 'closed' && $cr->date->isToday())
                                        <button type="button" class="btn btn-outline-warning btn-sm" 
                                                data-bs-toggle="modal" data-bs-target="#reopenModal{{ $cr->id }}"
                                                title="Réouvrir">
                                            <i class="bi bi-unlock"></i>
                                        </button>
                                    @elseif($cr->status === 'open')
                                        <button type="button" class="btn btn-outline-danger btn-sm"
                                                data-bs-toggle="modal" data-bs-target="#forceCloseModal{{ $cr->id }}"
                                                title="Forcer fermeture">
                                            <i class="bi bi-lock"></i>
                                        </button>
                                    @endif

                                    @if($cr->transactions->count() === 0)
                                        <button type="submit" form="delete-register-{{ $cr->id }}" class="btn btn-outline-danger btn-sm" title="Supprimer" aria-label="Supprimer">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    @endif
                                </div>
                                @if($cr->transactions->count() === 0)
                                    <form id="delete-register-{{ $cr->id }}" action="{{ route('admin.cash-registers.destroy', $cr) }}" method="POST" class="d-none"
                                          data-confirm="Supprimer cette caisse ? Elle ne contient aucune opération." data-confirm-ok="Supprimer la caisse" data-confirm-cancel="Garder" data-confirm-danger>
                                        @csrf
                                        @method('DELETE')
                                    </form>
                                @endif

                                <!-- Modal Réouvrir -->
                                <div class="modal fade" id="reopenModal{{ $cr->id }}" tabindex="-1">
                                    <div class="modal-dialog">
                                        <div class="modal-content">
                                            <form action="{{ route('admin.cash-registers.reopen', $cr) }}" method="POST">
                                                @csrf
                                                <div class="modal-header">
                                                    <h5 class="modal-title">Réouvrir la caisse</h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                                                </div>
                                                <div class="modal-body text-start">
                                                    <div class="alert alert-warning">
                                                        <i class="bi bi-exclamation-triangle me-2"></i>
                                                        <strong>Attention !</strong> Réouvrir une caisse permet à la caissière de continuer à enregistrer des transactions.
                                                    </div>
                                                    <p><strong>Caissière :</strong> {{ $cr->user?->name }}</p>
                                                    <p><strong>Date :</strong> {{ $cr->date->format('d/m/Y') }}</p>
                                                    <p><strong>Solde fermeture :</strong> {{ number_format($cr->closing_balance ?? 0, 0, ',', ' ') }} F</p>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                                                    <button type="submit" class="btn btn-warning">
                                                        <i class="bi bi-unlock me-1"></i>Réouvrir
                                                    </button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <!-- Modal Forcer fermeture -->
                                <div class="modal fade" id="forceCloseModal{{ $cr->id }}" tabindex="-1">
                                    <div class="modal-dialog">
                                        <div class="modal-content">
                                            <form action="{{ route('admin.cash-registers.force-close', $cr) }}" method="POST">
                                                @csrf
                                                <div class="modal-header">
                                                    <h5 class="modal-title">Forcer la fermeture</h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                                                </div>
                                                <div class="modal-body text-start">
                                                    <div class="alert alert-danger">
                                                        <i class="bi bi-exclamation-triangle me-2"></i>
                                                        <strong>Attention !</strong> Cette action fermera la caisse de force.
                                                    </div>
                                                    <p><strong>Caissière :</strong> {{ $cr->user?->name }}</p>
                                                    <p class="mb-1">Fond d'ouverture : {{ number_format($cr->opening_balance, 0, ',', ' ') }} F</p>
                                                    @foreach($cr->netByPaymentMethod() as $label => $net)
                                                        <p class="mb-1">{{ $label }} (entrées − sorties) : {{ number_format($net, 0, ',', ' ') }} F</p>
                                                    @endforeach
                                                    <p><strong>Total attendu en caisse :</strong> {{ number_format($cr->calculated_balance, 0, ',', ' ') }} F</p>

                                                    <div class="mb-3">
                                                        <label class="form-label">Total constaté (espèces + Mobile Money) *</label>
                                                        <input aria-label="Total constaté (espèces + Mobile Money)" type="number" name="closing_balance" class="form-control"
                                                               value="{{ $cr->calculated_balance }}" required min="0">
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label">Notes</label>
                                                        <textarea aria-label="Notes" name="notes" class="form-control" rows="2"
                                                                  placeholder="Raison de la fermeture forcée..."></textarea>
                                                    </div>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                                                    <button type="submit" class="btn btn-danger">
                                                        <i class="bi bi-lock me-1"></i>Forcer fermeture
                                                    </button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="11" class="text-center py-5">
                                <i class="bi bi-inbox text-muted fs-1"></i>
                                <p class="text-muted mb-0 mt-2">Aucune caisse trouvée</p>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @if($cashRegisters->hasPages())
        <div class="card-footer">
            {{ $cashRegisters->appends(request()->query())->links() }}
        </div>
        @endif
    </div>
</div>
@endsection
