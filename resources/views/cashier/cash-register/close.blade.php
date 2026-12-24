@extends('layouts.app')

@section('title', 'Fermeture de caisse')

@section('sidebar')
    @include('cashier.partials.sidebar')
@endsection

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-1"><i class="bi bi-lock me-2"></i>Fermeture de caisse</h1>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item"><a href="{{ route('cashier.cash-register.index') }}">Caisse</a></li>
                    <li class="breadcrumb-item active">Fermeture</li>
                </ol>
            </nav>
        </div>
        <a href="{{ route('cashier.cash-register.index') }}" class="btn btn-secondary">
            <i class="bi bi-arrow-left me-1"></i>Retour
        </a>
    </div>

    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-6">

            {{-- Résumé de la caisse --}}
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white">
                    <h6 class="mb-0"><i class="bi bi-calculator me-2"></i>Résumé de la journée</h6>
                </div>
                <div class="card-body">
                    @php $theoretical = $cashRegister->calculated_balance; @endphp
                    <dl class="row mb-0">
                        <dt class="col-sm-7">Fond d'ouverture</dt>
                        <dd class="col-sm-5 text-end">{{ number_format($cashRegister->opening_balance, 0, ',', ' ') }} FCFA</dd>

                        @foreach($cashRegister->netByPaymentMethod() as $label => $net)
                            <dt class="col-sm-7">{{ $label }} (entrées − sorties)</dt>
                            <dd class="col-sm-5 text-end {{ $net < 0 ? 'text-danger' : 'text-success' }}">
                                {{ $net < 0 ? '-' : '+' }} {{ number_format(abs($net), 0, ',', ' ') }} FCFA
                            </dd>
                        @endforeach

                        <dt class="col-sm-7 fw-bold border-top pt-2">Total attendu en caisse</dt>
                        <dd class="col-sm-5 text-end fw-bold border-top pt-2">{{ number_format($theoretical, 0, ',', ' ') }} FCFA</dd>
                    </dl>
                </div>
            </div>

            {{-- Formulaire de fermeture --}}
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white">
                    <h6 class="mb-0"><i class="bi bi-lock me-2 text-warning"></i>Clôturer la caisse</h6>
                </div>
                <div class="card-body">
                    <form action="{{ route('cashier.cash-register.close') }}" method="POST">
                        @csrf
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle me-2"></i>
                            Total attendu : <strong>{{ number_format($theoretical, 0, ',', ' ') }} FCFA</strong>
                            <div class="small">Comptez les espèces du tiroir et ajoutez le solde Mobile Money reçu.</div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Total constaté (espèces + Mobile Money) <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input aria-label="Total constaté (espèces + Mobile Money)" type="number" class="form-control form-control-lg mobile-amount @error('closing_balance') is-invalid @enderror"
                                       name="closing_balance" value="{{ old('closing_balance') }}"
                                       min="0" step="1" required placeholder="0">
                                <span class="input-group-text">FCFA</span>
                            </div>
                            @error('closing_balance')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-semibold">Notes</label>
                            <textarea aria-label="Notes" class="form-control" name="notes" rows="3"
                                      placeholder="Observations, écarts constatés...">{{ old('notes') }}</textarea>
                        </div>

                        <div class="d-grid">
                            <button type="submit" class="btn btn-warning btn-lg fw-bold"
                                    data-confirm="Clôturer la caisse ? Plus aucune opération ne pourra y être enregistrée aujourd'hui." data-confirm-ok="Clôturer la caisse" data-confirm-cancel="Revenir">
                                <i class="bi bi-lock me-2"></i>Fermer la caisse
                            </button>
                        </div>
                    </form>
                </div>
            </div>

        </div>
    </div>
</div>
@endsection
