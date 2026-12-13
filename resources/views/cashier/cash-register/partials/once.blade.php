@push('scripts')
<script>
// Un seul envoi par formulaire : un double clic n'enregistre pas l'opération deux fois.
document.querySelectorAll('form.js-once').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (form.dataset.sent) { e.preventDefault(); return; }
        form.dataset.sent = '1';
        form.querySelectorAll('[type="submit"]').forEach(function (b) { b.disabled = true; });
    });
});
</script>
@endpush
