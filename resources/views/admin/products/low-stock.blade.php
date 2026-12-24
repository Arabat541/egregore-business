@extends('layouts.app')

@section('title', 'Produits en stock faible')

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-exclamation-triangle text-warning"></i> Produits en stock faible</h1>
    <div>
        <a href="{{ route('admin.products.low-stock-pdf', request()->only(['shop_id', 'category', 'level'])) }}" class="btn btn-danger me-2" target="_blank">
            <i class="bi bi-file-pdf"></i> Liste à commander (PDF)
        </a>
        <a href="{{ route('admin.products.index') }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left"></i> Retour aux produits
        </a>
    </div>
</div>

<form data-mobile-filters method="GET" class="card card-body mb-4">
    <div class="row g-2 align-items-end">
        <div class="col-md-4">
            <label class="form-label small" for="f-shop">Boutique</label>
            <select name="shop_id" id="f-shop" class="form-select form-select-sm">
                <option value="">Toutes les boutiques</option>
                @foreach($shops as $s)
                    <option value="{{ $s->id }}" @selected(request('shop_id') == $s->id)>{{ $s->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small" for="f-cat">Catégorie</label>
            <select name="category" id="f-cat" class="form-select form-select-sm">
                <option value="">Toutes</option>
                @foreach($categories as $c)
                    <option value="{{ $c->id }}" @selected(request('category') == $c->id)>{{ $c->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small" for="f-level">Niveau</label>
            <select name="level" id="f-level" class="form-select form-select-sm">
                <option value="">Ruptures et stock faible</option>
                <option value="out" @selected(request('level') === 'out')>Ruptures seulement</option>
                <option value="low" @selected(request('level') === 'low')>Stock faible seulement</option>
            </select>
        </div>
        <div class="col-md-2 d-flex gap-1">
            <button type="submit" class="btn btn-primary btn-sm flex-grow-1"><i class="bi bi-funnel"></i> Filtrer</button>
            <a href="{{ route('admin.products.low-stock') }}" class="btn btn-outline-secondary btn-sm" title="Effacer"><i class="bi bi-x-lg"></i></a>
        </div>
    </div>
</form>

@if($productsByShop->count() > 0)
    @foreach($productsByShop as $shopName => $products)
    <div class="card mb-4">
        <div class="card-header bg-primary text-white">
            <h5 class="mb-0">
                <i class="bi bi-shop"></i> {{ $shopName }}
                <span class="badge bg-light text-dark ms-2">{{ $products->count() }} produit(s)</span>
            </h5>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>Produit</th>
                            <th>Catégorie</th>
                            <th>Stock actuel</th>
                            <th>Seuil alerte</th>
                            <th>Statut</th>
                            <th>Prix d'achat</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($products as $product)
                        <tr>
                            <td>
                                <strong>{{ $product->name }}</strong>
                                @if($product->sku)
                                    <br><small class="text-muted">{{ $product->sku }}</small>
                                @endif
                            </td>
                            <td><span class="badge bg-secondary">{{ $product->category->name ?? 'N/A' }}</span></td>
                            <td>
                                <span class="badge bg-{{ $product->quantity_in_stock <= 0 ? 'danger' : 'warning' }} fs-6">
                                    {{ $product->quantity_in_stock }}
                                </span>
                            </td>
                            <td>{{ $product->stock_alert_threshold }}</td>
                            <td>
                                @if($product->quantity_in_stock <= 0)
                                    <span class="badge bg-danger">Rupture</span>
                                @else
                                    <span class="badge bg-warning">Stock faible</span>
                                @endif
                            </td>
                            <td>{{ number_format($product->purchase_price, 0, ',', ' ') }} FCFA</td>
                            <td>
                                <a href="{{ route('admin.products.stock-entry', $product) }}" class="btn btn-sm btn-success">
                                    <i class="bi bi-plus-circle"></i> Réapprovisionner
                                </a>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    @endforeach
@else
<div class="alert alert-success">
    <i class="bi bi-check-circle"></i> Aucun produit en stock faible !
</div>
@endif
@endsection
