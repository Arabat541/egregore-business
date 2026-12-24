/*
 * Couche mobile d'EGREGORE BUSINESS : petits comportements pour le téléphone (< 768 px).
 * Sans dépendance ; ne fait rien tant que l'écran fait 768 px ou plus.
 *
 * Tableaux → fiches : chaque tableau de liste de la page reçoit la classe « table-cards »
 * et chaque cellule l'étiquette de sa colonne (data-label, tirée du <th>) ; mobile.css
 * en fait une pile de fiches. Restent des tableaux : ceux d'une fenêtre (.modal), ceux
 * sans <thead>, ceux qui contiennent des champs de saisie (panier, inventaire…), et
 * ceux marqués à la main avec la classe « table-keep ».
 */
(function () {
    'use strict';

    var phone = window.matchMedia('(max-width: 767.98px)');

    /** Libellés des colonnes, en tenant compte des colspan de l'en-tête. */
    function headerLabels(table) {
        var labels = [];
        var row = table.tHead && table.tHead.rows[table.tHead.rows.length - 1];
        if (!row) return labels;
        Array.prototype.forEach.call(row.cells, function (th) {
            var text = th.textContent.replace(/\s+/g, ' ').trim();
            for (var i = 0; i < (th.colSpan || 1); i++) labels.push(text);
        });
        return labels;
    }

    function hasEditableField(table) {
        var fields = table.querySelectorAll('tbody input, tbody select, tbody textarea');
        // Les champs cachés des petits formulaires (jeton, _method des boutons Supprimer) ne comptent pas.
        return Array.prototype.some.call(fields, function (f) { return f.type !== 'hidden'; });
    }

    /** Cellule faite seulement de boutons ou de liens : elle passe en pied de fiche. */
    function isActionCell(td) {
        var controls = td.querySelectorAll('a, button');
        if (!controls.length) return false;
        var text = td.textContent;
        Array.prototype.forEach.call(controls, function (c) { text = text.replace(c.textContent, ''); });
        return text.trim() === '';
    }

    function labelRow(tr, labels, columns) {
        var index = 0;
        var titled = false;
        var cells = tr.cells;
        Array.prototype.forEach.call(cells, function (td, i) {
            var span = td.colSpan || 1;
            if (span >= columns && cells.length === 1) {
                td.classList.add('card-empty'); // ligne « aucun résultat »
                return;
            }
            td.setAttribute('data-label', labels[index] || '');
            index += span;
            var hidden = td.classList.contains('d-none') || td.offsetParent === null && td.classList.contains('d-md-table-cell');
            if (!titled && !hidden && td.textContent.trim() !== '') {
                td.classList.add('card-title');
                titled = true;
            } else if (i === cells.length - 1 && isActionCell(td)) {
                td.classList.add('card-actions');
            }
        });
    }

    function cardify(table) {
        if (table.dataset.cardsReady || table.closest('.modal') || table.classList.contains('table-keep')) return;
        if (!table.tHead || hasEditableField(table)) return;
        var labels = headerLabels(table);
        if (!labels.length) return;

        table.dataset.cardsReady = '1';
        table.classList.add('table-cards');
        var label = function (tr) { if (tr.cells) labelRow(tr, labels, labels.length); };

        Array.prototype.forEach.call(table.tBodies, function (tbody) {
            Array.prototype.forEach.call(tbody.rows, label);
            // Lignes ajoutées plus tard (listes rechargées en AJAX) : étiquetées aussi.
            new MutationObserver(function (changes) {
                changes.forEach(function (change) {
                    Array.prototype.forEach.call(change.addedNodes, function (node) {
                        if (node.nodeName === 'TR') label(node);
                    });
                });
            }).observe(tbody, { childList: true });
        });
        if (table.tFoot) Array.prototype.forEach.call(table.tFoot.rows, label);
    }

    /* ── Filtres repliés : [data-mobile-filters] caché derrière un bouton « Filtres (n) ». ── */
    function activeFilterCount(box) {
        // Actif = présent dans l'adresse avec une valeur (les valeurs par défaut du formulaire ne comptent pas).
        var query = new URLSearchParams(window.location.search);
        var names = {};
        box.querySelectorAll('[name]').forEach(function (f) {
            if (f.type !== 'hidden' && f.name !== 'page' && query.get(f.name)) names[f.name] = true;
        });
        return Object.keys(names).length;
    }

    function collapseFilters(box) {
        if (box.dataset.filtersReady) return;
        box.dataset.filtersReady = '1';
        var count = activeFilterCount(box);
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-outline-secondary w-100 mb-3 d-md-none mobile-filters-toggle';
        button.setAttribute('aria-expanded', 'false');
        button.innerHTML = '<i class="bi bi-funnel"></i> Filtres' + (count ? ' (' + count + ')' : '');
        button.addEventListener('click', function () {
            var open = box.classList.toggle('mobile-filters-open');
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        box.parentNode.insertBefore(button, box);
        box.classList.add('mobile-filters');
        // Raccourcis de période ([data-mobile-keep]) : une copie reste visible au-dessus du bouton.
        box.querySelectorAll('[data-mobile-keep]').forEach(function (keep) {
            var copy = keep.cloneNode(true);
            copy.removeAttribute('data-mobile-keep');
            var row = document.createElement('div');
            row.className = 'mobile-scroll-x mb-2 d-md-none';
            row.appendChild(copy);
            box.parentNode.insertBefore(row, button);
        });
    }

    /* ── Sections repliables : toucher l'en-tête d'une carte [data-mobile-collapse]. ── */
    function makeCollapsible(card) {
        var header = card.querySelector('.card-header');
        if (card.dataset.collapseReady || !header) return;
        card.dataset.collapseReady = '1';
        header.setAttribute('role', 'button');
        header.setAttribute('tabindex', '0');
        header.setAttribute('aria-expanded', 'true');
        var toggle = function () {
            var closed = card.classList.toggle('mobile-collapsed');
            header.setAttribute('aria-expanded', closed ? 'false' : 'true');
        };
        header.addEventListener('click', toggle);
        header.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); }
        });
    }

    // Champ obligatoire dans une section repliée : on la rouvre, sinon l'envoi échoue sans rien montrer.
    document.addEventListener('invalid', function (e) {
        var card = e.target.closest && e.target.closest('[data-mobile-collapse].mobile-collapsed');
        if (!card) return;
        card.classList.remove('mobile-collapsed');
        var header = card.querySelector('.card-header');
        if (header) header.setAttribute('aria-expanded', 'true');
    }, true);

    /* ── Barre d'action fixe : recopie d'un texte (total) et de l'état d'un bouton. ── */
    function mirror(el) {
        var text = el.getAttribute('data-mirror');
        var state = el.getAttribute('data-mirror-disabled');
        var src = text && document.querySelector(text);
        if (src) {
            var copy = function () { el.textContent = src.textContent.trim(); };
            copy();
            new MutationObserver(copy).observe(src, { childList: true, characterData: true, subtree: true });
        }
        var btn = state && document.querySelector(state);
        if (btn) {
            var sync = function () { el.disabled = btn.disabled; };
            sync();
            new MutationObserver(sync).observe(btn, { attributes: true, attributeFilter: ['disabled'] });
        }
    }
    document.querySelectorAll('[data-mirror], [data-mirror-disabled]').forEach(mirror);

    /* ── Claviers : pavé numérique sur les champs nombre (montants, quantités). ── */
    function setKeyboard(input) {
        if (input.type !== 'number' || input.hasAttribute('inputmode')) return;
        var step = input.getAttribute('step') || '';
        input.setAttribute('inputmode', step === 'any' || step.indexOf('.') !== -1 ? 'decimal' : 'numeric');
    }
    // Avant que le clavier s'ouvre, y compris pour les champs ajoutés après le chargement (panier).
    document.addEventListener('focusin', function (e) { if (phone.matches) setKeyboard(e.target); });

    function cardifyAll() {
        if (!phone.matches) return;
        document.querySelectorAll('.page-body table.table').forEach(cardify);
        document.querySelectorAll('[data-mobile-filters]').forEach(collapseFilters);
        document.querySelectorAll('[data-mobile-collapse]').forEach(makeCollapsible);
        document.querySelectorAll('input[type=number]').forEach(setKeyboard);
    }

    cardifyAll();
    // Téléphone tourné ou fenêtre réduite sous 768 px après le chargement.
    if (phone.addEventListener) phone.addEventListener('change', cardifyAll);
})();
