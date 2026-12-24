@extends('layouts.app')

@section('title', 'Évolution du stock')

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@php $f = fn ($v) => number_format((float) $v, 0, ',', ' '); @endphp

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-0"><i class="bi bi-graph-up me-2"></i>Évolution du stock</h1>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item"><a href="{{ route('admin.reports.index') }}">Rapports</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('admin.reports.stock') }}">Stock</a></li>
                    <li class="breadcrumb-item active">Évolution</li>
                </ol>
            </nav>
        </div>
        <a href="{{ route('admin.reports.stock-evolution.pdf', request()->only(['shop_id', 'category_id', 'start', 'end'])) }}" class="btn btn-outline-danger" target="_blank">
            <i class="bi bi-file-earmark-pdf me-1"></i>PDF
        </a>
    </div>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <form data-mobile-filters method="GET" class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label class="form-label">Boutique</label>
                    <select name="shop_id" class="form-select" aria-label="Boutique">
                        <option value="">Toutes les boutiques</option>
                        @foreach($shops as $shop)
                            <option value="{{ $shop->id }}" @selected($shopId == $shop->id)>{{ $shop->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Catégorie</label>
                    <select name="category_id" class="form-select" aria-label="Catégorie">
                        <option value="">Toutes catégories</option>
                        @foreach($categories as $cat)
                            <option value="{{ $cat->id }}" @selected($categoryId == $cat->id)>{{ $cat->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Du mois</label>
                    <input type="month" name="start" class="form-control" aria-label="Mois de début" value="{{ $start }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Au mois</label>
                    <input type="month" name="end" class="form-control" aria-label="Mois de fin" value="{{ $end }}">
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-filter me-2"></i>Filtrer</button>
                    <a href="{{ route('admin.reports.stock-evolution') }}" class="btn btn-outline-secondary" title="Réinitialiser" aria-label="Réinitialiser">
                        <i class="bi bi-arrow-counterclockwise"></i>
                    </a>
                </div>
            </form>
            <small class="text-muted d-block mt-2">
                Stock en fin de mois reconstruit depuis les mouvements de stock. Valeur au prix d'achat en vigueur à la date.
                Valeurs <span class="badge bg-warning text-dark">estimées</span> avant le {{ $liveSince->format('d/m/Y') }} :
                prix d'achat repris des réceptions fournisseurs.
            </small>
        </div>
    </div>

    <!-- Vue mois par mois -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white border-0"><h5 class="mb-0"><i class="bi bi-calendar3 me-2"></i>Mois par mois</h5></div>
        <div class="card-body">
            <div style="height: 300px;"><canvas id="evolutionChart" aria-label="Valeur du stock, achats et ventes par mois"></canvas></div>
            <div class="table-responsive mt-4">
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Mois</th>
                            <th class="text-end">Stock fin de mois</th>
                            <th class="text-end">Valeur du stock</th>
                            <th class="text-end">Achats</th>
                            <th class="text-end">Montant des achats</th>
                            <th class="text-end">Ventes nettes</th>
                            <th class="text-end">Réparations</th>
                            <th class="text-end">Transferts</th>
                            <th class="text-end">Pertes, ajustements, inventaires</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($monthly as $m)
                            <tr>
                                <td>{{ $m['label'] }}</td>
                                <td class="text-end">{{ $f($m['stock_qty']) }}</td>
                                <td class="text-end">
                                    {{ $f($m['stock_value']) }} F
                                    @if($m['estimated'])<span class="badge bg-warning text-dark ms-1">estimée</span>@endif
                                </td>
                                <td class="text-end text-success">{{ $m['purchases_qty'] > 0 ? '+' : '' }}{{ $f($m['purchases_qty']) }}</td>
                                <td class="text-end">{{ $f($m['purchases_amount']) }} F</td>
                                <td class="text-end text-danger">{{ $f($m['sales_qty']) }}</td>
                                <td class="text-end">{{ $f($m['repairs_qty']) }}</td>
                                <td class="text-end">{{ $m['transfers_qty'] > 0 ? '+' : '' }}{{ $f($m['transfers_qty']) }}</td>
                                <td class="text-end">{{ $m['losses_qty'] > 0 ? '+' : '' }}{{ $f($m['losses_qty']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="9"><x-empty-state compact title="Aucun mois dans la période" /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Vue par produit -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white border-0 d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="bi bi-box-seam me-2"></i>Par produit</h5>
            <small class="text-muted">Du plus urgent (stock qui tient le moins longtemps) au moins urgent ; produits inactifs à la fin. Ventes / mois calculées sur les mois où le produit existait.</small>
        </div>
        <div class="card-body">
            <div class="table-responsive" style="max-height: 600px; overflow-y: auto;">
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light sticky-top">
                        <tr>
                            <th>Produit</th>
                            <th>Catégorie</th>
                            <th class="text-end">Stock début</th>
                            <th class="text-end">Stock fin</th>
                            <th class="text-end">Ventes / mois</th>
                            <th class="text-end">Le stock actuel tient</th>
                            <th class="text-end">Dernier prix payé</th>
                            <th class="text-end">Prix d'achat sur la période</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($products as $p)
                            <tr>
                                <td>
                                    <a href="{{ route('admin.reports.stock-evolution.product', ['product' => $p->id, 'start' => $start, 'end' => $end]) }}">{{ $p->name }}</a>
                                    @unless($p->is_active)<span class="badge bg-secondary ms-1">inactif</span>@endunless
                                    @if($p->sku)<br><small class="text-muted">{{ $p->sku }}</small>@endif
                                </td>
                                <td><small>{{ $p->category ?? '—' }}</small></td>
                                <td class="text-end">{{ $p->stock_start }}</td>
                                <td class="text-end">{{ $p->stock_end }}</td>
                                <td class="text-end">{{ number_format($p->avg_monthly_sales, 1, ',', ' ') }}</td>
                                <td class="text-end">
                                    @if($p->coverage_months === null)
                                        <span class="text-muted">— pas de vente</span>
                                    @else
                                        <span class="badge bg-{{ $p->coverage_months < 1 ? 'danger' : ($p->coverage_months < 3 ? 'warning text-dark' : 'success') }}">
                                            {{ number_format($p->coverage_months, 1, ',', ' ') }} mois
                                        </span>
                                    @endif
                                </td>
                                <td class="text-end">{{ $p->last_paid_price !== null ? $f($p->last_paid_price) . ' F' : '—' }}</td>
                                <td class="text-end">
                                    @if($p->price_change_pct === null || $p->price_change_pct == 0)
                                        <span class="text-muted">stable</span>
                                    @else
                                        <span class="text-{{ $p->price_change_pct > 0 ? 'danger' : 'success' }}">
                                            {{ $p->price_change_pct > 0 ? '+' : '' }}{{ number_format($p->price_change_pct, 1, ',', ' ') }} %
                                        </span>
                                    @endif
                                    @if($p->price_estimated)
                                        <span class="badge bg-warning text-dark ms-1" title="Prix repris avant le {{ $liveSince->format('d/m/Y') }} : prix payés aux fournisseurs, puis coût moyen actuel">estimé</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8"><x-empty-state compact title="Aucun produit pour ces filtres" /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const rows = @json($monthly);
    new Chart(document.getElementById('evolutionChart'), {
        data: {
            labels: rows.map(r => r.label),
            datasets: [
                { type: 'line', label: 'Valeur du stock (F)', data: rows.map(r => r.stock_value), yAxisID: 'value', borderColor: '#0d6efd', tension: 0.2 },
                { type: 'bar', label: 'Achats (pièces)', data: rows.map(r => r.purchases_qty), yAxisID: 'qty', backgroundColor: 'rgba(25,135,84,.6)' },
                { type: 'bar', label: 'Ventes nettes (pièces)', data: rows.map(r => r.sales_qty), yAxisID: 'qty', backgroundColor: 'rgba(220,53,69,.6)' },
            ],
        },
        options: {
            maintainAspectRatio: false,
            scales: {
                value: { position: 'left', title: { display: true, text: 'F' } },
                qty: { position: 'right', grid: { drawOnChartArea: false }, title: { display: true, text: 'pièces' } },
            },
        },
    });
});
</script>
@endpush
@endsection
