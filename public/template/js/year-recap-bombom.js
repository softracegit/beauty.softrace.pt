/* Year Recap — Bombom: a cada slide, as bolas de massa saltam e esborracham.
   Só volta a disparar a animação CSS (.bb-bounce); o resto é feito em CSS. */
(function () {
  'use strict';

  var root = document.getElementById('yearRecap');
  if (!root || !root.classList.contains('yr--bombom')) return;

  // No telemóvel o seletor de template faz scroll: mostra o "Bombom" (último)
  var sw = root.querySelector('.yr__template-switch');
  if (sw) sw.scrollLeft = sw.scrollWidth;

  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

  function bounce() {
    root.classList.remove('bb-bounce');
    void root.offsetWidth; // reinicia a animação
    root.classList.add('bb-bounce');
  }

  root.addEventListener('yr:slide', bounce);
  root.addEventListener('animationend', function (e) {
    if (e.animationName === 'yrBbSquash' && e.target.classList.contains('yr__fx-dot--b')) {
      root.classList.remove('bb-bounce');
    }
  });

  bounce();
})();
