@extends('layouts.app')

@section('title', 'Nouvelle vente')

@section('sidebar')
    @include('cashier.partials.sidebar')
@endsection

@section('content')
@push('styles')
<style>
    /* Téléphone : chaque article du panier devient une fiche (nom · retirer / − qté + · total / remise). */
    @@media (max-width: 767.98px) {
        #cartTable thead { display: none; }
        #cartTable tbody tr:not(#emptyCartRow) {
            display: grid;
            grid-template-columns: 1fr auto;
            grid-template-areas: "name del" "qty total" "disc disc";
            align-items: center;
            gap: .5rem .75rem;
            padding: .75rem .875rem;
            border-bottom: 1px solid #e2e8f0;
        }
        #cartTable tbody tr:not(#emptyCartRow) > td { padding: 0 !important; border: 0; box-shadow: none; }
        #cartTable td:nth-child(2) { grid-area: name; font-size: 1rem; font-weight: 600; }
        #cartTable td:nth-child(3) { grid-area: qty; }
        #cartTable td:nth-child(5) { grid-area: disc; display: flex; align-items: center; gap: .5rem; }
        #cartTable td:nth-child(5)::before { content: "Remise (F)"; color: #64748b; font-size: .85rem; }
        #cartTable td:nth-child(6) { grid-area: total; font-size: 1.05rem; }
        #cartTable td:nth-child(7) { grid-area: del; }
        #cartTable .cart-qty  { width: 64px !important; }
        #cartTable .cart-disc { width: 110px !important; }
        #cartTable .cart-step, #cartTable td:nth-child(7) .btn { width: 44px; height: 44px; font-size: 1.25rem; line-height: 1; }
    }
</style>
@endpush
<div class="d-flex justify-content-between align-items-center mb-2">
    <h1 class="h3 mb-0"><i class="bi bi-cart-plus"></i> Nouvelle vente</h1>
    <span class="badge bg-secondary fs-6" id="cartCount">0 article</span>
</div>



