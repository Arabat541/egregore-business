@extends('layouts.app')

@section('title', 'Gestion des produits')

@section('sidebar')
    @include('admin.partials.sidebar')
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3"><i class="bi bi-box-seam"></i> Gestion des produits</h1>
    <div>
        <a href="{{ route('admin.products.pdf', array_filter(request()->except('page'), 'filled')) }}" class="btn btn-danger me-2"
           title="Tous les prix, le stock et sa valeur, avec les filtres en cours">
            <i class="bi bi-file-pdf"></i> PDF complet
        </a>
        <div class="dropdown d-inline-block me-2">
            <button class="btn btn-success dropdown-toggle" type="button" data-bs-toggle="dropdown">
                <i class="bi bi-file-pdf"></i> Liste des prix
            </button>
            <ul class="dropdown-menu">
                @if(collect(request()->except('page'))->filter(fn($v) => filled($v))->isNotEmpty())
                <li><a class="dropdown-item fw-bold" href="{{ route('admin.products.prices-pdf', request()->except('page')) }}">
                    <i class="bi bi-funnel"></i> Selon les filtres en cours
                </a></li>
                <li><hr class="dropdown-divider"></li>
                @endif
                <li><a class="dropdown-item" href="{{ route('admin.products.prices-pdf') }}">
                    <i class="bi bi-shop"></i> Toutes les boutiques
                </a></li>
                <li><hr class="dropdown-divider"></li>
                @foreach($shops as $shop)
                <li><a class="dropdown-item" href="{{ route('admin.products.prices-pdf', ['shop_id' => $shop->id]) }}">
                    <i class="bi bi-shop-window"></i> {{ $shop->name }}
                </a></li>
                @endforeach
            </ul>
        </div>
        <a href="{{ route('admin.products.low-stock') }}" class="btn btn-warning me-2">
            <i class="bi bi-exclamation-triangle"></i> Stock faible
        </a>
        <a href="{{ route('admin.products.create') }}" class="btn btn-primary">
            <i class="bi bi-plus-circle"></i> Nouveau produit
        </a>
    </div>
</div>

