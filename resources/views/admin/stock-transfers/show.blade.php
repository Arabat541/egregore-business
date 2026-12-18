@extends('layouts.app')

@section('title', 'Transfert ' . $stockTransfer->reference)

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3"><i class="bi bi-arrow-left-right"></i> Transfert {{ $stockTransfer->reference }}</h1>
        <span class="badge bg-{{ $stockTransfer->status_color }} fs-6">{{ $stockTransfer->status_label }}</span>
        @if($stockTransfer->has_discrepancy)
            <span class="badge bg-danger fs-6 ms-1"><i class="bi bi-exclamation-triangle"></i> Écart signalé</span>
        @endif
    </div>
    <div>
        <a href="{{ route('admin.stock-transfers.slip', $stockTransfer) }}" class="btn btn-danger me-2" target="_blank">
            <i class="bi bi-file-pdf"></i> Bon de transfert
        </a>
        <a href="{{ route('admin.stock-transfers.index') }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left"></i> Retour
        </a>
    </div>
</div>

{{-- Alerte écart de réception --}}
@if($stockTransfer->status === 'received' && $stockTransfer->has_discrepancy)
<div class="alert alert-warning border-warning">
    <div class="d-flex align-items-start">
        <i class="bi bi-exclamation-triangle-fill fs-4 me-3 text-warning mt-1"></i>
        <div>
            <strong>Écart de réception détecté</strong><br>
            Les quantités reçues ne correspondent pas à celles expédiées. Les stocks ont été ajustés automatiquement.
            Consultez le détail ci-dessous et les mouvements de stock pour les régularisations effectuées.
            @if($stockTransfer->reception_notes)
                <br><strong>Note :</strong> {{ $stockTransfer->reception_notes }}
            @endif
        </div>
    </div>
</div>
@endif