<form action="{{ route('cashier.sales.store') }}" method="POST" id="saleForm">
    @csrf

    {{-- 1. Barre client ──────────────────────────────────────── --}}
    <div class="card mb-2 border-0 shadow-sm">
        <div class="card-body py-3">
            <div class="row align-items-center g-3">
                <div class="col-auto">
                    <select class="form-select form-select-lg" name="client_type" id="clientType" style="width:auto;">
                        <option value="walk-in">Client comptoir</option>
                        <option value="customer">Client enregistré</option>
                        <option value="reseller">Réparateur</option>
                    </select>
                </div>
                <div class="col-md-5 d-none" id="customerSection">
                    <div class="input-group">
                        <select class="form-select form-select-lg" name="customer_id" id="customerSelect">
                            <option value="">— Choisir un client —</option>
                            @foreach($customers as $customer)
                                <option value="{{ $customer->id }}">{{ $customer->full_name }} — {{ $customer->phone }}</option>
                            @endforeach
                        </select>
                        <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-toggle="modal" data-bs-target="#newCustomerModal" title="Nouveau client" aria-label="Nouveau client">
                            <i class="bi bi-person-plus"></i>
                        </button>
                    </div>
                </div>
                <div class="col-md-5 d-none" id="resellerSection">
                    <div class="position-relative">
                        <div class="input-group">
                            <input type="text" id="resellerSearch" class="form-control form-control-lg"
                                   placeholder="Rechercher réparateur..." autocomplete="off">
                            <span class="input-group-text fw-bold fs-6" id="availableCredit"
                                  style="min-width:130px;">—</span>
                        </div>
                        <input type="hidden" name="reseller_id" id="resellerIdInput">
                        <div id="resellerDropdown"
                             style="display:none; position:absolute; top:100%; left:0; right:0; z-index:1050;
                                    background:#fff; border:1px solid var(--bs-border-color); border-radius:0 0 6px 6px;
                                    max-height:280px; overflow-y:auto; box-shadow:0 4px 12px rgba(0,0,0,.1);">
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- 2. Barre saisie produit (style Sage) ─────────────────── --}}
    <div class="card mb-2 border-0 shadow-sm">
        <div class="card-body py-3">
            <div class="row g-3 align-items-center">
                <div class="col">
                    <div class="position-relative" id="productSearchWrapper">
                        <input type="text" id="productSearch" class="form-control form-control-lg"
                               placeholder="Référence, nom ou catégorie..." autofocus autocomplete="off"
                               style="font-size:1.1rem;">
                        <div id="productDropdown"
                             style="display:none; position:absolute; top:100%; left:0; right:0; z-index:1050;
                                    background:#fff; border:1px solid var(--bs-border-color); border-radius:0 0 6px 6px;
                                    max-height:360px; overflow-y:auto; box-shadow:0 4px 12px rgba(0,0,0,.1);">
                        </div>
                    </div>
                </div>
                <div class="col-auto d-flex align-items-center gap-2">
                    <label for="qtyInput" class="mb-0 text-muted fw-semibold">Qté</label>
                    <input type="number" id="qtyInput" class="form-control form-control-lg text-center"
                           value="1" min="1" style="width:90px;">
                    <button type="button" class="btn btn-primary btn-lg d-none" id="qtyAddBtn" title="Ajouter au panier (Entrée)">
                        <i class="bi bi-plus-lg"></i> Ajouter
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- Alerte panier ────────────────────────────────────────── --}}
    <div id="cartAlert" class="alert alert-danger alert-dismissible py-2 small mb-2" style="display:none">
        <button type="button" class="btn-close btn-sm" onclick="hideCartAlert()" aria-label="Fermer"></button>
        <span id="cartAlertMsg"></span>
    </div>

    {{-- 3. Tableau articles (style Sage) ─────────────────────── --}}
    <div class="card mb-2 border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-keep table-hover mb-0 fs-6" id="cartTable">
                <thead style="background:#2c3e50; color:#fff;">
                    <tr>
                        <th class="d-none d-md-table-cell" style="width:12%; padding:.75rem 1rem;">Référence</th>
                        <th style="padding:.75rem 1rem;">Désignation</th>
                        <th class="text-center" style="width:110px; padding:.75rem 1rem;"><span class="d-none d-md-inline">Quantité</span><span class="d-md-none">Qté</span></th>
                        <th class="text-end d-none d-md-table-cell" style="width:140px; padding:.75rem 1rem;">P.U. TTC</th>
                        <th class="text-end" style="width:120px; padding:.75rem 1rem;"><span class="d-none d-md-inline">Remise (F)</span><span class="d-md-none">Rem.</span></th>
                        <th class="text-end" style="width:150px; padding:.75rem 1rem;"><span class="d-none d-md-inline">Montant TTC</span><span class="d-md-none">Total</span></th>
                        <th style="width:52px;"><span class="visually-hidden">Retirer</span></th>
                    </tr>
                </thead>
                <tbody id="cartItems">
                    <tr id="emptyCartRow">
                        <td colspan="7" class="text-center text-muted py-5">
                            <i class="bi bi-cart3 fs-2 d-block mb-2"></i>
                            Aucun article — recherchez un produit ci-dessus
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    {{-- 4. Barre paiement + Total TTC (style Sage) ───────────── --}}
    <div class="card border-0 shadow-sm">
        <div class="card-body py-3">
            <div class="row g-3 align-items-start">

                {{-- Remise + mode + notes --}}
                <div class="col-md-4">
                    <button type="button" class="btn btn-outline-secondary w-100 mb-3 d-md-none" data-bs-toggle="collapse"
                            data-bs-target=".sale-extra" aria-expanded="false">
                        <i class="bi bi-sliders"></i> Remise et notes
                    </button>
                    <div class="mb-3 collapse d-md-block sale-extra">
                        <label for="discountAmount" class="form-label fw-semibold">Remise globale (FCFA)</label>
                        <input type="number" class="form-control form-control-lg" name="discount_amount"
                               id="discountAmount" value="0" min="0" step="100" oninput="calculateTotals()">
                        <div id="discountError" class="text-danger small mt-1" style="display:none"></div>
                    </div>
                    <div class="mb-3">
                        <label for="paymentMethod" class="form-label fw-semibold">Mode de paiement</label>
                        <select class="form-select form-select-lg" name="payment_method_id" id="paymentMethod" required>
                            @foreach($paymentMethods as $method)
                                <option value="{{ $method->id }}">{{ $method->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="collapse d-md-block sale-extra">
                        <label class="form-label fw-semibold">Notes</label>
                        <textarea aria-label="Notes" class="form-control" name="notes" rows="2" placeholder="Notes optionnelles…"></textarea>
                    </div>
                </div>

                {{-- Montant reçu + monnaie --}}
                <div class="col-md-3">
                    {{-- Réparateur : à cocher d'un coup d'œil, juste avant de saisir le montant reçu --}}
                    <div class="form-check form-switch border border-2 border-warning rounded bg-warning-subtle py-2 ps-5 pe-3 mb-3 d-none" id="creditSection">
                        <input class="form-check-input" type="checkbox" role="switch" name="is_credit" id="isCredit" value="1"
                               style="width:3em; height:1.5em; cursor:pointer;">
                        <label class="form-check-label fw-bold fs-5 ms-2" for="isCredit" style="cursor:pointer;">Vente à crédit</label>
                        <div class="small text-muted ms-2">Laisser un reste dû au réparateur</div>
                    </div>
                    <label for="paidAmount" class="form-label fw-semibold fs-5">Montant reçu (FCFA)</label>
                    <input type="number" class="form-control form-control-lg" name="paid_amount"
                           id="paidAmount" value="0" min="0" style="font-size:1.3rem;">
                    <div id="dueSection" class="mt-3 p-3 rounded text-center bg-warning-subtle" style="display:none;">
                        <div class="text-muted mb-1" id="dueLabel">Reste à crédit</div>
                        <div class="fw-bold text-danger" style="font-size:1.6rem;" id="dueAmount">0 FCFA</div>
                        <div class="small text-danger mt-1" id="dueHint"></div>
                    </div>
                    <div id="changeSection" class="mt-3 p-3 rounded text-center" style="display:none;">
                        <div class="text-muted mb-1">A rendre</div>
                        <div class="fw-bold text-success" style="font-size:2rem;" id="changeAmount">0 FCFA</div>
                    </div>
                </div>

                {{-- Total TTC (grand affichage Sage) --}}
                <div class="col-md-3">
                    <div id="subtotalRow" style="display:none;">
                        <div class="d-flex justify-content-between text-muted small mb-1">
                            <span>Sous-total</span><span id="subtotalAmount">0 FCFA</span>
                        </div>
                        <div class="d-flex justify-content-between text-success small mb-2" id="discountRow" style="display:none;">
                            <span>Remise</span><span id="discountDisplay">- 0 FCFA</span>
                        </div>
                    </div>
                    <div class="rounded p-4 text-center" style="background:#e8f4fd; border:2px solid var(--bs-primary);">
                        <div class="text-primary small fw-semibold mb-1 text-uppercase tracking-wide">Total TTC</div>
                        <div class="fw-bold text-primary" style="font-size:2.2rem; line-height:1;" id="totalAmount">0 FCFA</div>
                    </div>
                    <input type="hidden" name="total_amount" id="totalAmountInput" value="0">
                </div>

                {{-- Boutons --}}
                <div class="col-md-2 d-flex flex-column gap-2 pt-md-4">
                    <button type="submit" class="btn btn-success btn-lg fw-bold d-none d-md-block" id="submitSale" disabled>
                        <i class="bi bi-check-lg"></i> Valider
                    </button>
                    <button type="button" class="btn btn-outline-danger btn-sm" onclick="clearCart()">
                        <i class="bi bi-trash"></i> Vider
                    </button>
                </div>

            </div>
        </div>
    </div>

    <div id="cartInputs"></div>
</form>

{{-- Téléphone : total et Valider toujours visibles en bas (recopiés du bloc ci-dessus par mobile.js). --}}
<div class="mobile-action-bar d-md-none">
    <div class="mobile-action-total"><small>Total TTC</small><strong data-mirror="#totalAmount">0 FCFA</strong></div>
    <button type="submit" form="saleForm" class="btn btn-success btn-lg fw-bold" data-mirror-disabled="#submitSale" disabled>
        <i class="bi bi-check-lg"></i> Valider
    </button>
</div>

{{-- Modal nouveau client --}}
<div class="modal fade" id="newCustomerModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="{{ route('cashier.customers.store') }}" method="POST" id="newCustomerForm">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-person-plus"></i> Nouveau client</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Prénom</label>
                            <input aria-label="Prénom" type="text" class="form-control" name="first_name" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Nom <span class="text-muted small">(facultatif)</span></label>
                            <input aria-label="Nom" type="text" class="form-control" name="last_name">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Téléphone</label>
                        <input aria-label="Téléphone" type="tel" class="form-control" name="phone" required>
                    </div>
                    <div class="alert alert-danger small d-none mb-0" id="newCustomerError"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-primary">Créer</button>
                </div>
            </form>
        </div>
    </div>
</div>

@push('scripts')
<script>
const products = @json($products);
const resellersData = @json($resellersData);
let cart = [];

/* ── Formatage ──────────────────────────────────────────── */
function fmt(n) { return new Intl.NumberFormat('fr-FR').format(Math.round(n)); }
function esc(str) {
    return String(str)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;')
        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}
function showCartAlert(msg, type = 'danger') {
    const el = document.getElementById('cartAlert');
    el.className = `alert alert-${type} alert-dismissible mx-2 mt-2 py-2 small mb-0`;
    document.getElementById('cartAlertMsg').textContent = msg;
    el.style.display = 'block';
}
function hideCartAlert() { document.getElementById('cartAlert').style.display = 'none'; }

/* ── Prix selon type/quantité ───────────────────────────── */
// Un prix à 0 F compte comme non rempli (même règle que SaleService::calculateCorrectPrice).
const priceOf = value => parseFloat(value) || 0;
function getPriceForQuantity(product, quantity, clientType = null) {
    const type = clientType || document.getElementById('clientType').value;
    if (type !== 'reseller') return priceOf(product.normal_price);
    const qW = parseInt(product.qty_wholesale_min) || 10;
    const qS = parseInt(product.qty_semi_wholesale_min) || 3;
    if (quantity >= qW) return priceOf(product.wholesale_price) || priceOf(product.semi_wholesale_price) || priceOf(product.reseller_price);
    if (quantity >= qS) return priceOf(product.semi_wholesale_price) || priceOf(product.reseller_price);
    return priceOf(product.reseller_price);
}

function getPriceLabel(quantity, product) {
    if (document.getElementById('clientType').value !== 'reseller') return '';
    const qW = parseInt(product.qty_wholesale_min) || 10;
    const qS = parseInt(product.qty_semi_wholesale_min) || 3;
    if (quantity >= qW) return '<span class="badge bg-primary ms-1">gros</span>';
    if (quantity >= qS) return '<span class="badge bg-info ms-1">demi-gros</span>';
    return '<span class="badge bg-secondary ms-1">répar.</span>';
}

/* ── Recherche produit (dropdown) ───────────────────────── */
(function() {
    const searchEl  = document.getElementById('productSearch');
    const dropdown  = document.getElementById('productDropdown');

    function clientType() { return document.getElementById('clientType').value; }

    function renderProductDropdown(list) {
        if (list.length === 0) {
            dropdown.innerHTML = '<div class="px-3 py-2 text-muted small">Aucun produit trouvé</div>';
        } else {
            const type = clientType();
            dropdown.innerHTML = list.slice(0, 30).map(p => {
                const price    = getPriceForQuantity(p, 1, type);
                const inCart   = cart.find(i => i.product_id === p.id);
                const stockCls = p.quantity_in_stock > 5 ? 'text-success' : p.quantity_in_stock > 0 ? 'text-warning' : 'text-danger';
                const catName  = (p.category && p.category.name) ? esc(p.category.name) : '';
                const disabled = p.quantity_in_stock < 1;
                return `<div class="px-3 py-3 product-dd-item d-flex justify-content-between align-items-center"
                             style="cursor:${disabled ? 'not-allowed' : 'pointer'}; border-bottom:1px solid #f0f0f0;
                                    opacity:${disabled ? '.5' : '1'}; ${inCart ? 'background:#f0fff4;' : ''}"
                             data-id="${p.id}" data-disabled="${disabled ? '1' : '0'}">
                    <div>
                        <div class="fw-semibold" style="font-size:1rem;">${esc(p.name)}${inCart ? ' <span class="badge bg-success ms-1">✓ panier</span>' : ''}</div>
                        <div class="text-muted" style="font-size:.85rem;">
                            ${p.sku ? `<span class="me-2 font-monospace">${esc(p.sku)}</span>` : ''}
                            ${catName ? `<span class="badge bg-secondary me-1">${catName}</span>` : ''}
                            <span class="${stockCls}"><i class="bi bi-layers"></i> ${p.quantity_in_stock}</span>
                        </div>
                    </div>
                    <div class="text-end text-nowrap ms-3">
                        <div class="fw-semibold" style="font-size:1rem;">${fmt(price)} FCFA</div>
                        <span class="badge ${disabled ? 'bg-secondary' : 'bg-primary'} fs-6">${disabled ? 'Rupture' : '+ Ajouter'}</span>
                    </div>
                </div>`;
            }).join('');
            dropdown.querySelectorAll('.product-dd-item').forEach(el => {
                el.addEventListener('mousedown', function() {
                    if (this.dataset.disabled === '1') return;
                    const product = products.find(p => p.id === parseInt(this.dataset.id));
                    if (product) choosePendingProduct(product);
                });
            });
        }
        dropdown.style.display = 'block';
    }

    // Produit choisi dans la liste : le curseur passe à la quantité ; Entrée (ou « Ajouter »)
    // le met au panier puis revient à la recherche. Échap annule.
    const qtyEl  = document.getElementById('qtyInput');
    const addBtn = document.getElementById('qtyAddBtn');
    let pendingProduct = null;

    function choosePendingProduct(product) {
        pendingProduct = product;
        searchEl.value = product.name;
        dropdown.style.display = 'none';
        addBtn.classList.remove('d-none');
        // mousedown : attendre la fin du clic pour que le curseur reste dans la quantité
        setTimeout(() => { qtyEl.focus(); qtyEl.select(); }, 0);
    }

    function resetPending() {
        pendingProduct = null;
        addBtn.classList.add('d-none');
        qtyEl.value = 1;
        searchEl.value = '';
        searchEl.focus();
    }

    function addPendingProduct() {
        if (!pendingProduct) return;
        addToCart(pendingProduct, Math.max(1, parseInt(qtyEl.value) || 1));
        resetPending();
    }

    addBtn.addEventListener('click', addPendingProduct);

    qtyEl.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault(); // Entrée ajoute l'article, jamais l'envoi de la vente
            addPendingProduct();
        } else if (e.key === 'Escape' && pendingProduct) {
            e.preventDefault();
            resetPending();
        }
    });

    searchEl.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') e.preventDefault(); // Entrée dans la recherche n'envoie pas la vente
    });

    window.refreshProductDropdown = function() {
        if (pendingProduct) return; // nom du produit choisi affiché : pas de liste par-dessus
        const q = searchEl.value.trim();
        if (q.length > 0) renderProductDropdown(filterProducts(q));
    };

    searchEl.addEventListener('input', function() {
        if (pendingProduct) { pendingProduct = null; addBtn.classList.add('d-none'); } // elle retape : nouveau choix
        const q = this.value.toLowerCase().trim();
        if (!q) { dropdown.style.display = 'none'; return; }
        renderProductDropdown(filterProducts(q));
    });

    searchEl.addEventListener('focus', function() {
        if (this.value.trim() && !pendingProduct) renderProductDropdown(filterProducts(this.value.trim().toLowerCase()));
    });

    document.addEventListener('click', e => {
        if (!e.target.closest('#productSearchWrapper')) dropdown.style.display = 'none';
    });

    document.head.insertAdjacentHTML('beforeend', `<style>
        .product-dd-item:hover { background:#f8f9fa !important; }
    </style>`);
})();

