@push('scripts')
<script>
// Un seul envoi par formulaire : un double clic n'enregistre pas l'opération deux fois.
document.querySelectorAll('form.js-once').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (form.dataset.sent) { e.preventDefault(); return; }
        form.dataset.sent = '1';
        // Un bouton désactivé n'envoie plus sa valeur : si le bouton cliqué en porte une
        // (ex. name="status" value="in_repair"), on la recopie dans un champ caché.
        if (e.submitter && e.submitter.name) {
            var hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = e.submitter.name;
            hidden.value = e.submitter.value;
            form.appendChild(hidden);
        }
        form.querySelectorAll('[type="submit"]').forEach(function (b) { b.disabled = true; });
    });
});
</script>
@endpush
