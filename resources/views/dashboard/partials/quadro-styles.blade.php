{{-- CSS do quadro do dia / O meu dia / listas do posto. --}}
@once
<style>
    .posto-first { display: inline-flex; align-items: center; gap: .2rem; margin-left: .4rem; padding: .05rem .45rem; border-radius: 999px; font-size: .6875rem; font-weight: 600; vertical-align: .1em; background: rgba(var(--accent-color-rgb, 99, 102, 241), .12); color: var(--accent-color); white-space: nowrap; }
    .posto-bday { display: inline-flex; align-items: center; gap: .2rem; margin-left: .4rem; padding: .05rem .45rem; border-radius: 999px; font-size: .6875rem; font-weight: 600; vertical-align: .1em; background: rgba(214, 51, 132, .12); color: #c2255c; white-space: nowrap; }
    /* Quadro (colunas estreitas): o nome encurta, os ícones (1.ª visita / faz anos) ficam sempre visíveis. */
    .posto-board .posto-next-name { display: flex; align-items: center; gap: .3rem; min-width: 0; }
    .posto-next-name-txt { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .posto-flag { display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; width: 1.3rem; height: 1.3rem; border-radius: 50%; font-size: .85rem; line-height: 1; }
    .posto-flag--first { background: rgba(var(--accent-color-rgb, 99, 102, 241), .12); color: var(--accent-color); }
    .posto-flag--bday { background: rgba(214, 51, 132, .12); color: #c2255c; }
    .posto-board { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 1rem; }
    .posto-col { border: 1px solid var(--border-color); border-radius: 14px; padding: .9rem 1rem 1rem; display: flex; flex-direction: column; gap: .6rem; }
    .posto-col-head { display: flex; align-items: center; justify-content: space-between; gap: .5rem; flex-wrap: wrap; }
    .posto-col-who { display: flex; align-items: center; gap: .6rem; min-width: 0; }
    .posto-col-avatar { width: 36px; height: 36px; border-radius: 50%; object-fit: cover; flex-shrink: 0; border: 2px solid rgba(0, 0, 0, .06); }
    .posto-col-name { font-weight: 600; color: var(--heading-color); }
    .posto-now { display: flex; flex-direction: column; gap: .1rem; padding: .65rem .75rem; border-radius: 10px; background: rgba(245, 159, 0, .1); text-decoration: none; color: inherit; }
    .posto-now.is-pausa { background: var(--background-color, #f5f6f8); }
    .posto-now:hover { outline: 1px solid var(--accent-color); }
    .posto-now-label { font-size: .75rem; font-weight: 600; color: var(--muted-color); text-transform: uppercase; letter-spacing: .03em; }
    .posto-now-title { font-weight: 600; color: var(--heading-color); }
    .posto-now-meta { font-size: .8125rem; color: var(--muted-color); }
    .posto-next-label { font-size: .75rem; font-weight: 600; color: var(--muted-color); text-transform: uppercase; letter-spacing: .03em; margin-top: .15rem; }
    .posto-next { list-style: none; margin: 0; padding: 0; }
    .posto-next li + li { border-top: 1px solid var(--border-color); }
    .posto-next a { display: flex; align-items: center; gap: .65rem; padding: .45rem .25rem; text-decoration: none; color: inherit; border-radius: 8px; }
    .posto-next a:hover { background: var(--background-color, #f5f6f8); }
    .posto-next-time { font-weight: 600; font-variant-numeric: tabular-nums; color: var(--accent-color); min-width: 2.9rem; }
    .posto-next-main { flex: 1; min-width: 0; display: flex; flex-direction: column; }
    .posto-next-name { font-weight: 500; color: var(--heading-color); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .posto-next-meta { font-size: .8125rem; color: var(--muted-color); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .posto-next-state { flex-shrink: 0; }
    .posto-next--wide a { padding: .6rem .25rem; }
    .posto-more, .posto-empty { font-size: .8125rem; color: var(--muted-color); }
</style>
@endonce