function filterProducts(q) {
    return products.filter(p =>
        p.name.toLowerCase().includes(q) ||
        (p.sku && p.sku.toLowerCase().includes(q)) ||
        (p.category && p.category.name && p.category.name.toLowerCase().includes(q))
    );
}

/* ── Panier ─────────────────────────────────────────────── */

function addToCart(product, qty = 1) {
    const clientType = document.getElementById('clientType').value;
    if (!getPriceForQuantity(product, 1, clientType)) {
        showCartAlert(`"${product.name}" n'a pas de ${clientType === 'reseller' ? 'prix réparateur' : 'prix de vente'} défini.`);
        return;
    }
    const idx = cart.findIndex(i => i.product_id === product.id);
    if (idx !== -1) {
        const item = cart[idx];
        const newQty = item.quantity + qty;
        if (newQty > product.quantity_in_stock) { showCartAlert('Stock insuffisant !'); return; }
        item.quantity   = newQty;
        item.unit_price = getPriceForQuantity(product, newQty);
        cart.splice(idx, 1);
        cart.unshift(item);
    } else {
        if (product.quantity_in_stock < 1) { showCartAlert('Rupture de stock !'); return; }
        cart.unshift({
            product_id:          product.id,
            name:                product.name,
            quantity:            qty,
            unit_price:          getPriceForQuantity(product, qty, clientType),
            discount:            0,
            normal_price:        product.normal_price,
            reseller_price:      product.reseller_price,
            semi_wholesale_price:product.semi_wholesale_price,
            wholesale_price:     product.wholesale_price,
            qty_semi_wholesale_min: parseInt(product.qty_semi_wholesale_min) || 3,
            qty_wholesale_min:   parseInt(product.qty_wholesale_min) || 10,
            max_stock:           product.quantity_in_stock,
        });
    }
    renderCart();
    if (window.refreshProductDropdown) refreshProductDropdown();
}

