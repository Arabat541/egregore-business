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

    function cardifyAll() {
        if (!phone.matches) return;
        document.querySelectorAll('.page-body table.table').forEach(cardify);
    }

    cardifyAll();
    // Téléphone tourné ou fenêtre réduite sous 768 px après le chargement.
    if (phone.addEventListener) phone.addEventListener('change', cardifyAll);
})();
