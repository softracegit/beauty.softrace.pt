/**
 * Agenda v2 — camada mobile sobre o offcanvas «Nova marcação».
 *
 * Não substitui lógica do agenda.js: os campos originais (selects, Choices, flatpickr,
 * dropdown de estado) continuam no DOM e são a fonte de verdade. Esta camada desenha
 * controlos de toque (chips, faixa de dias, grelha de horas, avatares, folha de serviços)
 * e, ao tocar, escreve nos campos originais disparando os mesmos eventos que o utilizador
 * dispararia — o agenda.js trata do resto (validações, horários, totais, gravação).
 *
 * Ativa em ecrãs ≤ 767px, ou em qualquer ecrã com ?ui=mobile no URL.
 */
(function () {
    'use strict';

    var C = window.AGENDA_CONFIG || {};
    var P = 'agendaOc';
    var OC_ID = 'agendaMarcacaoTestOffcanvas';

    var WD = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
    var MO = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
    var WKEYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
    var DAYS_IN_STRIP = 21;

    function $id(id) { return document.getElementById(id); }
    function pad(n) { return String(n).padStart(2, '0'); }
    function esc(t) {
        return String(t == null ? '' : t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function ymdOf(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
    function parseYmd(s) {
        var p = String(s || '').split('-');
        if (p.length !== 3) return null;
        var d = new Date(+p[0], +p[1] - 1, +p[2], 12, 0, 0, 0);
        return isNaN(d.getTime()) ? null : d;
    }
    function addDays(d, n) { var x = new Date(d.getTime()); x.setDate(x.getDate() + n); return x; }
    function toMin(hhmm) { var p = String(hhmm || '').split(':'); return (+p[0] || 0) * 60 + (+p[1] || 0); }
    function initials(name) {
        var parts = String(name || '').trim().split(/\s+/).filter(Boolean);
        if (!parts.length) return '?';
        return ((parts[0][0] || '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
    }
    function money(n) { return (Number(n) || 0).toFixed(2).replace('.', ',') + ' €'; }

    /** Data/hora de parede no fuso da loja. */
    function wallClock(dateLike) {
        var d = dateLike instanceof Date ? dateLike : new Date(dateLike);
        var tz = C.storeTimezone || 'Europe/Lisbon';
        try {
            var o = {};
            new Intl.DateTimeFormat('en-GB', {
                timeZone: tz, year: 'numeric', month: '2-digit', day: '2-digit',
                hour: '2-digit', minute: '2-digit', hour12: false
            }).formatToParts(d).forEach(function (p) { o[p.type] = p.value; });
            var h = o.hour === '24' ? '00' : o.hour;
            return { ymd: o.year + '-' + o.month + '-' + o.day, min: (+h) * 60 + (+o.minute) };
        } catch (e) {
            return { ymd: ymdOf(d), min: d.getHours() * 60 + d.getMinutes() };
        }
    }

    /* ---------- Modo mobile ---------- */
    var forceMobile = /[?&]ui=mobile\b/.test(window.location.search);
    var mq = window.matchMedia('(max-width: 767.98px)');
    function isMobileUi() { return forceMobile || mq.matches; }
    function applyMode() {
        document.body.classList.add('agenda-v2');
        document.body.classList.toggle('av2-mobile', isMobileUi());
        document.body.classList.toggle('av2-forced', forceMobile && !mq.matches);
    }
    applyMode();
    if (mq.addEventListener) mq.addEventListener('change', applyMode);

    /* ---------- Choices.js: escolher um valor simulando o toque na opção ---------- */
    function choicesPick(selectEl, value) {
        if (!selectEl) return false;
        var wrap = selectEl.closest('.choices');
        if (!wrap) {
            selectEl.value = value;
            selectEl.dispatchEvent(new Event('change', { bubbles: true }));
            return true;
        }
        var sel = '[data-choice][data-value="' + (window.CSS && CSS.escape ? CSS.escape(String(value)) : String(value)) + '"]';
        var el = wrap.querySelector(sel);
        if (!el) return false;
        el.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
        return true;
    }
    function choicesDisabled(selectEl) {
        if (!selectEl) return true;
        var wrap = selectEl.closest('.choices');
        return selectEl.disabled || !!(wrap && wrap.classList.contains('is-disabled'));
    }

    /* ---------- Dados auxiliares (cache) ---------- */
    var eventsCache = {};
    function fetchDayEvents(ymd) {
        if (!ymd || !C.urlEvents) return Promise.resolve([]);
        if (eventsCache[ymd]) return eventsCache[ymd];
        var d = parseYmd(ymd);
        var next = ymdOf(addDays(d, 1));
        var url = C.urlEvents + '?start=' + encodeURIComponent(ymd + 'T00:00:00') + '&end=' + encodeURIComponent(next + 'T00:00:00');
        eventsCache[ymd] = fetch(url, { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : []; })
            .then(function (list) {
                return (Array.isArray(list) ? list : []).map(function (ev) {
                    var xp = ev.extendedProps || {};
                    var s = wallClock(ev.start), e = wallClock(ev.end);
                    return {
                        id: String(ev.id),
                        userId: String(xp.user_id != null ? xp.user_id : (ev.resourceId || '')),
                        start: s.ymd === ymd ? s.min : 0,
                        end: e.ymd === ymd ? e.min : 24 * 60
                    };
                });
            })
            .catch(function () { return []; });
        // Cache curto: marcações mudam durante o dia.
        setTimeout(function () { delete eventsCache[ymd]; }, 60000);
        return eventsCache[ymd];
    }

    var servicesCache = {};
    function fetchMemberServices(memberId) {
        if (!memberId) return Promise.resolve([]);
        if (servicesCache[memberId]) return servicesCache[memberId];
        servicesCache[memberId] = fetch(C.agendaMembersServicesUrl + '/' + encodeURIComponent(memberId) + '/services', { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) { return (data && data.categories) || []; })
            .catch(function () { delete servicesCache[memberId]; return []; });
        return servicesCache[memberId];
    }

    function allMembers() {
        var groups = Array.isArray(C.usersForConsultantByStore) && C.usersForConsultantByStore.length
            ? C.usersForConsultantByStore
            : [{ store_id: C.currentStoreId, store_name: '', users: C.usersForConsultant || [] }];
        return groups.map(function (g) {
            return {
                storeId: String(g.store_id || ''),
                storeName: String(g.store_name || ''),
                users: (g.users || []).map(function (u) { return { id: String(u.id), name: u.name || ('#' + u.id) }; })
            };
        }).filter(function (g) { return g.users.length; });
    }

    /* ---------- Estado da UI ---------- */
    var ui = {};
    var showAllTimes = false;
    var timesToken = 0;
    var prosToken = 0;

    function readDate() {
        var el = $id(P + 'Date');
        return el ? String(el.value || '').trim() : '';
    }
    function readTime() {
        var el = $id(P + 'Time');
        return el ? String(el.value || '').trim() : '';
    }
    function readMember() {
        var el = $id(P + 'Member');
        return el ? String(el.value || '').trim() : '';
    }
    function todayYmd() { return wallClock(new Date()).ymd; }

    /* ---------- Construção ---------- */
    function el(tag, cls, html) {
        var x = document.createElement(tag);
        if (cls) x.className = cls;
        if (html != null) x.innerHTML = html;
        return x;
    }
    function hideOnMobile(node) { if (node) node.classList.add('av2-hide-m'); }

    function build() {
        var oc = $id(OC_ID);
        if (!oc || oc.dataset.av2Built) return;
        oc.dataset.av2Built = '1';
        ui.oc = oc;

        // Pega + título
        ui.grip = el('div', 'av2-grip av2-only', '<span></span>');
        ui.head = el('div', 'av2-head av2-only', '<div class="av2-head__title">Nova marcação</div><div class="av2-head__sub" id="av2HeadSub"></div>');
        oc.insertBefore(ui.head, oc.firstChild);
        oc.insertBefore(ui.grip, oc.firstChild);
        bindDrag();

        var rightBody = oc.querySelector('.agenda-oc-shell__right-body');
        var scheduleRow = oc.querySelector('.agenda-oc-schedule-row');
        var memberField = oc.querySelector('.agenda-oc-field--member');
        var servicesField = oc.querySelector('.agenda-oc-field--services');
        if (!rightBody || !scheduleRow || !memberField || !servicesField) return;

        // Estado
        ui.status = el('div', 'av2-section av2-only',
            '<div class="av2-section__title">Estado</div><div class="av2-chips" role="radiogroup" aria-label="Estado"></div>');
        // Data e hora
        ui.schedule = el('div', 'av2-section av2-only',
            '<div class="av2-section__title">Data e hora <span class="av2-section__aside" data-av2="dateLabel"></span></div>' +
            '<div class="av2-days" data-av2="days"></div>' +
            '<div class="av2-times" data-av2="times"></div>');
        scheduleRow.parentNode.insertBefore(ui.status, scheduleRow);
        scheduleRow.parentNode.insertBefore(ui.schedule, scheduleRow);
        hideOnMobile($id(P + 'StatusRow'));
        hideOnMobile(scheduleRow.querySelector('.agenda-oc-schedule-row__grid'));

        // Prestador(a)
        ui.pros = el('div', 'av2-section av2-only',
            '<div class="av2-section__title">Prestador(a)</div><div class="av2-pros" data-av2="pros"></div>');
        memberField.parentNode.insertBefore(ui.pros, memberField);
        hideOnMobile(memberField);

        // Serviços: título próprio + botão que abre a folha de serviços
        ui.svcTitle = el('div', 'av2-section__title av2-only', 'Serviços <span class="av2-section__aside" data-av2="svcMeta"></span>');
        servicesField.insertBefore(ui.svcTitle, servicesField.firstChild);
        hideOnMobile(servicesField.querySelector('.agenda-oc-services-head'));
        hideOnMobile($id(P + 'ServiceSelectWrap'));
        hideOnMobile($id(P + 'TotalRow'));
        ui.addSvc = el('button', 'av2-add-svc av2-only', '');
        ui.addSvc.type = 'button';
        var list = $id(P + 'SelectedServicesList');
        list.parentNode.insertBefore(ui.addSvc, list.nextSibling);
        ui.addSvc.addEventListener('click', openServicesSheet);

        // Resumo no footer
        var foot = $id(P + 'OffcanvasFooter');
        if (foot) {
            ui.footSum = el('div', 'av2-foot-sum av2-only',
                '<span class="av2-foot-sum__lbl" data-av2="footLbl"></span><span class="av2-foot-sum__tot" data-av2="footTot"></span>');
            foot.insertBefore(ui.footSum, foot.firstChild);
        }

        // Folha secundária (serviços)
        ui.subScrim = el('div', 'av2-sub-scrim');
        ui.sub = el('div', 'av2-sub', '');
        ui.sub.setAttribute('role', 'dialog');
        ui.sub.setAttribute('aria-modal', 'true');
        oc.appendChild(ui.subScrim);
        oc.appendChild(ui.sub);
        ui.subScrim.addEventListener('click', closeSub);

        bindSources();
    }

    function q(root, key) { return root.querySelector('[data-av2="' + key + '"]'); }

    /* ---------- Ligações às fontes de verdade ---------- */
    function bindSources() {
        var oc = ui.oc;
        oc.addEventListener('show.bs.offcanvas', function () {
            showAllTimes = false;
            closeSub();
            hookFlatpickr();
            renderAll();
            // Choices/serviços/cliente são preparados de forma assíncrona após abrir.
            setTimeout(renderAll, 300);
        });
        oc.addEventListener('shown.bs.offcanvas', function () {
            renderAll();
            scrollSelectedIntoView();
        });
        oc.addEventListener('hidden.bs.offcanvas', function () {
            closeSub();
            oc.style.transform = '';
        });

        var mem = $id(P + 'Member');
        if (mem) mem.addEventListener('change', function () { renderPros(); renderTimes(); renderAddSvc(); });
        var time = $id(P + 'Time');
        if (time) time.addEventListener('change', function () { renderTimes(); renderPros(); updateHeadSub(); });

        var statusLabel = $id(P + 'StatusLabel');
        if (statusLabel) new MutationObserver(renderStatus).observe(statusLabel, { childList: true, characterData: true, subtree: true });

        var list = $id(P + 'SelectedServicesList');
        var total = $id(P + 'TotalPrice');
        var mo = new MutationObserver(function () { renderFoot(); renderAddSvc(); });
        if (list) mo.observe(list, { childList: true, subtree: false, attributes: true, attributeFilter: ['class'] });
        if (total) mo.observe(total, { childList: true, characterData: true, subtree: true });

        var submit = $id(P + 'Submit');
        if (submit) new MutationObserver(renderFoot).observe(submit, { attributes: true, attributeFilter: ['disabled'] });
    }

    function hookFlatpickr() {
        var dateEl = $id(P + 'Date');
        var fp = dateEl && dateEl._flatpickr;
        if (!fp || fp.__av2) return;
        fp.__av2 = true;
        var cbs = fp.config.onChange;
        if (Array.isArray(cbs)) {
            cbs.push(function () { renderDays(); renderTimes(); renderPros(); updateHeadSub(); scrollSelectedIntoView(); });
        }
    }

    function renderAll() {
        if (!ui.oc) return;
        hookFlatpickr();
        renderStatus();
        renderDays();
        renderTimes();
        renderPros();
        renderAddSvc();
        renderFoot();
        updateHeadSub();
    }

    function updateHeadSub() {
        var sub = $id('av2HeadSub');
        var d = parseYmd(readDate());
        var label = d ? (WD[d.getDay()] + ', ' + d.getDate() + ' ' + MO[d.getMonth()] + (readTime() ? ' · ' + readTime() : '')) : '';
        if (sub) sub.textContent = label;
        var dl = q(ui.schedule, 'dateLabel');
        if (dl) dl.textContent = label;
    }

    /* ---------- Estado ---------- */
    function renderStatus() {
        if (!ui.status) return;
        var wrap = ui.status.querySelector('.av2-chips');
        var menu = $id(P + 'StatusMenu');
        var current = ($id(P + 'Status') && $id(P + 'Status').value) || 'agendado';
        if (!menu) return;
        var opts = Array.prototype.slice.call(menu.querySelectorAll('.event-detail-status-opt'))
            .filter(function (o) { return !o.hasAttribute('data-terminal-action'); });
        wrap.innerHTML = opts.map(function (o) {
            var k = o.getAttribute('data-status');
            var icon = o.querySelector('i');
            var on = k === current;
            return '<button type="button" class="av2-chip' + (on ? ' is-on' : '') + '" role="radio" aria-checked="' + on + '" data-status="' + esc(k) + '">' +
                (icon ? '<i class="' + esc(icon.className) + '" aria-hidden="true"></i>' : '') +
                esc(o.textContent.trim()) + '</button>';
        }).join('');
        wrap.querySelectorAll('.av2-chip').forEach(function (b) {
            b.addEventListener('click', function () {
                var src = menu.querySelector('.event-detail-status-opt[data-status="' + b.getAttribute('data-status') + '"]');
                if (src) src.click();
                setTimeout(renderStatus, 0);
            });
        });
    }

    /* ---------- Dias ---------- */
    function dayInfo(d) {
        var sched = C.storeWeeklySchedule || {};
        var key = WKEYS[d.getDay()];
        var s = sched[key];
        var ymd = ymdOf(d);
        return {
            ymd: ymd,
            closed: !!(s && s.enabled === false),
            holiday: (C.nationalHolidaysPt || []).indexOf(ymd) !== -1,
            holidayName: (C.nationalHolidayNamesPt || {})[ymd] || '',
            open: s && s.enabled !== false ? s.start : null,
            close: s && s.enabled !== false ? s.end : null
        };
    }

    function renderDays() {
        var box = q(ui.schedule, 'days');
        if (!box) return;
        var sel = readDate();
        var today = parseYmd(todayYmd());
        var selD = parseYmd(sel) || today;
        var start = today;
        var diff = Math.round((selD - today) / 86400000);
        if (diff < 0 || diff >= DAYS_IN_STRIP - 2) start = addDays(selD, -3);

        var html = '';
        for (var i = 0; i < DAYS_IN_STRIP; i++) {
            var d = addDays(start, i);
            var info = dayInfo(d);
            var isToday = info.ymd === ymdOf(today);
            var cls = 'av2-day' + (info.ymd === sel ? ' is-on' : '') + (info.closed ? ' is-closed' : '') + (info.holiday ? ' is-holiday' : '') + (isToday ? ' is-today' : '');
            var title = info.holidayName ? ' title="' + esc(info.holidayName) + '"' : (info.closed ? ' title="Loja fechada"' : '');
            html += '<button type="button" class="' + cls + '" data-ymd="' + info.ymd + '"' + title + '>' +
                '<small>' + (isToday ? 'Hoje' : WD[d.getDay()]) + '</small><b>' + d.getDate() + '</b>' +
                '<em>' + (d.getDate() === 1 || i === 0 ? MO[d.getMonth()] : '&nbsp;') + '</em></button>';
        }
        html += '<label class="av2-day av2-day--cal" title="Outra data"><i class="ph ph-calendar-blank" aria-hidden="true"></i>' +
            '<input type="date" class="av2-native-date" value="' + esc(sel) + '" aria-label="Escolher outra data"></label>';
        box.innerHTML = html;

        box.querySelectorAll('[data-ymd]').forEach(function (b) {
            b.addEventListener('click', function () { setDate(b.getAttribute('data-ymd')); });
        });
        var nat = box.querySelector('.av2-native-date');
        if (nat) {
            nat.addEventListener('change', function () { if (nat.value) setDate(nat.value); });
            nat.addEventListener('click', function () {
                if (typeof nat.showPicker === 'function') { try { nat.showPicker(); } catch (e) { /* ignore */ } }
            });
        }
    }

    function setDate(ymd) {
        var dateEl = $id(P + 'Date');
        if (!dateEl) return;
        var fp = dateEl._flatpickr;
        if (fp) {
            fp.setDate(ymd, true); // dispara onChange do agenda.js (aviso de horário, aniversário…)
        } else {
            dateEl.value = ymd;
            dateEl.dispatchEvent(new Event('change', { bubbles: true }));
        }
        renderDays();
        renderTimes();
        renderPros();
        updateHeadSub();
        scrollSelectedIntoView();
    }

    function scrollSelectedIntoView() {
        [q(ui.schedule, 'days'), q(ui.pros, 'pros')].forEach(function (box) {
            var on = box && box.querySelector('.is-on');
            if (on && box.scrollWidth > box.clientWidth) {
                box.scrollLeft = on.offsetLeft - (box.clientWidth / 2) + (on.offsetWidth / 2);
            }
        });
    }

    /* ---------- Horas ---------- */
    function renderTimes() {
        var box = q(ui.schedule, 'times');
        var selEl = $id(P + 'Time');
        if (!box || !selEl) return;
        var current = readTime();
        var ymd = readDate();
        var d = parseYmd(ymd);
        var info = d ? dayInfo(d) : {};
        var minM = toMin(info.open || C.agendaSlotMin || '09:00');
        var maxM = toMin(info.close || C.agendaSlotMax || '20:00');
        if (info.closed) { minM = toMin(C.agendaSlotMin || '09:00'); maxM = toMin(C.agendaSlotMax || '20:00'); }
        var step = showAllTimes ? 15 : 30;
        var nowWall = wallClock(new Date());
        var isToday = ymd === nowWall.ymd;

        var values = Array.prototype.map.call(selEl.options, function (o) { return o.value; }).filter(function (v) {
            if (!v) return false;
            var m = toMin(v);
            if (v === current) return true;
            return m >= minM && m < maxM && m % step === 0;
        });

        var token = ++timesToken;
        draw([]);
        var member = readMember();
        if (ymd) {
            fetchDayEvents(ymd).then(function (evs) {
                if (token !== timesToken) return;
                draw(evs.filter(function (e) { return member && e.userId === member; }));
            });
        }

        function draw(busyEvs) {
            var html = values.map(function (v) {
                var m = toMin(v);
                var busy = busyEvs.some(function (e) { return m >= e.start && m < e.end; });
                var past = isToday && m + 15 <= nowWall.min;
                var outside = m < minM || m >= maxM;
                var cls = 'av2-time' + (v === current ? ' is-on' : '') + (busy ? ' is-busy' : '') + (past ? ' is-past' : '') + (outside ? ' is-outside' : '');
                var title = busy ? ' title="Já tem marcação neste horário"' : '';
                return '<button type="button" class="' + cls + '" data-time="' + v + '"' + title + '>' + v + '</button>';
            }).join('');
            html += '<button type="button" class="av2-times__more" data-av2="moreTimes">' +
                (showAllTimes ? 'Mostrar menos horários' : 'Ver de 15 em 15 min') + '</button>';
            box.innerHTML = html;
            box.querySelectorAll('[data-time]').forEach(function (b) {
                b.addEventListener('click', function () {
                    selEl.value = b.getAttribute('data-time');
                    selEl.dispatchEvent(new Event('change', { bubbles: true }));
                });
            });
            var more = q(box, 'moreTimes');
            if (more) more.addEventListener('click', function () { showAllTimes = !showAllTimes; renderTimes(); });
        }
    }

    /* ---------- Prestador(a) ---------- */
    function renderPros() {
        var box = q(ui.pros, 'pros');
        var memSel = $id(P + 'Member');
        if (!box || !memSel) return;
        var current = readMember();
        var locked = choicesDisabled(memSel);
        var groups = allMembers();
        var multi = groups.length > 1;
        var ymd = readDate();
        var tMin = readTime() ? toMin(readTime()) : null;

        var token = ++prosToken;
        draw(null);
        if (ymd && tMin != null) {
            fetchDayEvents(ymd).then(function (evs) {
                if (token !== prosToken) return;
                draw(evs);
            });
        }

        function draw(evs) {
            var html = groups.map(function (g) {
                var users = locked ? g.users.filter(function (u) { return u.id === current; }) : g.users;
                if (!users.length) return '';
                return (multi ? '<div class="av2-pros__store">' + esc(g.storeName) + '</div>' : '') +
                    '<div class="av2-pros__row">' + users.map(function (u) {
                        var on = u.id === current;
                        var badge = '';
                        if (evs && tMin != null) {
                            var busy = evs.some(function (e) { return e.userId === u.id && tMin >= e.start && tMin < e.end; });
                            badge = '<span class="av2-pro__free' + (busy ? ' is-busy' : '') + '">' + (busy ? 'Ocupada' : 'Livre') + '</span>';
                        }
                        return '<button type="button" class="av2-pro' + (on ? ' is-on' : '') + '" data-member="' + esc(u.id) + '"' + (locked ? ' disabled' : '') + '>' +
                            '<span class="av2-pro__avatar">' + esc(initials(u.name)) + '</span>' +
                            '<span class="av2-pro__name">' + esc(u.name.split(' ')[0]) + '</span>' + badge + '</button>';
                    }).join('') + '</div>';
            }).join('');
            box.innerHTML = html || '<div class="av2-empty">Sem prestadores disponíveis.</div>';
            box.querySelectorAll('[data-member]').forEach(function (b) {
                b.addEventListener('click', function () {
                    var id = b.getAttribute('data-member');
                    if (id === readMember()) return;
                    if (!choicesPick(memSel, id)) {
                        memSel.closest('.agenda-oc-field--member')?.classList.remove('av2-hide-m');
                    }
                });
            });
        }
    }

    /* ---------- Serviços ---------- */
    function selectedServicesCount() {
        var list = $id(P + 'SelectedServicesList');
        return list ? list.querySelectorAll('.agenda-oc-service-card').length : 0;
    }

    function renderAddSvc() {
        if (!ui.addSvc) return;
        var member = readMember();
        ui.addSvc.disabled = !member;
        ui.addSvc.innerHTML = member
            ? '<i class="ph ph-plus" aria-hidden="true"></i><span>' + (selectedServicesCount() ? 'Adicionar outro serviço' : 'Adicionar serviço') + '</span>'
            : '<span>Escolha primeiro o prestador(a)</span>';
        var meta = q(ui.svcTitle, 'svcMeta');
        var n = selectedServicesCount();
        if (meta) meta.textContent = n ? (n + (n === 1 ? ' serviço' : ' serviços')) : '';
    }

    function renderFoot() {
        if (!ui.footSum) return;
        var n = selectedServicesCount();
        var tot = $id(P + 'TotalPrice');
        q(ui.footSum, 'footLbl').textContent = n ? (n + (n === 1 ? ' serviço' : ' serviços')) : 'Sem serviços';
        q(ui.footSum, 'footTot').textContent = tot ? tot.textContent : money(0);
    }

    function openSub(html) {
        ui.sub.innerHTML = '<div class="av2-grip av2-grip--sub"><span></span></div>' + html;
        ui.sub.classList.add('is-open');
        ui.subScrim.classList.add('is-open');
    }
    function closeSub() {
        if (!ui.sub) return;
        ui.sub.classList.remove('is-open');
        ui.subScrim.classList.remove('is-open');
    }

    function openServicesSheet() {
        var member = readMember();
        if (!member) return;
        openSub('<div class="av2-sub__head"><div class="av2-sub__title">Adicionar serviço</div>' +
            '<button type="button" class="av2-icon-btn" data-av2="subClose" aria-label="Fechar"><i class="ph ph-x"></i></button></div>' +
            '<input type="search" class="av2-search" placeholder="Pesquisar serviço…" data-av2="svcSearch" autocomplete="off">' +
            '<div class="av2-sub__list" data-av2="svcList"><div class="av2-empty">A carregar…</div></div>');
        q(ui.sub, 'subClose').addEventListener('click', closeSub);

        fetchMemberServices(member).then(function (cats) {
            var listBox = q(ui.sub, 'svcList');
            var search = q(ui.sub, 'svcSearch');
            if (!listBox) return;
            var rows = [];
            cats.forEach(function (cat) {
                var catName = String(cat.name || '').trim() || 'Serviços';
                (cat.services || []).forEach(function (s) {
                    if (s.options && s.options.length) {
                        s.options.forEach(function (o) {
                            rows.push({
                                cat: catName, group: s.name || '', value: s.id + '|' + o.id,
                                name: o.name || ('Opção #' + o.id), parent: s.name || '',
                                dur: o.formatted_duration || ((parseInt(o.duration, 10) || 60) + ' min'),
                                price: o.formatted_price || money(o.price)
                            });
                        });
                    } else {
                        rows.push({
                            cat: catName, group: '', value: String(s.id), name: s.name || '', parent: '',
                            dur: s.formatted_duration || ((parseInt(s.duration, 10) || 60) + ' min'),
                            price: s.formatted_price || money(s.price)
                        });
                    }
                });
            });

            function norm(t) { return String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }
            function draw(term) {
                var t = norm(term);
                var filtered = t ? rows.filter(function (r) { return norm(r.name + ' ' + r.parent).indexOf(t) !== -1; }) : rows;
                if (!filtered.length) {
                    listBox.innerHTML = '<div class="av2-empty">' + (rows.length ? 'Nenhum serviço encontrado.' : 'Este prestador(a) não tem serviços associados.') + '</div>';
                    return;
                }
                var html = '', lastCat = null;
                filtered.forEach(function (r) {
                    if (r.cat !== lastCat) { html += '<div class="av2-sub__cat">' + esc(r.cat) + '</div>'; lastCat = r.cat; }
                    html += '<button type="button" class="av2-opt" data-value="' + esc(r.value) + '">' +
                        '<span class="av2-opt__txt"><span class="av2-opt__name">' + esc(r.name) + '</span>' +
                        '<span class="av2-opt__meta">' + esc([r.parent, r.dur].filter(Boolean).join(' · ')) + '</span></span>' +
                        '<span class="av2-opt__price">' + esc(r.price) + '</span></button>';
                });
                listBox.innerHTML = html;
                listBox.querySelectorAll('[data-value]').forEach(function (b) {
                    b.addEventListener('click', function () {
                        var ok = choicesPick($id(P + 'Service'), b.getAttribute('data-value'));
                        if (!ok) {
                            $id(P + 'ServiceSelectWrap')?.classList.remove('av2-hide-m');
                        }
                        closeSub();
                    });
                });
            }
            draw('');
            if (search) search.addEventListener('input', function () { draw(search.value); });
        });
    }

    /* ---------- Arrastar a pega para fechar ---------- */
    function bindDrag() {
        var oc = ui.oc, grip = ui.grip, y0 = null, dy = 0;
        grip.addEventListener('pointerdown', function (e) {
            if (!document.body.classList.contains('av2-mobile')) return;
            y0 = e.clientY; dy = 0;
            oc.classList.add('av2-dragging');
            try { grip.setPointerCapture(e.pointerId); } catch (err) { /* ignore */ }
        });
        grip.addEventListener('pointermove', function (e) {
            if (y0 == null) return;
            dy = Math.max(0, e.clientY - y0);
            oc.style.transform = 'translateY(' + dy + 'px)';
        });
        function end() {
            if (y0 == null) return;
            y0 = null;
            oc.classList.remove('av2-dragging');
            oc.style.transform = '';
            if (dy > 110 && window.bootstrap && bootstrap.Offcanvas) {
                var closeBtn = oc.querySelector('[data-agenda-oc-close]');
                // Usa o mesmo caminho do botão fechar (respeita eventuais confirmações do agenda.js).
                if (closeBtn) closeBtn.click();
                else bootstrap.Offcanvas.getOrCreateInstance(oc).hide();
            }
        }
        grip.addEventListener('pointerup', end);
        grip.addEventListener('pointercancel', end);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', build);
    } else {
        build();
    }
})();