function removeFromCart(index) {
    cart.splice(index, 1);
    renderCart();
    if (window.refreshProductDropdown) refreshProductDropdown();
}

function updateQuantity(index, qty) {
    const item = cart[index];
    qty = parseInt(qty);
    if (qty > 0 && qty <= item.max_stock) {
        item.quantity   = qty;
        const product   = products.find(p => p.id === item.product_id);
        if (product) item.unit_price = getPriceForQuantity(product, qty);
        const maxDiscount = item.unit_price * item.quantity - 1;
        if ((item.discount || 0) > maxDiscount) item.discount = 0;
        renderCart();
    }
}

function clearCart() {
    cart = [];
    renderCart();
}

function renderCart() {
    const tbody      = document.getElementById('cartItems');
    const cartInputs = document.getElementById('cartInputs');
    const countEl    = document.getElementById('cartCount');

    const total = cart.reduce((s, i) => s + i.quantity, 0);
    countEl.textContent = total + (total <= 1 ? ' article' : ' articles');

    if (cart.length === 0) {
        tbody.innerHTML = `<tr id="emptyCartRow">
            <td colspan="7" class="text-center text-muted py-5">
                <i class="bi bi-cart3 fs-2 d-block mb-2"></i>
                Aucun article — recherchez un produit ci-dessus
            </td>
        </tr>`;
        cartInputs.innerHTML = '';
        document.getElementById('submitSale').disabled = true;
        calculateTotals();
        return;
    }

    document.getElementById('submitSale').disabled = false;

    tbody.innerHTML = cart.map((item, i) => {
        const product = products.find(p => p.id === item.product_id);
        const sku     = product?.sku || '—';
        const label   = product ? getPriceLabel(item.quantity, product) : '';
        const lineTotal = item.quantity * item.unit_price - (item.discount || 0);
        return `<tr>
            <td class="font-monospace small text-muted d-none d-md-table-cell">${esc(sku)}</td>
            <td class="small">${esc(item.name)}${label}
                <div class="d-md-none text-muted">${fmt(item.unit_price)} F / u</div></td>
            <td class="text-center">
                <div class="d-flex d-md-block align-items-center gap-1">
                    <button type="button" class="btn btn-outline-secondary cart-step d-md-none" aria-label="Un de moins"
                            onclick="updateQuantity(${i}, ${item.quantity - 1})" ${item.quantity <= 1 ? 'disabled' : ''}>−</button>
                    <input type="number" class="form-control form-control-sm text-center cart-qty" aria-label="Quantité"
                           value="${item.quantity}" min="1" max="${item.max_stock}"
                           onchange="updateQuantity(${i}, this.value)" style="width:65px;">
                    <button type="button" class="btn btn-outline-secondary cart-step d-md-none" aria-label="Un de plus"
                            onclick="updateQuantity(${i}, ${item.quantity + 1})" ${item.quantity >= item.max_stock ? 'disabled' : ''}>+</button>
                </div>
            </td>
            <td class="text-end small text-muted text-nowrap d-none d-md-table-cell">${fmt(item.unit_price)} FCFA</td>
            <td class="text-end">
                <input type="number" class="form-control form-control-sm text-end cart-disc" aria-label="Remise"
                       value="${item.discount || 0}" min="0" max="${item.unit_price * item.quantity - 1}"
                       oninput="updateDiscount(${i}, this.value)"
                       placeholder="0" style="width:100px;" id="discountInput_${i}">
            </td>
            <td class="text-end small fw-bold text-nowrap" id="lineTotal_${i}">${fmt(lineTotal)} FCFA</td>
            <td class="text-center">
                <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeFromCart(${i})" title="Retirer du panier" aria-label="Retirer du panier">
                    <i class="bi bi-x"></i>
                </button>
            </td>
        </tr>`;
    }).join('');

    cartInputs.innerHTML = cart.map((item, i) => `
        <input type="hidden" name="items[${i}][product_id]" value="${item.product_id}">
        <input type="hidden" name="items[${i}][quantity]" value="${item.quantity}">
        <input type="hidden" name="items[${i}][unit_price]" value="${item.unit_price}">
        <input type="hidden" id="hiddenDiscount_${i}" name="items[${i}][discount]" value="${item.discount || 0}">
    `).join('');

    calculateTotals();
}

