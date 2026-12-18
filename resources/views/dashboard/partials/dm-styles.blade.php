{{-- Estilos partilhados dos dashboards Marcações e Financeiro (prefixo dm-). --}}
<style>
    /* ---- Filtros ---- */
    .dm-filterbar {
        display: flex;
        align-items: center;
        gap: 0.75rem;
        padding: 0.6rem 0.75rem;
        background: var(--surface-color);
        border: 1px solid var(--border-color);
        border-radius: var(--radius-lg, 12px);
    }
    .dm-filterbar .dm-range {
        margin-left: auto;
    }
    .dm-filterbar .dm-filter-btn {
        flex-shrink: 0;
    }
    @media (max-width: 991px) {
        .dm-filterbar { flex-wrap: wrap; }
        .dm-filterbar .dm-range { margin-left: 0; }
    }
    .dm-periods {
        display: inline-flex;
        flex-wrap: wrap;
        gap: 2px;
        padding: 2px;
        border-radius: var(--radius-md);
        background: var(--background-color);
    }
    .dm-periods button {
        border: 0;
        background: transparent;
        padding: 5px 12px;
        font-size: 0.8125rem;
        border-radius: calc(var(--radius-md) - 2px);
        color: var(--muted-color);
        cursor: pointer;
    }
    .dm-periods button:hover { color: var(--heading-color); }
    .dm-periods button.active {
        background: var(--surface-color);
        color: var(--heading-color);
        font-weight: 600;
        box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08);
    }
    .dm-range {
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
    }
    .dm-range input {
        width: 7.2rem;
    }
    .dm-range.is-active input {
        border-color: var(--accent-color);
    }
    @media (max-width: 575px) {
        .dm-filter-btn { width: 100%; }
        .dm-periods { width: 100%; justify-content: space-between; }
        .dm-periods button { flex: 1 1 auto; padding: 5px 6px; }
        .dm-range { width: 100%; }
        .dm-range input { flex: 1 1 0; min-width: 0; width: auto; }
        .dm-series-tools { width: 100%; min-width: 0; }
        #dmSeriesTabs { max-width: 100%; overflow-x: auto; scrollbar-width: none; }
        #dmSeriesTabs .dash-chart-tab { white-space: nowrap; }
        .dm-kpis { grid-template-columns: minmax(0, 1fr) !important; gap: var(--spacing-md); }
        .dm-stat-list .value { font-size: 1.15rem; }
    }

    /* ---- Indicadores ---- */
    .dm-kpis {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: var(--spacing-lg);
        margin-bottom: var(--spacing-xl);
    }
    .dm-kpis .dash-kpi { align-items: flex-start; }
    .dm-kpi-sub {
        font-size: 0.75rem;
        color: var(--muted-color);
        margin-top: 2px;
    }
    .dm-trend {
        display: inline-block;
        margin-left: 0.35rem;
        font-size: 0.75rem;
        font-weight: 600;
    }
    .dm-trend.up { color: var(--success-color); }
    .dm-trend.down { color: var(--danger-color); }
    .dm-trend.bad.up { color: var(--danger-color); }
    .dm-trend.bad.down { color: var(--success-color); }
    @media (max-width: 991px) {
        .dm-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }

    /* ---- Cartões ---- */
    .dm-grid-3 {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: var(--spacing-lg);
        margin-bottom: var(--spacing-lg);
    }
    .dm-grid-2 {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: var(--spacing-lg);
        margin-bottom: var(--spacing-lg);
        align-items: start;
    }
    .dm-grid-2 > .card, .dm-grid-3 > .card { height: auto; }
    .dm-split + .dm-split {
        margin-top: 1.4rem;
        padding-top: 1.2rem;
        border-top: 1px solid var(--border-color);
    }
    .dm-split h6 {
        font-size: 0.8125rem;
        font-weight: 600;
        margin-bottom: 0.6rem;
        color: var(--heading-color);
    }
    @media (max-width: 1199px) {
        .dm-grid-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 991px) {
        .dm-grid-3, .dm-grid-2 { grid-template-columns: minmax(0, 1fr) !important; }
    }
    .dm-split-legend {
        display: flex;
        flex-direction: column;
        gap: 0.35rem;
        font-size: 0.875rem;
    }
    .dm-split-legend .total {
        color: var(--muted-color);
        font-size: 0.8125rem;
    }
    /* Confirmação e origem: grelha 2 × 2 (no telemóvel, um bloco por linha) */
    @media (min-width: 768px) {
        .dm-splits {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
        .dm-splits > .dm-split { margin: 0; padding: 0 1.5rem 0 0; border-top: 0; }
        .dm-splits > .dm-split:nth-child(even) { padding: 0 0 0 1.5rem; border-left: 1px solid var(--border-color); }
        .dm-splits > .dm-split:nth-child(n+3) { margin-top: 1.4rem; padding-top: 1.2rem; border-top: 1px solid var(--border-color); }
    }
    .dm-split-legend--row { flex-flow: row wrap; gap: 0.35rem 1.25rem; }
    .dm-link-tecnicas {
        list-style: none;
        margin: 0.75rem 0 0;
        padding: 0;
        max-height: 9.5rem;
        overflow-y: auto;
        font-size: 0.8125rem;
    }
    .dm-link-tecnicas li { display: flex; justify-content: space-between; gap: 0.75rem; padding: 0.2rem 0.25rem 0.2rem 0; }
    .progress .progress-bar.dm-bar-tecnica { background-color: #0ea5e9; }

    /* Cancelamentos e Faltas */
    .dm-stat-pct { font-size: 0.8125rem; font-weight: 600; color: var(--muted-color); }
    .dm-quem { margin-top: 1.4rem; padding-top: 1.2rem; border-top: 1px solid var(--border-color); }
    .dm-motivos-bar { width: 35%; }
    .dm-motivos .dm-motivo-grupo td { font-weight: 600; background: var(--background-color); }
    .dm-motivos .dm-motivo-sub td:first-child { padding-left: 1.75rem; }
    .dm-motivos-bar .progress { height: 0.5rem; }
    .dm-subhead, .dm-correcoes-head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 0.25rem 1rem; }
    .dm-subhead { padding: 1.1rem 0.75rem 0.4rem; }
    .dm-correcoes { padding: 1rem 0.75rem; border-top: 1px solid var(--border-color); background: var(--background-color); }
    .dm-correcoes .dm-split-legend { margin-top: 0.6rem; font-size: 0.8125rem; }
    .dm-subhead h6, .dm-correcoes h6 { font-size: 0.8125rem; font-weight: 600; color: var(--heading-color); }
    @media (max-width: 575px) {
        .dm-motivos-bar { display: none; }
    }

    .progress .progress-bar.dm-bar-sms { background-color: #14b8a6; }
    .progress .progress-bar.dm-bar-email { background-color: #8b5cf6; }
    .progress .progress-bar.dm-bar-agenda { background-color: var(--accent-color, #4f6bed); }
    .progress .progress-bar.dm-bar-booking { background-color: #e8559a; }

    .dm-table {
        font-size: 0.8125rem;
        margin-bottom: 0;
    }
    .dm-table th {
        font-size: 0.72rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.02em;
        color: var(--muted-color);
        white-space: nowrap;
        padding: 0.5rem 0.75rem;
    }
    .dm-table td {
        padding: 0.5rem 0.75rem;
        vertical-align: middle;
    }
    .dm-table .num {
        text-align: right;
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }
    .dm-table .muted { color: var(--muted-color); }
    .dm-pct-warn { color: var(--danger-color); font-weight: 600; }
    .dm-inactive summary {
        cursor: pointer;
        padding: 0.6rem 1rem;
        font-size: 0.8125rem;
        color: var(--muted-color);
        border-top: 1px solid var(--border-color);
    }
    .dm-inactive[open] summary { color: var(--heading-color); }

    /* ---- Mapa de calor ---- */
    .dm-heat {
        overflow-x: auto;
    }
    .dm-heat table {
        border-collapse: separate;
        border-spacing: 3px;
        width: 100%;
        min-width: 560px;
        font-size: 0.72rem;
    }
    .dm-heat th {
        color: var(--muted-color);
        font-weight: 500;
        text-align: center;
        padding: 0 2px;
    }
    .dm-heat th.day {
        text-align: left;
        width: 2.5rem;
    }
    .dm-heat td {
        height: 1.9rem;
        border-radius: 5px;
        text-align: center;
        color: transparent;
        background: color-mix(in srgb, var(--accent-color, #4f6bed) calc(var(--v, 0) * 100%), var(--background-color));
        transition: color 0.15s;
    }
    .dm-heat td:hover { color: var(--heading-color); outline: 2px solid var(--accent-color); }
    .dm-heat td.strong { color: #fff; }
    .dm-heat-legend {
        display: flex;
        align-items: center;
        gap: 0.4rem;
        font-size: 0.75rem;
        color: var(--muted-color);
        margin-top: 0.6rem;
    }
    .dm-heat-legend span {
        width: 1.4rem;
        height: 0.7rem;
        border-radius: 3px;
    }

    .dm-stat-list {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 1rem;
    }
    @media (min-width: 992px) {
        .dm-stat-list--4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        .dm-stat-list--3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    }
    .dm-stat-list .value {
        font-size: 1.35rem;
        font-weight: 700;
        color: var(--heading-color);
        line-height: 1.2;
    }
    .dm-stat-list .label {
        font-size: 0.75rem;
        color: var(--muted-color);
    }
    .dm-empty {
        color: var(--muted-color);
        font-size: 0.875rem;
        padding: 1rem;
        text-align: center;
    }
</style>
