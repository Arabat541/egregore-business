@extends('layouts.app')

@section('title', 'Gestion de la caisse')

@section('sidebar')
    @include('cashier.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-cash-stack"></i> Gestion de la caisse</h1>
</div>

@if($cashRegister)
    @php
        // Même « solde attendu » que la page de clôture : fond + entrées − sorties, tous moyens confondus
        $calculatedAmount = $cashRegister->calculated_balance;
        $openDays = (int) $cashRegister->opened_at->copy()->startOfDay()->diffInDays(today());
    @endphp

    @if($openDays > 0)
        <div class="alert alert-danger">
            <i class="bi bi-exclamation-octagon me-1"></i>
            <strong>Caisse ouverte depuis le {{ $cashRegister->opened_at->format('d/m/Y') }} ({{ $openDays }} {{ $openDays > 1 ? 'jours' : 'jour' }})</strong> :
            comptez et clôturez-la, puis ouvrez une nouvelle caisse.
        </div>
    @endif

    <div class="row g-4">
        <div class="col-md-4">
            <div class="card bg-success text-white">
                <div class="card-body text-center">
                    <h5><i class="bi bi-unlock"></i> Caisse ouverte</h5>
                    <p class="mb-0">{{ $cashRegister->user->name }}</p>
                    <small>{{ $cashRegister->opened_at->format('d/m/Y H:i') }}</small>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card">
                <div class="card-body text-center">
                    <h6 class="text-muted">Fond initial</h6>
                    <h3>{{ number_format($cashRegister->opening_balance, 0, ',', ' ') }} FCFA</h3>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card">
                <div class="card-body text-center">
                    <h6 class="text-muted">Solde attendu</h6>
                    <h3 class="text-primary">{{ number_format($calculatedAmount, 0, ',', ' ') }} FCFA</h3>
                    <small class="text-muted">espèces + Mobile Money</small>
                    <div class="small fw-semibold mt-1">dont espèces : {{ number_format($cashRegister->cashOnHand(), 0, ',', ' ') }} FCFA</div>
                </div>
            </div>
        </div>
    </div>

    <div class="card mt-4">
        <div class="card-header">Actions</div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-4">
                    <button class="btn btn-outline-success w-100" data-bs-toggle="modal" data-bs-target="#cashInModal">
                        <i class="bi bi-plus-circle"></i> Entrée
                    </button>
                </div>
                <div class="col-md-4">
                    <button class="btn btn-outline-danger w-100" data-bs-toggle="modal" data-bs-target="#cashOutModal">
                        <i class="bi bi-dash-circle"></i> Sortie
                    </button>
                </div>
                <div class="col-md-4">
                    {{-- La clôture se fait sur sa page : détail espèces / Mobile Money et confirmation --}}
                    <a href="{{ route('cashier.cash-register.close-form') }}" class="btn btn-warning w-100">
                        <i class="bi bi-lock"></i> Fermer la caisse
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="card mt-4">
        <div class="card-header">Transactions</div>
        <div class="card-body">
            <div class="table-responsive"><table class="table table-sm">
                <thead>
                    <tr><th>Date et heure</th><th>Type</th><th>Nature</th><th>Moyen</th><th>Description</th><th class="text-end">Montant</th></tr>
                </thead>
                <tbody>
                    @forelse($cashRegister->transactions->sortByDesc('created_at') as $t)
                    <tr>
                        <td class="text-nowrap">{{ $t->created_at->format('d/m/Y H:i') }}</td>
                        @php $isOut = $t->type === \App\Models\CashTransaction::TYPE_EXPENSE; @endphp
                        <td><span class="badge bg-{{ $isOut ? 'danger' : 'success' }}">{{ $t->type_label }}</span></td>
                        <td>{{ $t->category_label }}</td>
                        <td>{{ $t->payment_method_label }}</td>
                        <td>{{ $t->description ?? '-' }}</td>
                        <td class="text-end text-nowrap {{ $isOut ? 'text-danger' : 'text-success' }}">{{ $isOut ? '-' : '+' }} {{ number_format((float) $t->amount, 0, ',', ' ') }}</td>
                    </tr>
                    @empty
                    <tr><td colspan="6"><x-empty-state compact title="Aucune transaction" /></td></tr>
                    @endforelse
                </tbody>
            </table></div>
        </div>
    </div>

    <div class="modal fade" id="cashInModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form action="{{ route('cashier.cash-register.cash-in') }}" method="POST" class="js-once">
                    @csrf
                    <div class="modal-header"><h5>Entrée de caisse (espèces)</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button></div>
                    <div class="modal-body">
                        <div class="mb-3"><label>Montant</label><input aria-label="Montant" type="number" class="form-control" name="amount" min="1" step="1" required></div>
                        <div class="mb-3"><label>Description</label><input aria-label="Description" type="text" class="form-control" name="description"></div>
                    </div>
                    <div class="modal-footer"><button type="submit" class="btn btn-success">Valider</button></div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="cashOutModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form action="{{ route('cashier.cash-register.cash-out') }}" method="POST" class="js-once">
                    @csrf
                    <div class="modal-header"><h5>Sortie de caisse (espèces)</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button></div>
                    <div class="modal-body">
                        <div class="mb-3"><label>Montant</label><input aria-label="Montant" type="number" class="form-control" name="amount" min="1" step="1" required></div>
                        <div class="mb-3"><label>Motif</label><input aria-label="Motif" type="text" class="form-control" name="description" required></div>
                    </div>
                    <div class="modal-footer"><button type="submit" class="btn btn-danger">Valider</button></div>
                </form>
            </div>
        </div>
    </div>

@else
    <div class="text-center py-5">
        <i class="bi bi-lock display-1 text-muted"></i>
        <h3 class="mt-3">La caisse est fermée</h3>
        <p class="text-muted">Ouvrez la caisse pour commencer</p>
        <a href="{{ route('cashier.cash-register.open-form') }}" class="btn btn-success btn-lg">
            <i class="bi bi-unlock"></i> Ouvrir la caisse
        </a>
    </div>
@endif

    @if($history->count() > 0)
    <div class="card mt-4">
        <div class="card-header">Historique</div>
        <div class="card-body">
            <div class="table-responsive"><table class="table table-sm">
                <thead><tr><th>Date</th><th>Ouverture</th><th>Clôture</th><th class="text-end">Fond initial</th><th class="text-end">Attendu</th><th class="text-end">Compté</th><th class="text-end">Écart</th></tr></thead>
                <tbody>
                    @foreach($history as $r)
                    <tr>
                        <td>{{ $r->opened_at->format('d/m/Y') }}</td>
                        <td>{{ $r->opened_at->format('H:i') }}</td>
                        <td>{{ $r->closed_at ? $r->closed_at->format('H:i') : '-' }}</td>
                        <td class="text-end">{{ number_format($r->opening_balance, 0, ',', ' ') }}</td>
                        <td class="text-end">{{ $r->expected_balance !== null ? number_format($r->expected_balance, 0, ',', ' ') : '-' }}</td>
                        <td class="text-end">{{ $r->closing_balance !== null ? number_format($r->closing_balance, 0, ',', ' ') : '-' }}</td>
                        @php $diff = $r->difference !== null ? (float) $r->difference : null; @endphp
                        <td class="text-end fw-bold {{ $diff === null || abs($diff) < 1 ? '' : ($diff < 0 ? 'text-danger' : 'text-warning') }}">
                            {{ $diff === null ? '-' : ($diff > 0 ? '+' : '') . number_format($diff, 0, ',', ' ') }}
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table></div>
            {{ $history->links() }}
        </div>
    </div>
    @endif

@include('cashier.cash-register.partials.once')
@endsection