function updateDiscount(index, value) {
    const item = cart[index];
    const raw  = parseFloat(value) || 0;
    const max  = item.unit_price * item.quantity - 1;
    item.discount = Math.max(0, Math.min(raw, max));
    const lineTotal = item.unit_price * item.quantity - item.discount;
    const lineTotalEl = document.getElementById('lineTotal_' + index);
    if (lineTotalEl) lineTotalEl.textContent = fmt(lineTotal) + ' FCFA';
    const hiddenEl = document.getElementById('hiddenDiscount_' + index);
    if (hiddenEl) hiddenEl.value = item.discount;
    calculateTotals();
}

function calculateTotals() {
    const subtotal     = cart.reduce((s, i) => s + i.quantity * i.unit_price - (i.discount || 0), 0);
    const discountEl   = document.getElementById('discountAmount');
    const discountErr  = document.getElementById('discountError');
    let discountAmount = parseFloat(discountEl.value) || 0;

    if (subtotal > 0 && discountAmount >= subtotal) {
        const max     = subtotal - 1;
        discountEl.value = max;
        discountAmount   = max;
        discountErr.textContent = 'La remise ne peut pas être supérieure ou égale au sous-total.';
        discountErr.style.display = 'block';
    } else {
        discountErr.style.display = 'none';
    }

    const effectiveDiscount = Math.min(discountAmount, subtotal > 0 ? subtotal - 1 : 0);
    const total  = subtotal - effectiveDiscount;
    const paid   = parseFloat(document.getElementById('paidAmount').value) || 0;
    const change = paid - total;

    document.getElementById('totalAmount').textContent   = fmt(total) + ' FCFA';
    document.getElementById('totalAmountInput').value    = total;

    const discountRow  = document.getElementById('discountRow');
    const subtotalRow  = document.getElementById('subtotalRow');
    if (effectiveDiscount > 0) {
        discountRow.style.display = 'flex';
        subtotalRow.style.removeProperty('display');
        document.getElementById('subtotalAmount').textContent = fmt(subtotal) + ' FCFA';
        document.getElementById('discountDisplay').textContent = '- ' + fmt(effectiveDiscount) + ' FCFA';
    } else {
        discountRow.style.display = 'none';
        subtotalRow.style.display = 'none';
    }

    const changeSection = document.getElementById('changeSection');
    if (paid > 0 && paid >= total) {
        changeSection.style.removeProperty('display');
        document.getElementById('changeAmount').textContent = fmt(change) + ' FCFA';
    } else {
        changeSection.style.display = 'none';
    }

    // Reste dû : crédit voulu (case cochée) pour un réparateur, interdit sinon.
    const isReseller = document.getElementById('clientType').value === 'reseller';
    const isCredit   = document.getElementById('isCredit').checked;
    const due        = cart.length > 0 ? total - paid : 0;
    const dueSection = document.getElementById('dueSection');
    let blocked = false;
    if (due > 0) {
        dueSection.style.removeProperty('display');
        document.getElementById('dueAmount').textContent = fmt(due) + ' FCFA';
        if (isReseller) {
            document.getElementById('dueLabel').textContent = 'Reste à crédit';
            document.getElementById('dueHint').textContent  = isCredit ? '' : 'Cochez « Vente à crédit » pour laisser ce reste dû.';
            blocked = !isCredit;
        } else {
            document.getElementById('dueLabel').textContent = 'Montant reçu insuffisant';
            document.getElementById('dueHint').textContent  = 'Un client particulier paie comptant.';
            blocked = true;
        }
    } else {
        dueSection.style.display = 'none';
    }
    document.getElementById('submitSale').disabled = cart.length === 0 || blocked;
}
document.getElementById('isCredit').addEventListener('change', calculateTotals);

