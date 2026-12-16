@extends('layouts.app')

@section('title', 'Vente ' . $sale->invoice_number)

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@php
    $fcfa = fn($v) => number_format((float) $v, 0, ',', ' ') . ' F';
    [$statusLabel, $statusColor] = match ($sale->payment_status) {
        'paid'      => ['Payée', 'success'],
        'partial'   => ['Paiement partiel', 'info'],
        'credit'    => ['Crédit', 'warning'],
        'cancelled' => ['Annulée', 'danger'],
        default     => [$sale->payment_status, 'secondary'],
    };
@endphp

@section('content')
<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-start mb-4">
        <div>
            <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('admin.reports.sales') }}" class="text-decoration-none text-muted small">
                <i class="bi bi-arrow-left me-1"></i>Retour
            </a>
            <h4 class="fw-bold mb-0 mt-1">
                <i class="bi bi-receipt me-2"></i>Vente {{ $sale->invoice_number }}
                <span class="badge bg-{{ $statusColor }} ms-2">{{ $statusLabel }}</span>
            </h4>
            <div class="text-muted small mt-1">
                {{ $sale->shop?->name ?? 'Boutique inconnue' }} · {{ $sale->user?->name ?? 'Vendeur inconnu' }} · {{ $sale->created_at->format('d/m/Y à H:i') }}
            </div>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-8">
            {{-- Articles --}}
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><i class="bi bi-cart me-1"></i>Articles vendus</div>
                <div class="card-body p-0">
                    <div class="table-responsive"><table class="table align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-3">Produit</th>
                                <th class="text-center">Qté</th>
                                <th class="text-end">Prix unit.</th>
                                <th class="text-end">Remise</th>
                                <th class="text-end">Total</th>
                                <th class="text-end">Coût d'achat</th>
                                <th class="text-end pe-3">Marge</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($sale->items as $item)
                                @php $cost = $item->quantity * (float) $item->purchase_cost; @endphp
                                <tr>
                                    <td class="ps-3">
                                        {{ $item->product?->name ?? 'Produit supprimé' }}
                                        @if($item->product?->sku)<br><small class="text-muted">{{ $item->product->sku }}</small>@endif
                                    </td>
                                    <td class="text-center">{{ $item->quantity }}</td>
                                    <td class="text-end text-nowrap">{{ $fcfa($item->unit_price) }}</td>
                                    <td class="text-end text-nowrap">{{ (float) $item->discount > 0 ? '-' . $fcfa($item->discount) : '—' }}</td>
                                    <td class="text-end text-nowrap fw-bold">{{ $fcfa($item->total_price) }}</td>
                                    <td class="text-end text-nowrap text-muted">{{ $fcfa($cost) }}</td>
                                    <td class="text-end text-nowrap pe-3">{{ $fcfa((float) $item->total_price - $cost) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-light">
                            <tr>
                                <td colspan="4" class="text-end">Sous-total</td>
                                <td class="text-end text-nowrap">{{ $fcfa($sale->subtotal) }}</td>
                                <td colspan="2"></td>
                            </tr>
                            @if((float) $sale->discount_amount > 0)
                            <tr>
                                <td colspan="4" class="text-end">Remise</td>
                                <td class="text-end text-nowrap text-danger">-{{ $fcfa($sale->discount_amount) }}</td>
                                <td colspan="2"></td>
                            </tr>
                            @endif
                            @if((float) $sale->tax_amount > 0)
                            <tr>
                                <td colspan="4" class="text-end">TVA</td>
                                <td class="text-end text-nowrap">{{ $fcfa($sale->tax_amount) }}</td>
                                <td colspan="2"></td>
                            </tr>
                            @endif
                            <tr class="fw-bold">
                                <td colspan="4" class="text-end">TOTAL</td>
                                <td class="text-end text-nowrap">{{ $fcfa($sale->total_amount) }}</td>
                                <td class="text-end text-nowrap text-muted">{{ $fcfa($purchaseCost) }}</td>
                                <td class="text-end text-nowrap pe-3 {{ $margin < 0 ? 'text-danger' : 'text-success' }}">{{ $fcfa($margin) }}</td>
                            </tr>
                        </tfoot>
                    </table></div>
                </div>
                <div class="card-footer bg-white small text-muted">
                    Marge = total encaissable (après remises) − coût d'achat figé au moment de la vente, avant retours éventuels.
                </div>
            </div>

            {{-- Paiements revendeur --}}
            @if($sale->reseller_id)
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><i class="bi bi-cash-coin me-1"></i>Paiements revendeur sur cette facture</div>
                <div class="card-body p-0">
                    <div class="table-responsive"><table class="table align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-3">Date</th>
                                <th>Encaissé par</th>
                                <th>Mode</th>
                                <th class="text-end">Paiement</th>
                                <th class="text-end pe-3">Affecté à cette facture</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($payments as ['payment' => $p, 'amount' => $amountForSale])
                                <tr class="{{ $p->is_cancelled ? 'text-decoration-line-through text-muted' : '' }}">
                                    <td class="ps-3 text-nowrap">{{ $p->created_at->format('d/m/Y H:i') }}</td>
                                    <td>{{ $p->user?->name ?? '—' }}</td>
                                    <td>{{ $p->payment_method_label }}@if($p->is_cancelled) <span class="badge bg-danger text-decoration-none">Annulé</span>@endif</td>
                                    <td class="text-end text-nowrap">{{ $fcfa($p->amount) }}</td>
                                    <td class="text-end text-nowrap pe-3 fw-bold">{{ $fcfa($amountForSale) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5"><x-empty-state compact title="Aucun paiement rattaché à cette facture" /></td></tr>
                            @endforelse
                        </tbody>
                    </table></div>
                </div>
            </div>
            @endif

            {{-- Retours produits --}}
            @if($returns->isNotEmpty())
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><i class="bi bi-arrow-return-left me-1"></i>Retours produits</div>
                <div class="card-body p-0">
                    <div class="table-responsive"><table class="table align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-3">Date</th>
                                <th>Produit</th>
                                <th class="text-center">Qté</th>
                                <th>État</th>
                                <th>Motif</th>
                                <th class="text-end pe-3">Valeur</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($returns as $r)
                                <tr>
                                    <td class="ps-3 text-nowrap">{{ $r->created_at->format('d/m/Y') }}</td>
                                    <td>{{ $r->product?->name ?? 'Produit supprimé' }}</td>
                                    <td class="text-center">{{ $r->quantity }}</td>
                                    <td>{{ $r->condition_label }}</td>
                                    <td class="small">{{ $r->reason }}</td>
                                    <td class="text-end text-nowrap pe-3">{{ $fcfa($r->total_value) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                </div>
            </div>
            @endif

            {{-- SAV --}}
            @if($savTickets->isNotEmpty())
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><i class="bi bi-tools me-1"></i>Tickets SAV</div>
                <ul class="list-group list-group-flush">
                    @foreach($savTickets as $t)
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            <a href="{{ route('sav.show', $t) }}">{{ $t->ticket_number }}</a>
                            <span class="small text-muted">{{ $t->type_name }} · {{ $t->created_at->format('d/m/Y') }}</span>
                            <span class="badge bg-{{ $t->status_color }}">{{ $t->status_name }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
            @endif
        </div>

        <div class="col-lg-4">
            {{-- Client --}}
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><i class="bi bi-person me-1"></i>Client</div>
                <div class="card-body">
                    @if($sale->reseller)
                        <div class="fw-bold"><a href="{{ route('admin.resellers.show', $sale->reseller) }}">{{ $sale->reseller->company_name }}</a></div>
                        <div class="small text-muted">Revendeur · {{ $sale->reseller->phone }}</div>
                    @elseif($sale->customer)
                        <div class="fw-bold">{{ $sale->customer->full_name }}</div>
                        <div class="small text-muted">Client enregistré · {{ $sale->customer->phone }}</div>
                        <a href="{{ route('admin.reports.sales', ['client_filter' => 'c_' . $sale->customer->id]) }}" class="small">
                            <i class="bi bi-bag me-1"></i>Voir tous ses achats
                        </a>
                    @else
                        <div class="fw-bold">Client comptoir</div>
                    @endif
                    @if($sale->repair)
                        <div class="small mt-2">Pièces de la réparation <strong>{{ $sale->repair->repair_number ?? '#' . $sale->repair->id }}</strong></div>
                    @endif
                </div>
            </div>

            {{-- Paiement --}}
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><i class="bi bi-credit-card me-1"></i>Paiement</div>
                <div class="card-body">
                    <table class="table table-sm table-borderless mb-0">
                        <tr><td class="text-muted">Mode</td><td class="text-end">{{ $sale->payment_method_label }}</td></tr>
                        <tr><td class="text-muted">Total</td><td class="text-end fw-bold">{{ $fcfa($sale->total_amount) }}</td></tr>
                        <tr><td class="text-muted">Payé</td><td class="text-end text-success">{{ $fcfa($sale->amount_paid) }}</td></tr>
                        @if($sale->payment_status !== 'cancelled')
                        <tr><td class="text-muted">Reste dû</td><td class="text-end {{ (float) $sale->amount_due > 0 ? 'text-danger fw-bold' : '' }}">{{ $fcfa($sale->amount_due) }}</td></tr>
                        @endif
                        @if((float) $sale->amount_given > (float) $sale->amount_paid)
                        <tr><td class="text-muted">Monnaie rendue</td><td class="text-end">{{ $fcfa((float) $sale->amount_given - (float) $sale->amount_paid) }}</td></tr>
                        @endif
                    </table>
                </div>
            </div>

            {{-- Notes (le motif d'annulation y est enregistré) --}}
            @if($sale->notes)
            <div class="card border-0 shadow-sm mb-4 {{ $sale->payment_status === 'cancelled' ? 'border-start border-danger border-3' : '' }}">
                <div class="card-header bg-white fw-bold"><i class="bi bi-sticky me-1"></i>Notes</div>
                <div class="card-body" style="white-space: pre-line">{{ $sale->notes }}</div>
            </div>
            @endif
        </div>
    </div>
</div>
@endsection
