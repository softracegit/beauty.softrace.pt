(function () {
  'use strict';

  var root = document.getElementById('yearRecap');
  if (!root) return;

  var slides = Array.prototype.slice.call(root.querySelectorAll('.yr__slide'));
  var segments = Array.prototype.slice.call(root.querySelectorAll('.yr__progress-seg'));
  var btnPrev = root.querySelector('[data-yr-prev]');
  var btnNext = root.querySelector('[data-yr-next]');
  var hitPrev = root.querySelector('[data-yr-hit-prev]');
  var hitNext = root.querySelector('[data-yr-hit-next]');
  var btnPause = root.querySelector('[data-yr-pause]');
  var pauseIcon = root.querySelector('[data-yr-pause-icon]');
  var autoMs = 10000;
  var isGloss = root.classList.contains('yr--gloss');
  // Gloss: a 3ª pincelada cobre o ecrã aos ~700ms e termina aos ~880ms
  var morphMs = 720;
  var morphEndMs = 920;
  var index = 0;
  var timer = null;
  var morphTimer = null;
  var morphEndTimer = null;
  var paused = false;
  var busy = false;
  var reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  // Modo captura (iframe que gera a imagem de um slide para partilhar): #yr-capture=N
  var captureMatch = /[#&]yr-capture=(\d+)/.exec(window.location.hash);
  var captureMode = !!captureMatch;
  if (captureMode) {
    root.classList.add('is-capture-mode', 'is-capturing');
    paused = true;
    reduced = true;
  }
  // Só o Gloss tem fundo por slide (data-bg) e transição em overlay (.yr__morph)
  var hasBg = isGloss;
  var useMorph = hasBg && !reduced;

  var morphVariants = ['swipe-r', 'swipe-up', 'swipe-l', 'swipe-down'];
  var morphColors = ['lime', 'cobalt', 'fuchsia', 'butter', 'tangerine', 'lilac', 'cherry'];
  var lastMorph = -1;
  var pendingBg = null;

  function bgFor(i) {
    if (i === 0) return 'cherry';
    if (i === slides.length - 1) return 'plum';
    return morphColors[(i - 1) % morphColors.length];
  }

  /* ---- Confetti no último slide ---- */
  var confettiColors = ['#ff4f8b', '#b9a2ff', '#9fe8cf', '#ffe08a', '#ff9dbb', '#7a5cff', '#ff7a3d'];

  function confetti() {
    if (reduced || captureMode) return;
    var canvas = document.createElement('canvas');
    canvas.className = 'yr__confetti';
    canvas.setAttribute('aria-hidden', 'true');
    root.appendChild(canvas);
    var ctx = canvas.getContext('2d');
    if (!ctx) return;
    var dpr = Math.min(window.devicePixelRatio || 1, 2);
    var w = root.clientWidth;
    var h = root.clientHeight;
    canvas.width = w * dpr;
    canvas.height = h * dpr;
    ctx.scale(dpr, dpr);

    var pieces = [];
    var count = Math.min(160, Math.round(w / 5));
    for (var i = 0; i < count; i++) {
      var fromLeft = i % 2 === 0;
      pieces.push({
        x: fromLeft ? -10 : w + 10,
        y: h * (0.55 + Math.random() * 0.35),
        vx: (fromLeft ? 1 : -1) * (4 + Math.random() * 7) * (w / 400),
        vy: -(9 + Math.random() * 9) * Math.min(1.4, h / 700),
        size: 6 + Math.random() * 6,
        rot: Math.random() * Math.PI,
        vr: (Math.random() - 0.5) * 0.35,
        color: confettiColors[i % confettiColors.length],
        round: Math.random() < 0.35,
        delay: Math.random() * 18
      });
    }

    var frame = 0;
    var maxFrames = 230;
    function tick() {
      frame++;
      ctx.clearRect(0, 0, w, h);
      pieces.forEach(function (p) {
        if (frame < p.delay) return;
        p.vy += 0.28;
        p.vx *= 0.985;
        p.x += p.vx;
        p.y += p.vy;
        p.rot += p.vr;
        var fade = frame > maxFrames - 40 ? Math.max(0, (maxFrames - frame) / 40) : 1;
        ctx.save();
        ctx.globalAlpha = fade;
        ctx.translate(p.x, p.y);
        ctx.rotate(p.rot);
        ctx.fillStyle = p.color;
        if (p.round) {
          ctx.beginPath();
          ctx.arc(0, 0, p.size / 2.4, 0, Math.PI * 2);
          ctx.fill();
        } else {
          ctx.fillRect(-p.size / 2, -p.size / 4, p.size, p.size / 2);
        }
        ctx.restore();
      });
      if (frame < maxFrames) {
        window.requestAnimationFrame(tick);
      } else if (canvas.parentNode) {
        canvas.parentNode.removeChild(canvas);
      }
    }
    window.requestAnimationFrame(tick);
  }

  root.addEventListener('yr:shown', function (e) {
    if (e.detail && e.detail.index === slides.length - 1) confetti();
  });

  function emit(name, i) {
    var ev;
    try {
      ev = new CustomEvent(name, { detail: { index: i } });
    } catch (err) {
      return;
    }
    root.dispatchEvent(ev);
  }

  function pickMorph(nextIndex) {
    var i = nextIndex % morphVariants.length;
    if (i === lastMorph) {
      i = (i + 1) % morphVariants.length;
    }
    lastMorph = i;
    pendingBg = bgFor(nextIndex);
    root.setAttribute('data-morph', morphVariants[i]);
    root.setAttribute('data-morph-color', pendingBg);
  }

  function commitBg() {
    if (pendingBg) {
      root.setAttribute('data-bg', pendingBg);
      pendingBg = null;
    }
  }

  function canAutoAdvance() {
    if (paused || reduced || busy) return false;
    var slide = slides[index];
    if (!slide) return false;
    var id = slide.getAttribute('data-id');
    return id !== 'cover' && id !== 'finale';
  }

  function syncPauseUi() {
    root.classList.toggle('is-paused', paused);
    if (btnPause) {
      btnPause.setAttribute('aria-label', paused ? 'Reproduzir' : 'Pausar');
      btnPause.setAttribute('title', paused ? 'Reproduzir' : 'Pausar');
    }
    if (pauseIcon) {
      pauseIcon.className = paused ? 'ph-duotone ph-play' : 'ph-duotone ph-pause';
      pauseIcon.setAttribute('data-yr-pause-icon', '');
    }
  }

  function clearTimer() {
    if (timer) {
      clearTimeout(timer);
      timer = null;
    }
  }

  function clearMorphTimers() {
    if (morphTimer) {
      clearTimeout(morphTimer);
      morphTimer = null;
    }
    if (morphEndTimer) {
      clearTimeout(morphEndTimer);
      morphEndTimer = null;
    }
  }

  function setPaused(next) {
    paused = !!next;
    syncPauseUi();
    if (paused) {
      clearTimer();
    } else {
      restartAuto();
    }
  }

  function togglePause() {
    setPaused(!paused);
  }

  function applySlide(nextIndex) {
    index = nextIndex;

    slides.forEach(function (slide, i) {
      var active = i === index;
      slide.classList.toggle('is-active', active);
      slide.setAttribute('aria-hidden', active ? 'false' : 'true');
    });

    segments.forEach(function (seg, i) {
      seg.classList.remove('is-done', 'is-active');
      var fill = seg.firstElementChild;
      if (fill) fill.style.width = '';
      if (i < index) seg.classList.add('is-done');
      if (i === index) seg.classList.add('is-active');
    });

    if (btnPrev) btnPrev.disabled = index === 0;
    if (btnNext) btnNext.disabled = index === slides.length - 1;

    var activeSlide = slides[index];
    if (activeSlide) {
      root.setAttribute('data-fx', activeSlide.getAttribute('data-theme') || 'ink');
    }

    emit('yr:slide', index);
  }

  function setActive(nextIndex, opts) {
    opts = opts || {};
    if (nextIndex < 0 || nextIndex >= slides.length) return;
    if (nextIndex === index && !opts.force) return;
    if (busy && !opts.instant) return;

    var skipMorph = opts.instant || opts.keepTimer || !useMorph;

    if (skipMorph) {
      if (hasBg) {
        root.setAttribute('data-bg', bgFor(nextIndex));
      }
      applySlide(nextIndex);
      emit('yr:shown', nextIndex);
      if (!opts.keepTimer) restartAuto();
      return;
    }

    busy = true;
    clearTimer();
    clearMorphTimers();

    pickMorph(nextIndex);

    // Force reflow so repeated same-class animation restarts cleanly
    root.classList.remove('is-morphing');
    void root.offsetWidth;
    root.classList.add('is-morphing');

    morphTimer = setTimeout(function () {
      commitBg();
      applySlide(nextIndex);
    }, morphMs);

    morphEndTimer = setTimeout(function () {
      root.classList.remove('is-morphing');
      busy = false;
      emit('yr:shown', nextIndex);
      restartAuto();
    }, morphEndMs);
  }

  function go(delta) {
    setActive(index + delta);
  }

  function restartAuto() {
    clearTimer();
    if (!canAutoAdvance()) return;
    timer = setTimeout(function () {
      if (!paused && !busy && index < slides.length - 1) go(1);
    }, autoMs);
  }

  function onKey(e) {
    if (e.key === ' ' || e.code === 'Space') {
      e.preventDefault();
      togglePause();
      return;
    }
    if (e.key === 'p' || e.key === 'P') {
      e.preventDefault();
      togglePause();
      return;
    }
    if (e.key === 'ArrowRight' || e.key === 'Enter') {
      e.preventDefault();
      go(1);
    } else if (e.key === 'ArrowLeft') {
      e.preventDefault();
      go(-1);
    } else if (e.key === 'Escape') {
      var close = root.querySelector('.yr__close');
      if (close && close.href) window.location.href = close.href;
    }
  }

  if (btnPrev) btnPrev.addEventListener('click', function () { go(-1); });
  if (btnNext) btnNext.addEventListener('click', function () { go(1); });
  if (hitPrev) hitPrev.addEventListener('click', function () { go(-1); });
  if (hitNext) hitNext.addEventListener('click', function () { go(1); });
  if (btnPause) btnPause.addEventListener('click', function (e) {
    e.stopPropagation();
    togglePause();
  });

  root.addEventListener('click', function (e) {
    var restart = e.target.closest('[data-yr-restart]');
    var start = e.target.closest('[data-yr-start]');
    if (restart || start) {
      e.preventDefault();
      setActive(restart ? 0 : 1);
    }
  });

  segments.forEach(function (seg, i) {
    seg.addEventListener('animationend', function () {
      if (paused || busy) return;
      if (i === index && index < slides.length - 1) go(1);
    });
  });

  document.addEventListener('keydown', onKey);

  // API mínima para outros scripts (partilhar)
  root.yrRecap = {
    index: function () { return index; },
    count: function () { return slides.length; },
    pause: function () { if (!paused) setPaused(true); },
    isPaused: function () { return paused; },
    isBusy: function () { return busy; },
    captureMode: captureMode
  };

  syncPauseUi();
  var startIndex = captureMode ? Math.max(0, Math.min(slides.length - 1, parseInt(captureMatch[1], 10) || 0)) : 0;
  if (hasBg) {
    root.setAttribute('data-bg', bgFor(startIndex));
  }
  setActive(startIndex, { keepTimer: true, instant: true, force: true });
  if (!captureMode) restartAuto();
})();