// Un seul envoi : un double toucher sur Valider n'enregistre pas la vente deux fois.
document.getElementById('saleForm').addEventListener('submit', () => { document.getElementById('submitSale').disabled = true; });
// Retour arrière du navigateur sur une page gardée en mémoire : Valider redevient utilisable.
window.addEventListener('pageshow', e => { if (e.persisted) calculateTotals(); });

/* ── Type de client ─────────────────────────────────────── */
document.getElementById('clientType').addEventListener('change', function() {
    const type = this.value;
    document.getElementById('customerSection').classList.toggle('d-none', type !== 'customer');
    document.getElementById('resellerSection').classList.toggle('d-none', type !== 'reseller');
    document.getElementById('creditSection').classList.toggle('d-none', type !== 'reseller');

    if (cart.length > 0) {
        const missing = cart.filter(i => {
            const p = products.find(p => p.id === i.product_id);
            return p && !getPriceForQuantity(p, 1, type);
        });
        if (missing.length > 0) {
            showCartAlert(`Produits sans ${type === 'reseller' ? 'prix réparateur' : 'prix de vente'} retirés : ` + missing.map(i => i.name).join(', '));
            cart = cart.filter(i => {
                const p = products.find(p => p.id === i.product_id);
                return p && getPriceForQuantity(p, 1, type);
            });
        }
    }

    cart.forEach(item => {
        const p = products.find(p => p.id === item.product_id);
        if (p) item.unit_price = getPriceForQuantity(p, item.quantity);
    });

    renderCart();
});

