@extends('layouts.app')

@section('title', 'Évolution du stock — ' . $product->name)

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@php $f = fn ($v) => number_format((float) $v, 0, ',', ' '); @endphp

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-0"><i class="bi bi-box-seam me-2"></i>{{ $product->name }}</h1>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item"><a href="{{ route('admin.reports.index') }}">Rapports</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('admin.reports.stock-evolution', ['start' => $start, 'end' => $end]) }}">Évolution du stock</a></li>
                    <li class="breadcrumb-item active">{{ $product->name }}</li>
                </ol>
            </nav>
        </div>
        <div class="text-end">
            <div class="text-muted small">Stock actuel</div>
            <div class="h4 mb-0">{{ $product->quantity_in_stock }}</div>
            <div class="text-muted small">Prix d'achat actuel : {{ $f($product->purchase_price) }} F</div>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white border-0"><h5 class="mb-0"><i class="bi bi-calendar3 me-2"></i>Mois par mois</h5></div>
                <div class="card-body">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Mois</th>
                                <th class="text-end">Stock fin</th>
                                <th class="text-end">Achetés</th>
                                <th class="text-end">Vendus</th>
                                <th class="text-end">Prix payé</th>
                                <th class="text-end">Prix en vigueur</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($months as $m)
                                <tr>
                                    <td>{{ $m['label'] }}</td>
                                    <td class="text-end">{{ $m['stock_qty'] }}</td>
                                    <td class="text-end">{{ $m['purchases_qty'] ?: '—' }}</td>
                                    <td class="text-end">{{ $m['sales_qty'] ?: '—' }}</td>
                                    <td class="text-end">{{ $m['paid_price'] !== null ? $f($m['paid_price']) . ' F' : '—' }}</td>
                                    <td class="text-end">{{ $f($m['price']) }} F @if($m['estimated'])<span class="badge bg-warning text-dark">estimé</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white border-0"><h5 class="mb-0"><i class="bi bi-clock-history me-2"></i>Historique du prix d'achat</h5></div>
                <div class="card-body">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Date</th>
                                <th class="text-end">Ancien</th>
                                <th class="text-end">Nouveau</th>
                                <th>Origine</th>
                                <th>Par</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($history as $h)
                                <tr>
                                    <td>{{ $h->changed_at->format('d/m/Y H:i') }}</td>
                                    <td class="text-end">{{ $h->old_price !== null ? $f($h->old_price) . ' F' : '—' }}</td>
                                    <td class="text-end fw-bold">{{ $f($h->new_price) }} F</td>
                                    <td>{{ $h->source_label }}@if($h->reference)<br><small class="text-muted">{{ $h->reference }}</small>@endif</td>
                                    <td><small>{{ $h->user->name ?? '—' }}</small></td>
                                </tr>
                            @empty
                                <tr><td colspan="5"><x-empty-state compact title="Aucun changement de prix enregistré" /></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
