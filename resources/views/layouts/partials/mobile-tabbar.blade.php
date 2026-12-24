{{-- Barre d'onglets du téléphone (< 768 px) : les écrans les plus utilisés du rôle, à portée du pouce.
     « Plus » ouvre le menu complet (le même que le bouton ☰). --}}
@php
    $user = auth()->user();
    // [libellé, route, motif de la page active, icône]
    $tabs = match (true) {
        $user?->hasRole('caissiere') => [
            ['Accueil', 'cashier.dashboard', 'cashier.dashboard', 'bi-house'],
            ['Vente', 'cashier.sales.create', 'cashier.sales.create', 'bi-cart-plus'],
            ['Réparation', 'cashier.repairs.create', 'cashier.repairs.create', 'bi-tools'],
            ['Caisse', 'cashier.cash-register.index', 'cashier.cash-register.*', 'bi-cash-stack'],
        ],
        $user?->hasRole('technicien') => [
            ['Accueil', 'technician.dashboard', 'technician.dashboard', 'bi-house'],
            ['Réparations', 'technician.repairs.index', 'technician.repairs.*', 'bi-tools'],
            ['Déductions SAV', 'technician.sav-deductions', 'technician.sav-deductions', 'bi-exclamation-triangle'],
        ],
        $user?->hasRole('admin') => [
            ['Accueil', 'admin.dashboard', 'admin.dashboard', 'bi-house'],
            ['Rapports', 'admin.reports.index', 'admin.reports.*', 'bi-graph-up'],
            ['Produits', 'admin.products.index', 'admin.products.*', 'bi-box-seam'],
            ['Transferts', 'admin.stock-transfers.index', 'admin.stock-transfers.*', 'bi-arrow-left-right'],
        ],
        default => [],
    };
@endphp
@if($tabs)
<nav class="mobile-tabbar d-md-none d-print-none" aria-label="Navigation principale">
    @foreach($tabs as [$label, $route, $pattern, $icon])
        <a href="{{ route($route) }}" class="mobile-tab{{ request()->routeIs($pattern) ? ' active' : '' }}"@if(request()->routeIs($pattern)) aria-current="page"@endif>
            <i class="bi {{ $icon }}" aria-hidden="true"></i><span class="mobile-tab-label">{{ $label }}</span>
        </a>
    @endforeach
    <button type="button" class="mobile-tab" data-bs-toggle="offcanvas" data-bs-target="#appSidebar" aria-controls="appSidebar">
        <i class="bi bi-grid" aria-hidden="true"></i><span class="mobile-tab-label">Plus</span>
    </button>
</nav>
@endif