/* ── Recherche réparateur ───────────────────────────────── */
(function() {
    const searchEl   = document.getElementById('resellerSearch');
    const dropdown   = document.getElementById('resellerDropdown');
    const hiddenId   = document.getElementById('resellerIdInput');
    const creditEl   = document.getElementById('availableCredit');

    function renderDropdown(list) {
        if (list.length === 0) {
            dropdown.innerHTML = '<div class="px-3 py-2 text-muted small">Aucun réparateur trouvé</div>';
        } else {
            dropdown.innerHTML = list.map(r => `
                <div class="px-3 py-3 reseller-item"
                     style="cursor:pointer; border-bottom:1px solid #f0f0f0;"
                     data-id="${r.id}"
                     data-name="${esc(r.company_name)}"
                     data-credit="${r.credit}">
                    <div class="fw-semibold" style="font-size:1rem;">${esc(r.company_name)}</div>
                    <div class="text-muted" style="font-size:.88rem;">
                        ${esc(r.contact_name)} · ${esc(r.phone)}
                        &nbsp;·&nbsp;<span class="text-${r.credit > 0 ? 'success' : 'danger'}">${fmt(r.credit)} FCFA crédit</span>
                    </div>
                </div>`).join('');
            dropdown.querySelectorAll('.reseller-item').forEach(el => {
                el.addEventListener('mousedown', function() {
                    pickReseller(parseInt(this.dataset.id), this.dataset.name, parseFloat(this.dataset.credit));
                });
            });
        }
        dropdown.style.display = 'block';
    }

    function clearSelection() {
        hiddenId.value      = '';
        creditEl.textContent = '—';
        creditEl.className   = 'input-group-text fw-bold';
    }

    searchEl.addEventListener('focus', () => renderDropdown(resellersData));

    searchEl.addEventListener('input', function() {
        const q = this.value.toLowerCase().trim();
        if (!q) { clearSelection(); renderDropdown(resellersData); return; }
        renderDropdown(resellersData.filter(r =>
            r.company_name.toLowerCase().includes(q) ||
            r.contact_name.toLowerCase().includes(q) ||
            r.phone.includes(q)
        ));
    });

    document.addEventListener('click', e => {
        if (!e.target.closest('#resellerSection')) dropdown.style.display = 'none';
    });

    // hover styles via CSS class injection
    document.head.insertAdjacentHTML('beforeend', `<style>
        .reseller-item:hover { background:#f8f9fa; }
    </style>`);
})();