<!-- Filtres -->
<div class="card mb-4">
    <div class="card-body">
        <form data-mobile-filters action="{{ route('admin.products.index') }}" method="GET" class="row g-3">
            <div class="col-md-2">
                <input type="text" class="form-control" name="search" 
                       placeholder="Rechercher..." value="{{ request('search') }}">
            </div>
            <div class="col-md-2">
                <select class="form-select" name="shop_id">
                    <option value="">Toutes boutiques</option>
                    @foreach($shops as $shop)
                        <option value="{{ $shop->id }}" {{ request('shop_id') == $shop->id ? 'selected' : '' }}>
                            {{ $shop->name }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select" name="category">
                    <option value="">Toutes catégories</option>
                    @foreach($categories as $category)
                        <option value="{{ $category->id }}" {{ request('category') == $category->id ? 'selected' : '' }}>
                            {{ $category->name }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select" name="stock_status">
                    <option value="">Tous stocks</option>
                    <option value="in_stock" {{ request('stock_status') === 'in_stock' ? 'selected' : '' }}>En stock</option>
                    <option value="low_stock" {{ request('stock_status') === 'low_stock' ? 'selected' : '' }}>Stock faible</option>
                    <option value="out_of_stock" {{ request('stock_status') === 'out_of_stock' ? 'selected' : '' }}>Rupture</option>
                    <option value="to_order" {{ request('stock_status') === 'to_order' ? 'selected' : '' }}>Faible ou rupture</option>
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select" name="supplier_id">
                    <option value="">Tous fournisseurs</option>
                    <option value="none" {{ request('supplier_id') === 'none' ? 'selected' : '' }}>Sans fournisseur</option>
                    @php
                        $allSuppliers = \App\Models\Supplier::active()->orderBy('company_name')->get();
                    @endphp
                    @foreach($allSuppliers as $supplier)
                        <option value="{{ $supplier->id }}" {{ request('supplier_id') == $supplier->id ? 'selected' : '' }}>
                            {{ $supplier->company_name }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select" name="brand" aria-label="Marque">
                    <option value="">Toutes marques</option>
                    @foreach($brands as $brand)
                        <option value="{{ $brand }}" {{ request('brand') === $brand ? 'selected' : '' }}>{{ $brand }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select" name="status" aria-label="Statut">
                    <option value="">Actifs et inactifs</option>
                    <option value="active" {{ request('status') === 'active' ? 'selected' : '' }}>Actifs</option>
                    <option value="inactive" {{ request('status') === 'inactive' ? 'selected' : '' }}>Inactifs</option>
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select" name="activity" aria-label="Toutes les sorties">
                    <option value="">Toutes les sorties</option>
                    @foreach($activities as $value => $label)
                        <option value="{{ $value }}" {{ request('activity') === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select" name="price_check" aria-label="Contrôle des prix">
                    <option value="">Contrôle des prix</option>
                    @foreach($priceChecks as $value => $label)
                        <option value="{{ $value }}" {{ request('price_check') === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <div class="input-group">
                    <input type="number" min="0" class="form-control" name="price_min" placeholder="Prix ≥" aria-label="Prix de vente minimum" value="{{ request('price_min') }}">
                    <input type="number" min="0" class="form-control" name="price_max" placeholder="Prix ≤" aria-label="Prix de vente maximum" value="{{ request('price_max') }}">
                </div>
            </div>
            <div class="col-md-2">
                <select class="form-select" name="sort" aria-label="Trier par…">
                    <option value="">Trier par…</option>
                    @foreach($sorts as $value => $label)
                        <option value="{{ $value }}" {{ request('sort') === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-primary flex-grow-1">
                    <i class="bi bi-search"></i> Filtrer
                </button>
                <a href="{{ route('admin.products.index') }}" class="btn btn-outline-secondary"
                   title="Réinitialiser les filtres" aria-label="Réinitialiser les filtres">
                    <i class="bi bi-arrow-counterclockwise"></i>
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <p class="text-muted small mb-2">{{ $products->total() }} {{ $products->total() > 1 ? 'produits' : 'produit' }}</p>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Nom</th>
                        <th>Boutique</th>
                        <th>Catégorie</th>
                        <th>Fournisseur</th>
                        <th>Prix</th>
                        <th>Stock</th>
                        <th>Statut</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($products as $product)
                    <tr>
                        <td><code>{{ $product->sku ?: '-' }}</code></td>
                        <td>
                            <strong>{{ $product->name }}</strong>
                        </td>
                        <td>
                            @if($product->shop)
                                <span class="badge bg-info">{{ $product->shop->name }}</span>
                            @else
                                <span class="text-muted">-</span>
                            @endif
                        </td>
                        <td>
                            <span class="badge bg-secondary">{{ $product->category->name ?? '-' }}</span>
                        </td>
                        <td>
                            @php
                                $cheapestSupplier = $product->cheapest_supplier;
                            @endphp
                            @if($cheapestSupplier)
                                <a href="{{ route('admin.suppliers.show', $cheapestSupplier->supplier) }}" 
                                   class="text-decoration-none" title="Voir le fournisseur">
                                    <i class="bi bi-trophy-fill text-warning me-1"></i>
                                    <small>{{ Str::limit($cheapestSupplier->supplier->company_name, 15) }}</small>
                                </a>
                                <small class="text-success d-block">{{ number_format($cheapestSupplier->unit_price, 0, ',', ' ') }} F</small>
                            @else
                                <span class="text-muted">-</span>
                            @endif
                        </td>
                        <td>{{ number_format($product->normal_price, 0, ',', ' ') }} F</td>
                        <td>
                            <span class="badge bg-{{ $product->quantity_in_stock <= 0 ? 'danger' : ($product->quantity_in_stock <= $product->stock_alert_threshold ? 'warning' : 'success') }}">
                                {{ $product->quantity_in_stock }}
                            </span>
                        </td>
                        <td>
                            @if($product->is_active)
                                <span class="badge bg-success">Actif</span>
                            @else
                                <span class="badge bg-danger">Inactif</span>
                            @endif
                        </td>
                        <td>
                            <div class="btn-group">
                                <a href="{{ route('admin.products.show', $product) }}" class="btn btn-sm btn-outline-info" title="Voir">
                                    <i class="bi bi-eye"></i>
                                </a>
                                <a href="{{ route('admin.products.edit', $product) }}" class="btn btn-sm btn-outline-primary" title="Modifier">
                                    <i class="bi bi-pencil"></i>
                                </a>
                                <a href="{{ route('admin.products.stock-entry', $product) }}" class="btn btn-sm btn-outline-success" title="Entrée stock">
                                    <i class="bi bi-plus-circle"></i>
                                </a>
                                <button type="submit" form="delete-product-{{ $product->id }}" class="btn btn-sm btn-outline-danger" title="Supprimer"
                                        data-confirm="Supprimer ce produit ? Il n'apparaîtra plus dans le catalogue ni à la caisse. (Possible seulement si son stock est à zéro.)" data-confirm-ok="Supprimer le produit" data-confirm-cancel="Garder" data-confirm-danger>
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                            <form id="delete-product-{{ $product->id }}" action="{{ route('admin.products.destroy', $product) }}" method="POST" class="d-none">
                                @csrf
                                @method('DELETE')
                            </form>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="9"><x-empty-state compact title="Aucun produit trouvé" /></td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $products->appends(request()->query())->links() }}
    </div>
</div>
@endsection
