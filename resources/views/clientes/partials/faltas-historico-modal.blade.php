{{-- Modal «Situação no booking» (faltas e pré-pagamento): abre com qualquer botão [data-faltas-historico-url] --}}
<div class="modal fade" id="faltasHistoricoModal" tabindex="-1" aria-labelledby="faltasHistoricoTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="faltasHistoricoTitle">Situação no booking</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body" data-fh-body>
                <div class="text-muted small">A carregar…</div>
            </div>
        </div>
    </div>
</div>

<style>
    .fh-now { padding: .75rem .9rem; border-radius: var(--radius-md, .5rem); background: var(--background-color, #f6f7f9); }
    .fh-heading { font-size: .8125rem; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; color: var(--muted-color, #6b7280); margin: 1rem 0 .5rem; }
    .fh-level { display: inline-flex; align-items: center; padding: 1px 8px; border-radius: 999px; font-size: .75rem; font-weight: 600; background: #eef0f4; color: #374151; }
    .fh-level--full { background: #fee2e2; color: #b91c1c; }
    .fh-level--deposit { background: #fef3c7; color: #b45309; }
    .fh-level--warning { background: #e0f2fe; color: #0369a1; }
    .fh-level--none { background: #dcfce7; color: #15803d; }
    .fh-level--dot { width: 8px; height: 8px; padding: 0; margin-right: 8px; vertical-align: middle; }
    .fh-timeline { list-style: none; margin: 0; padding: 0; }
    .fh-item { display: flex; gap: .65rem; padding: .55rem 0; border-top: 1px solid var(--border-color, rgba(0,0,0,.06)); }
    .fh-item:first-child { border-top: 0; }
    .fh-icon { font-size: 1.1rem; margin-top: .1rem; color: var(--muted-color, #6b7280); }
    .fh-item--incident .fh-icon { color: #b91c1c; }
    .fh-item--reset .fh-icon { color: #15803d; }
    .fh-item--waived .fh-title, .fh-item--before_count .fh-title { color: var(--muted-color, #6b7280); }
    .fh-date { font-size: .75rem; color: var(--muted-color, #6b7280); font-variant-numeric: tabular-nums; }
    .fh-title { font-weight: 600; font-size: .875rem; }
    .fh-meta { font-size: .8125rem; color: var(--muted-color, #6b7280); }
    .fh-bookings { font-size: .8125rem; }
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var modalEl = document.getElementById('faltasHistoricoModal');
    if (!modalEl || !window.bootstrap) return;
    var body = modalEl.querySelector('[data-fh-body]');
    var title = modalEl.querySelector('#faltasHistoricoTitle');
    var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    var seq = 0;
    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-faltas-historico-url]');
        if (!btn) return;
        ev.preventDefault();
        var mySeq = ++seq;
        var name = btn.getAttribute('data-client-name') || '';
        title.textContent = name ? 'Situação no booking · ' + name : 'Situação no booking';
        body.innerHTML = '<div class="text-muted small">A carregar…</div>';
        modal.show();
        fetch(btn.getAttribute('data-faltas-historico-url'), { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' }, credentials: 'same-origin' })
            .then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.text();
            })
            .then(function (html) {
                if (mySeq === seq) body.innerHTML = html;
            })
            .catch(function () {
                if (mySeq === seq) body.innerHTML = '<div class="alert alert-danger small mb-0">Não foi possível carregar a situação da cliente. Tente novamente.</div>';
            });
    });
});
</script>