window.pickReseller = function(id, name, credit) {
    document.getElementById('resellerIdInput').value = id;
    document.getElementById('resellerSearch').value  = name;
    document.getElementById('resellerDropdown').style.display = 'none';
    const el = document.getElementById('availableCredit');
    el.textContent  = fmt(credit) + ' FCFA';
    el.className    = 'input-group-text fw-bold ' + (credit > 0 ? 'text-success' : 'text-danger');
    setTimeout(() => document.getElementById('productSearch').focus(), 0);
};

document.getElementById('resellerSearch').addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });

document.getElementById('paidAmount').addEventListener('input', calculateTotals);

/* ── Nouveau client : créé sans quitter la vente ─────────── */
document.getElementById('newCustomerForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    const errEl = document.getElementById('newCustomerError');
    errEl.classList.add('d-none');
    const res  = await fetch(this.action, {
        method: 'POST', body: new FormData(this),
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.customer) {
        errEl.textContent = data.errors ? Object.values(data.errors).flat().join(' ') : (data.message || 'Création impossible.');
        errEl.classList.remove('d-none');
        return;
    }
    const c = data.customer;
    const select = document.getElementById('customerSelect');
    let opt = select.querySelector(`option[value="${c.id}"]`);
    if (!opt) {
        opt = new Option(`${c.first_name} ${c.last_name || ''}`.trim() + ' — ' + c.phone, c.id);
        select.add(opt);
    }
    select.value = c.id;
    this.reset();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('newCustomerModal')).hide();
    showCartAlert(data.message || 'Client créé.', 'success');
});

/* ── Après un refus : on retrouve la saisie ─────────────── */
// Après un refus : la saisie ; depuis la fiche client : le client déjà choisi.
const oldInput = @json(session()->hasOldInput() ? old() : (request()->filled('customer_id') ? ['client_type' => 'customer', 'customer_id' => (string) request('customer_id')] : null));
function restoreOldInput() {
    if (!oldInput) return;
    const typeEl = document.getElementById('clientType');
    typeEl.value = oldInput.client_type || 'walk-in';
    typeEl.dispatchEvent(new Event('change'));
    if (oldInput.customer_id) document.getElementById('customerSelect').value = oldInput.customer_id;
    if (oldInput.reseller_id) {
        const r = resellersData.find(r => r.id === parseInt(oldInput.reseller_id));
        if (r) pickReseller(r.id, r.company_name, r.credit);
    }
    const missing = [];
    (oldInput.items || []).forEach(it => {
        const p = products.find(p => p.id === parseInt(it.product_id));
        if (!p) { missing.push(it.product_id); return; }
        addToCart(p, Math.min(parseInt(it.quantity) || 1, p.quantity_in_stock));
        const line = cart.find(i => i.product_id === p.id);
        if (line) line.discount = parseFloat(it.discount) || 0;
    });
    if (oldInput.payment_method_id) document.getElementById('paymentMethod').value = oldInput.payment_method_id;
    document.getElementById('paidAmount').value     = oldInput.paid_amount ?? 0;
    document.getElementById('discountAmount').value = oldInput.discount_amount ?? 0;
    document.querySelector('textarea[name="notes"]').value = oldInput.notes ?? '';
    document.getElementById('isCredit').checked = !!oldInput.is_credit;
    renderCart();
    if (missing.length) showCartAlert('Certains articles ne sont plus en stock et ont été retirés du panier.');
}

/* ── Init ───────────────────────────────────────────────── */
document.addEventListener('DOMContentLoaded', function() {
    renderCart();
    restoreOldInput();
});
</script>
@endpush
@endsection
