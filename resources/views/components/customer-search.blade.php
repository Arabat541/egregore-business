{{--
    Composant : choix d'un client en tapant (prénom, nom ou téléphone).
    Envoie customer_id via un champ caché. Accents et majuscules ignorés ; tous les mots doivent correspondre.
    Usage : <x-customer-search :customers="$customers" :selected="old('customer_id', $repair->customer_id ?? null)" />
    Ajout depuis une autre fenêtre : window.customerPicker.choose({ id, label })
--}}
@props(['customers', 'selected' => null])
@php
    $customerList = $customers->map(fn($c) => ['id' => $c->id, 'label' => $c->full_name . ' - ' . $c->phone])->values();
    $current      = $customerList->firstWhere('id', (int) $selected);
@endphp
<label for="customerSearch" class="form-label">Client <span class="text-danger">*</span></label>
<div class="position-relative">
    <input type="text" id="customerSearch" class="form-control @error('customer_id') is-invalid @enderror"
           placeholder="Tapez le prénom, le nom ou le téléphone" autocomplete="off"
           role="combobox" aria-expanded="false" aria-controls="customerResults"
           value="{{ $current['label'] ?? '' }}">
    <input type="hidden" name="customer_id" id="customerId" value="{{ $current['id'] ?? '' }}">
    <div id="customerResults" class="list-group position-absolute w-100 shadow d-none" role="listbox"
         style="z-index:1050; max-height:280px; overflow-y:auto;"></div>
    <div class="invalid-feedback">@error('customer_id'){{ $message }}@else Choisissez un client dans la liste ou créez-le.@enderror</div>
</div>
<script>
(function () {
    const CUSTOMERS = @json($customerList);
    const search  = document.getElementById('customerSearch');
    const hidden  = document.getElementById('customerId');
    const results = document.getElementById('customerResults');
    const norm = s => (s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    let matches = [], active = -1;

    function close() {
        results.classList.add('d-none');
        search.setAttribute('aria-expanded', 'false');
        active = -1;
    }
    function choose(c) {
        if (!CUSTOMERS.some(x => x.id === c.id)) CUSTOMERS.push(c);
        hidden.value = c.id;
        search.value = c.label;
        search.classList.remove('is-invalid');
        close();
    }
    function render() {
        results.innerHTML = '';
        if (!matches.length) {
            results.innerHTML = '<div class="list-group-item text-muted small">Aucun client trouvé — utilisez « Nouveau client ».</div>';
        }
        matches.forEach((c, i) => {
            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'list-group-item list-group-item-action' + (i === active ? ' active' : '');
            item.setAttribute('role', 'option');
            item.textContent = c.label;
            item.addEventListener('mousedown', e => { e.preventDefault(); choose(c); });
            results.appendChild(item);
        });
        results.classList.remove('d-none');
        search.setAttribute('aria-expanded', 'true');
        const el = results.children[active];
        if (el) el.scrollIntoView({ block: 'nearest' });
    }
    search.addEventListener('input', function () {
        hidden.value = '';
        const words = norm(this.value).split(/\s+/).filter(Boolean);
        if (!words.length) { close(); return; }
        matches = CUSTOMERS.filter(c => { const l = norm(c.label); return words.every(w => l.includes(w)); }).slice(0, 20);
        active = matches.length ? 0 : -1;
        render();
    });
    search.addEventListener('keydown', function (e) {
        const open = !results.classList.contains('d-none');
        if (e.key === 'ArrowDown' && open && matches.length) { e.preventDefault(); active = (active + 1) % matches.length; render(); }
        else if (e.key === 'ArrowUp' && open && matches.length) { e.preventDefault(); active = (active - 1 + matches.length) % matches.length; render(); }
        else if (e.key === 'Enter') { e.preventDefault(); if (open && matches[active]) choose(matches[active]); }
        else if (e.key === 'Escape') { close(); }
    });
    search.addEventListener('blur', close);
    // Pas de client choisi : on bloque l'envoi et on montre le champ.
    search.form.addEventListener('submit', function (e) {
        if (!hidden.value) {
            e.preventDefault();
            e.stopImmediatePropagation();
            search.classList.add('is-invalid');
            search.focus();
        }
    }, true);

    window.customerPicker = { choose };
})();
</script>
