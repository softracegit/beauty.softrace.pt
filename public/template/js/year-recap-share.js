/* Year Recap — partilhar o slide atual como imagem (para Instagram Stories, WhatsApp…).
 *
 * - Telemóvel (ecrã vertical): fotografa o próprio ecrã, sem os botões.
 * - Desktop: abre a mesma página num iframe escondido em formato vertical (9:16), já no
 *   slide certo e sem animações (#yr-capture=N), e é esse iframe que gera a imagem.
 * - A imagem mostra-se numa folha com "Partilhar" (folha nativa do telemóvel) e
 *   "Guardar imagem". O 2.º toque é preciso: o iOS só abre a partilha a partir de um toque.
 */
(function () {
  'use strict';

  var root = document.getElementById('yearRecap');
  if (!root) return;

  var STORY_W = 412;
  var STORY_H = 732;
  var OUT_W = 1080;

  function lib() {
    return window.modernScreenshot || null;
  }

  function wait(ms) {
    return new Promise(function (resolve) { setTimeout(resolve, ms); });
  }

  function fontsReady(doc) {
    try {
      return doc.fonts && doc.fonts.ready ? doc.fonts.ready : Promise.resolve();
    } catch (e) {
      return Promise.resolve();
    }
  }

  /** Fotografa o recap (sem os botões; com a assinatura em baixo). */
  function captureRoot(el, doc) {
    var ms = lib();
    if (!ms) return Promise.reject(new Error('modern-screenshot em falta'));

    el.classList.add('is-capturing');
    return fontsReady(doc)
      .then(function () { return wait(120); })
      .then(function () {
        return ms.domToBlob(el, {
          scale: OUT_W / Math.max(1, el.offsetWidth),
          type: 'image/png',
          filter: function (node) {
            return !(node.classList && (
              node.classList.contains('yr__share') ||
              node.classList.contains('yr__confetti')
            ));
          }
        });
      })
      .finally(function () {
        if (!el.classList.contains('is-capture-mode')) el.classList.remove('is-capturing');
      });
  }

  /* ---- Dentro do iframe de captura: gera e devolve a imagem à página ---- */
  if (root.yrRecap && root.yrRecap.captureMode) {
    var started = false;
    var run = function () {
      if (started) return;
      started = true;
      wait(450)
        .then(function () { return captureRoot(root, document); })
        .then(function (blob) {
          window.parent.postMessage({ type: 'yr-capture', blob: blob }, window.location.origin);
        })
        .catch(function (err) {
          window.parent.postMessage({ type: 'yr-capture', error: String(err && err.message || err) }, window.location.origin);
        });
    };
    if (document.readyState === 'complete') run();
    else window.addEventListener('load', run);
    return;
  }

  /* ---- Página normal ---- */
  var btn = root.querySelector('[data-yr-share]');
  var sheet = root.querySelector('[data-yr-share-sheet]');
  if (!btn || !sheet) return;

  var img = sheet.querySelector('[data-yr-share-img]');
  var loading = sheet.querySelector('[data-yr-share-loading]');
  var errorBox = sheet.querySelector('[data-yr-share-error]');
  var btnNative = sheet.querySelector('[data-yr-share-native]');
  var btnDownload = sheet.querySelector('[data-yr-share-download]');
  var currentUrl = null;
  var currentFile = null;
  var shownAt = Date.now();
  var job = 0;
  var busy = false;
  var pending = null;
  var pendingTimer = null;

  /** Indicador "A preparar a imagem…": fica no <body>, fora do recap, para não sair na fotografia. */
  function showPending() {
    if (!pending) {
      pending = document.createElement('div');
      pending.className = 'yr-share-pending';
      pending.setAttribute('role', 'status');
      pending.setAttribute('aria-live', 'polite');
      pending.innerHTML = '<span class="yr__share-spinner" aria-hidden="true"></span><span>A preparar a imagem…</span>';
      document.body.appendChild(pending);
    }
    clearTimeout(pendingTimer);
    pending.hidden = false;
    void pending.offsetWidth;
    pending.classList.add('is-visible');
  }

  function hidePending() {
    if (!pending) return;
    pending.classList.remove('is-visible');
    clearTimeout(pendingTimer);
    pendingTimer = setTimeout(function () { if (pending) pending.hidden = true; }, 220);
  }

  function setBusy(on) {
    busy = on;
    btn.classList.toggle('is-busy', on);
    if (on) btn.setAttribute('aria-busy', 'true');
    else btn.removeAttribute('aria-busy');
  }

  root.addEventListener('yr:shown', function () { shownAt = Date.now(); });

  function slideId() {
    var active = root.querySelector('.yr__slide.is-active');
    return active ? (active.getAttribute('data-id') || 'slide') : 'slide';
  }

  function fileName() {
    var year = (root.getAttribute('aria-label') || '').replace(/\D+/g, '') || 'recap';
    return 'year-recap-' + year + '-' + slideId() + '.png';
  }

  function useIframe() {
    // Ecrã vertical estreito = já está em formato "story": fotografa diretamente.
    return window.innerWidth > 640 || window.innerWidth > window.innerHeight;
  }

  function captureViaIframe(slideIndex) {
    return new Promise(function (resolve, reject) {
      var frame = document.createElement('iframe');
      frame.setAttribute('aria-hidden', 'true');
      frame.tabIndex = -1;
      frame.style.cssText = 'position:fixed;left:-10000px;top:0;width:' + STORY_W + 'px;height:' + STORY_H + 'px;border:0;opacity:0;pointer-events:none;';
      var url = window.location.href.split('#')[0] + '#yr-capture=' + slideIndex;
      var done = false;

      function cleanup() {
        window.removeEventListener('message', onMessage);
        clearTimeout(timeout);
        if (frame.parentNode) frame.parentNode.removeChild(frame);
      }

      function onMessage(e) {
        if (e.origin !== window.location.origin || e.source !== frame.contentWindow) return;
        if (!e.data || e.data.type !== 'yr-capture' || done) return;
        done = true;
        cleanup();
        if (e.data.blob) resolve(e.data.blob);
        else reject(new Error(e.data.error || 'captura falhou'));
      }

      var timeout = setTimeout(function () {
        if (done) return;
        done = true;
        cleanup();
        reject(new Error('tempo esgotado'));
      }, 20000);

      window.addEventListener('message', onMessage);
      frame.src = url;
      document.body.appendChild(frame);
    });
  }

  function captureHere() {
    // Deixa terminar a animação de entrada do slide antes de fotografar.
    var remaining = Math.max(0, 1300 - (Date.now() - shownAt));
    return wait(remaining).then(function () { return captureRoot(root, document); });
  }

  function resetSheet() {
    if (currentUrl) URL.revokeObjectURL(currentUrl);
    currentUrl = null;
    currentFile = null;
    img.hidden = true;
    img.removeAttribute('src');
    loading.hidden = false;
    errorBox.hidden = true;
    btnNative.hidden = true;
    btnDownload.hidden = true;
    btnDownload.removeAttribute('href');
  }

  function openSheet() {
    sheet.hidden = false;
    void sheet.offsetWidth;
    sheet.classList.add('is-open');
    document.addEventListener('keydown', onKey, true);
  }

  function closeSheet() {
    job++;
    setBusy(false);
    hidePending();
    sheet.classList.remove('is-open');
    document.removeEventListener('keydown', onKey, true);
    setTimeout(function () {
      sheet.hidden = true;
      resetSheet();
    }, 250);
  }

  function onKey(e) {
    if (e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
      closeSheet();
    } else if (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === ' ' || e.key === 'Enter') {
      // Com a folha aberta, as teclas não mudam de slide.
      e.stopPropagation();
    }
  }

  function showResult(blob) {
    currentFile = null;
    try {
      currentFile = new File([blob], fileName(), { type: 'image/png' });
    } catch (e) { /* browsers antigos sem File(): fica só o "Guardar" */ }
    currentUrl = URL.createObjectURL(blob);
    img.src = currentUrl;
    img.hidden = false;
    loading.hidden = true;

    btnDownload.href = currentUrl;
    btnDownload.setAttribute('download', fileName());
    btnDownload.hidden = false;

    var canShare = false;
    try {
      canShare = !!(currentFile && navigator.canShare && navigator.canShare({ files: [currentFile] }));
    } catch (e) { canShare = false; }
    btnNative.hidden = !canShare;
  }

  function showError() {
    loading.hidden = true;
    errorBox.hidden = false;
  }

  btn.addEventListener('click', function (e) {
    e.stopPropagation();
    if (busy) return;
    if (root.yrRecap && root.yrRecap.isBusy()) return;
    if (root.yrRecap) root.yrRecap.pause();

    var myJob = ++job;
    var index = root.yrRecap ? root.yrRecap.index() : 0;
    resetSheet();
    setBusy(true);

    var capture;
    if (useIframe()) {
      openSheet();
      capture = captureViaIframe(index);
    } else {
      // No telemóvel fotografa primeiro (a folha ficaria na fotografia) e só depois abre.
      // Entretanto mostra o indicador, para se perceber que algo está a acontecer.
      showPending();
      capture = captureHere().then(function (blob) {
        hidePending();
        openSheet();
        return blob;
      });
    }

    capture
      .then(function (blob) {
        if (myJob !== job) return;
        showResult(blob);
      })
      .catch(function (err) {
        if (myJob !== job) return;
        if (window.console) console.warn('Year recap: partilha falhou', err);
        openSheet();
        showError();
      })
      .finally(function () {
        hidePending();
        if (myJob === job) setBusy(false);
      });
  });

  btnNative.addEventListener('click', function () {
    if (!currentFile || !navigator.share) return;
    navigator.share({ files: [currentFile], title: 'O meu Year Recap' }).catch(function () {
      /* cancelado pelo utilizador */
    });
  });

  sheet.querySelectorAll('[data-yr-share-close]').forEach(function (el) {
    el.addEventListener('click', function (e) {
      e.stopPropagation();
      closeSheet();
    });
  });

  // Toques dentro da folha não chegam às zonas de navegação do recap.
  sheet.addEventListener('click', function (e) { e.stopPropagation(); });
})();
