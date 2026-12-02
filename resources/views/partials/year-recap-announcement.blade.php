{{-- Aviso "novidade" do Year Recap: aparece uma única vez (ver App\Support\YearRecapAnnouncement). --}}
@php
  $yraYear = \App\Support\YearRecapAnnouncement::year();
  $yraPersonal = auth()->user()?->isPrestador();
  $yraName = trim((string) (auth()->user()?->agent?->name ?: auth()->user()?->name));
  $yraFirst = $yraName !== '' ? explode(' ', $yraName)[0] : '';
@endphp
<div class="yra" id="yearRecapAnnouncement" role="dialog" aria-modal="true" aria-labelledby="yraTitle" data-seen-url="{{ route('year-recap.seen') }}" hidden>
  <div class="yra__backdrop" data-yra-close></div>
  <div class="yra__card">
    <span class="yra__ball yra__ball--pink" aria-hidden="true"></span>
    <span class="yra__ball yra__ball--lilac" aria-hidden="true"></span>
    <span class="yra__ball yra__ball--mint" aria-hidden="true"></span>
    <span class="yra__ball yra__ball--butter" aria-hidden="true"></span>

    <button type="button" class="yra__x" data-yra-close aria-label="Fechar">
      <i class="ph ph-x" aria-hidden="true"></i>
    </button>

    <span class="yra__kicker">Novidade</span>
    <p class="yra__year" aria-hidden="true">{{ $yraYear }}</p>
    <h2 class="yra__title" id="yraTitle">
      {{ $yraPersonal ? 'O teu ano em revista' : 'O vosso ano em revista' }}
    </h2>
    <p class="yra__body">
      @if($yraPersonal)
        {{ $yraFirst !== '' ? $yraFirst.', as' : 'As' }} tuas marcações, clientes fiéis, horas e recordes de {{ $yraYear }} — numa história de 1 minuto.
      @else
        Marcações, clientes, equipa e momentos que marcaram {{ $yraYear }} — numa história de 1 minuto.
      @endif
    </p>

    <div class="yra__actions">
      <a class="yra__btn yra__btn--primary" href="{{ route('year-recap.show', ['year' => $yraYear]) }}">
        Ver o Year Recap
      </a>
      <button type="button" class="yra__btn yra__btn--ghost" data-yra-close>Mais tarde</button>
    </div>

    <p class="yra__hint">
      <i class="ph ph-confetti" aria-hidden="true"></i>
      Fica sempre disponível no menu lateral.
    </p>
  </div>
</div>
<script>
  (function () {
    'use strict';
    var el = document.getElementById('yearRecapAnnouncement');
    if (!el) return;

    function markSeen() {
      var token = document.querySelector('meta[name="csrf-token"]');
      try {
        fetch(el.getAttribute('data-seen-url'), {
          method: 'POST',
          credentials: 'same-origin',
          keepalive: true,
          headers: {
            'X-CSRF-TOKEN': token ? token.getAttribute('content') : '',
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json'
          }
        });
      } catch (e) { /* sem rede: volta a aparecer na próxima página */ }
    }

    function close() {
      el.classList.remove('is-open');
      document.removeEventListener('keydown', onKey);
      setTimeout(function () { el.hidden = true; }, 300);
    }

    function onKey(e) {
      if (e.key === 'Escape') close();
    }

    function open() {
      el.hidden = false;
      void el.offsetWidth;
      el.classList.add('is-open');
      document.addEventListener('keydown', onKey);
      // Mostrado uma vez = visto (não volta a aparecer, mesmo sem clicar).
      markSeen();
    }

    el.querySelectorAll('[data-yra-close]').forEach(function (btn) {
      btn.addEventListener('click', close);
    });

    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () { setTimeout(open, 600); });
    } else {
      setTimeout(open, 600);
    }
  })();
</script>
