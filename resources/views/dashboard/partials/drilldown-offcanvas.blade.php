{{--
    Números clicáveis dos dashboards: um offcanvas partilhado.
    Qualquer elemento com data-dd-metrica + data-dd-desde + data-dd-ate (Y-m-d) abre a lista por trás do número;
    ou com data-dd-url (URL completo de uma lista HTML, ex.: Clientes a recuperar).
    data-dd-title (opcional) é o título enquanto carrega. Ctrl/⌘-clique num <a> segue o href (relatório).
--}}
<div class="offcanvas offcanvas-end dd-offcanvas" tabindex="-1" id="dashDrilldown" aria-labelledby="dashDrilldownTitle">
    <div class="offcanvas-header">
        <h5 class="offcanvas-title" id="dashDrilldownTitle">Detalhe</h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Fechar"></button>
    </div>
    <div class="offcanvas-body" id="dashDrilldownBody" aria-live="polite"></div>
</div>

<style>
    /* Mesmo aspeto do offcanvas da agenda (public/template/css/agenda.css) */
    /* Paddings e rodapé iguais aos do offcanvas da agenda (public/template/css/agenda.css): 1,75rem; mobile 1rem */
    .dd-offcanvas { --bs-offcanvas-width: 480px; --bs-offcanvas-padding-x: 1.75rem; --bs-offcanvas-padding-y: 1.25rem; }
    .dd-offcanvas.offcanvas-end {
        border-left: 1px solid var(--border-color, rgba(0, 0, 0, 0.1));
        border-radius: 20px 0 0 20px;
        overflow: hidden;
    }
    @media (max-width: 575px) {
        .dd-offcanvas { --bs-offcanvas-width: 100vw; --bs-offcanvas-padding-x: 1rem; --bs-offcanvas-padding-y: 1rem; }
        .dd-offcanvas.offcanvas-end { border-left: none; border-radius: 0; }
    }
    .dd-offcanvas .offcanvas-body { display: flex; flex-direction: column; }
    [data-dd-metrica], [data-dd-url] { cursor: pointer; }
    /* Gráficos clicáveis (barras, pontos e fatias abrem a lista): classe .dd-chart no contentor do gráfico */
    .dd-chart .apexcharts-bar-area, .dd-chart .apexcharts-pie-area, .dd-chart .apexcharts-marker { cursor: pointer; }
    .dash-kpi:is([data-dd-metrica], [data-dd-url]):not(.dash-kpi--link) { transition: border-color .15s ease, box-shadow .15s ease; }
    .dash-kpi:is([data-dd-metrica], [data-dd-url]):not(.dash-kpi--link):hover,
    .dash-kpi:is([data-dd-metrica], [data-dd-url]):focus-visible { border-color: var(--accent-color); box-shadow: 0 2px 10px rgba(0, 0, 0, .06); }
    .dd-sublink {
        border: 0; background: none; padding: 0; color: inherit; font: inherit;
        text-decoration: underline; text-decoration-style: dotted; text-underline-offset: 3px;
    }
    .dd-sublink:hover { color: var(--accent-color); }
    /* Blocos e células clicáveis (abrem este offcanvas) */
    .dd-clickable { cursor: pointer; border-radius: 10px; transition: background .15s ease; }
    .dd-clickable:hover, .dd-clickable:focus-visible { background: var(--background-color, #f5f6f8); outline: none; }
    .dd-cell { cursor: pointer; }
    .dd-cell > .dd-cell-num, td.dd-cell > span.dd-cell-num { text-decoration: underline; text-decoration-style: dotted; text-underline-offset: 3px; }
    .dd-cell:hover > .dd-cell-num { color: var(--accent-color); }
    .dd-cell .dd-cell-num { text-decoration: underline; text-decoration-style: dotted; text-underline-offset: 3px; }
    tr.dd-clickable-row { cursor: pointer; }
    tr.dd-clickable-row:hover > td { background: var(--background-color, #f5f6f8); }
    .dd-summary { display: flex; align-items: baseline; justify-content: space-between; gap: .75rem; padding: .5rem 0 .75rem; border-bottom: 1px solid var(--border-color); }
    .dd-count { font-size: .95rem; color: var(--muted-color); }
    .dd-count strong { font-size: 1.35rem; color: var(--heading-color); margin-right: .15rem; }
    .dd-period { font-size: .8125rem; color: var(--muted-color); white-space: nowrap; }
    .dd-list { list-style: none; margin: 0; padding: 0; }
    .dd-row { display: flex; gap: .75rem; padding: .65rem 0; border-bottom: 1px solid var(--border-color); align-items: flex-start; }
    .dd-when { display: flex; flex-direction: column; width: 6.6rem; flex-shrink: 0; font-size: .8125rem; line-height: 1.3; }
    .dd-day { color: var(--muted-color); }
    .dd-time { font-weight: 600; color: var(--heading-color); font-variant-numeric: tabular-nums; }
    .dd-main { flex: 1; min-width: 0; }
    .dd-name { font-weight: 600; color: var(--heading-color); text-decoration: none; display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    a.dd-name:hover { color: var(--accent-color); text-decoration: underline; }
    .dd-meta { font-size: .8125rem; color: var(--muted-color); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .dd-side { flex-shrink: 0; }
    .dd-side { display: flex; flex-direction: column; align-items: flex-end; gap: .35rem; }
    .dd-agenda { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 8px; border: 1px solid var(--border-color); color: var(--muted-color); text-decoration: none; }
    .dd-agenda:hover { color: var(--accent-color); border-color: var(--accent-color); }
    .dd-name-row { display: flex; align-items: center; gap: .35rem; min-width: 0; }
    .dd-name-row .dd-name { min-width: 0; }
    .dd-flags { display: inline-flex; gap: .25rem; flex-shrink: 0; }
    .dd-flag { display: inline-flex; align-items: center; justify-content: center; width: 1.4rem; height: 1.4rem; border-radius: 50%; font-size: .9rem; line-height: 1; }
    .dd-flag--first { background: rgba(var(--accent-color-rgb, 99, 102, 241), .12); color: var(--accent-color); }
    .dd-flag--bday { background: rgba(214, 51, 132, .12); color: #c2255c; }
    .dd-amount { font-weight: 600; font-variant-numeric: tabular-nums; color: var(--heading-color); white-space: nowrap; }
    .dd-status, .dd-pill { display: inline-block; font-size: .75rem; font-weight: 600; padding: .2rem .5rem; border-radius: 999px; white-space: nowrap; background: var(--background-color); color: var(--muted-color); }
    .dd-status--success { background: rgba(25, 135, 84, .12); color: #198754; }
    .dd-status--danger { background: rgba(220, 53, 69, .12); color: #dc3545; }
    .dd-status--warning { background: rgba(255, 193, 7, .2); color: #9a6b00; }
    .dd-status--info { background: rgba(13, 110, 253, .1); color: #0d6efd; }
    .dd-empty, .dd-loading, .dd-error { display: flex; flex-direction: column; align-items: center; gap: .5rem; padding: 3rem 1rem; color: var(--muted-color); text-align: center; }
    .dd-empty i { font-size: 2rem; }
    .dd-offcanvas .offcanvas-header { border-bottom: 1px solid var(--border-color, rgba(0, 0, 0, .1)); }
    .dd-offcanvas .offcanvas-body { padding-top: .5rem; }
    /* Rodapé fixo em baixo, de ponta a ponta, como o da agenda */
    .dd-footer {
        position: sticky; bottom: calc(-1 * var(--bs-offcanvas-padding-y));
        margin: auto calc(-1 * var(--bs-offcanvas-padding-x)) calc(-1 * var(--bs-offcanvas-padding-y));
        padding: 1rem var(--bs-offcanvas-padding-x);
        background: var(--surface-color, #fff);
        border-top: 1px solid var(--border-color, rgba(0, 0, 0, .1));
    }
    .dd-note { font-size: .8125rem; color: var(--muted-color); margin-bottom: .65rem; }
    .dd-note:last-child { margin-bottom: 0; }
    .dd-actions { display: flex; flex-wrap: wrap; gap: .5rem; }
    .dd-actions .btn {
        display: inline-flex; align-items: center; justify-content: center; gap: .4rem;
        font-size: .875rem; font-weight: 500; line-height: 1.5;
        padding: var(--spacing-sm, .5rem) var(--spacing-lg, 1rem);
        height: calc(.875rem * 1.5 + var(--spacing-sm, .5rem) * 2 + 2px);
        border-radius: var(--radius-md, .5rem);
    }
    .dd-actions .btn i { font-size: 1rem; }
    @media (max-width: 575px) {
        .dd-row { flex-wrap: wrap; row-gap: .15rem; }
        .dd-when { flex-direction: row; gap: .4rem; width: 100%; min-width: 0; }
        .dd-main { flex-basis: 0; }
        .dd-meta { white-space: normal; }
        .dd-footer { padding: .65rem var(--bs-offcanvas-padding-x) .85rem; }
        .dd-actions .btn { padding-left: .65rem; padding-right: .65rem; flex: 1 1 auto; }
    }
</style>

<script>
(function () {
    var url = @json(route('dashboard.detalhe.marcacoes'));
    var el = document.getElementById('dashDrilldown');
    if (!el) return;
    var titleEl = document.getElementById('dashDrilldownTitle');
    var bodyEl = document.getElementById('dashDrilldownBody');
    var controller = null;

    function open(trigger) {
        var target = trigger.getAttribute('data-dd-url');
        if (!target) {
            target = url + '?' + new URLSearchParams({
                metrica: trigger.getAttribute('data-dd-metrica'),
                desde: trigger.getAttribute('data-dd-desde'),
                ate: trigger.getAttribute('data-dd-ate')
            }).toString();
        }
        titleEl.textContent = trigger.getAttribute('data-dd-title') || 'Detalhe';
        bodyEl.innerHTML = '<div class="dd-loading"><div class="spinner-border spinner-border-sm" role="status"></div><span>A carregar…</span></div>';
        bootstrap.Offcanvas.getOrCreateInstance(el).show();

        if (controller) controller.abort();
        controller = new AbortController();
        fetch(target, {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' },
            credentials: 'same-origin',
            signal: controller.signal
        }).then(function (res) {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.text();
        }).then(function (html) {
            bodyEl.innerHTML = html;
            var summary = bodyEl.querySelector('[data-dd-title]');
            if (summary && !trigger.getAttribute('data-dd-title')) titleEl.textContent = summary.getAttribute('data-dd-title');
        }).catch(function (err) {
            if (err.name === 'AbortError') return;
            bodyEl.innerHTML = '<div class="dd-error"><i class="ph-duotone ph-warning-circle fs-3"></i><span>Não foi possível carregar a lista. Tente novamente.</span></div>';
        });
    }

    /**
     * Gráficos: abre a lista a partir de JS. params = { metrica, desde, ate, ...filtros (estado, hora, dia, tecnica) }.
     * dashDrillChartEvents(fn) devolve os eventos ApexCharts: fn(seriesIndex, dataPointIndex) ao clicar numa barra/fatia/ponto.
     */
    window.dashDrillOpen = function (params, title) {
        var t = document.createElement('span');
        t.setAttribute('data-dd-url', url + '?' + new URLSearchParams(params).toString());
        if (title) t.setAttribute('data-dd-title', title);
        open(t);
    };
    window.dashDrillChartEvents = function (fn) {
        return {
            dataPointSelection: function (e, ctx, cfg) {
                if (!cfg || cfg.dataPointIndex == null || cfg.dataPointIndex < 0) return;
                fn(cfg.seriesIndex, cfg.dataPointIndex);
            }
        };
    };

    document.addEventListener('click', function (e) {
        var trigger = e.target.closest('[data-dd-metrica], [data-dd-url]');
        if (!trigger) return;
        // Ctrl/⌘/Shift-clique num link: abre o relatório normalmente.
        if (trigger.tagName === 'A' && (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1)) return;
        e.preventDefault();
        open(trigger);
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        var trigger = e.target.closest('[data-dd-metrica], [data-dd-url]');
        if (!trigger || trigger.tagName === 'A' || trigger.tagName === 'BUTTON') return;
        e.preventDefault();
        open(trigger);
    });
})();
</script>
