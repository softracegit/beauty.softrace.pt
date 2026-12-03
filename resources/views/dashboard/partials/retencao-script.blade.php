{{-- Ações de contacto das linhas "Clientes a recuperar" (cartão e offcanvas). Incluir uma vez por página. --}}
<template id="rtContactFormTpl">
    <form class="rt-form" novalidate>
        <div class="rt-form-fields">
            <select name="channel" class="form-select form-select-sm" aria-label="Canal">
                @foreach (\App\Models\ClientContact::channels() as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
            <input type="text" name="note" class="form-control form-control-sm" maxlength="500" placeholder="Nota (opcional) — ex.: liga na 2.ª feira">
        </div>
        <div class="rt-form-actions">
            <button type="button" class="btn btn-sm btn-link text-muted" data-rt-cancel>Cancelar</button>
            <button type="submit" class="btn btn-sm btn-primary">Marcar contactado</button>
        </div>
        <div class="rt-form-error text-danger small d-none"></div>
    </form>
</template>

<style>
    .rt-rule { font-size: .8125rem; color: var(--muted-color); padding: .5rem 0 .25rem; }
    .rt-results { margin-top: 1.25rem; padding: 1rem 1.1rem; border-radius: 12px; background: var(--background-color, #f5f6f8); }
    .rt-results-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 1rem; margin-bottom: .65rem; }
    .rt-results-title { font-weight: 600; color: var(--heading-color); font-size: .875rem; }
    .rt-results-sub { font-size: .8125rem; color: var(--muted-color); }
    .rt-results-rate { text-align: right; line-height: 1.15; }
    .rt-results-rate strong { display: block; font-size: 1.5rem; font-weight: 700; color: #198754; font-variant-numeric: tabular-nums; }
    .rt-results-rate span { font-size: .75rem; color: var(--muted-color); }
    .rt-results-rate.is-empty strong { color: var(--muted-color); }
    .rt-stack { display: flex; height: 12px; border-radius: 999px; overflow: hidden; background: var(--border-color, #e5e7eb); gap: 2px; }
    .rt-stack span { display: block; height: 100%; }
    .rt-stack--sm { height: 8px; flex: 1; min-width: 4rem; }
    .rt-stack-ok { background: #22a06b; }
    .rt-stack-wait { background: #9db4d8; }
    .rt-stack-no { background: #e8b4b4; }
    .rt-legend { display: flex; flex-wrap: wrap; gap: .35rem 1rem; margin-top: .55rem; font-size: .8125rem; color: var(--muted-color); }
    .rt-legend span { display: inline-flex; align-items: center; gap: .35rem; }
    .rt-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; }
    .rt-channels { margin-top: .85rem; padding-top: .75rem; border-top: 1px solid var(--border-color, rgba(0,0,0,.08)); display: grid; gap: .5rem; }
    .rt-channel { display: flex; align-items: center; gap: .75rem; font-size: .8125rem; }
    .rt-channel-name { width: 6.5rem; flex-shrink: 0; color: var(--heading-color); font-weight: 500; }
    .rt-channel-val { flex-shrink: 0; min-width: 6.5rem; text-align: right; color: var(--muted-color); font-variant-numeric: tabular-nums; }
    .rt-results-note { margin-top: .65rem; font-size: .75rem; color: var(--muted-color); }
    @media (max-width: 575px) {
        .rt-results-head { flex-direction: column; align-items: flex-start; gap: .35rem; }
        .rt-results-rate { text-align: left; }
        .rt-channel { flex-wrap: wrap; gap: .25rem .75rem; }
        .rt-channel-name { width: auto; flex: 1 1 auto; }
        .rt-channel-val { min-width: 0; }
        .rt-channel .rt-stack--sm { flex-basis: 100%; order: 3; }
    }
    .rt-row { flex-wrap: wrap; }
    .rt-row.is-done { opacity: .55; }
    .rt-actions { display: flex; gap: .35rem; flex-shrink: 0; align-items: flex-start; }
    .rt-btn {
        display: inline-flex; align-items: center; justify-content: center;
        width: 34px; height: 34px; border-radius: 10px; border: 1px solid var(--border-color);
        background: var(--surface-color, #fff); color: var(--heading-color); font-size: 1.05rem; text-decoration: none;
        transition: background .15s ease, color .15s ease, border-color .15s ease;
    }
    .rt-btn:hover { border-color: var(--accent-color); color: var(--accent-color); }
    .rt-btn--wa:hover { border-color: #25d366; color: #1da851; }
    .rt-btn--done:hover { border-color: #198754; color: #198754; }
    .rt-done-label { font-size: .75rem; font-weight: 600; color: #198754; display: inline-flex; align-items: center; gap: .25rem; padding-top: .45rem; white-space: nowrap; }
    .rt-last-contact { color: #198754; }
    .rt-form { flex-basis: 100%; margin-top: .5rem; padding: .6rem; border-radius: 10px; background: var(--background-color); }
    .rt-form-fields { display: flex; gap: .5rem; }
    .rt-form-fields select { max-width: 9.5rem; }
    .rt-form-actions { display: flex; justify-content: flex-end; gap: .25rem; margin-top: .5rem; }
    @media (max-width: 575px) {
        .rt-row .dd-main { flex-basis: 100%; }
        .rt-actions { margin-top: .15rem; }
        .rt-done-label { padding-top: 0; }
        .rt-form-fields { flex-direction: column; }
        .rt-form-fields select { max-width: none; }
    }
    .rt-tabs { display: inline-flex; gap: 2px; padding: 2px; border-radius: var(--radius-md); background: var(--background-color); }
    .rt-tabs button { border: 0; background: transparent; padding: 5px 12px; font-size: .8125rem; border-radius: calc(var(--radius-md) - 2px); color: var(--muted-color); }
    .rt-tabs button.active { background: var(--surface-color); color: var(--heading-color); font-weight: 600; box-shadow: 0 1px 2px rgba(0,0,0,.08); }
    .rt-tabs .rt-count { font-variant-numeric: tabular-nums; margin-left: .25rem; }
    .rt-pane .dd-list .dd-row:last-child { border-bottom: 0; }
</style>

<script>
(function () {
    var tpl = document.getElementById('rtContactFormTpl');
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    if (!tpl) return;

    function openForm(row, channel) {
        var form = row.querySelector('.rt-form');
        if (!form) {
            form = tpl.content.firstElementChild.cloneNode(true);
            row.appendChild(form);
        }
        if (channel) form.elements.channel.value = channel;
        form.elements.note.focus({ preventScroll: true });
    }

    document.addEventListener('click', function (e) {
        var chan = e.target.closest('[data-rt-channel]');
        if (chan) {
            // Deixa abrir o telefone / WhatsApp e prepara o registo com esse canal.
            var row = chan.closest('[data-rt-row]');
            if (row) setTimeout(function () { openForm(row, chan.getAttribute('data-rt-channel')); }, 150);
            return;
        }
        var done = e.target.closest('[data-rt-contacted]');
        if (done) {
            openForm(done.closest('[data-rt-row]'), null);
            return;
        }
        var cancel = e.target.closest('[data-rt-cancel]');
        if (cancel) {
            cancel.closest('.rt-form').remove();
        }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target.closest('.rt-form');
        if (!form) return;
        e.preventDefault();
        var row = form.closest('[data-rt-row]');
        var btn = form.querySelector('[type=submit]');
        var err = form.querySelector('.rt-form-error');
        btn.disabled = true;
        err.classList.add('d-none');

        fetch(row.getAttribute('data-rt-url'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            body: JSON.stringify({
                channel: form.elements.channel.value,
                note: form.elements.note.value,
                reason: row.getAttribute('data-rt-reason')
            })
        }).then(function (res) {
            return res.json().then(function (data) { if (!res.ok) throw data; return data; });
        }).then(function (data) {
            form.remove();
            row.classList.add('is-done');
            var actions = row.querySelector('.rt-actions');
            actions.innerHTML = '';
            var label = document.createElement('span');
            label.className = 'rt-done-label';
            label.innerHTML = '<i class="ph ph-check-circle"></i>';
            label.appendChild(document.createTextNode(' ' + (data.label || 'Contactado')));
            actions.appendChild(label);
        }).catch(function (data) {
            btn.disabled = false;
            err.textContent = (data && data.message) ? data.message : 'Não foi possível guardar. Tente novamente.';
            err.classList.remove('d-none');
        });
    });
})();
</script>