<div class="row">
    <div class="col-md-8">
        <!-- Informations du transfert -->
        <div class="card mb-4">
            <div class="card-header">
                <i class="bi bi-info-circle"></i> Informations
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-6">
                        <div class="table-responsive"><table class="table table-sm">
                            <tr>
                                <th width="40%">Référence</th>
                                <td><strong>{{ $stockTransfer->reference }}</strong></td>
                            </tr>
                            <tr>
                                <th>Boutique source</th>
                                <td><i class="bi bi-shop text-primary"></i> {{ $stockTransfer->fromShop->name }}</td>
                            </tr>
                            <tr>
                                <th>Boutique destination</th>
                                <td><i class="bi bi-shop text-success"></i> {{ $stockTransfer->toShop->name }}</td>
                            </tr>
                            @if($stockTransfer->notes)
                            <tr>
                                <th>Notes</th>
                                <td class="text-muted" style="white-space: pre-line">{{ trim($stockTransfer->notes) }}</td>
                            </tr>
                            @endif
                        </table></div>
                    </div>
                    <div class="col-md-6">
                        <div class="table-responsive"><table class="table table-sm">
                            <tr>
                                <th width="45%">Créé par</th>
                                <td>{{ $stockTransfer->user->name ?? '-' }}</td>
                            </tr>
                            <tr>
                                <th>Date création</th>
                                <td>{{ $stockTransfer->created_at->format('d/m/Y H:i') }}</td>
                            </tr>
                            @if($stockTransfer->in_transit_at)
                            <tr>
                                <th>Expédié par</th>
                                <td>{{ $stockTransfer->sentBy->name ?? $stockTransfer->validatedBy->name ?? '-' }}</td>
                            </tr>
                            <tr>
                                <th>Date expédition</th>
                                <td>{{ $stockTransfer->in_transit_at->format('d/m/Y H:i') }}</td>
                            </tr>
                            @endif
                            @if($stockTransfer->received_at)
                            <tr>
                                <th>Réceptionné par</th>
                                <td>{{ $stockTransfer->receivedBy->name ?? '-' }}</td>
                            </tr>
                            <tr>
                                <th>Date réception</th>
                                <td>{{ $stockTransfer->received_at->format('d/m/Y H:i') }}</td>
                            </tr>
                            @endif
                            @if($stockTransfer->status === 'completed')
                            <tr>
                                <th>Validé par</th>
                                <td>{{ $stockTransfer->validatedBy->name ?? '-' }}</td>
                            </tr>
                            <tr>
                                <th>Date validation</th>
                                <td>{{ $stockTransfer->validated_at?->format('d/m/Y H:i') ?? '-' }}</td>
                            </tr>
                            @endif
                        </table></div>
                    </div>
                </div>
                @if($stockTransfer->reception_notes)
                    <div class="mt-2 p-2 bg-light rounded">
                        <strong><i class="bi bi-chat-text me-1"></i>Notes de réception :</strong>
                        {{ $stockTransfer->reception_notes }}
                    </div>
                @endif
            </div>
        </div>

        <!-- Articles du transfert -->
        <div class="card">
            <div class="card-header">
                <i class="bi bi-box-seam"></i> Articles ({{ $stockTransfer->items->count() }})
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Produit</th>
                                <th>Catégorie</th>
                                <th class="text-center">Qté expédiée</th>
                                @if(in_array($stockTransfer->status, ['received', 'completed']))
                                <th class="text-center">Qté reçue</th>
                                @endif
                                <th class="text-end">Prix unitaire</th>
                                <th class="text-end">Valeur</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($stockTransfer->items as $item)
                                <tr class="{{ $item->has_discrepancy ? 'table-warning' : '' }}">
                                    <td>
                                        <strong>{{ $item->product->name ?? '-' }}</strong>
                                        @if($item->product?->sku)
                                            <br><small class="text-muted">{{ $item->product->sku }}</small>
                                        @endif
                                        @if($item->product?->trashed())
                                            <br><small class="text-danger">Produit supprimé</small>
                                        @endif
                                        @if($item->has_discrepancy)
                                            <br><span class="badge bg-warning text-dark"><i class="bi bi-exclamation-triangle"></i> Écart</span>
                                        @endif
                                    </td>
                                    <td>{{ $item->product->category->name ?? '-' }}</td>
                                    <td class="text-center">
                                        <span class="badge bg-primary fs-6">{{ $item->quantity }}</span>
                                    </td>
                                    @if(in_array($stockTransfer->status, ['received', 'completed']))
                                    <td class="text-center">
                                        @if($item->quantity_received !== null)
                                            @if($item->quantity_received === $item->quantity)
                                                <span class="badge bg-success fs-6">{{ $item->quantity_received }}</span>
                                            @elseif($item->quantity_received < $item->quantity)
                                                <span class="badge bg-danger fs-6">{{ $item->quantity_received }}</span>
                                                <small class="text-danger d-block">-{{ $item->quantity - $item->quantity_received }}</small>
                                            @else
                                                <span class="badge bg-warning text-dark fs-6">{{ $item->quantity_received }}</span>
                                                <small class="text-success d-block">+{{ $item->quantity_received - $item->quantity }}</small>
                                            @endif
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    @endif
                                    <td class="text-end">{{ number_format($item->purchase_price, 0, ',', ' ') }} FCFA</td>
                                    <td class="text-end">{{ number_format($item->total_value, 0, ',', ' ') }} FCFA</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="table-dark">
                            <tr>
                                <th colspan="2">TOTAL</th>
                                <th class="text-center">{{ $stockTransfer->total_items }}</th>
                                @if(in_array($stockTransfer->status, ['received', 'completed']))
                                <th class="text-center">
                                    @if($stockTransfer->status === 'received')
                                        {{ $stockTransfer->items->sum('quantity_received') }}
                                    @endif
                                </th>
                                @endif
                                <th></th>
                                <th class="text-end">{{ number_format($stockTransfer->total_value, 0, ',', ' ') }} FCFA</th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <!-- Actions -->
        <div class="card mb-4">
            <div class="card-header bg-primary text-white">
                <i class="bi bi-lightning"></i> Actions
            </div>
            <div class="card-body">
                @if($stockTransfer->status === 'pending')
                    <div class="text-center py-2 mb-3">
                        <i class="bi bi-hourglass-split display-4 text-warning"></i>
                        <p class="mt-2 mb-1 fw-bold">Demande en attente</p>
                        <small class="text-muted">La caissière de <strong>{{ $stockTransfer->fromShop->name }}</strong> doit expédier ou refuser.</small>
                    </div>
                    <button type="button" class="btn btn-outline-danger w-100" data-bs-toggle="modal" data-bs-target="#cancelModal">
                        <i class="bi bi-x-lg"></i> Annuler le transfert
                    </button>

                @elseif($stockTransfer->status === 'in_transit')
                    <div class="text-center py-2 mb-3">
                        <i class="bi bi-truck display-4 text-info"></i>
                        <p class="mt-2 mb-1 fw-bold">En transit</p>
                        <small class="text-muted">
                            En attente de confirmation par la caissière de<br>
                            <strong>{{ $stockTransfer->toShop->name }}</strong>
                        </small>
                    </div>
                    <button type="button" class="btn btn-outline-danger w-100 btn-sm"
                            data-bs-toggle="modal" data-bs-target="#cancelModal">
                        <i class="bi bi-arrow-counterclockwise me-1"></i>Annuler et rendre le stock à {{ $stockTransfer->fromShop->name }}
                    </button>

                @elseif($stockTransfer->status === 'received')
                    @if($stockTransfer->has_discrepancy)
                        <div class="text-center py-3">
                            <i class="bi bi-exclamation-triangle-fill display-4 text-warning"></i>
                            <p class="mt-2 mb-1 fw-bold">Reçu avec écarts</p>
                            <small class="text-muted">Stocks ajustés automatiquement</small>
                        </div>
                    @else
                        <div class="text-center py-3 text-success">
                            <i class="bi bi-check-circle-fill display-4"></i>
                            <p class="mt-2 mb-1 fw-bold">Réception confirmée</p>
                            <small class="text-muted">Tous les articles correspondent</small>
                        </div>
                    @endif
                    <small class="text-muted d-block text-center">
                        Par {{ $stockTransfer->receivedBy->name ?? '—' }}<br>
                        le {{ $stockTransfer->received_at?->format('d/m/Y à H:i') }}
                    </small>

                @elseif($stockTransfer->status === 'completed')
                    <div class="text-center text-success py-3">
                        <i class="bi bi-check-circle display-4"></i>
                        <p class="mt-2 mb-0">Transfert validé</p>
                        <small class="text-muted">Le stock a été mis à jour</small>
                    </div>

                @else
                    <div class="text-center text-secondary py-3">
                        <i class="bi bi-x-circle display-4"></i>
                        <p class="mt-2 mb-0">Transfert annulé</p>
                    </div>
                @endif
            </div>
        </div>

        <!-- Résumé -->
        <div class="card">
            <div class="card-header">
                <i class="bi bi-calculator"></i> Résumé
            </div>
            <div class="card-body">
                <div class="d-flex justify-content-between mb-2">
                    <span>Nb produits :</span>
                    <strong>{{ $stockTransfer->items->count() }}</strong>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span>Qté expédiée :</span>
                    <strong>{{ $stockTransfer->total_items }}</strong>
                </div>
                @if($stockTransfer->status === 'received')
                <div class="d-flex justify-content-between mb-2">
                    <span>Qté reçue :</span>
                    <strong class="{{ $stockTransfer->has_discrepancy ? 'text-warning' : 'text-success' }}">
                        {{ $stockTransfer->items->sum('quantity_received') }}
                    </strong>
                </div>
                @endif
                <hr>
                <div class="d-flex justify-content-between">
                    <span>Valeur :</span>
                    <strong class="text-primary">{{ number_format($stockTransfer->total_value, 0, ',', ' ') }} FCFA</strong>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Modal: Annulation --}}
@if(in_array($stockTransfer->status, ['pending', 'in_transit'], true))
<div class="modal fade" id="cancelModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="{{ route('admin.stock-transfers.cancel', $stockTransfer) }}" method="POST">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">Annuler le transfert</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    @if($stockTransfer->status === 'in_transit')
                        <div class="alert alert-warning small">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            Ce transfert est déjà parti. En l'annulant, les {{ $stockTransfer->total_items }} article(s) reviennent dans le stock de
                            <strong>{{ $stockTransfer->fromShop->name }}</strong>, et {{ $stockTransfer->toShop->name }} ne pourra plus le réceptionner.
                        </div>
                    @endif
                    <div class="mb-3">
                        <label class="form-label">Motif de l'annulation <span class="text-danger">*</span></label>
                        <textarea aria-label="Motif de l&#039;annulation" name="cancel_reason" class="form-control" rows="3" required
                                  placeholder="Indiquez le motif de l'annulation..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fermer</button>
                    <button type="submit" class="btn btn-danger">Annuler le transfert</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

@endsection
