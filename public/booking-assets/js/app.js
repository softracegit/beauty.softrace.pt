/**
 * Fluxo público de marcação — carrinho local + modal Bootstrap.
 */
(function () {
    'use strict';

    var locale = (typeof window !== 'undefined' && window.bookingLocale) ? window.bookingLocale : 'pt-PT';
    function stripeLocale() {
        var normalized = String(locale).toLowerCase();
        if (normalized.indexOf('en') === 0) {
            return 'en';
        }
        if (normalized.indexOf('es') === 0) {
            return 'es';
        }
        return 'pt';
    }
    function t(key, replacements) {
        var str = (window.bookingI18n && window.bookingI18n[key]) || key;
        if (!replacements) return str;
        Object.keys(replacements).forEach(function (k) {
            str = str.split(':' + k).join(String(replacements[k]));
        });
        return str;
    }

    function readBookingStoreSlug() {
        var body = typeof document !== 'undefined' ? document.body : null;
        if (!body) {
            return 'default';
        }
        var attr = body.getAttribute('data-booking-store-slug');
        if (attr && String(attr).trim() !== '') {
            return String(attr).trim();
        }
        var idx = body.getAttribute('data-booking-index-url');
        if (idx && typeof idx === 'string') {
            var path = idx.replace(/^https?:\/\/[^/]+/i, '');
            var parts = path.split('/').filter(function (p) {
                return p.length > 0;
            });
            if (parts.length >= 2 && parts[0] === 'booking') {
                return parts[1];
            }
        }
        return 'default';
    }

    var BOOKING_STORE_SLUG = readBookingStoreSlug();
    var STORAGE_KEY = 'booking_cart_v1:' + BOOKING_STORE_SLUG;
    var TECH_STORAGE_KEY = 'booking_technician_v1:' + BOOKING_STORE_SLUG;
    var DATETIME_STORAGE_KEY = 'booking_datetime_v1:' + BOOKING_STORE_SLUG;
    var CONTACT_STORAGE_KEY = 'booking_contact_v1:' + BOOKING_STORE_SLUG;
    var STRIPE_CHECKOUT_PUBLIC_ID_KEY = 'booking_checkout_public_id:' + BOOKING_STORE_SLUG;
    var BOOKING_CHECKOUT_INVOICE_OPTS_KEY = 'booking_checkout_invoice_opts_v1:' + BOOKING_STORE_SLUG;
    var SLOT_HOLD_STORAGE_KEY = 'booking_slot_hold_v1:' + BOOKING_STORE_SLUG;
    /** Aviso a mostrar no passo Data/Hora depois de o horário ter sido ocupado (ex.: na agenda durante o checkout). */
    var SLOTS_NOTICE_STORAGE_KEY = 'booking_slots_notice_v1:' + BOOKING_STORE_SLUG;

    (function migrateLegacyBookingStorageKeys() {
        if (BOOKING_STORE_SLUG !== 'default') {
            return;
        }
        var map = [
            ['booking_cart_v1', STORAGE_KEY],
            ['booking_technician_v1', TECH_STORAGE_KEY],
            ['booking_datetime_v1', DATETIME_STORAGE_KEY],
            ['booking_contact_v1', CONTACT_STORAGE_KEY],
            ['booking_checkout_public_id', STRIPE_CHECKOUT_PUBLIC_ID_KEY],
            ['booking_slot_hold_v1', SLOT_HOLD_STORAGE_KEY],
        ];
        try {
            map.forEach(function (pair) {
                var legacy = localStorage.getItem(pair[0]);
                if (legacy != null && legacy !== '' && !localStorage.getItem(pair[1])) {
                    localStorage.setItem(pair[1], legacy);
                }
            });
        } catch (e) {
            /* ignore */
        }
    })();

    var bookingStorage = createBookingStorage();
    var dateTimeInitAttempts = 0;
    /** Definido em initDateTimeStep: volta a pedir horários com a duração atual do carrinho. */
    var bookingRefreshDateTimeSlotsFn = null;
    /** Definido em initDateTimeStep: alinha `selectedTime` com booking_datetime_v1 (evita re-acquire em loop após conflito). */
    var syncBookingDateTimeSlotFromStorage = null;

    var checkoutPaymentState = {
        clientSecret: null,
        customerSessionClientSecret: null,
        publishableKey: null,
        bookingPublicId: null,
        stripe: null,
        elements: null,
        walletAppliedCents: 0,
        stripeAmountCents: null,
        intentPrepareInFlight: false,
        intentPrepareSeq: 0,
        ensureIntentScheduled: false,
        /** Intents por combinação wallet:stripe (ex. "0:1200", "800:400") ou wallet_only:800 */
        intentCache: {},
        /** Resposta do servidor sobre o que esta cliente paga: { level: none|deposit|full, amount, message } */
        serverRequirement: null,
    };

    var CHECKOUT_INTENT_CACHE_STORAGE_KEY = 'booking_checkout_intent_cache:' + BOOKING_STORE_SLUG;

    function formatMoneyEUR(amount) {
        return (
            new Intl.NumberFormat(locale, {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            }).format(amount) + '\u00A0€'
        );
    }

    /** Preço de catálogo (serviço / variante / extra): 0 € → «Sob consulta». */
    function isOnRequestPrice(amount) {
        var n = Number(amount);
        return !Number.isFinite(n) || Math.round(n * 100) / 100 <= 0;
    }

    function formatCatalogPriceEUR(amount, opts) {
        if (isOnRequestPrice(amount)) {
            return t('price_on_request');
        }
        var formatted = formatMoneyEUR(amount);
        return opts && opts.plus ? '+' + formatted : formatted;
    }

    /** Usa priceFormatted do PHP quando existe, mas força «Sob consulta» se o valor numérico for 0. */
    function catalogPriceLabel(item, opts) {
        if (!item || typeof item !== 'object') {
            return formatCatalogPriceEUR(0, opts);
        }
        if (isOnRequestPrice(item.price)) {
            return t('price_on_request');
        }
        if (item.priceFormatted != null && String(item.priceFormatted).trim() !== '') {
            var label = String(item.priceFormatted);
            return opts && opts.plus ? '+' + label : label;
        }
        return formatCatalogPriceEUR(item.price, opts);
    }

    function createBookingStorage() {
        function makeNoopStorage() {
            return {
                setItem: function () {},
                getItem: function () {
                    return null;
                },
                removeItem: function () {},
            };
        }

        try {
            var testKeyLocal = '__booking_local_test__';
            window.localStorage.setItem(testKeyLocal, '1');
            window.localStorage.removeItem(testKeyLocal);
            return {
                setItem: function (key, value) {
                    window.localStorage.setItem(key, value);
                },
                getItem: function (key) {
                    var val = window.localStorage.getItem(key);
                    if (val != null) {
                        return val;
                    }
                    try {
                        var sessionVal = window.sessionStorage.getItem(key);
                        if (sessionVal != null) {
                            window.localStorage.setItem(key, sessionVal);
                        }
                        return sessionVal;
                    } catch (e) {
                        return null;
                    }
                },
                removeItem: function (key) {
                    window.localStorage.removeItem(key);
                    try {
                        window.sessionStorage.removeItem(key);
                    } catch (e) {
                        /* ignore */
                    }
                },
            };
        } catch (e) {
            try {
                var testKeySession = '__booking_session_test__';
                window.sessionStorage.setItem(testKeySession, '1');
                window.sessionStorage.removeItem(testKeySession);
                return {
                    setItem: function (key, value) {
                        window.sessionStorage.setItem(key, value);
                    },
                    getItem: function (key) {
                        return window.sessionStorage.getItem(key);
                    },
                    removeItem: function (key) {
                        window.sessionStorage.removeItem(key);
                    },
                };
            } catch (err) {
                return makeNoopStorage();
            }
        }
    }

    function parseServicePayload(raw) {
        if (!raw) {
            return null;
        }
        try {
            return JSON.parse(raw);
        } catch (e) {
            return null;
        }
    }

    function generateLineId() {
        if (typeof crypto !== 'undefined' && crypto.randomUUID) {
            return crypto.randomUUID();
        }
        return 'line-' + Date.now() + '-' + Math.random().toString(36).slice(2, 9);
    }

    var state = {
        items: [],
        pending: null,
    };

    var slotHoldState = {
        holdPublicId: '',
        sessionToken: '',
        expiresAt: '',
        date: '',
        time: '',
        agentId: '',
        servicesSignature: '',
    };
    var slotHoldTimer = {
        intervalId: null,
        expiredModalShown: false,
    };
    var suppressSlotHoldUiErrors = false;
    var slotHoldAcquirePromise = null;
    var slotHoldAcquireKey = '';
    var pendingDateTimeSlotsErrorNotice = '';
    var slotHoldShowZeroDuringExpiredModal = false;

    var els = {};

    function cacheElements() {
        els.modal = document.getElementById('bookingModal');
        els.modalTitle = document.getElementById('bookingModalTitle');
        els.modalMeta = document.getElementById('booking-modal-service-meta');
        els.modalOptionsWrap = document.getElementById('booking-modal-options-wrap');
        els.modalSingleWrap = document.getElementById('booking-modal-single-wrap');
        els.modalSingle = document.getElementById('booking-modal-single');
        els.modalOptions = document.getElementById('booking-modal-options');
        els.modalOptionsError = document.getElementById('booking-modal-options-error');
        els.modalAddons = document.getElementById('booking-modal-addons');
        els.modalStepper = document.getElementById('booking-modal-stepper');
        els.modalBack = document.getElementById('booking-modal-back');
        els.modalExtrasWrap = document.getElementById('booking-modal-extras-wrap');
        els.modalExtras = document.getElementById('booking-modal-extras');
        els.modalConfirm = document.getElementById('booking-modal-confirm');
        els.modalFooterAdd = document.getElementById('booking-modal-footer-add');
        els.modalFooterEdit = document.getElementById('booking-modal-footer-edit');
        els.modalRemoveLine = document.getElementById('booking-modal-remove-line');
        els.modalApplyEdit = document.getElementById('booking-modal-apply-edit');
        els.summaryEmpty = document.getElementById('booking-summary-empty');
        els.summaryList = document.getElementById('booking-summary-list');
        els.summaryFees = document.getElementById('booking-summary-fees');
        els.summaryTotal = document.getElementById('booking-summary-total');
        els.summaryTotalValue = document.getElementById('booking-summary-total-value');
        els.summaryTotalCount = document.getElementById('booking-summary-total-count');
        els.summaryTotalDuration = document.getElementById('booking-summary-total-duration');
        els.summaryTotalMobileMeta = document.getElementById('booking-summary-total-mobile-meta');
        els.summaryTech = document.getElementById('booking-summary-technician');
        els.summaryTechAvatar = document.getElementById('booking-summary-tech-avatar');
        els.summaryTechName = document.getElementById('booking-summary-tech-name');
        els.summaryTechMeta = document.getElementById('booking-summary-tech-meta');
        els.summaryDateTime = document.getElementById('booking-summary-datetime');
        els.summaryDateLabel = document.getElementById('booking-summary-date-label');
        els.summaryTimeLabel = document.getElementById('booking-summary-time-label');
        els.summarySlotHold = document.getElementById('booking-summary-slot-hold');
        els.summarySlotHoldTime = document.getElementById('booking-summary-slot-hold-time');
        els.servicesPageHeading = document.getElementById('booking-services-page-heading');
        els.nextBtn = document.getElementById('booking-next');
        els.slotHoldExpiredModal = document.getElementById('booking-slot-hold-expired-modal');
        els.slotHoldRestartBtn = document.getElementById('booking-slot-hold-restart');
        els.slotHoldExtendBtn = document.getElementById('booking-slot-hold-extend');
        els.slotHoldFeedback = document.getElementById('booking-slot-hold-feedback');
    }

    function getModalInstance() {
        if (!els.modal || typeof bootstrap === 'undefined' || !bootstrap.Modal) {
            return null;
        }
        return bootstrap.Modal.getOrCreateInstance(els.modal);
    }

    function lockSummaryPanelDuringModal() {
        var panel = document.querySelector('.booking-summary-panel');
        if (!panel) {
            return;
        }
        var rect = panel.getBoundingClientRect();
        if (!rect || rect.width <= 0) {
            return;
        }
        panel.setAttribute('data-modal-locked', '1');
        panel.style.position = 'fixed';
        panel.style.top = 'var(--booking-sticky-offset)';
        panel.style.left = rect.left + 'px';
        panel.style.width = rect.width + 'px';
        panel.style.zIndex = '1010';
    }

    function unlockSummaryPanelAfterModal() {
        var panel = document.querySelector('.booking-summary-panel[data-modal-locked="1"]');
        if (!panel) {
            return;
        }
        panel.removeAttribute('data-modal-locked');
        panel.style.removeProperty('position');
        panel.style.removeProperty('top');
        panel.style.removeProperty('left');
        panel.style.removeProperty('width');
        panel.style.removeProperty('z-index');
    }

    function normalizeFeeEntry(fee) {
        if (!fee || typeof fee !== 'object') {
            return null;
        }
        var feeId = fee.fee_id != null ? fee.fee_id : fee.id;
        if (feeId == null || feeId === '') {
            return null;
        }
        var price = Number(fee.price);
        if (!Number.isFinite(price)) {
            price = 0;
        }
        var entry = {
            fee_id: Number(feeId),
            name: String(fee.name || 'Taxa'),
            price: price,
            priceFormatted: fee.priceFormatted || formatMoneyEUR(price),
        };
        if (fee.price_token) {
            entry.price_token = String(fee.price_token);
        }
        return entry;
    }

    function feesFromServiceSnapshot(svc) {
        if (!svc || !Array.isArray(svc.fees)) {
            return [];
        }
        return svc.fees.map(normalizeFeeEntry).filter(Boolean);
    }

    function getApplicableFees() {
        var byId = {};
        state.items.forEach(function (line) {
            var sourceFees = [];
            if (Array.isArray(line.fees) && line.fees.length) {
                sourceFees = line.fees;
            } else if (line.editSnapshot) {
                sourceFees = feesFromServiceSnapshot(line.editSnapshot);
            }
            sourceFees.forEach(function (raw) {
                var fee = normalizeFeeEntry(raw);
                if (!fee) {
                    return;
                }
                var key = String(fee.fee_id);
                if (!byId[key]) {
                    byId[key] = fee;
                }
            });
        });
        return Object.keys(byId)
            .map(function (key) {
                return byId[key];
            })
            .sort(function (a, b) {
                return String(a.name).localeCompare(String(b.name), 'pt');
            });
    }

    function getServicesSubtotal() {
        return state.items.reduce(function (sum, line) {
            return sum + (Number(line.price) || 0);
        }, 0);
    }

    function getFeesSubtotal() {
        return getApplicableFees().reduce(function (sum, fee) {
            return sum + (Number(fee.price) || 0);
        }, 0);
    }

    function getTotalAmount() {
        return Math.round((getServicesSubtotal() + getFeesSubtotal()) * 100) / 100;
    }

    function parseDurationToMinutes(text) {
        if (!text) {
            return 0;
        }
        var raw = String(text).toLowerCase();
        var hoursMatch = raw.match(/(\d+)\s*h/);
        var minsMatch = raw.match(/(\d+)\s*min/);
        var hours = hoursMatch ? Number(hoursMatch[1]) : 0;
        var mins = minsMatch ? Number(minsMatch[1]) : 0;
        return (hours * 60) + mins;
    }

    function getTotalDurationMinutes() {
        return state.items.reduce(function (sum, line) {
            var mins = Number(line.durationMinutes);
            if (!Number.isFinite(mins) || mins <= 0) {
                mins = parseDurationToMinutes(line.duration);
            }
            return sum + (Number.isFinite(mins) ? mins : 0);
        }, 0);
    }

    function formatDuration(totalMinutes) {
        var mins = Math.max(0, Math.round(Number(totalMinutes) || 0));
        var hours = Math.floor(mins / 60);
        var rest = mins % 60;
        if (hours > 0 && rest > 0) {
            return hours + 'h' + String(rest).padStart(2, '0') + 'min';
        }
        if (hours > 0) {
            return hours + 'h';
        }
        return rest + 'min';
    }
    var formatDurationPT = formatDuration;

    function formatDateLabel(dateIso) {
        if (!dateIso || !/^\d{4}-\d{2}-\d{2}$/.test(String(dateIso))) {
            return '';
        }
        var parts = String(dateIso).split('-');
        var year = Number(parts[0]);
        var month = Number(parts[1]) - 1;
        var day = Number(parts[2]);
        var d = new Date(year, month, day);
        if (isNaN(d.getTime())) {
            return '';
        }
        var weekday = new Intl.DateTimeFormat(locale, { weekday: 'long' }).format(d);
        var monthLabel = new Intl.DateTimeFormat(locale, { month: 'short' }).format(d);
        var weekdayCap = weekday.charAt(0).toUpperCase() + weekday.slice(1);
        var monthCap = monthLabel.charAt(0).toUpperCase() + monthLabel.slice(1).replace(/\.$/, '');
        return weekdayCap + ', ' + day + ' ' + monthCap;
    }
    var formatDateLabelPt = formatDateLabel;

    function formatEndTime(startTime, totalMinutes) {
        if (!startTime || !/^\d{2}:\d{2}$/.test(String(startTime))) {
            return '';
        }
        var h = Number(String(startTime).slice(0, 2));
        var m = Number(String(startTime).slice(3, 5));
        if (isNaN(h) || isNaN(m)) {
            return '';
        }
        var total = (h * 60 + m + Math.max(0, Math.round(Number(totalMinutes) || 0))) % (24 * 60);
        var hh = String(Math.floor(total / 60)).padStart(2, '0');
        var mm = String(total % 60).padStart(2, '0');
        return hh + ':' + mm;
    }

    function getTechnicianInitials(name) {
        if (!name || typeof name !== 'string') {
            return '?';
        }
        var parts = name.trim().split(/\s+/).filter(function (p) {
            return p.length > 0;
        });
        if (parts.length === 0) {
            return '?';
        }
        var first = parts[0];
        var last = parts[parts.length - 1];
        var a = first.charAt(0);
        var b =
            parts.length > 1
                ? last.charAt(0)
                : first.length > 1
                  ? first.charAt(1)
                  : '';
        var s = (a + b).toUpperCase();
        return s || '?';
    }

    function renderSummaryTechAvatar(tech) {
        if (!els.summaryTechAvatar) {
            return;
        }
        var container = els.summaryTechAvatar;
        container.innerHTML = '';
        container.classList.remove('booking-summary-tech__avatar--has-img');

        var rawUrl = tech.avatar != null ? String(tech.avatar).trim() : '';
        var initials = getTechnicianInitials(tech.name);

        function showInitials() {
            var span = document.createElement('span');
            span.className = 'booking-summary-tech__avatar-fallback';
            span.textContent = initials;
            container.appendChild(span);
        }

        if (rawUrl) {
            var img = document.createElement('img');
            img.alt = '';
            img.loading = 'lazy';
            img.decoding = 'async';
            img.src = rawUrl;
            img.addEventListener('load', function () {
                container.classList.add('booking-summary-tech__avatar--has-img');
            });
            img.addEventListener('error', function () {
                img.remove();
                showInitials();
            });
            container.appendChild(img);
        } else {
            showInitials();
        }
    }

    function isPresetAgentBookingFlow() {
        var body = document.body;
        if (!body) {
            return false;
        }
        if (body.getAttribute('data-booking-skip-staff-step') === '1') {
            return true;
        }
        if (body.classList.contains('booking-flow--preset-agent')) {
            return true;
        }
        var tech = getTechnicianSelection();
        return !!(tech && tech.agentLandingUrl);
    }

    function renderSummaryExtras() {
        var hasItems = state.items.length > 0;
        var tech = getTechnicianSelection();
        var dt = getDateTimeSelection();

        if (els.summaryTech) {
            var showTech = !!tech && (hasItems || isPresetAgentBookingFlow());
            els.summaryTech.classList.toggle('is-hidden', !showTech);
            if (showTech) {
                if (els.summaryTechName) {
                    els.summaryTechName.textContent = tech.name || '';
                }
                if (els.summaryTechMeta) {
                    els.summaryTechMeta.textContent = tech.specialization || '';
                }
                renderSummaryTechAvatar(tech);
            }
        }

        if (els.summaryDateTime) {
            var showDateTime = hasItems && !!dt;
            els.summaryDateTime.classList.toggle('is-hidden', !showDateTime);
            if (showDateTime) {
                if (els.summaryDateLabel) {
                    els.summaryDateLabel.textContent = formatDateLabelPt(dt.date);
                }
                if (els.summaryTimeLabel) {
                    var start = dt.time || '';
                    var end = formatEndTime(start, getTotalDurationMinutes());
                    els.summaryTimeLabel.textContent = end ? start + ' - ' + end : start;
                }
            }
        }
    }

    function isServiceParentInCart(serviceId) {
        if (serviceId == null || serviceId === '') {
            return false;
        }
        var sid = String(serviceId);
        return state.items.some(function (l) {
            return l && l.id != null && String(l.id) === sid;
        });
    }

    function syncBookingServicesPageHeading() {
        var el = els.servicesPageHeading;
        if (!el) {
            return;
        }
        var emptyText = el.getAttribute('data-heading-empty') || '';
        var hasItemsText = el.getAttribute('data-heading-has-items') || '';
        if (!emptyText || !hasItemsText) {
            return;
        }
        el.textContent = state.items.length > 0 ? hasItemsText : emptyText;
    }

    /** Marca na lista o serviço que está no resumo (radio ativo). Sem name no input — senão o grupo nativo desmarca os outros. */
    function syncServiceListSelection() {
        var selectedIds = {};
        (state.items || []).forEach(function (line) {
            if (line && line.id != null && line.id !== '') {
                selectedIds[String(line.id)] = true;
            }
        });
        document.querySelectorAll('.booking-row--btn[data-service]').forEach(function (btn) {
            var payload = parseServicePayload(btn.getAttribute('data-service'));
            var selected = !!(payload && payload.id != null && selectedIds[String(payload.id)]);
            btn.classList.toggle('is-selected', selected);
            btn.setAttribute('aria-pressed', selected ? 'true' : 'false');
            var radio = btn.querySelector('.booking-row__chevron input[type="radio"]');
            if (radio) {
                radio.checked = selected;
                if (selected) {
                    radio.setAttribute('checked', 'checked');
                } else {
                    radio.removeAttribute('checked');
                }
            }
        });
    }

    function renderSummary() {
        var holdPromise = Promise.resolve();
        try {
            if (!els.summaryList || !els.summaryEmpty || !els.summaryTotal) {
                return holdPromise;
            }
            renderSlotHoldBanner();

            if (state.items.length === 0) {
                els.summaryEmpty.classList.remove('is-hidden');
                els.summaryList.classList.add('is-hidden');
                els.summaryList.innerHTML = '';
                if (els.summaryFees) {
                    els.summaryFees.classList.add('is-hidden');
                    els.summaryFees.innerHTML = '';
                }
                els.summaryTotal.classList.add('is-hidden');
                if (els.nextBtn) {
                    els.nextBtn.disabled = true;
                }
                renderSummaryExtras();
                closeSummaryDrawer();
                holdPromise = releaseSlotHold('cart_empty', { keepalive: true });
                scheduleBookingSummaryFooterVisualBottom();
                return holdPromise;
            }

            els.summaryEmpty.classList.add('is-hidden');
            els.summaryList.classList.remove('is-hidden');
            els.summaryTotal.classList.remove('is-hidden');
            if (els.nextBtn) {
                var requirement = els.nextBtn.getAttribute('data-next-requires');
                if (requirement === 'technician') {
                    els.nextBtn.disabled = !hasSelectedTechnician();
                } else if (requirement === 'datetime') {
                    els.nextBtn.disabled = !hasSelectedDateTime();
                } else if (requirement === 'checkout') {
                    els.nextBtn.disabled = !hasCheckoutContact();
                } else {
                    els.nextBtn.disabled = false;
                }
            }

            els.summaryList.innerHTML = '';
            state.items.forEach(function (line) {
                var li = document.createElement('li');
                li.className = 'booking-summary-line';
                li.setAttribute('data-line-id', line.lineId);

                var snap = line.editSnapshot;
                var hasOption =
                    line.service_option_id != null &&
                    line.service_option_id !== '' &&
                    String(line.service_option_id) !== 'undefined';
                var parentName = hasOption && snap && snap.name ? snap.name : '';
                var displayName = line.name || parentName || '';

                var hasVariantName = hasOption && parentName && displayName && displayName !== parentName;

                var body = document.createElement('div');
                body.className = 'booking-summary-line__body';

                var serviceNameEl = document.createElement('span');
                serviceNameEl.className = 'booking-summary-line__service';
                // "Categoria - Serviço"; a variante fica na linha de baixo, mais pequena
                serviceNameEl.textContent = serviceNameWithCategory(snap, hasVariantName ? parentName : displayName);
                body.appendChild(serviceNameEl);

                if (hasVariantName) {
                    var optionNameEl = document.createElement('span');
                    optionNameEl.className = 'booking-summary-line__option';
                    optionNameEl.textContent = displayName;
                    body.appendChild(optionNameEl);
                }

                if (Array.isArray(line.extras) && line.extras.length) {
                    line.extras.forEach(function (ex) {
                        var extraEl = document.createElement('span');
                        extraEl.className = 'booking-summary-line__extra';
                        extraEl.textContent = '+ ' + (ex.name || t('extra_fallback'));
                        body.appendChild(extraEl);
                    });
                }
                if (Array.isArray(line.addons) && line.addons.length) {
                    line.addons.forEach(function (addon) {
                        var addonEl = document.createElement('span');
                        addonEl.className = 'booking-summary-line__extra booking-summary-line__extra--addon';
                        addonEl.textContent = '+ ' + (addon.name || t('extra_fallback'));
                        body.appendChild(addonEl);
                    });
                }

                var durationEl = document.createElement('span');
                durationEl.className = 'booking-summary-line__duration';
                durationEl.textContent = line.duration || '';
                body.appendChild(durationEl);

                var side = document.createElement('div');
                side.className = 'booking-summary-line__side';

                var asideStack = document.createElement('div');
                asideStack.className = 'booking-summary-line__aside-stack';

                var price = document.createElement('span');
                price.className = 'booking-summary-line__price';
                price.textContent = line.priceFormatted || formatCatalogPriceEUR(line.price);

                var editBtn = document.createElement('button');
                editBtn.type = 'button';
                editBtn.className = 'booking-summary-line__edit';
                var editLabel =
                    hasVariantName
                        ? serviceNameWithCategory(snap, parentName) + ' — ' + displayName
                        : serviceNameWithCategory(snap, displayName);
                editBtn.setAttribute('aria-label', t('edit_service_aria', { label: editLabel }));
                editBtn.innerHTML = '<i class="bi bi-pencil-square" aria-hidden="true"></i>';
                editBtn.addEventListener('click', function () {
                    openEditModal(line);
                });

                asideStack.appendChild(price);
                asideStack.appendChild(editBtn);
                side.appendChild(asideStack);

                li.appendChild(body);
                li.appendChild(side);
                els.summaryList.appendChild(li);
            });

            var applicableFees = getApplicableFees();
            if (els.summaryFees) {
                els.summaryFees.innerHTML = '';
                if (applicableFees.length) {
                    els.summaryFees.classList.remove('is-hidden');
                    applicableFees.forEach(function (fee) {
                        var row = document.createElement('div');
                        row.className = 'booking-summary-fee';
                        row.setAttribute('role', 'listitem');

                        var label = document.createElement('span');
                        label.className = 'booking-summary-fee__label';
                        label.textContent = fee.name || '';

                        var value = document.createElement('span');
                        value.className = 'booking-summary-fee__value';
                        value.textContent = fee.priceFormatted || formatMoneyEUR(fee.price);

                        row.appendChild(label);
                        row.appendChild(value);
                        els.summaryFees.appendChild(row);
                    });
                } else {
                    els.summaryFees.classList.add('is-hidden');
                }
            }

            if (els.summaryTotalValue) {
                els.summaryTotalValue.textContent = formatCatalogPriceEUR(getTotalAmount());
            }
            if (els.summaryTotalCount) {
                var count = state.items.length;
                els.summaryTotalCount.textContent = count + ' ' + t(count === 1 ? 'service_one' : 'services_other');
            }
            if (els.summaryTotalDuration) {
                els.summaryTotalDuration.textContent = formatDurationPT(getTotalDurationMinutes());
            }
            renderSummaryExtras();
            renderSlotHoldBanner();
            updateCheckoutPaymentPreview();
            holdPromise = ensureSlotHoldForCurrentSelection();
            scheduleBookingSummaryFooterVisualBottom();
            return holdPromise;
        } finally {
            syncBookingServicesPageHeading();
            syncServiceListSelection();
        }
    }

    function removeLine(lineId) {
        state.items = state.items.filter(function (l) {
            return l.lineId !== lineId;
        });
        persist();
        var summaryPromise = renderSummary() || Promise.resolve();
        if (state.items.length > 0 && bookingRefreshDateTimeSlotsFn) {
            bookingRefreshDateTimeSlotsFn();
        }
        if (state.items.length === 0) {
            summaryPromise.finally(function () {
                redirectToStep1IfNeeded();
            });
        }
    }

    function redirectToStep1IfNeeded() {
        var body = document.body;
        if (!body) {
            return;
        }
        var classList = body.classList;
        var isStep2Or3 =
            classList.contains('booking-page--technician') ||
            classList.contains('booking-page--datetime') ||
            classList.contains('booking-page--step3');
        if (!isStep2Or3) {
            return;
        }
        var indexUrl = body.getAttribute('data-booking-index-url');
        if (indexUrl) {
            window.location.href = indexUrl;
        }
    }

    function persist() {
        try {
            bookingStorage.setItem(
                STORAGE_KEY,
                JSON.stringify({
                    items: state.items,
                    updatedAt: Date.now(),
                })
            );
        } catch (e) {
            /* ignore */
        }
        if (document.body && document.body.classList.contains('booking-page--technician')) {
            refreshTechnicianEligibility();
        }
    }

    function getSelectedServiceIds() {
        var ids = {};
        state.items.forEach(function (line) {
            if (line && line.id != null) {
                ids[String(line.id)] = true;
            }
        });
        return Object.keys(ids);
    }

    /** Variantes no carrinho: a escolhida em cada serviço e os adicionais. */
    function getSelectedOptionIds() {
        var ids = {};
        (state.items || []).forEach(function (line) {
            if (!line) {
                return;
            }
            if (line.service_option_id != null && line.service_option_id !== '') {
                ids[String(line.service_option_id)] = true;
            }
            (Array.isArray(line.addons) ? line.addons : []).forEach(function (addon) {
                if (addon && addon.id != null && addon.id !== '') {
                    ids[String(addon.id)] = true;
                }
            });
        });
        return Object.keys(ids).filter(function (id) {
            return /^\d+$/.test(id);
        });
    }

    function getSelectedExtraPairs() {
        var pairs = [];
        var seen = {};
        (state.items || []).forEach(function (line) {
            if (!line || line.id == null) {
                return;
            }
            (line.extras || []).forEach(function (ex) {
                if (!ex || ex.id == null || ex.id === '') {
                    return;
                }
                var key = String(line.id) + ':' + String(ex.id);
                if (seen[key]) {
                    return;
                }
                seen[key] = true;
                pairs.push({ serviceId: String(line.id), extraId: String(ex.id) });
            });
        });
        return pairs;
    }

    function saveTechnicianSelection(tech) {
        try {
            bookingStorage.setItem(
                TECH_STORAGE_KEY,
                JSON.stringify({
                    id: tech.id,
                    name: tech.name,
                    specialization: tech.specialization || '',
                    avatar: tech.avatar || '',
                    agentLandingUrl: tech.agentLandingUrl || '',
                    updatedAt: Date.now(),
                })
            );
        } catch (e) {
            /* ignore */
        }
    }

    function clearTechnicianSelection() {
        try {
            bookingStorage.removeItem(TECH_STORAGE_KEY);
        } catch (e) {
            /* ignore */
        }
        releaseSlotHold('technician_cleared');
    }

    function getTechnicianSelection() {
        try {
            var raw = bookingStorage.getItem(TECH_STORAGE_KEY);
            if (!raw) {
                return null;
            }
            var data = JSON.parse(raw);
            if (!data || data.id == null) {
                return null;
            }
            if (isBookingStoredSelectionExpired(data.updatedAt)) {
                clearPersistedBookingSelection();
                return null;
            }
            if (String(data.id) === 'any') {
                data.name = t('any_staff') || data.name || '';
                data.specialization = t('no_preference') || data.specialization || '';
            }
            return data;
        } catch (e) {
            return null;
        }
    }

    function hasSelectedTechnician() {
        return !!getTechnicianSelection();
    }

    function initPresetAgentFromDom() {
        var body = document.body;
        if (!body) {
            return;
        }
        var presetId = body.getAttribute('data-booking-preset-agent-id');
        if (!presetId) {
            return;
        }
        saveTechnicianSelection({
            id: presetId,
            name: body.getAttribute('data-booking-preset-agent-name') || '',
            specialization: body.getAttribute('data-booking-preset-agent-specialization') || '',
            avatar: body.getAttribute('data-booking-preset-agent-avatar') || '',
            agentLandingUrl: body.getAttribute('data-booking-preset-agent-url') || '',
        });
        body.classList.add('booking-flow--preset-agent');
        renderSummary();
    }

    function applyPresetAgentNavLinks() {
        var tech = getTechnicianSelection();
        if (!tech || !tech.agentLandingUrl) {
            return;
        }
        document.body.classList.add('booking-flow--preset-agent');
        if (!document.body.classList.contains('booking-page--datetime')) {
            return;
        }
        document.querySelectorAll('.booking-navbar__back, .booking-minimal-back').forEach(function (back) {
            back.setAttribute('href', tech.agentLandingUrl);
        });
    }

    function saveDateTimeSelection(payload) {
        try {
            bookingStorage.setItem(
                DATETIME_STORAGE_KEY,
                JSON.stringify({
                    date: payload.date || '',
                    time: payload.time || '',
                    updatedAt: Date.now(),
                })
            );
        } catch (e) {
            /* ignore */
        }
    }

    function getDateTimeSelection() {
        try {
            var raw = bookingStorage.getItem(DATETIME_STORAGE_KEY);
            if (!raw) {
                return null;
            }
            var data = JSON.parse(raw);
            if (!data || !data.date || !data.time) {
                return null;
            }
            if (isBookingStoredSelectionExpired(data.updatedAt)) {
                clearPersistedBookingSelection();
                return null;
            }
            return data;
        } catch (e) {
            return null;
        }
    }

    function hasSelectedDateTime() {
        return !!getDateTimeSelection();
    }

    function loadSlotHoldState() {
        try {
            var raw = bookingStorage.getItem(SLOT_HOLD_STORAGE_KEY);
            if (!raw) {
                return;
            }
            var parsed = JSON.parse(raw);
            if (!parsed || typeof parsed !== 'object') {
                return;
            }
            slotHoldState = Object.assign({}, slotHoldState, parsed);
        } catch (e) {
            /* ignore */
        }
    }

    function persistSlotHoldState() {
        try {
            bookingStorage.setItem(SLOT_HOLD_STORAGE_KEY, JSON.stringify(slotHoldState));
        } catch (e) {
            /* ignore */
        }
    }

    function clearSlotHoldState() {
        slotHoldState = {
            holdPublicId: '',
            sessionToken: slotHoldState.sessionToken || '',
            expiresAt: '',
            date: '',
            time: '',
            agentId: '',
            servicesSignature: '',
        };
        try {
            bookingStorage.removeItem(SLOT_HOLD_STORAGE_KEY);
        } catch (e) {
            /* ignore */
        }
    }

    function ensureSlotHoldSessionToken() {
        if (slotHoldState.sessionToken) {
            return slotHoldState.sessionToken;
        }
        if (typeof crypto !== 'undefined' && crypto.randomUUID) {
            slotHoldState.sessionToken = crypto.randomUUID().replace(/-/g, '');
        } else {
            slotHoldState.sessionToken =
                String(Date.now()) + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
        }
        persistSlotHoldState();
        return slotHoldState.sessionToken;
    }

    function buildServicesPayloadRow(line) {
        var row = { id: Number(line.id) };
        if (line.service_option_id != null && line.service_option_id !== '') {
            row.service_option_id = Number(line.service_option_id);
        }
        if (line.price_token) {
            row.price_token = String(line.price_token);
        }
        if (Array.isArray(line.extras) && line.extras.length) {
            row.extras = line.extras
                .map(function (ex) {
                    var extraRow = { extra_id: Number(ex.id) };
                    if (ex.price_token) {
                        extraRow.price_token = String(ex.price_token);
                    }
                    return extraRow;
                })
                .filter(function (ex) {
                    return Number.isFinite(ex.extra_id) && ex.extra_id > 0;
                });
        }
        var fees = [];
        if (Array.isArray(line.fees) && line.fees.length) {
            fees = line.fees;
        } else if (line.editSnapshot) {
            fees = feesFromServiceSnapshot(line.editSnapshot);
        }
        if (fees.length) {
            row.fees = fees
                .map(function (fee) {
                    var normalized = normalizeFeeEntry(fee);
                    if (!normalized) {
                        return null;
                    }
                    var feeRow = { fee_id: normalized.fee_id };
                    if (normalized.price_token) {
                        feeRow.price_token = String(normalized.price_token);
                    }
                    return feeRow;
                })
                .filter(Boolean);
        }
        return row;
    }

    /** Linhas para o servidor: cada variante adicional segue como linha própria do mesmo serviço. */
    function buildServicesPayloadRows() {
        var rows = [];
        state.items.forEach(function (line) {
            rows.push(buildServicesPayloadRow(line));
            (line.addons || []).forEach(function (addon) {
                var addonId = Number(addon && addon.id);
                if (!Number.isFinite(addonId) || addonId <= 0) {
                    return;
                }
                var addonRow = { id: Number(line.id), service_option_id: addonId };
                if (addon.price_token) {
                    addonRow.price_token = String(addon.price_token);
                }
                rows.push(addonRow);
            });
        });
        return rows;
    }

    function buildServicesForSlotHoldPayload() {
        return buildServicesPayloadRows();
    }

    function computeServicesSignature(items) {
        var list = (items || [])
            .map(function (row) {
                var sid = Number(row && row.id);
                var opt =
                    row && row.service_option_id != null && row.service_option_id !== ''
                        ? Number(row.service_option_id)
                        : null;
                if (!Number.isFinite(sid) || sid <= 0) {
                    return null;
                }
                var extraIds = (row.extras || [])
                    .map(function (ex) {
                        return Number(ex && ex.id);
                    })
                    .filter(function (id) {
                        return Number.isFinite(id) && id > 0;
                    })
                    .sort(function (a, b) {
                        return a - b;
                    });
                var addonIds = (row.addons || [])
                    .map(function (a) {
                        return Number(a && a.id);
                    })
                    .filter(function (id) {
                        return Number.isFinite(id) && id > 0;
                    })
                    .sort(function (a, b) {
                        return a - b;
                    });
                return [
                    sid,
                    Number.isFinite(opt) ? opt : null,
                    extraIds.join(',') + (addonIds.length ? '|' + addonIds.join(',') : ''),
                ];
            })
            .filter(function (x) {
                return !!x;
            })
            .sort(function (a, b) {
                if (a[0] === b[0]) {
                    if (a[1] === b[1]) {
                        return String(a[2]).localeCompare(String(b[2]));
                    }
                    return (a[1] == null ? -1 : a[1]) - (b[1] == null ? -1 : b[1]);
                }
                return a[0] - b[0];
            });
        return JSON.stringify(list);
    }

    function saveContactSelection(payload) {
        try {
            bookingStorage.setItem(
                CONTACT_STORAGE_KEY,
                JSON.stringify({
                    name: payload.name || '',
                    phone: payload.phone || '',
                    phoneDisplay: payload.phoneDisplay || '',
                    email: payload.email || '',
                    notes: payload.notes || '',
                    updatedAt: Date.now(),
                })
            );
        } catch (e) {
            /* ignore */
        }
    }

    function getContactSelection() {
        try {
            var raw = bookingStorage.getItem(CONTACT_STORAGE_KEY);
            if (!raw) {
                return null;
            }
            var data = JSON.parse(raw);
            if (!data) {
                return null;
            }
            return data;
        } catch (e) {
            return null;
        }
    }

    /**
     * Checkout com cliente autenticado: só hidden name/email/phone (sem campo tel visível).
     * Convidado também tem <input name="phone" type="hidden"> para E.164 — não confundir com perfil.
     */
    function isBookingCheckoutProfileMode() {
        var form = document.getElementById('booking-checkout-form');
        if (!form) {
            return false;
        }
        return !document.getElementById('booking-contact-phone');
    }

    /** Checkout com sessão de cliente: hidden name/email/phone no formulário. */
    function mergeInvoiceSupplementEmailIntoContactPayload(contact) {
        if (!contact) {
            return contact;
        }
        var supp = document.getElementById('booking-invoice-supplement-email');
        if (supp) {
            var se = String(supp.value || '').trim();
            if (se && (!contact.email || !String(contact.email).trim())) {
                contact.email = se;
            }
        }
        return contact;
    }

    function getCheckoutContactPayload() {
        var form = document.getElementById('booking-checkout-form');
        if (form && isBookingCheckoutProfileMode()) {
            var nameEl = form.querySelector('input[name="name"]');
            var emailEl = form.querySelector('input[name="email"]');
            var phoneEl = form.querySelector('input[name="phone"]');
            var notesEl = document.getElementById('booking-contact-notes');
            return mergeInvoiceSupplementEmailIntoContactPayload({
                name: nameEl ? nameEl.value.trim() : '',
                email: emailEl ? emailEl.value.trim() : '',
                phone: phoneEl ? phoneEl.value.trim() : '',
                phoneDisplay: phoneEl ? phoneEl.value.trim() : '',
                notes: notesEl ? notesEl.value.trim() : '',
            });
        }
        /** Convidado: ler sempre o DOM (sessionStorage pode estar vazio ou desatualizado). */
        var nameInput = document.getElementById('booking-contact-name');
        var emailInput = document.getElementById('booking-contact-email');
        var phoneHidden = document.getElementById('booking-contact-phone-e164');
        var phoneInput = document.getElementById('booking-contact-phone');
        var notesInput = document.getElementById('booking-contact-notes');
        if (nameInput || emailInput || phoneHidden || phoneInput) {
            var phoneE164 = phoneHidden && phoneHidden.value ? phoneHidden.value.trim() : '';
            if (!phoneE164 && phoneInput && typeof window.intlTelInput === 'function') {
                var iti = window.intlTelInput.getInstance(phoneInput);
                if (iti && typeof iti.getNumber === 'function' && phoneInput.value.trim() !== '') {
                    if (typeof iti.isValidNumber !== 'function' || iti.isValidNumber()) {
                        phoneE164 = iti.getNumber() || '';
                    }
                }
            }
            var stored = getContactSelection() || {};
            return mergeInvoiceSupplementEmailIntoContactPayload({
                name: (nameInput && nameInput.value.trim()) || stored.name || '',
                email: (emailInput && emailInput.value.trim()) || stored.email || '',
                phone: phoneE164 || stored.phone || '',
                phoneDisplay: (phoneInput && phoneInput.value.trim()) || stored.phoneDisplay || '',
                notes: (notesInput && notesInput.value.trim()) || stored.notes || '',
            });
        }
        return mergeInvoiceSupplementEmailIntoContactPayload(getContactSelection());
    }

    function flushGuestContactFromDomToStorage() {
        if (isBookingCheckoutProfileMode()) {
            return;
        }
        var p = getCheckoutContactPayload();
        if (p && (p.name || p.email || p.phone)) {
            saveContactSelection(p);
        }
    }

    function getBookingDepositPercent() {
        var app = document.querySelector('.booking-app[data-booking-deposit-percent]');
        var pct = 20;
        if (app) {
            var rawPct = parseInt(app.getAttribute('data-booking-deposit-percent'), 10);
            if (Number.isFinite(rawPct) && rawPct >= 0 && rawPct <= 100) {
                pct = rawPct;
            }
        }
        return pct;
    }

    function getBookingDepositPolicy() {
        var app = document.querySelector('.booking-app[data-booking-deposit-policy]');
        if (!app) return null;
        try {
            var raw = app.getAttribute('data-booking-deposit-policy') || '';
            if (!raw) return null;
            var parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' ? parsed : null;
        } catch (e) {
            return null;
        }
    }

    function matchDepositTier(subtotal) {
        var policy = getBookingDepositPolicy();
        var sub = Math.max(0, parseFloat(subtotal) || 0);
        var channelOn = policy && (policy.booking_enabled === true
            || (policy.booking_enabled == null && policy.enabled));
        if (!channelOn || sub <= 0) {
            return null;
        }
        var tiers = Array.isArray(policy.tiers) ? policy.tiers.slice() : [];
        tiers.sort(function (a, b) {
            var au = a && a.up_to != null && a.up_to !== '' ? parseFloat(a.up_to) : Infinity;
            var bu = b && b.up_to != null && b.up_to !== '' ? parseFloat(b.up_to) : Infinity;
            return au - bu;
        });
        for (var i = 0; i < tiers.length; i++) {
            var up = tiers[i] && tiers[i].up_to != null && tiers[i].up_to !== '' ? parseFloat(tiers[i].up_to) : null;
            if (up === null || !Number.isFinite(up) || sub <= up + 0.00001) {
                return tiers[i];
            }
        }
        return tiers.length ? tiers[tiers.length - 1] : null;
    }

    function amountFromDepositPolicy(subtotal) {
        var sub = Math.max(0, parseFloat(subtotal) || 0);
        var tier = matchDepositTier(sub);
        if (!tier) {
            return getBookingDepositPolicy() ? 0 : null;
        }
        var value = parseFloat(tier.value) || 0;
        if (String(tier.mode || '') === 'fixed') {
            return Math.round(Math.min(Math.max(0, value), sub) * 100) / 100;
        }
        var pct = Math.max(0, Math.min(100, value));
        return Math.round(sub * (pct / 100) * 100) / 100;
    }

    function getWalletBalanceCents() {
        var wrap = document.getElementById('booking-wallet-apply-wrap');
        if (!wrap) {
            return 0;
        }
        return parseInt(wrap.getAttribute('data-balance-cents') || '0', 10) || 0;
    }

    function isFullPaymentRequired() {
        var req = checkoutPaymentState.serverRequirement;
        return !!(req && req.level === 'full');
    }

    function getDepositCentsForCheckout() {
        var total = getTotalAmount();
        if (isFullPaymentRequired()) {
            return Math.round(total * 100);
        }
        var fromPolicy = amountFromDepositPolicy(total);
        var paid = fromPolicy !== null
            ? fromPolicy
            : Math.round(total * (getBookingDepositPercent() / 100) * 100) / 100;
        return Math.round(paid * 100);
    }

    function wantsWalletApplied() {
        var cb = document.getElementById('booking-wallet-apply');
        return !!(cb && cb.checked);
    }

    function walletCoversFullDeposit() {
        if (!wantsWalletApplied()) {
            return false;
        }
        var depositCents = getDepositCentsForCheckout();
        if (depositCents <= 0) {
            return false;
        }
        return getWalletApplyCentsForCheckout() >= depositCents;
    }

    function getExpectedCheckoutWalletCents() {
        return wantsWalletApplied() ? getWalletApplyCentsForCheckout() : 0;
    }

    function getExpectedCheckoutStripeCents() {
        return Math.max(0, getDepositCentsForCheckout() - getExpectedCheckoutWalletCents());
    }

    function checkoutIntentMatchesWalletPreference() {
        if (!checkoutPaymentState.clientSecret) {
            return false;
        }
        var expectedWallet = getExpectedCheckoutWalletCents();
        var expectedStripe = getExpectedCheckoutStripeCents();
        return (
            (checkoutPaymentState.walletAppliedCents || 0) === expectedWallet &&
            (checkoutPaymentState.stripeAmountCents != null
                ? checkoutPaymentState.stripeAmountCents
                : -1) === expectedStripe
        );
    }

    function checkoutIntentNeedsRefreshForWallet() {
        if (walletCoversFullDeposit()) {
            return (
                !checkoutPaymentState.bookingPublicId ||
                (checkoutPaymentState.walletAppliedCents || 0) !== getExpectedCheckoutWalletCents()
            );
        }
        if (!checkoutPaymentState.clientSecret) {
            return true;
        }
        return !checkoutIntentMatchesWalletPreference();
    }

    function getCheckoutIntentCacheKey(walletCents, stripeCents) {
        return String(walletCents || 0) + ':' + String(stripeCents || 0);
    }

    function snapshotFromIntentResponse(d) {
        var walletCents = parseInt(d.wallet_applied_cents, 10) || 0;
        var depositCents = Math.round((Number(d.paid_amount) || 0) * 100);
        var stripeCents =
            d.stripe_amount_cents != null
                ? parseInt(d.stripe_amount_cents, 10) || 0
                : Math.max(0, depositCents - walletCents);
        return {
            wallet_applied_cents: walletCents,
            stripe_amount_cents: stripeCents,
            deposit_cents: depositCents,
            client_secret: d.client_secret || null,
            customer_session_client_secret: d.customer_session_client_secret || null,
            publishable_key: d.publishable_key || null,
            booking_public_id: d.booking_public_id || null,
            wallet_only: !!(d.wallet_only && d.booking_public_id),
        };
    }

    function checkoutIntentSnapshotStillValid(snap) {
        return snap.deposit_cents === getDepositCentsForCheckout();
    }

    function cacheCheckoutIntentResponse(d) {
        var snap = snapshotFromIntentResponse(d);
        var key = snap.wallet_only
            ? 'wallet_only:' + snap.wallet_applied_cents
            : getCheckoutIntentCacheKey(snap.wallet_applied_cents, snap.stripe_amount_cents);
        checkoutPaymentState.intentCache[key] = snap;
        persistCheckoutIntentCacheToStorage();
    }

    function persistCheckoutIntentCacheToStorage() {
        if (!slotHoldState.holdPublicId) {
            return;
        }
        try {
            bookingStorage.setItem(
                CHECKOUT_INTENT_CACHE_STORAGE_KEY,
                JSON.stringify({
                    holdId: slotHoldState.holdPublicId,
                    depositCents: getDepositCentsForCheckout(),
                    methods: getBookingStripeMethodsSignature(),
                    cache: checkoutPaymentState.intentCache,
                }),
            );
        } catch (e) {
            /* ignore */
        }
    }

    function loadCheckoutIntentCacheFromStorage() {
        if (!slotHoldState.holdPublicId) {
            return;
        }
        try {
            var raw = bookingStorage.getItem(CHECKOUT_INTENT_CACHE_STORAGE_KEY);
            if (!raw) {
                return;
            }
            var parsed = JSON.parse(raw);
            if (!parsed || parsed.holdId !== slotHoldState.holdPublicId) {
                return;
            }
            if (parsed.depositCents !== getDepositCentsForCheckout()) {
                return;
            }
            // Métodos mudaram no CRM: o PaymentIntent guardado ainda tem a lista antiga.
            if (parsed.methods !== getBookingStripeMethodsSignature()) {
                clearCheckoutIntentCacheStorage();
                return;
            }
            checkoutPaymentState.intentCache = parsed.cache || {};
        } catch (e) {
            /* ignore */
        }
    }

    function getBookingStripeMethodsSignature() {
        var app = document.querySelector('.booking-app[data-booking-stripe-methods]');
        return app ? app.getAttribute('data-booking-stripe-methods') || '' : '';
    }

    function clearCheckoutIntentCacheStorage() {
        try {
            bookingStorage.removeItem(CHECKOUT_INTENT_CACHE_STORAGE_KEY);
        } catch (e) {
            /* ignore */
        }
    }

    function tryBeginCheckoutIntentPrepare() {
        if (checkoutPaymentState.intentPrepareInFlight || checkoutPaymentState.clientSecret) {
            return false;
        }
        checkoutPaymentState.intentPrepareInFlight = true;
        checkoutPaymentState.intentPrepareSeq += 1;
        return true;
    }

    function applyStripeIntentSnapshot(snap) {
        checkoutPaymentState.walletAppliedCents = snap.wallet_applied_cents || 0;
        checkoutPaymentState.stripeAmountCents =
            snap.stripe_amount_cents != null ? snap.stripe_amount_cents : 0;
        checkoutPaymentState.clientSecret = snap.client_secret || null;
        checkoutPaymentState.customerSessionClientSecret =
            snap.customer_session_client_secret || null;
        if (snap.publishable_key) {
            checkoutPaymentState.publishableKey = snap.publishable_key;
        }
        checkoutPaymentState.bookingPublicId = snap.booking_public_id || null;
        if (snap.booking_public_id) {
            try {
                bookingStorage.setItem(STRIPE_CHECKOUT_PUBLIC_ID_KEY, snap.booking_public_id);
            } catch (e) {
                /* ignore */
            }
            persistBookingCheckoutInvoiceOpts(snap.booking_public_id);
        }
    }

    function tryRestoreCheckoutIntentFromCache(walletCents, stripeCents) {
        var key =
            walletCoversFullDeposit() && stripeCents <= 0
                ? 'wallet_only:' + walletCents
                : getCheckoutIntentCacheKey(walletCents, stripeCents);
        var snap = checkoutPaymentState.intentCache[key];
        if (!snap || !checkoutIntentSnapshotStillValid(snap)) {
            return false;
        }
        if (snap.wallet_only) {
            if (!snap.booking_public_id) {
                return false;
            }
            applyStripeIntentSnapshot(snap);
            updateBookingDepositAmountDisplay();
            syncCheckoutConfirmButtonState();
            return true;
        }
        if (!snap.client_secret || !snap.publishable_key) {
            return false;
        }
        applyStripeIntentSnapshot(snap);
        updateBookingDepositAmountDisplay();
        var panel = document.getElementById('booking-payment-panel');
        if (panel) {
            panel.classList.remove('d-none');
        }
        syncBookingPaymentStripeVisibility();
        checkoutPaymentState.walletIntentRetryDone = false;
        mountStripePaymentElement();
        syncCheckoutConfirmButtonState();
        return true;
    }

    function canPrepareCheckoutPaymentIntent() {
        if (!isCheckoutPaymentRequired() || !document.body.classList.contains('booking-page--step3')) {
            return false;
        }
        if (state.items.length === 0) {
            return false;
        }
        if (
            !slotHoldState.holdPublicId ||
            !slotHoldState.expiresAt ||
            new Date(slotHoldState.expiresAt).getTime() <= Date.now()
        ) {
            return false;
        }
        return true;
    }

    function scheduleEnsureCheckoutPaymentIntent() {
        if (checkoutPaymentState.ensureIntentScheduled) {
            return;
        }
        checkoutPaymentState.ensureIntentScheduled = true;
        window.requestAnimationFrame(function () {
            checkoutPaymentState.ensureIntentScheduled = false;
            ensureCheckoutPaymentIntent();
        });
    }

    function ensureCheckoutPaymentIntent() {
        if (!canPrepareCheckoutPaymentIntent()) {
            return;
        }
        var expectedWallet = getExpectedCheckoutWalletCents();
        var expectedStripe = getExpectedCheckoutStripeCents();
        if (!checkoutIntentNeedsRefreshForWallet()) {
            if (
                !walletCoversFullDeposit() &&
                checkoutPaymentState.clientSecret &&
                !checkoutPaymentState.elements
            ) {
                mountStripePaymentElement();
            }
            syncCheckoutConfirmButtonState();
            return;
        }
        detachCheckoutPaymentIntent();
        if (tryRestoreCheckoutIntentFromCache(expectedWallet, expectedStripe)) {
            return;
        }
        if (!checkoutPaymentState.clientSecret && !checkoutPaymentState.intentPrepareInFlight) {
            prepareStripeCheckoutIntent();
        } else {
            syncCheckoutConfirmButtonState();
        }
    }

    function syncBookingPaymentStripeVisibility() {
        var stripeWrap = document.getElementById('booking-stripe-payment-wrap');
        var walletMsg = document.getElementById('booking-wallet-covers-deposit-msg');
        var walletWrap = document.getElementById('booking-wallet-apply-wrap');
        var covers = walletCoversFullDeposit();
        if (stripeWrap) {
            stripeWrap.classList.toggle('d-none', covers);
        }
        if (walletMsg) {
            walletMsg.classList.toggle('d-none', !covers);
        }
        if (walletWrap) {
            walletWrap.classList.toggle(
                'booking-payment-wallet-option--active',
                wantsWalletApplied() && getWalletBalanceCents() > 0
            );
        }
        if (covers) {
            setStripeInlineError('');
        } else if (
            checkoutPaymentState.clientSecret &&
            checkoutPaymentState.publishableKey &&
            !checkoutPaymentState.elements
        ) {
            mountStripePaymentElement();
        }
    }

    function getWalletApplyCentsForCheckout() {
        if (!wantsWalletApplied()) {
            return 0;
        }
        return Math.min(getWalletBalanceCents(), getDepositCentsForCheckout());
    }

    function appendWalletFieldsToCheckoutPayload(payload) {
        var cents = getWalletApplyCentsForCheckout();
        if (cents > 0) {
            payload.wallet_apply = true;
            payload.wallet_apply_cents = cents;
        }
        return payload;
    }

    function syncWalletCheckboxAutoDefault() {
        var cb = document.getElementById('booking-wallet-apply');
        if (!cb || cb.dataset.userTouched === '1') {
            return;
        }
        if (getWalletBalanceCents() > 0) {
            cb.checked = true;
        }
    }

    function updateBookingDepositAmountDisplay() {
        var depEl = document.getElementById('booking-pay-deposit-amount');
        var pctEl = document.getElementById('booking-pay-deposit-pct');
        var pctWrap = document.getElementById('booking-pay-deposit-pct-wrap');
        var remEl = document.getElementById('booking-pay-remaining-amount');
        var totalEl = document.getElementById('booking-pay-total-amount');
        var cardSectionAmtEl = document.getElementById('booking-pay-card-amount');
        var walletUsedLine = document.getElementById('booking-pay-wallet-used-line');
        var walletUsedAmtEl = document.getElementById('booking-pay-wallet-used-amount');
        if (!depEl && !pctEl && !remEl) {
            return;
        }
        var total = getTotalAmount();
        var fromPolicy = amountFromDepositPolicy(total);
        var deposit = fromPolicy !== null
            ? fromPolicy
            : Math.round(total * (getBookingDepositPercent() / 100) * 100) / 100;
        var fullPayment = isFullPaymentRequired();
        if (fullPayment) {
            deposit = total;
        }
        var remaining = Math.round((total - deposit) * 100) / 100;
        var tier = fullPayment ? { mode: 'percent', value: 100 } : matchDepositTier(total);
        syncDepositRequirementMessage();
        var walletCents = getExpectedCheckoutWalletCents();
        if (checkoutPaymentState.clientSecret || checkoutPaymentState.bookingPublicId) {
            if (checkoutIntentMatchesWalletPreference()) {
                walletCents = checkoutPaymentState.walletAppliedCents || 0;
            }
        }
        var stripeCents = getExpectedCheckoutStripeCents();
        if (
            checkoutPaymentState.clientSecret &&
            checkoutIntentMatchesWalletPreference() &&
            checkoutPaymentState.stripeAmountCents != null
        ) {
            stripeCents = checkoutPaymentState.stripeAmountCents;
        }
        var stripePart = stripeCents / 100;

        if (totalEl) {
            totalEl.textContent = formatMoneyEUR(total);
        }
        if (depEl) {
            depEl.textContent = formatMoneyEUR(deposit);
        }
        if (pctWrap && pctEl) {
            if (tier && String(tier.mode || '') === 'percent') {
                pctWrap.classList.remove('d-none');
                pctEl.textContent = String(Math.round(parseFloat(tier.value) || 0));
            } else if (tier && String(tier.mode || '') === 'fixed') {
                pctWrap.classList.add('d-none');
            } else {
                pctWrap.classList.remove('d-none');
                pctEl.textContent = String(getBookingDepositPercent());
            }
        } else if (pctEl) {
            pctEl.textContent = tier && String(tier.mode || '') === 'percent'
                ? String(Math.round(parseFloat(tier.value) || 0))
                : String(getBookingDepositPercent());
        }
        if (remEl) {
            remEl.textContent = formatMoneyEUR(remaining);
        }
        syncBookingPayTodayNote(deposit, remaining);
        if (cardSectionAmtEl) {
            cardSectionAmtEl.textContent =
                stripePart > 0 ? formatMoneyEUR(stripePart) : formatMoneyEUR(deposit);
        }
        var showWalletUsed = walletCents > 0 && stripePart > 0;
        if (walletUsedLine) {
            walletUsedLine.classList.toggle('d-none', !showWalletUsed);
        }
        if (walletUsedAmtEl && showWalletUsed) {
            walletUsedAmtEl.textContent = formatMoneyEUR(walletCents / 100);
        }
        syncBookingPaymentStripeVisibility();
        syncCheckoutConfirmButtonState();
    }

    function syncCheckoutConfirmButtonState() {
        if (!els.nextBtn || !document.body.classList.contains('booking-page--step3')) {
            return;
        }
        if (!isCheckoutPaymentRequired()) {
            return;
        }
        if (checkoutPaymentState.intentPrepareInFlight) {
            setCheckoutNextBtnColor(false);
            setCheckoutNextBtnLoading(true, t('preparing_payment'));
            return;
        }
        if (walletCoversFullDeposit()) {
            setCheckoutNextBtnColor(true);
            setCheckoutNextBtnLoading(false, t('confirm'));
            return;
        }
        if (checkoutPaymentState.clientSecret) {
            setCheckoutNextBtnColor(true);
            setCheckoutNextBtnLoading(false, t('confirm'));
            return;
        }
        setCheckoutNextBtnColor(false);
        setCheckoutNextBtnLoading(false, t('payment'));
    }

    function detachCheckoutPaymentIntent() {
        checkoutPaymentState.intentPrepareSeq += 1;
        checkoutPaymentState.walletIntentRetryDone = false;
        checkoutPaymentState.clientSecret = null;
        checkoutPaymentState.customerSessionClientSecret = null;
        checkoutPaymentState.bookingPublicId = null;
        checkoutPaymentState.stripe = null;
        checkoutPaymentState.elements = null;
        checkoutPaymentState.walletAppliedCents = 0;
        checkoutPaymentState.stripeAmountCents = null;
        checkoutPaymentState.intentPrepareInFlight = false;
        var mount = document.getElementById('booking-stripe-mount');
        if (mount) {
            mount.innerHTML = '';
        }
        setStripeInlineError('');
    }

    function invalidateCheckoutPaymentIntent() {
        detachCheckoutPaymentIntent();
        resetServerDepositRequirement();
        checkoutPaymentState.publishableKey = null;
        checkoutPaymentState.intentCache = {};
        clearCheckoutIntentCacheStorage();
        if (els.nextBtn) {
            setCheckoutNextBtnColor(false);
            els.nextBtn.textContent = isCheckoutPaymentRequired() ? t('payment') : t('book');
        }
        updateBookingDepositAmountDisplay();
        syncCheckoutConfirmButtonState();
    }

    function buildCheckoutSubmissionPayload(includeWallet) {
        var contact = getCheckoutContactPayload();
        var tech = getTechnicianSelection();
        var dt = getDateTimeSelection();
        if (!contact || !tech || !dt || !contact.phone || !state.items.length) {
            return { valid: false };
        }
        var payload = {
            name: contact.name,
            email: contact.email,
            phone: contact.phone,
            notes: contact.notes || '',
            date: dt.date,
            time: dt.time,
            agent_id: String(tech.id),
            services: buildServicesPayloadRows(),
        };
        if (slotHoldState.holdPublicId) {
            payload.slot_hold_public_id = slotHoldState.holdPublicId;
        }
        if (slotHoldState.sessionToken) {
            payload.slot_hold_token = slotHoldState.sessionToken;
        }
        var invPayload = getBookingInvoicePayload();
        payload.send_invoice_email = invPayload.send_invoice_email;
        payload.want_invoice_with_nif = invPayload.want_invoice_with_nif;
        payload.billing_nif = invPayload.billing_nif;
        payload.invoice_email = invPayload.invoice_email;
        payload.accept_terms = isBookingTermsAccepted();
        if (includeWallet) {
            appendWalletFieldsToCheckoutPayload(payload);
        }
        return { valid: true, payload: payload };
    }

    /** Caixa «Li e aceito os Termos…» do checkout (sem caixa na página, não bloqueia). */
    function isBookingTermsAccepted() {
        var el = document.getElementById('booking-accept-terms');
        return !el || !!el.checked;
    }

    /** Aviso junto à caixa dos termos (o erro geral fica no topo, fora da vista de quem está em baixo). */
    function showBookingTermsRequired() {
        var termsEl = document.getElementById('booking-accept-terms');
        var errEl = document.getElementById('booking-accept-terms-error');
        var wrap = termsEl ? termsEl.closest('.booking-accept-terms') : null;
        if (!termsEl || !errEl || !wrap) {
            setCheckoutError(t('accept_terms_required'));
            return;
        }
        hideCheckoutError();
        errEl.textContent = t('accept_terms_required');
        errEl.classList.remove('d-none');
        termsEl.classList.add('is-invalid');
        wrap.classList.remove('booking-accept-terms--shake');
        void wrap.offsetWidth;
        wrap.classList.add('booking-accept-terms--invalid', 'booking-accept-terms--shake');
        wrap.scrollIntoView({ behavior: 'smooth', block: 'center' });
        termsEl.focus({ preventScroll: true });
        if (!termsEl.dataset.termsErrorBound) {
            termsEl.dataset.termsErrorBound = '1';
            termsEl.addEventListener('change', function () {
                if (termsEl.checked) {
                    termsEl.classList.remove('is-invalid');
                    wrap.classList.remove('booking-accept-terms--invalid', 'booking-accept-terms--shake');
                    errEl.classList.add('d-none');
                    errEl.textContent = '';
                }
            });
        }
    }

    function getBookingAcceptTermsUrl() {
        var app = document.querySelector('.booking-app[data-booking-accept-terms-url]');
        return app ? app.getAttribute('data-booking-accept-terms-url') || '' : '';
    }

    /**
     * Regista a aceitação dos Termos no Booking pendente, antes de pagar.
     * strict = true: rejeita se o registo falhar (o pagamento não avança).
     */
    function recordBookingTermsAcceptance(bookingPublicId, strict) {
        var url = getBookingAcceptTermsUrl();
        if (!url || !bookingPublicId || !isBookingTermsAccepted()) {
            return strict && !isBookingTermsAccepted() ? Promise.reject(new Error('terms')) : Promise.resolve();
        }
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ booking_public_id: bookingPublicId, accept_terms: true }),
        }).then(function (r) {
            if (!r.ok && strict) {
                // Não é a caixa dos termos: o pagamento preparado já não é válido (ex.: expirou ou foi recusado).
                return r.json().catch(function () { return {}; }).then(function (data) {
                    var e = new Error('server');
                    e.userMessage = (data && data.message) || '';
                    throw e;
                });
            }
        }, function (err) {
            if (strict) {
                var e = new Error('server');
                e.userMessage = '';
                throw e;
            }
        });
    }

    function applyStripeIntentResponse(d) {
        cacheCheckoutIntentResponse(d);
        applyStripeIntentSnapshot(snapshotFromIntentResponse(d));
        updateBookingDepositAmountDisplay();
        var panel = document.getElementById('booking-payment-panel');
        if (panel) {
            panel.classList.remove('d-none');
        }
        syncBookingPaymentStripeVisibility();
        if (
            checkoutPaymentState.clientSecret &&
            !checkoutIntentMatchesWalletPreference() &&
            !checkoutPaymentState.intentPrepareInFlight
        ) {
            if (!checkoutPaymentState.walletIntentRetryDone) {
                checkoutPaymentState.walletIntentRetryDone = true;
                detachCheckoutPaymentIntent();
                ensureCheckoutPaymentIntent();
                return;
            }
            setCheckoutError(
                t('wallet_apply_failed'),
            );
            return;
        }
        checkoutPaymentState.walletIntentRetryDone = false;
        mountStripePaymentElement();
        syncCheckoutConfirmButtonState();
    }

    function prepareStripeCheckoutIntent() {
        var expectedWallet = getExpectedCheckoutWalletCents();
        var expectedStripe = getExpectedCheckoutStripeCents();
        if (tryRestoreCheckoutIntentFromCache(expectedWallet, expectedStripe)) {
            return;
        }
        if (!tryBeginCheckoutIntentPrepare()) {
            syncCheckoutConfirmButtonState();
            return;
        }
        var prepareSeq = checkoutPaymentState.intentPrepareSeq;
        var urls = getBookingPaymentUrls();
        if (!urls || !urls.intentUrl) {
            checkoutPaymentState.intentPrepareInFlight = false;
            setCheckoutError(t('booking_unavailable'));
            return;
        }
        if (!slotHoldState.holdPublicId || !slotHoldState.expiresAt || new Date(slotHoldState.expiresAt).getTime() <= Date.now()) {
            checkoutPaymentState.intentPrepareInFlight = false;
            return;
        }
        var built = buildCheckoutSubmissionPayload(wantsWalletApplied());
        if (!built.valid) {
            checkoutPaymentState.intentPrepareInFlight = false;
            return;
        }
        hideCheckoutError();
        syncCheckoutConfirmButtonState();
        fetch(urls.intentUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(built.payload),
        })
            .then(function (r) {
                return r
                    .json()
                    .catch(function () {
                        return {};
                    })
                    .then(function (data) {
                        return { ok: r.ok, status: r.status, data: data };
                    });
            })
            .then(function (res) {
                if (prepareSeq !== checkoutPaymentState.intentPrepareSeq) {
                    return;
                }
                checkoutPaymentState.intentPrepareInFlight = false;
                var prepareSlotTakenMsg = !res.ok ? slotTakenMessageFromErrorData(res.data) : '';
                if (prepareSlotTakenMsg) {
                    returnToDateTimeAfterSlotTaken(prepareSlotTakenMsg);
                    return;
                }
                if (!res.ok || !res.data) {
                    var msg = t('payment_start_failed');
                    if (res.data && res.data.message) {
                        msg = res.data.message;
                    }
                    setCheckoutError(msg);
                    syncCheckoutConfirmButtonState();
                    return;
                }
                if (res.data.payment_required === false) {
                    applyNoPaymentRequirement(res.data.requirement);
                    return;
                }
                if (res.data.requirement) {
                    checkoutPaymentState.serverRequirement = res.data.requirement;
                }
                if (res.data.wallet_only && res.data.booking_public_id) {
                    cacheCheckoutIntentResponse(res.data);
                    applyStripeIntentSnapshot(snapshotFromIntentResponse(res.data));
                    updateBookingDepositAmountDisplay();
                    syncCheckoutConfirmButtonState();
                    return;
                }
                if (!res.data.client_secret) {
                    var msgNoSecret = t('payment_start_failed');
                    if (res.data.message) {
                        msgNoSecret = res.data.message;
                    }
                    setCheckoutError(msgNoSecret);
                    syncCheckoutConfirmButtonState();
                    return;
                }
                applyStripeIntentResponse(res.data);
                syncCheckoutConfirmButtonState();
            })
            .catch(function () {
                if (prepareSeq !== checkoutPaymentState.intentPrepareSeq) {
                    return;
                }
                checkoutPaymentState.intentPrepareInFlight = false;
                setCheckoutError(t('network_error'));
                syncCheckoutConfirmButtonState();
            });
    }

    function bindBookingWalletCheckbox() {
        var cb = document.getElementById('booking-wallet-apply');
        if (!cb || cb.dataset.walletBound === '1') {
            return;
        }
        cb.dataset.walletBound = '1';
        cb.addEventListener('change', function () {
            cb.dataset.userTouched = '1';
            updateBookingDepositAmountDisplay();
            ensureCheckoutPaymentIntent();
        });
    }

    var cancellationPolicyPreviewState = {
        requestId: 0,
        lastKey: '',
        lastSuccess: false,
    };

    function visualCancellationPinPercent(data) {
        var raw = typeof data.deadline_percent === 'number' ? data.deadline_percent : 50;
        var visMin = 54;
        var visMax = 70;
        var center = 62;

        if (data.cancellation_unavailable) {
            return center;
        }

        if (data.notice_hours <= 0) {
            return visMax;
        }

        var t = Math.max(0, Math.min(100, raw)) / 100;
        return visMin + t * (visMax - visMin);
    }

    function positionCancellationDeadlinePoint(pinEl, data) {
        if (!pinEl) {
            return;
        }
        var wrap = pinEl.closest('.booking-cancel-policy__track-wrap');
        var pct = visualCancellationPinPercent(data);
        pinEl.style.left = pct + '%';

        window.requestAnimationFrame(function () {
            if (!wrap) {
                return;
            }
            var stack = pinEl.querySelector('.booking-cancel-policy__badge-stack');
            var measureEl = stack || pinEl;
            var wrapRect = wrap.getBoundingClientRect();
            var measureRect = measureEl.getBoundingClientRect();
            var pad = 6;
            var half = measureRect.width / 2;
            var minLeft = pad + half;
            var maxLeft = wrapRect.width - pad - half;
            var desiredLeft = (pct / 100) * wrapRect.width;
            var clampedLeft = Math.max(minLeft, Math.min(maxLeft, desiredLeft));
            if (Math.abs(clampedLeft - desiredLeft) > 0.5) {
                pinEl.style.left = (clampedLeft / wrapRect.width) * 100 + '%';
            }
        });
    }

    function cancellationSelectDatetimeMessage() {
        return isCheckoutPaymentRequired()
            ? t('cancellation_select_datetime')
            : t('cancellation_select_datetime_no_payment');
    }

    function renderCancellationPolicyVisual() {
        var root = document.getElementById('booking-cancellation-policy');
        if (!root || !document.body.classList.contains('booking-page--step3')) {
            return;
        }
        var emptyEl = document.getElementById('booking-cancel-policy-empty');
        var timelineEl = document.getElementById('booking-cancel-policy-timeline');
        if (!emptyEl || !timelineEl) {
            return;
        }

        var previewUrl = root.getAttribute('data-preview-url') || '';
        var dt = getDateTimeSelection();
        if (!dt || !dt.date || !dt.time || !previewUrl) {
            emptyEl.classList.remove('d-none');
            timelineEl.classList.add('d-none');
            if (!dt || !dt.date || !dt.time) {
                emptyEl.textContent = cancellationSelectDatetimeMessage();
            } else {
                emptyEl.textContent = t('cancellation_load_failed');
            }
            return;
        }

        var key = dt.date + '|' + dt.time;
        if (key === cancellationPolicyPreviewState.lastKey && cancellationPolicyPreviewState.lastSuccess) {
            return;
        }

        cancellationPolicyPreviewState.lastKey = key;
        cancellationPolicyPreviewState.lastSuccess = false;
        var requestId = ++cancellationPolicyPreviewState.requestId;

        emptyEl.classList.remove('d-none');
        timelineEl.classList.add('d-none');
        emptyEl.textContent = t('cancellation_loading');

        var url = previewUrl + (previewUrl.indexOf('?') >= 0 ? '&' : '?') + 'date=' + encodeURIComponent(dt.date) + '&time=' + encodeURIComponent(dt.time);

        fetch(url, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then(function (res) {
                if (!res.ok) {
                    throw new Error('preview_failed');
                }
                return res.json();
            })
            .then(function (data) {
                if (requestId !== cancellationPolicyPreviewState.requestId) {
                    return;
                }
                if (!data || !data.ready) {
                    emptyEl.classList.remove('d-none');
                    timelineEl.classList.add('d-none');
                    emptyEl.textContent =
                        (data && data.message) ||
                        cancellationSelectDatetimeMessage();
                    return;
                }

                var pin = document.getElementById('booking-cancel-policy-pin');
                var badge = document.getElementById('booking-cancel-policy-badge');
                var badgeLimit = document.getElementById('booking-cancel-policy-badge-limit');
                var warning = document.getElementById('booking-cancel-policy-warning');
                var nowLabel = document.getElementById('booking-cancel-policy-now-label');
                var apptLabel = document.getElementById('booking-cancel-policy-appt-label');
                var desc = document.getElementById('booking-cancel-policy-description');
                var unavailable = !!data.cancellation_unavailable;

                root.classList.toggle('booking-cancel-policy--unavailable', unavailable);
                timelineEl.classList.toggle('booking-cancel-policy__timeline--unavailable', unavailable);

                if (warning) {
                    if (unavailable && data.warning_message) {
                        warning.textContent = data.warning_message;
                        warning.classList.remove('d-none');
                    } else {
                        warning.textContent = '';
                        warning.classList.add('d-none');
                    }
                }

                positionCancellationDeadlinePoint(pin, data);

                if (badge) {
                    badge.textContent = data.deadline_badge || '';
                }
                if (badgeLimit) {
                    if (unavailable && data.deadline_limit_label) {
                        badgeLimit.textContent = t('cancellation_limit_prefix') + ' ' + data.deadline_limit_label;
                        badgeLimit.classList.remove('d-none');
                    } else {
                        badgeLimit.textContent = '';
                        badgeLimit.classList.add('d-none');
                    }
                }
                if (nowLabel) {
                    nowLabel.textContent = data.now_label || t('cancellation_today');
                }
                if (apptLabel) {
                    var apptDate = data.appointment_label || '';
                    var apptTime = data.appointment_time || '';
                    apptLabel.textContent = apptTime ? apptDate + ', ' + apptTime : apptDate;
                }
                if (desc) {
                    var deadlineText = data.description_deadline || '';
                    var limitLabel = data.deadline_limit_label || '';
                    var fullText = data.description || '';
                    if (unavailable && limitLabel && fullText.indexOf(limitLabel) >= 0) {
                        desc.innerHTML = fullText.replace(limitLabel, '<strong>' + limitLabel + '</strong>');
                    } else if (!unavailable && deadlineText && fullText.indexOf(deadlineText) >= 0) {
                        desc.innerHTML = fullText.replace(deadlineText, '<strong>' + deadlineText + '</strong>');
                    } else {
                        desc.textContent = fullText;
                    }
                }

                emptyEl.classList.add('d-none');
                timelineEl.classList.remove('d-none');
                cancellationPolicyPreviewState.lastSuccess = true;
                positionCancellationDeadlinePoint(pin, data);
            })
            .catch(function () {
                if (requestId !== cancellationPolicyPreviewState.requestId) {
                    return;
                }
                emptyEl.classList.remove('d-none');
                timelineEl.classList.add('d-none');
                emptyEl.textContent = t('cancellation_load_retry');
            });
    }

    function updateCheckoutPaymentPreview() {
        if (document.body.classList.contains('booking-page--step3')) {
            renderCancellationPolicyVisual();
        }
        var panel = document.getElementById('booking-payment-panel');
        if (!panel || !document.body.classList.contains('booking-page--step3')) {
            return;
        }
        if (!isCheckoutPaymentRequired()) {
            panel.classList.add('d-none');
            return;
        }
        if (state.items.length === 0) {
            panel.classList.add('d-none');
            return;
        }
        panel.classList.remove('d-none');
        syncWalletCheckboxAutoDefault();
        bindBookingWalletCheckbox();
        updateBookingDepositAmountDisplay();
        scheduleEnsureCheckoutPaymentIntent();
        var hint = document.getElementById('booking-payment-stripe-hint');
        if (hint) {
            hint.classList.toggle('d-none', !!checkoutPaymentState.clientSecret);
        }
    }

    function hasCheckoutContact() {
        var form = document.getElementById('booking-checkout-form');
        if (form && isBookingCheckoutProfileMode()) {
            var p = form.querySelector('input[name="phone"]');
            var e = form.querySelector('input[name="email"]');
            var n = form.querySelector('input[name="name"]');
            return !!(p && p.value && e && e.value && n && n.value);
        }
        var c = getContactSelection();
        if (!c) {
            return false;
        }
        return !!(c.name && c.phone && c.email);
    }

    /** Nome + apelido: ≥2 palavras, cada uma com ≥2 letras (rejeita «Maria», «Maria S.»). */
    function isClientFullNameValid(name) {
        var parts = String(name || '').trim().split(/\s+/).filter(Boolean);
        if (parts.length < 2) {
            return false;
        }
        for (var i = 0; i < parts.length; i++) {
            var letters = parts[i].match(/\p{L}/gu);
            if (!letters || letters.length < 2) {
                return false;
            }
        }
        return true;
    }

    function pad2(n) {
        return String(n).padStart(2, '0');
    }

    function formatPtDateHeading(date) {
        var weekday = new Intl.DateTimeFormat(locale, { weekday: 'long' }).format(date);
        var monthLabel = new Intl.DateTimeFormat(locale, { month: 'long' }).format(date);
        var weekdayCap = weekday.charAt(0).toUpperCase() + weekday.slice(1);
        var monthCap = monthLabel.charAt(0).toUpperCase() + monthLabel.slice(1);
        return weekdayCap + ', ' + date.getDate() + ' ' + monthCap + ' ' + date.getFullYear();
    }

    function formatPtMonthYear(monthIdx, year) {
        var d = new Date(year, monthIdx, 1);
        var monthLabel = new Intl.DateTimeFormat(locale, { month: 'long' }).format(d);
        var monthCap = monthLabel.charAt(0).toUpperCase() + monthLabel.slice(1);
        return monthCap + ' ' + year;
    }

    function syncFlatpickrMonthTitle(instance) {
        if (!instance || !instance.calendarContainer) {
            return;
        }
        var currentMonthEl = instance.calendarContainer.querySelector('.flatpickr-current-month');
        if (!currentMonthEl) {
            return;
        }
        currentMonthEl.textContent = formatPtMonthYear(instance.currentMonth, instance.currentYear);
        currentMonthEl.setAttribute('aria-live', 'polite');
    }

    function syncFlatpickrNavButtons(instance) {
        if (!instance || !instance.calendarContainer) {
            return;
        }
        var prev = instance.calendarContainer.querySelector('.flatpickr-prev-month');
        var next = instance.calendarContainer.querySelector('.flatpickr-next-month');
        if (prev) {
            prev.innerHTML = '<i class="bi bi-arrow-left booking-flatpickr-nav-icon" aria-hidden="true"></i>';
        }
        if (next) {
            next.innerHTML = '<i class="bi bi-arrow-right booking-flatpickr-nav-icon" aria-hidden="true"></i>';
        }
    }

    function slotTimeToMinutes(time) {
        var parts = String(time).split(':');
        var h = parseInt(parts[0], 10);
        var m = parseInt(parts[1], 10);
        if (isNaN(h) || isNaN(m)) {
            return 0;
        }
        return h * 60 + m;
    }

    /** Manhã antes das 13:00; tarde a partir das 13:00 (horário contínuo 9h–20h). */
    function splitSlotsMorningAfternoon(timeStrings) {
        var splitMin = 13 * 60;
        var morning = [];
        var afternoon = [];
        timeStrings.forEach(function (t) {
            var mins = slotTimeToMinutes(t);
            if (mins < splitMin) {
                morning.push(t);
            } else {
                afternoon.push(t);
            }
        });
        return { morning: morning, afternoon: afternoon };
    }

    function initDateTimeStep() {
        var calendarInput = document.getElementById('booking-calendar');
        var weekView = document.getElementById('booking-week-view');
        var weekDays = document.getElementById('booking-week-days');
        var weekTitle = document.getElementById('booking-week-title');
        var weekPrev = document.getElementById('booking-week-prev');
        var weekNext = document.getElementById('booking-week-next');
        var calendarViewToggle = document.getElementById('booking-calendar-view-toggle');
        var dayTitle = document.getElementById('booking-slots-day');
        var morningWrap = document.getElementById('booking-slots-morning');
        var afternoonWrap = document.getElementById('booking-slots-afternoon');
        var slotsStatus = document.getElementById('booking-slots-status');
        var slotsPeriods = document.getElementById('booking-slots-periods');
        var suggestedWrap = document.getElementById('booking-slots-suggested-wrap');
        var suggestedList = document.getElementById('booking-slots-suggested-list');
        var moreBtn = document.getElementById('booking-slots-more');
        if (
            !calendarInput ||
            !weekView ||
            !weekDays ||
            !weekTitle ||
            !weekPrev ||
            !weekNext ||
            !calendarViewToggle ||
            !dayTitle ||
            !morningWrap ||
            !afternoonWrap ||
            !suggestedWrap ||
            !suggestedList ||
            !moreBtn
        ) {
            return;
        }
        try {
            var storedSlotsNotice = bookingStorage.getItem(SLOTS_NOTICE_STORAGE_KEY);
            if (storedSlotsNotice) {
                pendingDateTimeSlotsErrorNotice = storedSlotsNotice;
                bookingStorage.removeItem(SLOTS_NOTICE_STORAGE_KEY);
            }
        } catch (e) {
            /* ignore */
        }
        if (typeof flatpickr === 'undefined') {
            if (dateTimeInitAttempts < 20) {
                dateTimeInitAttempts += 1;
                window.setTimeout(initDateTimeStep, 100);
            }
            return;
        }
        if (calendarInput.getAttribute('data-flatpickr-ready') === '1') {
            return;
        }

        var bookingApp = document.querySelector('.booking-app[data-booking-availability-url]');
        var availabilityUrl = bookingApp ? bookingApp.getAttribute('data-booking-availability-url') : '';
        var suggestedSlotsEnabled = !bookingApp || bookingApp.getAttribute('data-booking-suggested-slots') !== '0';
        var nationalHolidaysSet = (function () {
            var set = {};
            var raw = bookingApp ? bookingApp.getAttribute('data-booking-national-holidays') : '';
            if (!raw) {
                return set;
            }
            try {
                var list = JSON.parse(raw);
                if (Array.isArray(list)) {
                    list.forEach(function (ymd) {
                        if (ymd) {
                            set[String(ymd)] = true;
                        }
                    });
                }
            } catch (e) {
                /* ignore */
            }
            return set;
        })();
        function isNationalHolidayDate(date) {
            return !!nationalHolidaysSet[formatIsoDate(date)];
        }
        var validAgentIdsRaw = bookingApp ? bookingApp.getAttribute('data-booking-valid-agent-ids') || '' : '';
        var validAgentSet = {};
        validAgentIdsRaw.split(',').forEach(function (piece) {
            var id = String(piece).trim();
            if (id !== '') {
                validAgentSet[id] = true;
            }
        });
        var techStaleCheck = getTechnicianSelection();
        if (
            techStaleCheck &&
            techStaleCheck.id != null &&
            String(techStaleCheck.id) !== '' &&
            String(techStaleCheck.id) !== 'any' &&
            Object.keys(validAgentSet).length &&
            !validAgentSet[String(techStaleCheck.id)]
        ) {
            clearTechnicianSelection();
        }
        var availabilityAbort = null;
        var cachedFilteredSlots = [];
        var slotsUiExpanded = false;
        var suggestedMorningSlots = 2;
        var suggestedAfternoonSlots = 2;

        /** Até 2 da manhã + 2 da tarde (ordem: manhã, depois tarde). */
        function pickSuggestedSlotTimes(filtered) {
            var split = splitSlotsMorningAfternoon(filtered);
            return split.morning.slice(0, suggestedMorningSlots).concat(split.afternoon.slice(0, suggestedAfternoonSlots));
        }

        /** Hora escolhida está fora dos sugeridos — ao voltar ao passo data/hora, abrir "outros horários" por defeito. */
        function shouldOpenMoreSlotsForSelection(filtered, time) {
            if (!time || !filtered || !filtered.length) {
                return false;
            }
            var suggestedTimes = pickSuggestedSlotTimes(filtered);
            var suggestedSet = {};
            suggestedTimes.forEach(function (t) {
                suggestedSet[t] = true;
            });
            var needMoreSlots = filtered.some(function (t) {
                return !suggestedSet[t];
            });
            if (!needMoreSlots) {
                return false;
            }
            return !suggestedSet[time];
        }

        var selected = getDateTimeSelection();
        var selectedDate = selected ? selected.date : null;
        var selectedTime = selected ? selected.time : null;
        var calendarView = 'week';
        var weekStart = null;
        var selectedDateObj = null;
        var today = new Date();
        today.setHours(0, 0, 0, 0);

        function parseIsoDate(iso) {
            if (!iso || !/^\d{4}-\d{2}-\d{2}$/.test(String(iso))) {
                return null;
            }
            var p = String(iso).split('-');
            var d = new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]));
            if (isNaN(d.getTime())) {
                return null;
            }
            d.setHours(0, 0, 0, 0);
            return d;
        }

        function startOfWeekMonday(date) {
            var d = new Date(date);
            d.setHours(0, 0, 0, 0);
            var day = d.getDay();
            var delta = day === 0 ? -6 : 1 - day;
            d.setDate(d.getDate() + delta);
            return d;
        }

        function addDays(date, days) {
            var d = new Date(date);
            d.setDate(d.getDate() + days);
            d.setHours(0, 0, 0, 0);
            return d;
        }

        function isBeforeToday(date) {
            return date.getTime() < today.getTime();
        }

        function sameDay(a, b) {
            return a && b && a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();
        }

        function formatIsoDate(date) {
            return date.getFullYear() + '-' + pad2(date.getMonth() + 1) + '-' + pad2(date.getDate());
        }

        function formatWeekdayShort(date) {
            var text = new Intl.DateTimeFormat(locale, { weekday: 'short' })
                .format(date)
                .replace(/\./g, '')
                .trim();
            // pt/es podem devolver "segunda"/"segunda-feira" — calendário usa 3 letras (Seg, Ter…).
            text = text.split(/[\s\-_\/]+/)[0] || text;
            if (text.length > 3) {
                text = text.slice(0, 3);
            }
            return text.charAt(0).toUpperCase() + text.slice(1).toLowerCase();
        }

        selectedDateObj = parseIsoDate(selectedDate) || new Date(today);
        if (isNationalHolidayDate(selectedDateObj) || isBeforeToday(selectedDateObj)) {
            var probe = new Date(today);
            var guard = 0;
            while ((isBeforeToday(probe) || isNationalHolidayDate(probe)) && guard < 60) {
                probe = addDays(probe, 1);
                guard += 1;
            }
            selectedDateObj = probe;
            selectedDate = formatIsoDate(selectedDateObj);
            selectedTime = null;
        }
        weekStart = startOfWeekMonday(selectedDateObj);

        function syncSelectedTimeFromDateTimeStorage() {
            if (!selectedDate) {
                selectedTime = null;
                return;
            }
            var storedDt = getDateTimeSelection();
            if (!storedDt || !storedDt.time || storedDt.date !== selectedDate) {
                selectedTime = null;
                return;
            }
            selectedTime = storedDt.time;
        }

        syncBookingDateTimeSlotFromStorage = syncSelectedTimeFromDateTimeStorage;

        function bookingDurationMinutes() {
            var m = getTotalDurationMinutes();
            if (!Number.isFinite(m) || m <= 0) {
                m = 30;
            }
            return Math.max(15, m);
        }

        function clearSlotsStatus() {
            if (!slotsStatus) {
                return;
            }
            slotsStatus.textContent = '';
            slotsStatus.className = 'booking-slots__status small mb-3';
        }

        function showSlotsStatus(kind, message) {
            if (!slotsStatus) {
                return;
            }
            slotsStatus.textContent = message;
            var extra = kind === 'error' ? ' text-danger' : ' text-muted';
            slotsStatus.className = 'booking-slots__status small mb-3' + extra;
            if (message && kind === 'error' && String(message).indexOf(t('slot_taken_by_other')) !== -1) {
                appendSlotTakenHelp(slotsStatus);
            }
        }

        function setSlotsPeriodsWrapperVisible(show) {
            if (slotsPeriods) {
                slotsPeriods.classList.toggle('d-none', !show);
            }
        }

        function fetchAvailabilitySlots(isoDate, agentId, durationMinutes, signal) {
            if (!availabilityUrl) {
                return Promise.resolve([]);
            }
            var serviceIds = getSelectedServiceIds();
            var url =
                availabilityUrl +
                '?date=' +
                encodeURIComponent(isoDate) +
                '&agent_id=' +
                encodeURIComponent(agentId) +
                '&duration=' +
                encodeURIComponent(String(durationMinutes));
            if (Array.isArray(serviceIds) && serviceIds.length) {
                url += '&service_ids=' + encodeURIComponent(serviceIds.join(','));
            }
            var optionIds = getSelectedOptionIds();
            if (optionIds.length) {
                url += '&option_ids=' + encodeURIComponent(optionIds.join(','));
            }
            var extraPairs = getSelectedExtraPairs();
            if (extraPairs.length) {
                url += '&extra_pairs=' + encodeURIComponent(extraPairs.map(function (pair) {
                    return pair.serviceId + ':' + pair.extraId;
                }).join(','));
            }
            var holdToken = ensureSlotHoldSessionToken();
            if (holdToken) {
                url += '&hold_session_token=' + encodeURIComponent(holdToken);
            }
            return fetch(url, { credentials: 'same-origin', signal: signal })
                .then(function (r) {
                    return r.json().then(
                        function (data) {
                            var slots = data && Array.isArray(data.slots) ? data.slots : [];
                            if (!r.ok && !data) {
                                throw new Error('availability HTTP ' + r.status);
                            }
                            if (!r.ok && data && !Array.isArray(data.slots)) {
                                throw new Error('availability HTTP ' + r.status);
                            }
                            return slots;
                        },
                        function () {
                            if (!r.ok) {
                                throw new Error('availability HTTP ' + r.status);
                            }
                            return [];
                        }
                    );
                });
        }

        function renderSlotButtons(container, slots) {
            container.innerHTML = '';
            slots.forEach(function (time) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-outline-secondary booking-slot-pill';
                btn.textContent = time;
                btn.setAttribute('data-slot-time', time);
                if (selectedTime && selectedTime === time) {
                    btn.classList.add('is-active');
                }
                btn.addEventListener('click', function () {
                    selectedTime = time;
                    var all = document.querySelectorAll('.booking-slot-pill');
                    all.forEach(function (el) {
                        el.classList.remove('is-active');
                    });
                    all.forEach(function (el) {
                        if (el.getAttribute('data-slot-time') === selectedTime) {
                            el.classList.add('is-active');
                        }
                    });
                    saveDateTimeSelection({
                        date: selectedDate,
                        time: selectedTime,
                    });
                    ensureSlotHoldForCurrentSelection();
                    renderSummary();
                    layoutSlotsPanels();
                });
                container.appendChild(btn);
            });
        }

        function fillSlotPeriod(container, slots) {
            if (!slots || slots.length === 0) {
                container.innerHTML = '';
                var emptyEl = document.createElement('p');
                emptyEl.className = 'text-muted small mb-0';
                emptyEl.textContent = t('slots_empty');
                container.appendChild(emptyEl);
                return;
            }
            renderSlotButtons(container, slots);
        }

        function layoutSlotsPanels() {
            var filtered = cachedFilteredSlots;
            if (!filtered || filtered.length === 0) {
                return;
            }

            var split = splitSlotsMorningAfternoon(filtered);

            if (!suggestedSlotsEnabled) {
                suggestedWrap.classList.add('d-none');
                suggestedList.innerHTML = '';
                moreBtn.classList.add('d-none');
                moreBtn.setAttribute('aria-expanded', 'true');
                setSlotsPeriodsWrapperVisible(true);
                fillSlotPeriod(morningWrap, split.morning);
                fillSlotPeriod(afternoonWrap, split.afternoon);
                return;
            }

            var suggestedTimes = pickSuggestedSlotTimes(filtered);
            var suggestedSet = {};
            suggestedTimes.forEach(function (t) {
                suggestedSet[t] = true;
            });
            var needMoreSlots = filtered.some(function (t) {
                return !suggestedSet[t];
            });

            suggestedWrap.classList.remove('d-none');
            renderSlotButtons(suggestedList, suggestedTimes);

            if (!needMoreSlots) {
                moreBtn.classList.add('d-none');
                setSlotsPeriodsWrapperVisible(false);
                fillSlotPeriod(morningWrap, []);
                fillSlotPeriod(afternoonWrap, []);
                return;
            }

            if (!slotsUiExpanded) {
                moreBtn.classList.remove('d-none');
                moreBtn.textContent = t('slots_show_more');
                moreBtn.setAttribute('aria-expanded', 'false');
                setSlotsPeriodsWrapperVisible(false);
                fillSlotPeriod(morningWrap, []);
                fillSlotPeriod(afternoonWrap, []);
                return;
            }

            setSlotsPeriodsWrapperVisible(true);
            fillSlotPeriod(morningWrap, split.morning);
            fillSlotPeriod(afternoonWrap, split.afternoon);

            var cannotCollapse = selectedTime && !suggestedSet[selectedTime];
            if (cannotCollapse) {
                moreBtn.classList.add('d-none');
            } else {
                moreBtn.classList.remove('d-none');
                moreBtn.textContent = t('slots_show_less');
                moreBtn.setAttribute('aria-expanded', 'true');
            }
        }

        function applySlotsToDom(date, slotList) {
            if (syncBookingDateTimeSlotFromStorage) {
                syncBookingDateTimeSlotFromStorage();
            }
            clearSlotsStatus();
            if (pendingDateTimeSlotsErrorNotice) {
                showSlotsStatus('error', pendingDateTimeSlotsErrorNotice);
                pendingDateTimeSlotsErrorNotice = '';
            }
            /** Slots já vêm filtrados no servidor (antecedência mínima, fusos da loja). Não filtrar aqui com `Date` do browser — mistura fusos e esvazia a lista. */
            var filtered = slotList.slice();
            cachedFilteredSlots = filtered.slice();

            if (filtered.length === 0) {
                selectedTime = null;
                slotsUiExpanded = false;
                suggestedWrap.classList.add('d-none');
                suggestedList.innerHTML = '';
                moreBtn.classList.add('d-none');
                fillSlotPeriod(morningWrap, []);
                fillSlotPeriod(afternoonWrap, []);
                setSlotsPeriodsWrapperVisible(true);
                saveDateTimeSelection({
                    date: selectedDate,
                    time: '',
                });
                releaseSlotHold('no_slots_for_day');
                renderSummary();
                return;
            }

            var valid = {};
            filtered.forEach(function (t) {
                valid[t] = true;
            });
            if (selectedTime && !valid[selectedTime]) {
                selectedTime = null;
                releaseSlotHold('slot_invalidated');
            }

            slotsUiExpanded =
                !suggestedSlotsEnabled ||
                slotsUiExpanded ||
                shouldOpenMoreSlotsForSelection(filtered, selectedTime);

            layoutSlotsPanels();

            if (!selectedTime) {
                saveDateTimeSelection({
                    date: selectedDate,
                    time: '',
                });
                releaseSlotHold('time_cleared');
            } else {
                saveDateTimeSelection({
                    date: selectedDate,
                    time: selectedTime,
                });
            }
            renderSummary();
        }

        function renderDaySlots(date) {
            selectedDateObj = new Date(date);
            selectedDateObj.setHours(0, 0, 0, 0);
            selectedDate = formatIsoDate(selectedDateObj);
            weekStart = startOfWeekMonday(selectedDateObj);
            dayTitle.textContent = formatPtDateHeading(date);
            var tech = getTechnicianSelection();
            var agentId = tech && tech.id != null && tech.id !== '' ? String(tech.id) : 'any';
            var durationM = bookingDurationMinutes();

            morningWrap.innerHTML = '';
            afternoonWrap.innerHTML = '';
            slotsUiExpanded = !suggestedSlotsEnabled;
            suggestedWrap.classList.add('d-none');
            suggestedList.innerHTML = '';
            moreBtn.classList.add('d-none');
            showSlotsStatus('loading', t('slots_loading'));
            setSlotsPeriodsWrapperVisible(!suggestedSlotsEnabled);

            if (availabilityAbort) {
                availabilityAbort.abort();
            }
            availabilityAbort = typeof AbortController !== 'undefined' ? new AbortController() : null;
            var signal = availabilityAbort ? availabilityAbort.signal : undefined;

            if (!availabilityUrl) {
                applySlotsToDom(date, []);
                return;
            }

            fetchAvailabilitySlots(selectedDate, agentId, durationM, signal)
                .then(function (slots) {
                    applySlotsToDom(date, slots);
                })
                .catch(function (err) {
                    if (err && err.name === 'AbortError') {
                        return;
                    }
                    clearSlotsStatus();
                    showSlotsStatus(
                        'error',
                        t('slots_load_failed')
                    );
                    slotsUiExpanded = false;
                    cachedFilteredSlots = [];
                    suggestedWrap.classList.add('d-none');
                    suggestedList.innerHTML = '';
                    moreBtn.classList.add('d-none');
                    setSlotsPeriodsWrapperVisible(true);
                    fillSlotPeriod(morningWrap, []);
                    fillSlotPeriod(afternoonWrap, []);
                    selectedTime = null;
                    saveDateTimeSelection({
                        date: selectedDate,
                        time: '',
                    });
                    renderSummary();
                });
        }

        function renderWeekView() {
            weekTitle.textContent = formatPtMonthYear(weekStart.getMonth(), weekStart.getFullYear());
            weekDays.innerHTML = '';
            var i;
            for (i = 0; i < 7; i += 1) {
                var d = addDays(weekStart, i);
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'booking-week-view__day';
                btn.setAttribute('role', 'option');
                btn.setAttribute('data-date', formatIsoDate(d));
                btn.disabled = isBeforeToday(d) || isNationalHolidayDate(d);

                var wd = document.createElement('span');
                wd.className = 'booking-week-view__weekday';
                wd.textContent = formatWeekdayShort(d);
                var dn = document.createElement('span');
                dn.className = 'booking-week-view__daynum';
                dn.textContent = String(d.getDate());
                btn.appendChild(wd);
                btn.appendChild(dn);

                if (isNationalHolidayDate(d)) {
                    btn.classList.add('is-holiday');
                }
                if (sameDay(d, today)) {
                    btn.classList.add('is-today');
                }
                if (sameDay(d, selectedDateObj)) {
                    btn.classList.add('is-active');
                    btn.setAttribute('aria-selected', 'true');
                } else {
                    btn.setAttribute('aria-selected', 'false');
                }

                btn.addEventListener('click', function () {
                    if (this.disabled) {
                        return;
                    }
                    var picked = parseIsoDate(this.getAttribute('data-date'));
                    if (!picked) {
                        return;
                    }
                    selectedTime = null;
                    fp.setDate(picked, false);
                    renderDaySlots(picked);
                    renderWeekView();
                });
                weekDays.appendChild(btn);
            }
            weekPrev.disabled = startOfWeekMonday(addDays(weekStart, 6)).getTime() <= startOfWeekMonday(today).getTime();
        }

        function setCalendarView(mode, fpInstance) {
            calendarView = mode === 'week' ? 'week' : 'month';
            var isWeek = calendarView === 'week';
            /* onReady corre antes de `var fp = flatpickr(...)` estar atribuído — usar instance do callback. */
            var calendarInstance = fpInstance || fp;
            if (calendarInstance && calendarInstance.calendarContainer) {
                calendarInstance.calendarContainer.classList.toggle('d-none', isWeek);
            }
            weekView.classList.toggle('d-none', !isWeek);
            calendarViewToggle.classList.toggle('is-week', isWeek);
            calendarViewToggle.setAttribute('aria-expanded', isWeek ? 'true' : 'false');
            calendarViewToggle.setAttribute('aria-label', isWeek ? t('toggle_month_view') : t('toggle_week_view'));
            if (isWeek) {
                renderWeekView();
            }
        }

        var baseLocale = (flatpickr && flatpickr.l10ns && flatpickr.l10ns.pt) ? flatpickr.l10ns.pt : {};
        var weekdayShorthand = [];
        var weekdayProbe = new Date(2024, 0, 7); // domingo
        for (var wi = 0; wi < 7; wi += 1) {
            weekdayShorthand.push(formatWeekdayShort(addDays(weekdayProbe, wi)));
        }
        var calendarLocale = Object.assign({}, baseLocale, {
            firstDayOfWeek: 1,
            weekdays: Object.assign({}, (baseLocale.weekdays || {}), {
                shorthand: weekdayShorthand,
                longhand: (baseLocale.weekdays && baseLocale.weekdays.longhand) || weekdayShorthand,
            }),
        });

        var fp = flatpickr(calendarInput, {
            inline: true,
            locale: calendarLocale,
            dateFormat: 'Y-m-d',
            minDate: 'today',
            defaultDate: selectedDate || 'today',
            disable: [
                function (date) {
                    return isNationalHolidayDate(date);
                },
            ],
            onChange: function (dates) {
                if (!dates || !dates.length) {
                    return;
                }
                selectedTime = null;
                renderDaySlots(dates[0]);
                if (calendarView === 'week') {
                    renderWeekView();
                }
            },
            onReady: function (dates, dateStr, instance) {
                syncFlatpickrMonthTitle(instance);
                syncFlatpickrNavButtons(instance);
                if (dates && dates.length) {
                    renderDaySlots(dates[0]);
                }
                setCalendarView('week', instance);
            },
            onMonthChange: function (dates, dateStr, instance) {
                syncFlatpickrMonthTitle(instance);
                syncFlatpickrNavButtons(instance);
            },
            onYearChange: function (dates, dateStr, instance) {
                syncFlatpickrMonthTitle(instance);
                syncFlatpickrNavButtons(instance);
            },
        });

        weekPrev.addEventListener('click', function () {
            weekStart = addDays(weekStart, -7);
            renderWeekView();
        });

        weekNext.addEventListener('click', function () {
            weekStart = addDays(weekStart, 7);
            renderWeekView();
        });

        calendarViewToggle.addEventListener('click', function () {
            setCalendarView(calendarView === 'week' ? 'month' : 'week');
        });

        moreBtn.addEventListener('click', function () {
            if (!suggestedSlotsEnabled) {
                return;
            }
            var list = cachedFilteredSlots;
            if (!list || !list.length) {
                return;
            }
            var sug = pickSuggestedSlotTimes(list);
            var sugSet = {};
            sug.forEach(function (t) {
                sugSet[t] = true;
            });
            if (!list.some(function (t) {
                return !sugSet[t];
            })) {
                return;
            }
            if (slotsUiExpanded) {
                if (selectedTime && !sugSet[selectedTime]) {
                    return;
                }
                slotsUiExpanded = false;
                layoutSlotsPanels();
            } else {
                slotsUiExpanded = true;
                var tech = getTechnicianSelection();
                var agentId = tech && tech.id != null && tech.id !== '' ? String(tech.id) : 'any';
                var durationM = bookingDurationMinutes();
                if (availabilityAbort) {
                    availabilityAbort.abort();
                }
                availabilityAbort = typeof AbortController !== 'undefined' ? new AbortController() : null;
                var signal = availabilityAbort ? availabilityAbort.signal : undefined;
                showSlotsStatus('loading', t('slots_updating'));
                fetchAvailabilitySlots(selectedDate, agentId, durationM, signal)
                    .then(function (slots) {
                        applySlotsToDom(selectedDateObj, slots);
                    })
                    .catch(function (err) {
                        if (err && err.name === 'AbortError') {
                            return;
                        }
                        clearSlotsStatus();
                        showSlotsStatus('error', t('slots_update_failed'));
                    });
            }
        });

        bookingRefreshDateTimeSlotsFn = function () {
            renderDaySlots(selectedDateObj);
        };

        calendarInput.setAttribute('data-flatpickr-ready', '1');
    }

    function refreshTechnicianEligibility() {
        var list = document.getElementById('booking-technician-list');
        if (!list) {
            return;
        }
        var rows = Array.prototype.slice.call(list.querySelectorAll('.booking-technician-row'));
        var serviceIds = getSelectedServiceIds();
        var extraPairs = getSelectedExtraPairs();
        var optionIds = getSelectedOptionIds();
        var eligibleAll = [];

        rows.forEach(function (row) {
            var isAnyStaff = row.getAttribute('data-any-staff') === '1';
            if (isAnyStaff) {
                return;
            }
            var raw = row.getAttribute('data-tech-service-ids');
            var techServiceIds = [];
            try {
                techServiceIds = JSON.parse(raw || '[]').map(function (id) { return String(id); });
            } catch (e) {
                techServiceIds = [];
            }
            var rawPairs = row.getAttribute('data-tech-extra-pairs');
            var techPairs = [];
            try {
                techPairs = JSON.parse(rawPairs || '[]');
            } catch (e2) {
                techPairs = [];
            }
            if (!Array.isArray(techPairs)) {
                techPairs = [];
            }
            var coversAll = serviceIds.length > 0 && serviceIds.every(function (sid) {
                return techServiceIds.indexOf(String(sid)) !== -1;
            });
            var coversExtras = extraPairs.every(function (pair) {
                return techPairs.some(function (techPair) {
                    return String(techPair.serviceId) === String(pair.serviceId)
                        && String(techPair.extraId) === String(pair.extraId);
                });
            });
            var excludedOptionIds = [];
            try {
                excludedOptionIds = JSON.parse(row.getAttribute('data-tech-excluded-options') || '[]').map(function (id) { return String(id); });
            } catch (e3) {
                excludedOptionIds = [];
            }
            var coversOptions = optionIds.every(function (id) {
                return excludedOptionIds.indexOf(String(id)) === -1;
            });
            if (coversAll && coversExtras && coversOptions) {
                eligibleAll.push(row);
            }
        });

        // Só quem cobre o carrinho completo (serviços + variantes + extras).
        // Sem ninguém elegível: esconder também «Qualquer staff» e mostrar aviso —
        // senão a cliente avançava e o backend devolvia slots vazios / erro no checkout.
        var chosenSet = eligibleAll;
        var hideAny = serviceIds.length > 0 && eligibleAll.length === 0;
        rows.forEach(function (row) {
            var isAnyStaff = row.getAttribute('data-any-staff') === '1';
            var isVisible = isAnyStaff ? !hideAny : chosenSet.indexOf(row) !== -1;
            row.classList.toggle('is-hidden-tech', !isVisible);
            var input = row.querySelector('input[type="radio"]');
            if (input) {
                input.disabled = !isVisible;
            }
        });

        var visibleCount = rows.filter(function (row) {
            return !row.classList.contains('is-hidden-tech');
        }).length;
        var emptyEl = document.getElementById('booking-technician-empty');
        if (emptyEl) {
            emptyEl.textContent = t('staff_unavailable_for_cart');
            emptyEl.classList.toggle('d-none', visibleCount > 0);
        }
        list.classList.toggle('d-none', visibleCount === 0);

        var previous = getTechnicianSelection();
        var previousId = previous ? String(previous.id) : null;
        var hasPreviousVisible = false;
        rows.forEach(function (row) {
            var input = row.querySelector('input[type="radio"]');
            if (!input) {
                return;
            }
            if (!row.classList.contains('is-hidden-tech') && previousId && String(input.value) === previousId) {
                input.checked = true;
                hasPreviousVisible = true;
            } else if (row.classList.contains('is-hidden-tech')) {
                input.checked = false;
            }
        });
        if ((previousId && !hasPreviousVisible) || visibleCount === 0) {
            if (previousId || getTechnicianSelection()) {
                clearTechnicianSelection();
            }
        }
    }

    function initTechnicianStep() {
        var list = document.getElementById('booking-technician-list');
        if (!list) {
            return;
        }
        refreshTechnicianEligibility();

        if (list.getAttribute('data-tech-bound') === '1') {
            renderSummary();
            return;
        }
        list.setAttribute('data-tech-bound', '1');

        Array.prototype.forEach.call(list.querySelectorAll('.booking-technician-row'), function (row) {
            var input = row.querySelector('input[type="radio"]');
            if (!input) {
                return;
            }
            input.addEventListener('change', function () {
                if (!input.checked) {
                    return;
                }
                var nameEl = row.querySelector('.booking-technician-row__name');
                var metaEl = row.querySelector('.booking-technician-row__meta');
                saveTechnicianSelection({
                    id: input.value,
                    name: nameEl ? nameEl.textContent.trim() : '',
                    specialization: metaEl ? metaEl.textContent.trim() : '',
                    avatar: row.getAttribute('data-tech-avatar') || '',
                    agentLandingUrl: '',
                });
                releaseSlotHold('technician_changed');
                renderSummary();
            });
        });
        renderSummary();
    }

    function enrichCartLinesFeesFromCatalog() {
        var el = document.getElementById('booking-services-options-catalog');
        if (!el || !el.textContent) {
            return;
        }
        try {
            var catalog = JSON.parse(el.textContent);
            state.items.forEach(function (line) {
                if (Array.isArray(line.fees) && line.fees.length) {
                    return;
                }
                var entry = catalog[String(line.id)] != null ? catalog[String(line.id)] : catalog[line.id];
                if (!entry) {
                    return;
                }
                var fees = feesFromServiceSnapshot(entry);
                if (!fees.length) {
                    return;
                }
                line.fees = fees;
                if (line.editSnapshot && typeof line.editSnapshot === 'object') {
                    line.editSnapshot.fees = fees;
                }
            });
        } catch (e) {
            /* ignore */
        }
    }

    function bookingCartTtlMs() {
        var body = document.body;
        var hours = 12;
        if (body) {
            var raw = parseInt(body.getAttribute('data-booking-cart-ttl-hours') || '', 10);
            if (Number.isFinite(raw) && raw >= 1) {
                hours = raw;
            }
        }
        return hours * 60 * 60 * 1000;
    }

    function isBookingStoredSelectionExpired(updatedAt) {
        var ts = typeof updatedAt === 'number' ? updatedAt : parseInt(updatedAt, 10);
        if (!Number.isFinite(ts) || ts <= 0) {
            // Sem carimbo: tratar como expirado para forçar limpeza de dados antigos.
            return true;
        }
        return Date.now() - ts > bookingCartTtlMs();
    }

    function clearPersistedBookingSelection() {
        try {
            bookingStorage.removeItem(STORAGE_KEY);
            bookingStorage.removeItem(TECH_STORAGE_KEY);
            bookingStorage.removeItem(DATETIME_STORAGE_KEY);
            bookingStorage.removeItem(CONTACT_STORAGE_KEY);
            bookingStorage.removeItem(STRIPE_CHECKOUT_PUBLIC_ID_KEY);
            bookingStorage.removeItem(BOOKING_CHECKOUT_INVOICE_OPTS_KEY);
            bookingStorage.removeItem(SLOT_HOLD_STORAGE_KEY);
            bookingStorage.removeItem(CHECKOUT_INTENT_CACHE_STORAGE_KEY);
        } catch (e) {
            /* ignore */
        }
        state.items = [];
    }

    function loadFromStorage() {
        try {
            var raw = bookingStorage.getItem(STORAGE_KEY);
            if (!raw) {
                // Limpar restos de técnico/data se o carrinho já não existe ou expirou noutro passo.
                try {
                    var techRaw = bookingStorage.getItem(TECH_STORAGE_KEY);
                    if (techRaw) {
                        var techData = JSON.parse(techRaw);
                        if (isBookingStoredSelectionExpired(techData && techData.updatedAt)) {
                            clearPersistedBookingSelection();
                        }
                    }
                } catch (e2) {
                    /* ignore */
                }
                return;
            }
            var data = JSON.parse(raw);
            if (isBookingStoredSelectionExpired(data && data.updatedAt)) {
                clearPersistedBookingSelection();
                return;
            }
            if (data && Array.isArray(data.items)) {
                state.items = data.items.filter(function (line) {
                    return line && line.lineId && line.id != null && line.name;
                });
                enrichCartLinesFeesFromCatalog();
            }
        } catch (e) {
            state.items = [];
        }
    }

    /**
     * Página de serviços: retira do carrinho variantes que já não existem no catálogo
     * (ex.: serviço editado no CRM com um carrinho guardado no browser). Sem isto, o
     * servidor recusa a marcação mais à frente, ao escolher a hora.
     */
    function reconcileCartWithCatalog() {
        var buttons = document.querySelectorAll('[data-service]');
        if (!buttons.length || !state.items.length) {
            return;
        }
        var catalog = {};
        buttons.forEach(function (btn) {
            var svc = parseServicePayload(btn.getAttribute('data-service'));
            if (svc && svc.id != null) {
                catalog[String(svc.id)] = svc;
            }
        });
        var changed = false;
        state.items = state.items.filter(function (line) {
            var svc = catalog[String(line.id)];
            if (!svc) {
                return true;
            }
            // Carrinhos guardados antes de a categoria aparecer no resumo (ou com a categoria renomeada)
            if (svc.categoryName && line.editSnapshot && line.editSnapshot.categoryName !== svc.categoryName) {
                line.editSnapshot.categoryName = svc.categoryName;
                changed = true;
            }
            var optionIds = getNormalizedServiceOptions(svc).map(function (o) {
                return String(o.id);
            });
            var hasOption = line.service_option_id != null && line.service_option_id !== '';
            if (hasOption && optionIds.indexOf(String(line.service_option_id)) === -1) {
                changed = true;
                return false;
            }
            if (Array.isArray(line.addons) && line.addons.length) {
                var addonIds = getAddonOptions(svc).map(function (o) {
                    return String(o.id);
                });
                var kept = line.addons.filter(function (addon) {
                    return addon && addonIds.indexOf(String(addon.id)) !== -1;
                });
                if (kept.length !== line.addons.length) {
                    // Adicionais desatualizados: a linha volta a ser escolhida de raiz, com preços certos
                    changed = true;
                    return false;
                }
            }
            return true;
        });
        if (changed) {
            persist();
        }
    }

    /** Área de conta: cartão "Continuar a minha marcação" com o que está guardado no resumo. */
    function renderAccountResumeCard() {
        var card = document.getElementById('booking-account-resume');
        if (!card) {
            return;
        }
        var listEl = document.getElementById('booking-account-resume-list');
        var metaEl = document.getElementById('booking-account-resume-meta');
        if (!state.items.length || !listEl || !metaEl) {
            card.classList.add('d-none');
            return;
        }
        listEl.innerHTML = '';
        state.items.forEach(function (line) {
            var snap = line.editSnapshot;
            var hasOption = line.service_option_id != null && line.service_option_id !== '';
            var parentName = hasOption && snap && snap.name ? snap.name : '';
            var name = line.name || parentName || '';
            if (parentName && name && name !== parentName) {
                name = parentName + ' - ' + name;
            }
            var extras = []
                .concat(Array.isArray(line.addons) ? line.addons : [], Array.isArray(line.extras) ? line.extras : [])
                .map(function (x) {
                    return x && x.name ? x.name : '';
                })
                .filter(Boolean);
            var item = document.createElement('span');
            item.className = 'booking-account-resume__item';
            item.textContent = extras.length ? name + ' + ' + extras.join(' + ') : name;
            listEl.appendChild(item);
        });
        var count = state.items.length;
        var countLabel =
            count === 1
                ? card.getAttribute('data-count-one') || ''
                : (card.getAttribute('data-count-many') || '').replace(':count', String(count));
        metaEl.textContent = [countLabel, formatDuration(getTotalDurationMinutes()), formatMoneyEUR(getTotalAmount())]
            .filter(Boolean)
            .join(' · ');
        card.classList.remove('d-none');
    }

    function clearModalServiceOptions() {
        if (els.modalOptions) {
            els.modalOptions.innerHTML = '';
        }
        if (els.modalSingle) {
            els.modalSingle.innerHTML = '';
        }
        if (els.modalSingleWrap) {
            els.modalSingleWrap.classList.add('d-none');
        }
        if (els.modalOptionsWrap) {
            els.modalOptionsWrap.classList.add('d-none');
        }
        if (els.modalAddons) {
            els.modalAddons.innerHTML = '';
            els.modalAddons.classList.add('d-none');
        }
        if (els.modalExtras) {
            els.modalExtras.innerHTML = '';
        }
        if (els.modalExtrasWrap) {
            els.modalExtrasWrap.classList.add('d-none');
        }
        clearModalOptionsError();
    }

    /**
     * Serviço sem variantes: mostra o próprio serviço como opção única já escolhida,
     * para o painel não abrir vazio (só visual; não envia variante).
     */
    function renderModalSingleOption(service) {
        if (!els.modalSingle || !els.modalSingleWrap || !service) {
            return;
        }
        var radWrap = document.createElement('div');
        radWrap.className = 'booking-modal-option__radio';
        var input = document.createElement('input');
        input.type = 'radio';
        input.name = 'booking-service-single';
        input.checked = true;
        input.setAttribute('aria-label', service.name || '');
        radWrap.appendChild(input);
        els.modalSingle.appendChild(
            assembleModalOption(
                service,
                catalogPriceLabel(service),
                service.duration,
                radWrap,
                'booking-modal-option--single'
            )
        );
        els.modalSingleWrap.classList.remove('d-none');
    }

    function clearModalOptionsError() {
        if (!els.modalOptionsError) {
            return;
        }
        els.modalOptionsError.textContent = '';
        els.modalOptionsError.classList.add('d-none');
    }

    function showModalOptionsError(message) {
        if (!els.modalOptionsError) {
            return;
        }
        els.modalOptionsError.textContent = message || '';
        els.modalOptionsError.classList.remove('d-none');
    }

    /**
     * Garante lista de opções como array (JSON/localStorage por vezes devolve object com chaves numéricas).
     */
    function getNormalizedServiceOptions(svc) {
        if (!svc || typeof svc !== 'object') {
            return [];
        }
        var raw = svc.options;
        if (Array.isArray(raw)) {
            return raw.filter(function (o) {
                return o && o.id != null && o.id !== '';
            });
        }
        if (raw && typeof raw === 'object') {
            var keys = Object.keys(raw);
            if (!keys.length) {
                return [];
            }
            var allNumeric = keys.every(function (k) {
                return /^\d+$/.test(k);
            });
            if (allNumeric) {
                return keys
                    .sort(function (a, b) {
                        return Number(a) - Number(b);
                    })
                    .map(function (k) {
                        return raw[k];
                    })
                    .filter(function (o) {
                        return o && o.id != null && o.id !== '';
                    });
            }
        }
        return [];
    }

    function getNormalizedServiceExtras(svc) {
        if (!svc || typeof svc !== 'object') {
            return [];
        }
        var raw = svc.extras;
        if (Array.isArray(raw)) {
            return raw.filter(function (ex) {
                return ex && ex.id != null && ex.id !== '';
            });
        }
        if (raw && typeof raw === 'object') {
            var keys = Object.keys(raw);
            if (!keys.length) {
                return [];
            }
            var allNumeric = keys.every(function (k) {
                return /^\d+$/.test(k);
            });
            if (allNumeric) {
                return keys
                    .sort(function (a, b) {
                        return Number(a) - Number(b);
                    })
                    .map(function (k) {
                        return raw[k];
                    })
                    .filter(function (ex) {
                        return ex && ex.id != null && ex.id !== '';
                    });
            }
        }
        return [];
    }

    /** Agrupa extras pelas categorias do CRM (ordem da categoria, depois ordem do extra). */
    function groupExtrasByCategory(extras) {
        var groups = [];
        var map = {};
        (extras || []).forEach(function (ex) {
            var key = ex.categoryId != null && ex.categoryId !== '' ? String(ex.categoryId) : '_none';
            if (!map[key]) {
                map[key] = {
                    id: key === '_none' ? null : ex.categoryId,
                    name: ex.categoryName ? String(ex.categoryName) : '',
                    sortOrder: Number(ex.categorySortOrder) || 0,
                    extras: [],
                };
                groups.push(map[key]);
            }
            map[key].extras.push(ex);
        });
        groups.sort(function (a, b) {
            if (a.sortOrder !== b.sortOrder) {
                return a.sortOrder - b.sortOrder;
            }
            return String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' });
        });
        return groups;
    }

    /** Variante adicional: soma-se à variante escolhida (interruptor), em vez de a substituir. */
    function isAddonOption(opt) {
        return !!opt && opt.type === 'addon';
    }

    /** Variantes de escolha única (radio). Se todas forem adicionais, tratam-se como escolhas. */
    function getChoiceOptions(svc) {
        var all = getNormalizedServiceOptions(svc);
        var choices = all.filter(function (o) {
            return !isAddonOption(o);
        });
        return choices.length ? choices : all;
    }

    function getAddonOptions(svc) {
        var all = getNormalizedServiceOptions(svc);
        var hasChoice = all.some(function (o) {
            return !isAddonOption(o);
        });
        return hasChoice ? all.filter(isAddonOption) : [];
    }

    function syncPendingAddonsFromDom() {
        if (!state.pending || !state.pending.service) {
            return;
        }
        var addons = getAddonOptions(state.pending.service);
        var selected = [];
        if (addons.length && els.modalAddons) {
            var checked = els.modalAddons.querySelectorAll('.booking-modal-addon-choice__input[value="1"]:checked');
            checked.forEach(function (input) {
                if (input.disabled) {
                    return;
                }
                addons.forEach(function (a) {
                    if (String(a.id) === String(input.getAttribute('data-addon-id'))) {
                        selected.push(a);
                    }
                });
            });
        }
        state.pending.selectedAddons = selected;
    }

    /** As adicionais só ficam disponíveis depois de escolhida a variante base. */
    function refreshModalAddonsAvailability() {
        if (!els.modalAddons) {
            return;
        }
        var hasChoice = !!(
            els.modalOptions && els.modalOptions.querySelector('input[name="booking-service-option"]:checked')
        );
        els.modalAddons.querySelectorAll('.booking-modal-addon-choice__input').forEach(function (input) {
            input.disabled = !hasChoice;
            var row = input.closest('.booking-modal-option');
            if (row) {
                row.classList.toggle('booking-modal-option--disabled', !hasChoice);
            }
        });
    }

    /** Adicionais sem resposta (nem Sim nem Não). */
    function getUnansweredAddonRows() {
        if (!els.modalAddons || els.modalAddons.classList.contains('d-none')) {
            return [];
        }
        return Array.prototype.filter.call(
            els.modalAddons.querySelectorAll('.booking-modal-option--addon'),
            function (row) {
                return !row.querySelector('.booking-modal-addon-choice__input:checked');
            }
        );
    }

    /**
     * Obriga a responder Sim ou Não a cada adicional (como "quer saco?": não se pode passar à frente).
     * Devolve true quando falta alguma resposta (e mostra o erro).
     */
    function blockOnUnansweredAddons() {
        var missing = getUnansweredAddonRows();
        if (!missing.length) {
            return false;
        }
        missing.forEach(function (row) {
            row.classList.remove('booking-modal-option--missing');
            void row.offsetWidth;
            row.classList.add('booking-modal-option--missing');
        });
        showModalOptionsError(t('addon_answer_required'));
        if (typeof missing[0].scrollIntoView === 'function') {
            missing[0].scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }
        return true;
    }

    function isSteppedModalTheme() {
        return document.body && document.body.getAttribute('data-booking-theme') === 'minimal';
    }

    /** Painel em dois momentos (tema Minimal): 1) opção + adicionais, 2) extras. */
    function applyModalStep() {
        if (!state.pending || !els.modal) {
            return;
        }
        var steps = state.pending.steps || 1;
        var step = state.pending.step || 1;
        var hasOptions = !!state.pending.hasOptionsBlock;
        var hasExtras = !!state.pending.hasExtrasBlock;
        els.modal.classList.toggle('booking-modal--stepped', steps === 2);
        els.modal.classList.toggle('booking-modal--step-2', steps === 2 && step === 2);
        if (els.modalOptionsWrap) {
            els.modalOptionsWrap.classList.toggle('d-none', !hasOptions || (steps === 2 && step === 2));
        }
        if (els.modalExtrasWrap) {
            els.modalExtrasWrap.classList.toggle('d-none', !hasExtras || (steps === 2 && step === 1));
        }
        if (els.modalStepper) {
            els.modalStepper.classList.toggle('d-none', steps !== 2);
            els.modalStepper.querySelectorAll('[data-step]').forEach(function (el) {
                var n = Number(el.getAttribute('data-step'));
                el.classList.toggle('is-current', n === step);
                el.classList.toggle('is-done', n < step);
            });
        }
        if (els.modalBack) {
            els.modalBack.classList.toggle('d-none', !(steps === 2 && step === 2));
        }
        updateModalActionLabels();
    }

    function updateModalActionLabels() {
        if (!isSteppedModalTheme() || !state.pending) {
            return;
        }
        var onFirstOfTwo = state.pending.steps === 2 && state.pending.step === 1;
        [els.modalConfirm, els.modalApplyEdit].forEach(function (btn) {
            if (!btn) {
                return;
            }
            if (!btn.getAttribute('data-label-default')) {
                btn.setAttribute('data-label-default', btn.textContent.trim());
            }
            var base = onFirstOfTwo
                ? btn.getAttribute('data-label-continue') || btn.getAttribute('data-label-default')
                : btn.getAttribute('data-label-default');
            // O total (preço e duração) já aparece no topo do painel
            btn.textContent = base;
        });
    }

    /** Devolve true se avançou para o 2.º momento (em vez de confirmar). */
    function advanceModalStepIfNeeded() {
        if (!state.pending || state.pending.steps !== 2 || state.pending.step !== 1) {
            return false;
        }
        syncPendingOptionFromDom();
        if (getNormalizedServiceOptions(state.pending.service).length && !state.pending.selectedOption) {
            showModalOptionsError(t('select_option_required'));
            return true;
        }
        if (blockOnUnansweredAddons()) {
            return true;
        }
        state.pending.step = 2;
        applyModalStep();
        var body = els.modal ? els.modal.querySelector('.modal-body') : null;
        if (body) {
            body.scrollTop = 0;
        }
        return true;
    }

    function syncPendingOptionFromDom() {
        if (!state.pending || !state.pending.service) {
            return;
        }
        var svc = state.pending.service;
        var opts = getNormalizedServiceOptions(svc);
        svc.options = opts;
        if (!opts.length) {
            state.pending.selectedOption = null;
            return;
        }
        var input =
            els.modalOptions && els.modalOptions.querySelector('input[name="booking-service-option"]:checked');
        if (!input) {
            state.pending.selectedOption = null;
            return;
        }
        var want = String(input.value);
        var found = null;
        opts.forEach(function (o) {
            if (String(o.id) === want) {
                found = o;
            }
        });
        state.pending.selectedOption = found;
    }

    function syncPendingExtrasFromDom() {
        if (!state.pending || !state.pending.service) {
            return;
        }
        var svc = state.pending.service;
        var extras = getNormalizedServiceExtras(svc);
        svc.extras = extras;
        if (!extras.length || !els.modalExtras) {
            state.pending.selectedExtras = [];
            return;
        }
        var checked = els.modalExtras.querySelectorAll('input[name="booking-service-extra"]:checked');
        var selected = [];
        checked.forEach(function (input) {
            var want = String(input.value);
            extras.forEach(function (ex) {
                if (String(ex.id) === want) {
                    selected.push(ex);
                }
            });
        });
        state.pending.selectedExtras = selected;
    }

    function sumExtrasMetrics(extras) {
        return (extras || []).reduce(
            function (acc, ex) {
                acc.price += Number(ex.price) || 0;
                acc.durationMinutes += Number(ex.durationMinutes) || 0;
                return acc;
            },
            { price: 0, durationMinutes: 0 },
        );
    }

    function buildLineFromServiceSelection(svc, opt, selectedExtras, selectedAddons) {
        var basePrice = opt ? Number(opt.price) : Number(svc.price);
        var baseMinutes = opt ? Number(opt.durationMinutes) : Number(svc.durationMinutes);
        if (!Number.isFinite(basePrice)) {
            basePrice = 0;
        }
        if (!Number.isFinite(baseMinutes)) {
            baseMinutes = 0;
        }
        var extraTotals = sumExtrasMetrics(selectedExtras);
        var addonTotals = sumExtrasMetrics(selectedAddons);
        var totalPrice = Math.round((basePrice + extraTotals.price + addonTotals.price) * 100) / 100;
        var totalMinutes = baseMinutes + extraTotals.durationMinutes + addonTotals.durationMinutes;
        var baseToken = opt ? opt.price_token : svc.price_token;
        var line = {
            lineId: generateLineId(),
            id: svc.id,
            name: opt ? opt.name : svc.name,
            duration: formatBookingMinutesLabel(totalMinutes),
            durationMinutes: totalMinutes,
            price: totalPrice,
            priceFormatted: formatCatalogPriceEUR(totalPrice),
            basePrice: basePrice,
            extras: (selectedExtras || []).map(function (ex) {
                var extraRow = {
                    id: ex.id,
                    name: ex.name,
                    duration: ex.duration,
                    durationMinutes: Number(ex.durationMinutes) || 0,
                    price: Number(ex.price) || 0,
                    priceFormatted: catalogPriceLabel(ex),
                };
                if (ex.price_token) {
                    extraRow.price_token = String(ex.price_token);
                }
                return extraRow;
            }),
            // Variantes adicionais: seguem para o servidor como linhas próprias do mesmo serviço
            addons: (selectedAddons || []).map(function (a) {
                var addonRow = {
                    id: a.id,
                    name: a.name,
                    duration: a.duration,
                    durationMinutes: Number(a.durationMinutes) || 0,
                    price: Number(a.price) || 0,
                    priceFormatted: catalogPriceLabel(a),
                };
                if (a.price_token) {
                    addonRow.price_token = String(a.price_token);
                }
                return addonRow;
            }),
            editSnapshot: cloneServiceForEditStorage(svc),
            fees: feesFromServiceSnapshot(svc),
        };
        if (baseToken) {
            line.price_token = String(baseToken);
        }
        if (opt) {
            line.service_option_id = opt.id;
        }
        return line;
    }

    function updateModalMetaFromSelection(service) {
        if (!els.modalMeta || !service) {
            return;
        }
        syncPendingOptionFromDom();
        syncPendingExtrasFromDom();
        refreshModalAddonsAvailability();
        syncPendingAddonsFromDom();
        var opt = state.pending ? state.pending.selectedOption : null;
        var selectedExtras = state.pending ? state.pending.selectedExtras || [] : [];
        var selectedAddons = state.pending ? state.pending.selectedAddons || [] : [];
        var opts = getNormalizedServiceOptions(service);
        var basePrice;
        var baseMinutes;
        if (opts.length) {
            if (opt) {
                basePrice = Number(opt.price) || 0;
                baseMinutes = Number(opt.durationMinutes) || 0;
            } else {
                var sum = modalSummaryFromOptions(service);
                els.modalMeta.textContent = joinPriceAndDuration(
                    service.summaryPriceLabel || sum.price,
                    service.summaryDurationLabel || sum.duration,
                );
                if (state.pending) {
                    state.pending.totalsLabel = '';
                }
                updateModalActionLabels();
                return;
            }
        } else {
            basePrice = Number(service.price) || 0;
            baseMinutes = Number(service.durationMinutes) || 0;
        }
        var extraTotals = sumExtrasMetrics(selectedExtras);
        var addonTotals = sumExtrasMetrics(selectedAddons);
        var totalPrice = Math.round((basePrice + extraTotals.price + addonTotals.price) * 100) / 100;
        var totalMinutes = baseMinutes + extraTotals.durationMinutes + addonTotals.durationMinutes;
        var totalsLabel = joinPriceAndDuration(
            formatCatalogPriceEUR(totalPrice),
            formatBookingMinutesLabel(totalMinutes),
        );
        els.modalMeta.textContent = totalsLabel;
        if (state.pending) {
            state.pending.totalsLabel = totalsLabel;
        }
        updateModalActionLabels();
    }

    function setModalConfirmEnabled(enabled) {
        if (els.modalConfirm) {
            els.modalConfirm.disabled = !enabled;
        }
    }

    function formatBookingMinutesLabel(totalMinutes) {
        var m = Math.max(0, Math.floor(Number(totalMinutes) || 0));
        var hours = Math.floor(m / 60);
        var mins = m % 60;
        if (hours > 0 && mins > 0) {
            return hours + 'h ' + mins + ' min';
        }
        if (hours > 0) {
            return hours + 'h';
        }
        return mins + ' min';
    }

    function modalSummaryFromOptions(service) {
        var opts = getChoiceOptions(service);
        if (!opts.length) {
            return { price: '', duration: '' };
        }
        // "Desde" ignora variantes a 0 €; se nenhuma tiver preço > 0 → só «Preço sob consulta»
        var minPaidPrice = Infinity;
        var minDur = Infinity;
        var maxDur = 0;
        opts.forEach(function (o) {
            var p = Number(o.price);
            if (!isNaN(p) && p > 0 && p < minPaidPrice) {
                minPaidPrice = p;
            }
            var dm = Number(o.durationMinutes);
            if (!isNaN(dm)) {
                if (dm < minDur) {
                    minDur = dm;
                }
                if (dm > maxDur) {
                    maxDur = dm;
                }
            }
        });
        var priceLabel;
        if (minPaidPrice === Infinity) {
            priceLabel = t('price_on_request');
        } else if (opts.length > 1) {
            priceLabel = t('price_from') + ' ' + formatMoneyEUR(minPaidPrice);
        } else {
            priceLabel = formatMoneyEUR(minPaidPrice);
        }
        var durationLabel =
            minDur === Infinity
                ? ''
                : minDur === maxDur
                  ? formatBookingMinutesLabel(minDur)
                  : formatBookingMinutesLabel(minDur) + '+';
        return { price: priceLabel, duration: durationLabel };
    }

    function buildIncludedParts(description) {
        var desc = description != null ? String(description).trim() : '';
        if (!desc) {
            return null;
        }
        var toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'booking-modal-option__included-toggle';
        toggle.setAttribute('aria-expanded', 'false');
        var label = document.createElement('span');
        label.textContent = t('whats_included');
        var caret = document.createElement('i');
        caret.className = 'bi bi-caret-down-fill booking-modal-option__included-caret';
        caret.setAttribute('aria-hidden', 'true');
        toggle.appendChild(label);
        toggle.appendChild(caret);
        var body = document.createElement('div');
        body.className = 'booking-modal-option__description is-collapsed';
        body.textContent = desc;
        function onToggle(e) {
            e.preventDefault();
            e.stopPropagation();
            var open = body.classList.toggle('is-collapsed') === false;
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            caret.classList.toggle('bi-caret-down-fill', !open);
            caret.classList.toggle('bi-caret-up-fill', open);
        }
        toggle.addEventListener('click', onToggle);
        toggle.addEventListener('mousedown', function (e) {
            e.preventDefault();
            e.stopPropagation();
        });
        // A descrição aberta também selecciona o card; só o link «O que está incluído» bloqueia.
        return { toggle: toggle, body: body };
    }

    function buildModalOptionMain(item) {
        var main = document.createElement('div');
        main.className = 'booking-modal-option__main';
        var nameEl = document.createElement('span');
        nameEl.className = 'booking-modal-option__name';
        nameEl.textContent = (item && item.name) || '';
        main.appendChild(nameEl);
        var shortDesc = item && (item.shortDescription || item.short_description);
        if (shortDesc) {
            var shortEl = document.createElement('span');
            shortEl.className = 'booking-modal-option__short';
            shortEl.textContent = String(shortDesc);
            main.appendChild(shortEl);
        }
        return main;
    }

    /**
     * Monta opção/extra.
     * Clique no card selecciona radio/checkbox; o link e a descrição não disparam essa escolha.
     */
    function assembleModalOption(item, priceLabel, durationLabel, controlEl, extraClass) {
        var root = document.createElement('div');
        root.className = 'booking-modal-option' + (extraClass ? ' ' + extraClass : '');
        var shortDesc = item && (item.shortDescription || item.short_description);
        var fullDesc = item && item.description;
        var hasCopy =
            (shortDesc != null && String(shortDesc).trim() !== '') ||
            (fullDesc != null && String(fullDesc).trim() !== '');
        if (hasCopy) {
            root.classList.add('booking-modal-option--has-copy');
        }
        var included = buildIncludedParts(item && item.description);

        var input =
            controlEl && controlEl.classList.contains('booking-modal-option__radio')
                ? controlEl.querySelector('input')
                : null;

        var top = document.createElement('div');
        top.className = 'booking-modal-option__top';

        var main = buildModalOptionMain(item);
        // Adicionais: o toggle fica depois do Sim/Não no DOM (em mobile o CSS coloca-o abaixo).
        var isAddonRow = !!(extraClass && String(extraClass).indexOf('booking-modal-option--addon') !== -1);
        if (included && !isAddonRow) {
            main.appendChild(included.toggle);
        }
        top.appendChild(main);
        top.appendChild(buildModalOptionAside(priceLabel, durationLabel));
        if (controlEl) {
            top.appendChild(controlEl);
        }
        if (included && isAddonRow) {
            top.appendChild(included.toggle);
        }
        root.appendChild(top);

        if (included) {
            root.appendChild(included.body);
        }

        if (input) {
            root.addEventListener('click', function (e) {
                if (
                    e.target.closest('.booking-modal-option__included-toggle') ||
                    e.target.closest('.booking-modal-option__radio') ||
                    e.target.closest('.booking-modal-addon-choice')
                ) {
                    return;
                }
                if (input.type === 'checkbox') {
                    input.checked = !input.checked;
                } else if (input.type === 'radio') {
                    if (input.checked) {
                        return;
                    }
                    input.checked = true;
                } else {
                    return;
                }
                input.dispatchEvent(new Event('change', { bubbles: true }));
            });
        }

        return root;
    }

    function buildModalOptionAside(priceLabel, durationLabel) {
        var aside = document.createElement('div');
        aside.className = 'booking-modal-option__aside';
        var dur = (durationLabel || '').trim();
        var price = (priceLabel || '').trim();
        if (dur) {
            var durEl = document.createElement('span');
            durEl.className = 'booking-modal-option__duration';
            durEl.textContent = dur;
            aside.appendChild(durEl);
            if (price) {
                var sep = document.createElement('span');
                sep.className = 'booking-modal-option__aside-sep';
                sep.setAttribute('aria-hidden', 'true');
                sep.textContent = '·';
                aside.appendChild(sep);
            }
        }
        if (price) {
            var priceEl = document.createElement('span');
            priceEl.className = 'booking-modal-option__price';
            priceEl.textContent = price;
            aside.appendChild(priceEl);
        }
        return aside;
    }

    function joinPriceAndDuration(pricePart, durationPart) {
        var p = (pricePart || '').trim();
        var d = (durationPart || '').trim();
        if (p && d) {
            return p + ' · ' + d;
        }
        return p || d;
    }

    function copyServiceCopyFields(from, to) {
        if (!from || !to) {
            return to;
        }
        var shortDesc = from.shortDescription != null ? from.shortDescription : from.short_description;
        if (shortDesc != null && String(shortDesc).trim() !== '') {
            to.shortDescription = String(shortDesc);
        }
        if (from.description != null && String(from.description).trim() !== '') {
            to.description = String(from.description);
        }
        return to;
    }

    /** "Categoria - Serviço" (título do painel e resumo). Sem categoria, ou com o mesmo nome, fica só o serviço. */
    function serviceNameWithCategory(svc, serviceName) {
        var name = String(serviceName || '').trim();
        var category = String((svc && svc.categoryName) || '').trim();
        if (!category || !name || category.toLowerCase() === name.toLowerCase()) {
            return name || category;
        }
        return category + ' - ' + name;
    }

    function cloneServiceForEditStorage(svc) {
        if (!svc) {
            return null;
        }
        var o = {
            id: svc.id,
            name: svc.name,
            categoryName: svc.categoryName ? String(svc.categoryName) : '',
            options: [],
            extras: [],
            duration: svc.duration,
            durationMinutes: Number(svc.durationMinutes) || 0,
            price: svc.price,
            priceFormatted: svc.priceFormatted,
            summaryPriceLabel: svc.summaryPriceLabel,
            summaryDurationLabel: svc.summaryDurationLabel,
            catalogMinPrice: svc.catalogMinPrice,
            fees: feesFromServiceSnapshot(svc),
        };
        copyServiceCopyFields(svc, o);
        if (svc.price_token) {
            o.price_token = String(svc.price_token);
        }
        var optList = getNormalizedServiceOptions(svc);
        if (optList.length) {
            o.options = optList.map(function (opt) {
                var optRow = {
                    id: opt.id,
                    name: opt.name,
                    type: isAddonOption(opt) ? 'addon' : 'choice',
                    duration: opt.duration,
                    durationMinutes: Number(opt.durationMinutes) || 0,
                    price: opt.price,
                    priceFormatted: opt.priceFormatted,
                };
                copyServiceCopyFields(opt, optRow);
                if (opt.price_token) {
                    optRow.price_token = String(opt.price_token);
                }
                return optRow;
            });
        }
        var extraList = getNormalizedServiceExtras(svc);
        if (extraList.length) {
            o.extras = extraList.map(function (ex) {
                var exRow = {
                    id: ex.id,
                    name: ex.name,
                    duration: ex.duration,
                    durationMinutes: Number(ex.durationMinutes) || 0,
                    price: ex.price,
                    priceFormatted: ex.priceFormatted,
                };
                copyServiceCopyFields(ex, exRow);
                if (ex.categoryId != null && ex.categoryId !== '') {
                    exRow.categoryId = ex.categoryId;
                }
                if (ex.categoryName) {
                    exRow.categoryName = String(ex.categoryName);
                }
                if (ex.categorySortOrder != null) {
                    exRow.categorySortOrder = Number(ex.categorySortOrder) || 0;
                }
                if (ex.price_token) {
                    exRow.price_token = String(ex.price_token);
                }
                return exRow;
            });
        }
        return o;
    }

    function buildFallbackEditSnapshot(line) {
        return {
            id: line.id,
            name: line.name || '',
            options: [],
            duration: line.duration,
            durationMinutes: Number(line.durationMinutes) || 0,
            price: line.price,
            priceFormatted: line.priceFormatted,
            summaryPriceLabel: '',
            summaryDurationLabel: '',
        };
    }

    function setModalFooterMode(mode) {
        var isEdit = mode === 'edit';
        if (els.modalFooterAdd) {
            els.modalFooterAdd.classList.toggle('d-none', isEdit);
        }
        if (els.modalFooterEdit) {
            els.modalFooterEdit.classList.toggle('d-none', !isEdit);
        }
        if (els.modalRemoveLine) {
            els.modalRemoveLine.classList.toggle('d-none', !isEdit);
        }
    }

    function populateModalFromService(service, preselectOptionId, preselectExtraIds, preselectAddonIds) {
        if (!els.modalTitle || !els.modalMeta) {
            return;
        }
        clearModalServiceOptions();
        els.modalTitle.textContent = serviceNameWithCategory(service, service.name);
        preselectExtraIds = Array.isArray(preselectExtraIds) ? preselectExtraIds : [];
        preselectAddonIds = Array.isArray(preselectAddonIds) ? preselectAddonIds : [];

        var opts = getNormalizedServiceOptions(service);
        if (opts.length) {
            service.options = opts;
        }
        var extras = getNormalizedServiceExtras(service);
        if (extras.length) {
            service.extras = extras;
        }

        if (opts.length > 0) {
            var sum = modalSummaryFromOptions(service);
            var dur = service.summaryDurationLabel || sum.duration;
            var price = service.summaryPriceLabel || sum.price;
            els.modalMeta.textContent = joinPriceAndDuration(price, dur);
            if (els.modalOptionsWrap) {
                els.modalOptionsWrap.classList.remove('d-none');
            }
            var choiceOpts = getChoiceOptions(service);
            var addonOpts = getAddonOptions(service);
            if (els.modalOptions) {
                choiceOpts.forEach(function (opt) {
                    var radWrap = document.createElement('div');
                    radWrap.className = 'booking-modal-option__radio';
                    var input = document.createElement('input');
                    input.type = 'radio';
                    input.name = 'booking-service-option';
                    input.value = String(opt.id);
                    input.setAttribute('aria-label', opt.name);
                    if (preselectOptionId != null && String(preselectOptionId) === String(opt.id)) {
                        input.checked = true;
                    } else if (preselectOptionId == null && choiceOpts.length === 1 && addonOpts.length) {
                        // Só há uma base (o próprio serviço): fica escolhida e as adicionais ficam logo disponíveis
                        input.checked = true;
                    }
                    input.addEventListener('change', function () {
                        syncPendingOptionFromDom();
                        clearModalOptionsError();
                        updateModalMetaFromSelection(service);
                    });
                    radWrap.appendChild(input);
                    els.modalOptions.appendChild(
                        assembleModalOption(
                            opt,
                            catalogPriceLabel(opt),
                            opt.duration,
                            radWrap
                        )
                    );
                });
            }
            if (els.modalAddons && addonOpts.length) {
                els.modalAddons.classList.remove('d-none');
                // Ao editar uma linha, o cliente já respondeu a cada adicional: Sim às que tem, Não às outras
                var addonsAnswered = Array.isArray(preselectAddonIds) && state.pending && state.pending.mode === 'edit';
                addonOpts.forEach(function (addon) {
                    // Resposta obrigatória: nenhuma das duas vem marcada ao adicionar
                    var isPreselected = (preselectAddonIds || []).some(function (id) {
                        return String(id) === String(addon.id);
                    });
                    var choice = document.createElement('div');
                    choice.className = 'booking-modal-addon-choice';
                    choice.setAttribute('role', 'radiogroup');
                    choice.setAttribute('aria-label', addon.name);
                    var label = assembleModalOption(
                        addon,
                        catalogPriceLabel(addon, { plus: true }),
                        addon.duration ? '+' + addon.duration : '',
                        choice,
                        'booking-modal-option--addon'
                    );
                    label.setAttribute('data-addon-id', String(addon.id));
                    [
                        { value: '1', text: t('addon_answer_yes') },
                        { value: '0', text: t('addon_answer_no') },
                    ].forEach(function (opt) {
                        var optLabel = document.createElement('label');
                        optLabel.className = 'booking-modal-addon-choice__item';
                        var radio = document.createElement('input');
                        radio.type = 'radio';
                        radio.className = 'booking-modal-addon-choice__input';
                        radio.name = 'booking-service-addon-' + String(addon.id);
                        radio.value = opt.value;
                        radio.setAttribute('data-addon-id', String(addon.id));
                        if (isPreselected && opt.value === '1') {
                            radio.checked = true;
                        } else if (!isPreselected && addonsAnswered && opt.value === '0') {
                            radio.checked = true;
                        }
                        radio.addEventListener('change', function () {
                            label.classList.remove('booking-modal-option--missing');
                            if (!getUnansweredAddonRows().length) {
                                clearModalOptionsError();
                            }
                            updateModalMetaFromSelection(service);
                        });
                        var span = document.createElement('span');
                        span.textContent = opt.text;
                        optLabel.appendChild(radio);
                        optLabel.appendChild(span);
                        choice.appendChild(optLabel);
                    });
                    els.modalAddons.appendChild(label);
                });
            }
            syncPendingOptionFromDom();
        } else {
            els.modalMeta.textContent = joinPriceAndDuration(
                catalogPriceLabel(service),
                service.duration
            );
            renderModalSingleOption(service);
        }

        if (extras.length > 0 && els.modalExtrasWrap && els.modalExtras) {
            els.modalExtrasWrap.classList.remove('d-none');
            groupExtrasByCategory(extras).forEach(function (group) {
                var block = document.createElement('div');
                block.className = 'booking-modal-extras-group';
                var title = document.createElement('p');
                title.className = 'small fw-semibold text-dark mb-2';
                title.textContent = group.name || t('extra_fallback');
                var list = document.createElement('div');
                list.className = 'booking-modal-options';
                list.setAttribute('role', 'group');
                if (group.name) {
                    list.setAttribute('aria-label', group.name);
                }
                group.extras.forEach(function (ex) {
                    var checkWrap = document.createElement('div');
                    checkWrap.className = 'booking-modal-option__radio';
                    var input = document.createElement('input');
                    input.type = 'checkbox';
                    input.name = 'booking-service-extra';
                    input.value = String(ex.id);
                    input.setAttribute('aria-label', ex.name);
                    if (
                        preselectExtraIds.some(function (id) {
                            return String(id) === String(ex.id);
                        })
                    ) {
                        input.checked = true;
                    }
                    input.addEventListener('change', function () {
                        syncPendingExtrasFromDom();
                        updateModalMetaFromSelection(service);
                    });
                    checkWrap.appendChild(input);
                    list.appendChild(
                        assembleModalOption(
                            ex,
                            catalogPriceLabel(ex),
                            ex.duration,
                            checkWrap
                        )
                    );
                });
                block.appendChild(title);
                block.appendChild(list);
                els.modalExtras.appendChild(block);
            });
            syncPendingExtrasFromDom();
        }

        if (state.pending) {
            state.pending.hasOptionsBlock = opts.length > 0;
            state.pending.hasExtrasBlock = extras.length > 0;
            state.pending.steps = isSteppedModalTheme() && opts.length > 0 && extras.length > 0 ? 2 : 1;
            state.pending.step = 1;
        }
        updateModalMetaFromSelection(service);
        applyModalStep();
        setModalConfirmEnabled(true);
    }

    /** Catálogo vivo da página de serviços (mesmo payload do “adicionar”). */
    function findLiveCatalogService(serviceId) {
        if (serviceId == null || serviceId === '') {
            return null;
        }
        var want = String(serviceId);
        var buttons = document.querySelectorAll('[data-service]');
        for (var i = 0; i < buttons.length; i++) {
            var payload = parseServicePayload(buttons[i].getAttribute('data-service'));
            if (payload && payload.id != null && String(payload.id) === want) {
                return payload;
            }
        }
        var el = document.getElementById('booking-services-options-catalog');
        if (!el || !el.textContent) {
            return null;
        }
        try {
            var catalog = JSON.parse(el.textContent);
            var entry = catalog[want] != null ? catalog[want] : catalog[serviceId];
            return entry || null;
        } catch (e) {
            return null;
        }
    }

    function mergeServiceSnapshotFromOptionsCatalog(svc, line) {
        if (!line || line.id == null) {
            return svc;
        }
        var entry = findLiveCatalogService(line.id);
        if (!entry) {
            return svc;
        }
        var merged = Object.assign({}, svc, {
            name: entry.name || svc.name,
            summaryPriceLabel: entry.summaryPriceLabel != null ? entry.summaryPriceLabel : svc.summaryPriceLabel,
            summaryDurationLabel:
                entry.summaryDurationLabel != null ? entry.summaryDurationLabel : svc.summaryDurationLabel,
            duration: entry.duration != null ? entry.duration : svc.duration,
            durationMinutes:
                entry.durationMinutes != null ? entry.durationMinutes : svc.durationMinutes,
            price: entry.price != null ? entry.price : svc.price,
            priceFormatted: entry.priceFormatted != null ? entry.priceFormatted : svc.priceFormatted,
            catalogMinPrice: entry.catalogMinPrice != null ? entry.catalogMinPrice : svc.catalogMinPrice,
        });
        copyServiceCopyFields(entry, merged);
        if (entry.price_token) {
            merged.price_token = String(entry.price_token);
        }
        var liveOptions = getNormalizedServiceOptions(entry);
        if (liveOptions.length) {
            merged.options = liveOptions;
        }
        var liveExtras = getNormalizedServiceExtras(entry);
        if (liveExtras.length) {
            merged.extras = liveExtras;
        }
        var catalogFees = feesFromServiceSnapshot(entry);
        if (catalogFees.length) {
            merged.fees = catalogFees;
        }
        return merged;
    }

    function openModal(service) {
        if (!els.modalTitle || !els.modalMeta) {
            return;
        }
        state.pending = {
            mode: 'add',
            lineId: null,
            service: service,
            selectedOption: null,
            selectedExtras: [],
        };
        setModalFooterMode('add');
        populateModalFromService(service, null);
        var m = getModalInstance();
        if (m) {
            m.show();
        }
    }

    function openEditModal(line) {
        if (!els.modalTitle || !els.modalMeta) {
            return;
        }
        var live = findLiveCatalogService(line.id);
        var raw = live || line.editSnapshot || buildFallbackEditSnapshot(line);
        var svc;
        try {
            svc = JSON.parse(JSON.stringify(raw));
        } catch (e) {
            svc = raw;
        }
        if (!live) {
            svc = mergeServiceSnapshotFromOptionsCatalog(svc, line);
        }
        svc.options = getNormalizedServiceOptions(svc);
        svc.extras = getNormalizedServiceExtras(svc);
        state.pending = {
            mode: 'edit',
            lineId: line.lineId,
            service: svc,
            selectedOption: null,
            selectedExtras: [],
        };
        setModalFooterMode('edit');
        var pre = line.service_option_id != null ? line.service_option_id : null;
        var preExtras = (line.extras || []).map(function (ex) {
            return ex.id;
        });
        var preAddons = (line.addons || []).map(function (a) {
            return a.id;
        });
        populateModalFromService(svc, pre, preExtras, preAddons);
        syncPendingOptionFromDom();
        clearModalOptionsError();
        var m = getModalInstance();
        if (m) {
            m.show();
        }
    }

    function confirmApplyEdit() {
        if (!state.pending || state.pending.mode !== 'edit' || !state.pending.service) {
            return;
        }
        var svc = state.pending.service;
        var lineId = state.pending.lineId;
        syncPendingOptionFromDom();
        syncPendingExtrasFromDom();
        syncPendingAddonsFromDom();
        var opt = state.pending.selectedOption;
        var selectedExtras = state.pending.selectedExtras || [];
        var selectedAddons = state.pending.selectedAddons || [];
        var editOpts = getNormalizedServiceOptions(svc);
        svc.options = editOpts;
        if (editOpts.length) {
            if (!opt) {
                showModalOptionsError(t('select_option_required'));
                return;
            }
            if (blockOnUnansweredAddons()) {
                return;
            }
            var line = state.items.find(function (l) {
                return l.lineId === lineId;
            });
            if (!line) {
                closeModal();
                return;
            }
            var updated = buildLineFromServiceSelection(svc, opt, selectedExtras, selectedAddons);
            line.name = updated.name;
            line.duration = updated.duration;
            line.durationMinutes = updated.durationMinutes;
            line.price = updated.price;
            line.priceFormatted = updated.priceFormatted;
            line.basePrice = updated.basePrice;
            line.price_token = updated.price_token;
            line.service_option_id = updated.service_option_id;
            line.extras = updated.extras;
            line.addons = updated.addons;
            line.editSnapshot = updated.editSnapshot;
            line.fees = updated.fees;
            persist();
            renderSummary();
            if (bookingRefreshDateTimeSlotsFn) {
                bookingRefreshDateTimeSlotsFn();
            }
            closeModal();
            return;
        }
        var lineNoOpts = state.items.find(function (l) {
            return l.lineId === lineId;
        });
        if (!lineNoOpts) {
            closeModal();
            return;
        }
        var updatedNoOpts = buildLineFromServiceSelection(svc, null, selectedExtras);
        lineNoOpts.name = updatedNoOpts.name;
        lineNoOpts.duration = updatedNoOpts.duration;
        lineNoOpts.durationMinutes = updatedNoOpts.durationMinutes;
        lineNoOpts.price = updatedNoOpts.price;
        lineNoOpts.priceFormatted = updatedNoOpts.priceFormatted;
        lineNoOpts.basePrice = updatedNoOpts.basePrice;
        lineNoOpts.price_token = updatedNoOpts.price_token;
        lineNoOpts.extras = updatedNoOpts.extras;
        lineNoOpts.addons = [];
        lineNoOpts.editSnapshot = updatedNoOpts.editSnapshot;
        lineNoOpts.fees = updatedNoOpts.fees;
        persist();
        renderSummary();
        if (bookingRefreshDateTimeSlotsFn) {
            bookingRefreshDateTimeSlotsFn();
        }
        closeModal();
    }

    function removeFromEditModal() {
        if (!state.pending || state.pending.mode !== 'edit') {
            return;
        }
        var lineId = state.pending.lineId;
        removeLine(lineId);
        closeModal();
    }

    function closeModal() {
        var m = getModalInstance();
        if (m) {
            m.hide();
        }
        state.pending = null;
        clearModalServiceOptions();
    }

    function confirmAdd() {
        if (!state.pending || state.pending.mode !== 'add' || !state.pending.service) {
            return;
        }
        var svc = state.pending.service;
        syncPendingOptionFromDom();
        syncPendingExtrasFromDom();
        syncPendingAddonsFromDom();
        var opt = state.pending.selectedOption;
        var selectedExtras = state.pending.selectedExtras || [];
        var selectedAddons = state.pending.selectedAddons || [];
        if (getNormalizedServiceOptions(svc).length) {
            if (!opt) {
                showModalOptionsError(t('select_option_required'));
                return;
            }
            if (blockOnUnansweredAddons()) {
                return;
            }
        }
        if (isServiceParentInCart(svc.id)) {
            showModalOptionsError(
                t('service_already_in_cart')
            );
            return;
        }
        var line = buildLineFromServiceSelection(svc, opt, selectedExtras, selectedAddons);
        state.items.push(line);
        persist();
        renderSummary();
        closeModal();
        syncServiceListSelection();
    }

    function lastSeenPricesStorageKey() {
        return 'booking_last_seen_prices_v1:' + BOOKING_STORE_SLUG;
    }

    function readLastSeenPrices() {
        try {
            var raw = sessionStorage.getItem(lastSeenPricesStorageKey());
            if (!raw) {
                return {};
            }
            var parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    function writeLastSeenPrices(map) {
        try {
            sessionStorage.setItem(lastSeenPricesStorageKey(), JSON.stringify(map || {}));
        } catch (e) {
            /* ignore */
        }
    }

    function catalogDisplayPrice(payload) {
        if (!payload || typeof payload !== 'object') {
            return null;
        }
        if (payload.hasOptions || (Array.isArray(payload.options) && payload.options.length)) {
            if (payload.catalogMinPrice != null && Number.isFinite(Number(payload.catalogMinPrice))) {
                return Math.round(Number(payload.catalogMinPrice) * 100) / 100;
            }
            var opts = getNormalizedServiceOptions(payload);
            if (!opts.length) {
                return null;
            }
            var min = Infinity;
            opts.forEach(function (opt) {
                var p = Number(opt.price);
                if (Number.isFinite(p) && p > 0 && p < min) {
                    min = p;
                }
            });
            return min === Infinity ? 0 : Math.round(min * 100) / 100;
        }
        var price = Number(payload.price);
        return Number.isFinite(price) ? Math.round(price * 100) / 100 : null;
    }

    function cartKeptPriceForService(serviceId) {
        var line = state.items.find(function (l) {
            return l && l.id != null && String(l.id) === String(serviceId);
        });
        if (!line) {
            return null;
        }
        if (line.basePrice != null && Number.isFinite(Number(line.basePrice))) {
            return Math.round(Number(line.basePrice) * 100) / 100;
        }
        var price = Number(line.price);
        return Number.isFinite(price) ? Math.round(price * 100) / 100 : null;
    }

    function applyCatalogPriceIncreaseNudges() {
        var buttons = document.querySelectorAll('.booking-row--btn[data-service]');
        if (!buttons.length) {
            return;
        }
        var lastSeen = readLastSeenPrices();
        var nextSeen = {};
        buttons.forEach(function (btn) {
            var payload = parseServicePayload(btn.getAttribute('data-service'));
            if (!payload || payload.id == null) {
                return;
            }
            var key = 's:' + String(payload.id);
            var live = catalogDisplayPrice(payload);
            if (live == null) {
                return;
            }
            var previous = lastSeen[key];
            var nudgeEl = btn.querySelector('.booking-row__price-nudge');
            var showNudge =
                previous != null &&
                Number.isFinite(Number(previous)) &&
                live > Math.round(Number(previous) * 100) / 100 + 0.001;
            if (nudgeEl) {
                if (showNudge) {
                    var kept = cartKeptPriceForService(payload.id);
                    var text =
                        kept != null && kept < live - 0.001
                            ? t('price_just_increased_cart_kept', { price: formatMoneyEUR(kept) })
                            : t('price_just_increased');
                    nudgeEl.textContent = text;
                    nudgeEl.classList.remove('d-none');
                    nudgeEl.removeAttribute('hidden');
                } else {
                    nudgeEl.textContent = '';
                    nudgeEl.classList.add('d-none');
                    nudgeEl.setAttribute('hidden', 'hidden');
                }
            }
            nextSeen[key] = live;
        });
        writeLastSeenPrices(nextSeen);
    }

    function bindServiceButtons() {
        var buttons = document.querySelectorAll('.booking-row--btn[data-service]');
        buttons.forEach(function (btn) {
            var includedToggle = btn.querySelector('.booking-row__included-toggle');
            if (includedToggle) {
                function toggleIncluded(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var desc = btn.querySelector('.booking-row__description');
                    if (!desc) {
                        return;
                    }
                    var open = desc.classList.toggle('is-collapsed') === false;
                    includedToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                    var caret = includedToggle.querySelector('.booking-row__included-caret');
                    if (caret) {
                        caret.classList.toggle('bi-caret-down-fill', !open);
                        caret.classList.toggle('bi-caret-up-fill', open);
                    }
                }
                includedToggle.addEventListener('click', toggleIncluded);
                includedToggle.addEventListener('mousedown', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                });
            }
            // Clique na descrição aberta também abre/selecciona o serviço; só o link bloqueia.
            function openFromRow() {
                var payload = parseServicePayload(btn.getAttribute('data-service'));
                if (!payload) {
                    return;
                }
                if (isServiceParentInCart(payload.id)) {
                    var existing = state.items.find(function (l) {
                        return l && l.id != null && String(l.id) === String(payload.id);
                    });
                    if (existing) {
                        openEditModal(existing);
                    }
                    return;
                }
                openModal(payload);
            }
            btn.addEventListener('click', function (e) {
                if (e.target.closest('.booking-row__included-toggle')) {
                    return;
                }
                openFromRow();
            });
            btn.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter' && e.key !== ' ') {
                    return;
                }
                if (e.target.closest('.booking-row__included-toggle')) {
                    return;
                }
                e.preventDefault();
                openFromRow();
            });
        });
        applyCatalogPriceIncreaseNudges();
    }

    function bindModal() {
        if (els.modalConfirm) {
            els.modalConfirm.addEventListener('click', function () {
                if (advanceModalStepIfNeeded()) {
                    return;
                }
                confirmAdd();
            });
        }
        if (els.modalApplyEdit) {
            els.modalApplyEdit.addEventListener('click', function () {
                if (advanceModalStepIfNeeded()) {
                    return;
                }
                confirmApplyEdit();
            });
        }
        if (els.modalBack) {
            els.modalBack.addEventListener('click', function () {
                if (state.pending && state.pending.steps === 2) {
                    state.pending.step = 1;
                    applyModalStep();
                }
            });
        }
        if (els.modalRemoveLine) {
            els.modalRemoveLine.addEventListener('click', removeFromEditModal);
        }
        if (els.modal) {
            els.modal.addEventListener('show.bs.modal', function () {
                document.body.classList.add('booking-modal-open');
                lockSummaryPanelDuringModal();
            });
            els.modal.addEventListener('hidden.bs.modal', function () {
                state.pending = null;
                clearModalServiceOptions();
                setModalFooterMode('add');
                if (els.modalTitle) {
                    els.modalTitle.textContent = '';
                }
                if (els.modalMeta) {
                    els.modalMeta.textContent = '';
                }
                clearModalOptionsError();
                els.modal.classList.remove('booking-modal--stepped', 'booking-modal--step-2');
                if (els.modalStepper) {
                    els.modalStepper.classList.add('d-none');
                }
                if (els.modalBack) {
                    els.modalBack.classList.add('d-none');
                }
                [els.modalConfirm, els.modalApplyEdit].forEach(function (btn) {
                    if (btn && btn.getAttribute('data-label-default')) {
                        btn.textContent = btn.getAttribute('data-label-default');
                    }
                });
                document.body.classList.remove('booking-modal-open');
                /* Garante que o Bootstrap não deixa estilos inline que possam afetar sticky */
                document.body.style.removeProperty('padding-right');
                document.body.style.removeProperty('overflow');
                unlockSummaryPanelAfterModal();
            });
            els.modal.addEventListener('shown.bs.modal', function () {
                if (state.pending && state.pending.mode === 'edit' && els.modalApplyEdit) {
                    els.modalApplyEdit.focus();
                } else if (els.modalConfirm) {
                    els.modalConfirm.focus();
                }
            });
        }
    }

    function getBookingInvoicePayload() {
        if (!isCheckoutPaymentRequired()) {
            return {
                send_invoice_email: false,
                want_invoice_with_nif: false,
                billing_nif: '',
                invoice_email: '',
            };
        }
        var sendEl = document.getElementById('booking-send-invoice-email');
        var wantNifEl = document.getElementById('booking-want-invoice-nif');
        var nifInput = document.getElementById('booking-invoice-nif');
        var suppEmail = document.getElementById('booking-invoice-supplement-email');
        var nifDigits =
            wantNifEl && wantNifEl.checked && nifInput
                ? String(nifInput.value || '').replace(/\D/g, '')
                : '';
        return {
            send_invoice_email: !!(sendEl && sendEl.checked),
            want_invoice_with_nif: !!(wantNifEl && wantNifEl.checked),
            billing_nif: nifDigits,
            invoice_email: suppEmail ? String(suppEmail.value || '').trim() : '',
        };
    }

    function persistBookingCheckoutInvoiceOpts(bookingPublicId) {
        try {
            if (!bookingPublicId) {
                return;
            }
            var inv = getBookingInvoicePayload();
            bookingStorage.setItem(
                BOOKING_CHECKOUT_INVOICE_OPTS_KEY,
                JSON.stringify({
                    booking_public_id: String(bookingPublicId),
                    send_invoice_email: !!inv.send_invoice_email,
                    want_invoice_with_nif: !!inv.want_invoice_with_nif,
                    billing_nif: inv.billing_nif,
                    invoice_email: inv.invoice_email,
                }),
            );
        } catch (e) {
            /* ignore */
        }
    }

    function onBookingInvoiceOptsChanged() {
        persistBookingCheckoutInvoiceOpts(checkoutPaymentState.bookingPublicId);
    }

    function getInvoiceOptsForCompleteRequest(bookingPublicId) {
        var dom = getBookingInvoicePayload();
        var bid = bookingPublicId ? String(bookingPublicId) : '';
        try {
            var raw = bookingStorage.getItem(BOOKING_CHECKOUT_INVOICE_OPTS_KEY);
            if (!raw || !bid) {
                return dom;
            }
            var o = JSON.parse(raw);
            if (!o || String(o.booking_public_id || '') !== bid) {
                return dom;
            }
            var nifDom = dom.billing_nif || '';
            var nifSt = String(o.billing_nif || '').replace(/\D/g, '');
            var want = !!(dom.want_invoice_with_nif || o.want_invoice_with_nif);
            var nif =
                nifDom.length === 9 ? nifDom : nifSt.length === 9 ? nifSt : want ? nifDom || nifSt : '';
            return {
                send_invoice_email: !!(dom.send_invoice_email || o.send_invoice_email),
                want_invoice_with_nif: want,
                billing_nif: nif,
                invoice_email: (dom.invoice_email && String(dom.invoice_email).trim()) ||
                    (typeof o.invoice_email === 'string' ? o.invoice_email.trim() : ''),
            };
        } catch (e) {
            return dom;
        }
    }

    function bindBookingInvoiceEmailLivePreview() {
        var form = document.getElementById('booking-checkout-form');
        var live = document.getElementById('booking-invoice-email-live');
        if (!live || !form || form.getAttribute('data-booking-invoice-email-live-bound') === '1') {
            return;
        }
        function sync() {
            var supp = document.getElementById('booking-invoice-supplement-email');
            var main = document.getElementById('booking-contact-email');
            var v = '';
            if (supp) {
                v = String(supp.value || '').trim();
            }
            if (!v && main) {
                v = String(main.value || '').trim();
            }
            live.textContent = v ? v : '—';
        }
        var supp = document.getElementById('booking-invoice-supplement-email');
        var main = document.getElementById('booking-contact-email');
        if (supp) {
            ['input', 'blur', 'change'].forEach(function (evt) {
                supp.addEventListener(evt, sync);
            });
        }
        if (main) {
            ['input', 'blur', 'change'].forEach(function (evt) {
                main.addEventListener(evt, sync);
            });
        }
        sync();
        form.setAttribute('data-booking-invoice-email-live-bound', '1');
    }

    function bindBookingInvoiceUiToggles() {
        var form = document.getElementById('booking-checkout-form');
        if (!form || form.getAttribute('data-booking-invoice-ui-toggles-bound') === '1') {
            return;
        }
        var send = document.getElementById('booking-send-invoice-email');
        var emailRow = document.getElementById('booking-invoice-email-row');
        function syncSendPhrase() {
            if (!emailRow || !send) {
                return;
            }
            emailRow.classList.toggle('d-none', !send.checked);
        }
        if (send && emailRow) {
            send.addEventListener('change', function () {
                syncSendPhrase();
                onBookingInvoiceOptsChanged();
            });
            syncSendPhrase();
        }
        var want = document.getElementById('booking-want-invoice-nif');
        var nifWrap = document.getElementById('booking-nif-input-wrap');
        function syncNifInput() {
            if (!want || !nifWrap) {
                return;
            }
            nifWrap.classList.toggle('d-none', !want.checked);
        }
        if (want && nifWrap) {
            want.addEventListener('change', function () {
                syncNifInput();
                onBookingInvoiceOptsChanged();
            });
            syncNifInput();
        }
        form.setAttribute('data-booking-invoice-ui-toggles-bound', '1');
    }

    function validateBookingInvoiceOptions() {
        if (!isCheckoutPaymentRequired()) {
            return true;
        }
        var wantNif = document.getElementById('booking-want-invoice-nif');
        var nifInput = document.getElementById('booking-invoice-nif');
        if (wantNif && wantNif.checked && nifInput) {
            var d = String(nifInput.value || '').replace(/\D/g, '');
            if (d.length !== 9) {
                nifInput.setCustomValidity(t('nif_invalid'));
                nifInput.reportValidity();
                return false;
            }
            nifInput.setCustomValidity('');
        }
        var send = document.getElementById('booking-send-invoice-email');
        var supp = document.getElementById('booking-invoice-supplement-email');
        if (send && send.checked && supp) {
            var em = String(supp.value || '').trim();
            if (!em) {
                supp.setCustomValidity(t('invoice_email_required'));
                supp.reportValidity();
                return false;
            }
            if (typeof supp.checkValidity === 'function' && !supp.checkValidity()) {
                supp.reportValidity();
                return false;
            }
            supp.setCustomValidity('');
        }
        return true;
    }

    function initCheckoutStep() {
        var form = document.getElementById('booking-checkout-form');
        if (!form) {
            return;
        }
        bindBookingWalletCheckbox();
        if (isCheckoutPaymentRequired()) {
            bindBookingInvoiceEmailLivePreview();
            bindBookingInvoiceUiToggles();
            ['booking-invoice-nif', 'booking-invoice-supplement-email'].forEach(function (id) {
                var el = document.getElementById(id);
                if (!el) {
                    return;
                }
                ['change', 'input', 'blur'].forEach(function (evt) {
                    el.addEventListener(evt, onBookingInvoiceOptsChanged);
                });
            });
        }
        var nameInput = document.getElementById('booking-contact-name');
        var phoneInput = document.getElementById('booking-contact-phone');
        var phoneE164Input = document.getElementById('booking-contact-phone-e164');
        var emailInput = document.getElementById('booking-contact-email');
        var notesInput = document.getElementById('booking-contact-notes');

        if (isBookingCheckoutProfileMode()) {
            var hName = form.querySelector('input[name="name"]');
            var hEmail = form.querySelector('input[name="email"]');
            var hPhone = form.querySelector('input[name="phone"]');
            function saveProfileContactNotes() {
                saveContactSelection({
                    name: hName ? hName.value.trim() : '',
                    phone: hPhone ? hPhone.value.trim() : '',
                    phoneDisplay: hPhone ? hPhone.value.trim() : '',
                    email: hEmail ? hEmail.value.trim() : '',
                    notes: notesInput ? notesInput.value.trim() : '',
                });
            }
            saveProfileContactNotes();
            ['input', 'blur', 'change'].forEach(function (evt) {
                if (notesInput) {
                    notesInput.addEventListener(evt, function () {
                        saveProfileContactNotes();
                        renderSummary();
                    });
                }
            });
            renderSummary();
            return;
        }

        var existing = getContactSelection();
        var lockedEmail = '';
        if (emailInput && emailInput.readOnly) {
            lockedEmail = String(emailInput.value || '').trim().toLowerCase();
        }
        if (lockedEmail && existing && existing.email) {
            var existingEmail = String(existing.email || '').trim().toLowerCase();
            if (existingEmail && existingEmail !== lockedEmail) {
                existing = null;
                saveContactSelection({
                    name: nameInput ? nameInput.value.trim() : '',
                    phone: phoneE164Input ? phoneE164Input.value.trim() : '',
                    phoneDisplay: phoneInput ? phoneInput.value.trim() : '',
                    email: lockedEmail,
                    notes: notesInput ? notesInput.value.trim() : '',
                });
            }
        }
        if (existing) {
            if (nameInput) nameInput.value = existing.name || '';
            if (phoneInput) phoneInput.value = existing.phoneDisplay || existing.phone || '';
            if (phoneE164Input) phoneE164Input.value = existing.phone || '';
            if (emailInput && !emailInput.readOnly) emailInput.value = existing.email || '';
            if (notesInput) notesInput.value = existing.notes || '';
        }

        function syncContactState() {
            var phoneE164 = phoneE164Input ? phoneE164Input.value : '';
            if (phoneInput && typeof window.intlTelInput === 'function') {
                var iti = window.intlTelInput.getInstance(phoneInput);
                if (iti && phoneInput.value.trim() !== '') {
                    if (typeof iti.isValidNumber === 'function' && iti.isValidNumber()) {
                        phoneE164 = iti.getNumber();
                    } else {
                        phoneE164 = '';
                    }
                } else if (phoneInput && phoneInput.value.trim() === '') {
                    phoneE164 = '';
                }
            }
            if (phoneE164Input) {
                phoneE164Input.value = phoneE164;
            }
            saveContactSelection({
                name: nameInput ? nameInput.value.trim() : '',
                phone: phoneE164,
                phoneDisplay: phoneInput ? phoneInput.value.trim() : '',
                email: emailInput ? emailInput.value.trim() : '',
                notes: notesInput ? notesInput.value.trim() : '',
            });
            renderSummary();
        }

        ['input', 'blur', 'change'].forEach(function (evt) {
            if (nameInput) nameInput.addEventListener(evt, syncContactState);
            if (emailInput) emailInput.addEventListener(evt, syncContactState);
            if (notesInput) notesInput.addEventListener(evt, syncContactState);
        });

        if (!phoneInput || typeof window.intlTelInput !== 'function') {
            syncContactState();
            return;
        }

        /** Mesma configuração que a agenda (PT + strictMode + limite de dígitos ao escrever). */
        var intlPtBase = 'https://cdn.jsdelivr.net/npm/intl-tel-input@23.8.1/build/js/i18n/pt';
        var loadPt = Promise.all([
            import(intlPtBase + '/countries.js'),
            import(intlPtBase + '/interface.js'),
        ])
            .then(function (mods) {
                return Object.assign({}, mods[0].default, mods[1].default);
            })
            .catch(function (err) {
                console.warn('intl-tel-input (booking): locale PT não carregado', err);
                return {};
            });

        loadPt.then(function (ptI18n) {
            var phoneIti = window.intlTelInput(phoneInput, {
                initialCountry: 'pt',
                countryOrder: ['pt', 'br', 'es', 'fr', 'gb', 'de'],
                separateDialCode: true,
                strictMode: true,
                validationNumberType: 'MOBILE',
                utilsScript: 'https://cdn.jsdelivr.net/npm/intl-tel-input@23.8.1/build/js/utils.js',
                i18n: Object.assign({}, ptI18n, {
                    searchPlaceholder: t('intl_search_placeholder'),
                    zeroSearchResults: t('intl_no_results'),
                }),
            });
            phoneInput.addEventListener('countrychange', syncContactState);
            ['input', 'blur', 'change'].forEach(function (evt) {
                phoneInput.addEventListener(evt, syncContactState);
            });
            if (phoneIti && phoneIti.promise && typeof phoneIti.promise.then === 'function') {
                phoneIti.promise.then(function () {
                    var existingPhone = existing && existing.phone ? String(existing.phone).trim() : '';
                    if (existingPhone && existingPhone.indexOf('+') === 0 && phoneIti.setNumber) {
                        phoneIti.setNumber(existingPhone);
                    }
                    syncContactState();
                });
            } else {
                syncContactState();
            }
        });
    }

    var bookingSessionKeepAliveTimerId = null;
    var BOOKING_SESSION_RELOAD_FLAG = 'booking_session_reload_v1:' + BOOKING_STORE_SLUG;

    function getCsrfToken() {
        var m = document.querySelector('meta[name="csrf-token"]');
        return m ? m.getAttribute('content') || '' : '';
    }

    function setCsrfToken(token) {
        if (!token) {
            return;
        }
        var m = document.querySelector('meta[name="csrf-token"]');
        if (m) {
            m.setAttribute('content', token);
        }
    }

    function getBookingSessionPingUrl() {
        var body = document.body;
        return body ? body.getAttribute('data-booking-session-ping-url') || '' : '';
    }

    function getBookingSessionKeepAliveMinutes() {
        var body = document.body;
        if (!body) {
            return 10;
        }
        var n = parseInt(body.getAttribute('data-booking-session-keepalive-minutes') || '10', 10);
        return isNaN(n) || n < 5 ? 10 : n;
    }

    /** Pedido leve que renova a sessão Laravel e devolve o CSRF atual. */
    function refreshBookingCsrfToken() {
        var pingUrl = getBookingSessionPingUrl();
        if (!pingUrl) {
            return Promise.resolve(false);
        }
        return fetch(pingUrl, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })
            .then(function (r) {
                return r
                    .json()
                    .catch(function () {
                        return {};
                    })
                    .then(function (data) {
                        if (!r.ok || !data || !data.csrf_token) {
                            return false;
                        }
                        setCsrfToken(data.csrf_token);
                        return true;
                    });
            })
            .catch(function () {
                return false;
            });
    }

    function tryBookingAutoReloadOnSessionExpired() {
        try {
            if (sessionStorage.getItem(BOOKING_SESSION_RELOAD_FLAG) === '1') {
                return false;
            }
            sessionStorage.setItem(BOOKING_SESSION_RELOAD_FLAG, '1');
        } catch (e) {
            return false;
        }
        window.location.reload();
        return true;
    }

    function clearBookingSessionReloadFlag() {
        try {
            sessionStorage.removeItem(BOOKING_SESSION_RELOAD_FLAG);
        } catch (e) {
            /* ignore */
        }
    }

    function startBookingSessionKeepAlive() {
        if (bookingSessionKeepAliveTimerId || !getBookingSessionPingUrl()) {
            return;
        }
        var intervalMs = getBookingSessionKeepAliveMinutes() * 60 * 1000;

        function tick() {
            if (document.visibilityState === 'hidden') {
                return;
            }
            refreshBookingCsrfToken();
        }

        tick();
        bookingSessionKeepAliveTimerId = setInterval(tick, intervalMs);
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') {
                tick();
            }
        });
    }

    function isBookingCsrfError(status, message) {
        if (typeof window.HttpFriendlyErrors !== 'undefined' && window.HttpFriendlyErrors.isCsrfMismatch) {
            return window.HttpFriendlyErrors.isCsrfMismatch(status, message);
        }
        return (
            status === 419 ||
            (message && /csrf|token mismatch|page expired|sua sessão expirou/i.test(String(message)))
        );
    }

    function resolveFetchErrorMessage(response, data, fallback) {
        if (typeof window.HttpFriendlyErrors !== 'undefined' && window.HttpFriendlyErrors.resolveError) {
            return window.HttpFriendlyErrors.resolveError(response.status, data, fallback);
        }
        var msg = data && data.message ? data.message : fallback || t('request_failed');
        if (data && data.errors) {
            var firstKey = Object.keys(data.errors)[0];
            if (firstKey && Array.isArray(data.errors[firstKey]) && data.errors[firstKey][0]) {
                msg = data.errors[firstKey][0];
            }
        }
        if (response.status === 419 || (msg && /csrf|token mismatch|page expired/i.test(msg))) {
            return t('session_expired');
        }
        return msg;
    }

    function resolveSlotHoldExtendError(err, fallback) {
        var status = err && typeof err.status === 'number' ? err.status : 0;
        var raw = err && err.message ? String(err.message) : '';
        if (typeof window.HttpFriendlyErrors !== 'undefined' && window.HttpFriendlyErrors.slotHoldExtendError) {
            return window.HttpFriendlyErrors.slotHoldExtendError(status, raw, fallback);
        }
        if (status === 419 || /csrf|token mismatch|page expired|sua sessão expirou/i.test(raw)) {
            return t('slot_extend_session_error');
        }
        return raw || fallback || t('slot_extend_failed');
    }

    /** intl-tel-input — mesma configuração que CRM / agenda (PT, strictMode, countryOrder). */
    function loadBookingIntlPtI18n() {
        var intlPtBase = 'https://cdn.jsdelivr.net/npm/intl-tel-input@23.8.1/build/js/i18n/pt';
        return Promise.all([
            import(intlPtBase + '/countries.js'),
            import(intlPtBase + '/interface.js'),
        ])
            .then(function (mods) {
                return Object.assign({}, mods[0].default, mods[1].default);
            })
            .catch(function (err) {
                console.warn('intl-tel-input (booking): locale PT não carregado', err);
                return {};
            });
    }

    function initBookingIntlTelInput(phoneInput) {
        if (!phoneInput || typeof window.intlTelInput !== 'function') {
            return Promise.resolve(null);
        }
        var existing = window.intlTelInput.getInstance(phoneInput);
        if (existing) {
            return Promise.resolve(existing);
        }
        return loadBookingIntlPtI18n().then(function (ptI18n) {
            return window.intlTelInput(phoneInput, {
                initialCountry: 'pt',
                countryOrder: ['pt', 'br', 'es', 'fr', 'gb', 'de'],
                separateDialCode: true,
                strictMode: true,
                validationNumberType: 'MOBILE',
                utilsScript: 'https://cdn.jsdelivr.net/npm/intl-tel-input@23.8.1/build/js/utils.js',
                i18n: Object.assign({}, ptI18n, {
                    searchPlaceholder: t('intl_search_placeholder'),
                    zeroSearchResults: t('intl_no_results'),
                }),
            });
        });
    }

    /** BR: DDD + 8 dígitos (6–9) → inserir 9 após o DDD (ex.: +553597222330 → +5535997222330). */
    function normalizeBrazilLegacyMobileE164(e164) {
        if (!e164 || e164.indexOf('+55') !== 0) {
            return e164;
        }
        var digits = e164.replace(/\D/g, '');
        if (digits.length !== 12) {
            return e164;
        }
        var subscriber = digits.slice(4);
        if (subscriber.length !== 8 || !/^[6789]/.test(subscriber)) {
            return e164;
        }
        return '+55' + digits.slice(2, 4) + '9' + subscriber;
    }

    function isBookingIntlMobileValid(e164) {
        var utils = window.intlTelInputUtils;
        if (!e164 || !utils || typeof utils.isValidNumber !== 'function') {
            return true;
        }
        var mobileType = utils.numberType && utils.numberType.MOBILE !== undefined
            ? utils.numberType.MOBILE
            : undefined;
        return utils.isValidNumber(e164, mobileType);
    }

    function getBookingIntlE164(phoneInput) {
        if (!phoneInput || typeof window.intlTelInput !== 'function') {
            return '';
        }
        var iti = window.intlTelInput.getInstance(phoneInput);
        if (!iti || phoneInput.value.trim() === '') {
            return '';
        }
        var raw = typeof iti.getNumber === 'function' ? iti.getNumber() || '' : '';
        var candidate = normalizeBrazilLegacyMobileE164(raw);
        if (!candidate) {
            return '';
        }
        if (!isBookingIntlMobileValid(candidate)) {
            if (typeof iti.isValidNumber === 'function' && !iti.isValidNumber()) {
                return '';
            }
            if (window.intlTelInputUtils) {
                return '';
            }
        }
        return candidate;
    }

    function setCheckoutNextBtnLoading(isLoading, label) {
        if (!els.nextBtn) {
            return;
        }
        if (isLoading) {
            els.nextBtn.disabled = true;
            els.nextBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>';
            els.nextBtn.setAttribute('aria-label', label || t('processing'));
            return;
        }
        els.nextBtn.disabled = false;
        els.nextBtn.removeAttribute('aria-label');
        if (label) {
            els.nextBtn.textContent = label;
        }
    }

    /** Rótulo do botão quando se sai de loading (evita ficar preso em spinner). */
    function checkoutDefaultNextLabel() {
        if (!isCheckoutPaymentRequired()) {
            return t('book');
        }
        return t('confirm');
    }

    function setCheckoutNextBtnColor(isFinalPayment) {
        if (!els.nextBtn) {
            return;
        }
        els.nextBtn.classList.remove('btn-dark', 'btn-success');
        els.nextBtn.classList.add(isFinalPayment ? 'btn-success' : 'btn-dark');
    }

    function setCheckoutError(message) {
        var el = document.getElementById('booking-checkout-error');
        if (!el) {
            return;
        }
        el.textContent = message || '';
        el.classList.toggle('d-none', !message);
    }

    function hideCheckoutError() {
        setCheckoutError('');
    }

    function setDateTimeSlotsNotice(kind, message) {
        var el = document.getElementById('booking-slots-status');
        if (!el) {
            return;
        }
        el.textContent = message || '';
        var extra = kind === 'error' ? ' text-danger' : ' text-muted';
        el.className = 'booking-slots__status small mb-3' + (message ? extra : '');
        if (message && kind === 'error' && message.indexOf(t('slot_taken_by_other')) !== -1) {
            appendSlotTakenHelp(el);
        }
    }

    /** Ícone «i» junto ao aviso de horário ocupado: mostra/esconde a explicação por baixo. */
    function appendSlotTakenHelp(el) {
        var helpId = 'booking-slots-status-help';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-link btn-sm p-0 ms-1 lh-1 align-baseline text-reset booking-slots__status-info';
        btn.setAttribute('aria-expanded', 'false');
        btn.setAttribute('aria-controls', helpId);
        btn.setAttribute('aria-label', t('slot_taken_help_aria'));
        btn.setAttribute('title', t('slot_taken_help_aria'));
        btn.innerHTML = '<i class="bi bi-info-circle" aria-hidden="true"></i>';

        var help = document.createElement('p');
        help.id = helpId;
        help.className = 'booking-slots__status-help small text-muted mt-1 mb-0 d-none';
        help.textContent = t('slot_taken_help');

        btn.addEventListener('click', function () {
            var open = help.classList.contains('d-none');
            help.classList.toggle('d-none', !open);
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });

        el.appendChild(btn);
        el.appendChild(help);
    }

    /**
     * Erro 422 com `errors.time` (horário ocupado entretanto, p. ex. na agenda da loja) → mensagem; senão ''.
     * A reserva expirada tem fluxo próprio (modal), por isso fica de fora.
     */
    function slotTakenMessageFromErrorData(data) {
        if (!data || !data.errors || !Array.isArray(data.errors.time) || !data.errors.time.length) {
            return '';
        }
        var msg = data.errors.time.join(' ');
        if (msg === t('slot_hold_expired_checkout')) {
            return '';
        }
        return msg;
    }

    /**
     * O horário escolhido deixou de estar disponível: limpa a reserva e volta ao passo Data/Hora com o aviso.
     */
    function returnToDateTimeAfterSlotTaken(msg) {
        var savedDate = slotHoldState.date || '';
        slotHoldShowZeroDuringExpiredModal = false;
        clearSlotHoldState();
        stopSlotHoldTimer();
        renderSlotHoldBanner();
        if (els.slotHoldExpiredModal && window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(els.slotHoldExpiredModal).hide();
        }
        setCheckoutError('');
        saveDateTimeSelection({ date: savedDate, time: '' });
        if (bookingRefreshDateTimeSlotsFn) {
            setDateTimeSlotsNotice('error', msg);
            pendingDateTimeSlotsErrorNotice = msg;
            if (syncBookingDateTimeSlotFromStorage) {
                syncBookingDateTimeSlotFromStorage();
            }
            renderSummary();
            bookingRefreshDateTimeSlotsFn();
            return;
        }
        var datetimeUrl = document.body.getAttribute('data-booking-datetime-url') || '';
        if (!datetimeUrl) {
            setCheckoutError(msg);
            return;
        }
        try {
            bookingStorage.setItem(SLOTS_NOTICE_STORAGE_KEY, msg);
        } catch (e) {
            /* ignore */
        }
        window.location.href = datetimeUrl;
    }

    /**
     * Imediatamente antes de cobrar: prolonga a reserva (tempo completo para o MB WAY) e confirma que o horário
     * não foi ocupado entretanto. Resolve true para avançar; false se o horário já não está disponível.
     * Outras falhas (rede, etc.) não impedem o pagamento: o servidor cria a marcação na mesma e avisa a receção.
     */
    function recheckSlotHoldBeforeCharge() {
        var urls = getSlotHoldUrls();
        var holdId = slotHoldState.holdPublicId;
        if (!urls || !urls.extendUrl || !holdId) {
            return Promise.resolve(true);
        }
        return postJsonWithCsrf(urls.extendUrl, {
            hold_public_id: holdId,
            hold_session_token: ensureSlotHoldSessionToken(),
            for_payment: true,
        }).then(function (res) {
            if (res && res.expires_at) {
                slotHoldState.expiresAt = res.expires_at;
                persistSlotHoldState();
                startSlotHoldTimer();
            }
            return true;
        }, function (err) {
            var msg = slotTakenMessageFromErrorData(err && err.data);
            if (msg) {
                returnToDateTimeAfterSlotTaken(msg);
                return false;
            }
            return true;
        });
    }

    function isCheckoutPaymentRequired() {
        var app = document.querySelector('.booking-app[data-booking-payment-required]');
        if (app && app.getAttribute('data-booking-payment-required') === '0') {
            return false;
        }
        var req = checkoutPaymentState.serverRequirement;
        if (req && req.level === 'none') {
            return false;
        }
        return true;
    }

    /** Motivo do pré-pagamento (ou da dispensa) devolvido pelo servidor: fica no modal de ajuda («No seu caso»). */
    function syncDepositRequirementMessage() {
        var box = document.getElementById('booking-deposit-help-case');
        var textEl = document.getElementById('booking-deposit-help-case-text');
        if (!box || !textEl) {
            return;
        }
        var req = checkoutPaymentState.serverRequirement;
        var msg = req && req.message ? String(req.message) : (box.getAttribute('data-default-text') || '');
        textEl.textContent = msg;
        box.classList.toggle('d-none', msg === '');
    }

    /** O servidor dispensou esta cliente do pré-pagamento: o checkout confirma sem pagamento. */
    /**
     * Nota junto ao botão (e no conteúdo, em mobile): «Hoje não paga nada» ou «Hoje paga X €»,
     * para não se confundir com o total da marcação que aparece por cima do botão.
     */
    function syncBookingPayTodayNote(deposit, remaining) {
        var notes = document.querySelectorAll('[data-booking-pay-note]');
        if (!notes.length) {
            return;
        }
        var free = !isCheckoutPaymentRequired();
        var title;
        var body;
        if (free) {
            title = t('pay_at_store_title');
            body = t('pay_at_store_body');
        } else {
            title = t('pay_today_title', { amount: formatMoneyEUR(deposit) });
            body = !isFullPaymentRequired() && remaining > 0.004
                ? t('pay_today_deposit_body', { remaining: formatMoneyEUR(remaining) })
                : t('pay_today_full_body');
        }
        notes.forEach(function (note) {
            var titleEl = note.querySelector('[data-booking-pay-note-title]');
            var bodyEl = note.querySelector('[data-booking-pay-note-body]');
            var iconEl = note.querySelector('[data-booking-pay-note-icon]');
            if (titleEl) {
                titleEl.textContent = title;
            }
            if (bodyEl) {
                bodyEl.textContent = body;
            }
            if (iconEl) {
                iconEl.classList.toggle('bi-check-circle', free);
                iconEl.classList.toggle('bi-credit-card', !free);
            }
            note.classList.remove('booking-summary-pay-note--pending');
        });
    }

    function applyNoPaymentRequirement(requirement) {
        checkoutPaymentState.serverRequirement = requirement || { level: 'none', amount: 0, message: null };
        if (checkoutPaymentState.serverRequirement.level !== 'none') {
            checkoutPaymentState.serverRequirement.level = 'none';
        }
        var panel = document.getElementById('booking-payment-panel');
        if (panel) {
            panel.classList.add('d-none');
        }
        syncDepositRequirementMessage();
        syncBookingPayTodayNote(0, 0);
        if (els.nextBtn && document.body.classList.contains('booking-page--step3')) {
            setCheckoutNextBtnColor(true);
            setCheckoutNextBtnLoading(false, t('book'));
        }
    }

    /** Volta a perguntar ao servidor o que esta cliente paga (ex.: mudou o contacto). */
    function resetServerDepositRequirement() {
        checkoutPaymentState.serverRequirement = null;
        syncDepositRequirementMessage();
    }

    function getBookingConfirmWithoutPaymentUrl() {
        var app = document.querySelector('.booking-app[data-booking-confirm-without-payment-url]');
        if (!app) {
            return '';
        }
        return app.getAttribute('data-booking-confirm-without-payment-url') || '';
    }

    function getBookingPaymentUrls() {
        var app = document.querySelector('.booking-app[data-booking-payment-intent-url]');
        if (!app) {
            return null;
        }
        return {
            intentUrl: app.getAttribute('data-booking-payment-intent-url') || '',
            completeUrl: app.getAttribute('data-booking-payment-complete-url') || '',
        };
    }

    function getSlotHoldUrls() {
        var body = document.body;
        if (!body) {
            return null;
        }
        return {
            acquireUrl: body.getAttribute('data-booking-slot-hold-acquire-url') || '',
            extendUrl: body.getAttribute('data-booking-slot-hold-extend-url') || '',
            releaseUrl: body.getAttribute('data-booking-slot-hold-release-url') || '',
            claimUrl: body.getAttribute('data-booking-slot-hold-claim-url') || '',
        };
    }

    /** Com sessão iniciada: a reserva de horário passa a mostrar o nome da cliente na Agenda da loja. */
    function claimSlotHoldForClient() {
        var body = document.body;
        var urls = getSlotHoldUrls();
        if (!body || !urls || !urls.claimUrl || !slotHoldState.holdPublicId) {
            return;
        }
        if (body.getAttribute('data-booking-authenticated-client') !== '1') {
            return;
        }
        if (new Date(slotHoldState.expiresAt).getTime() <= Date.now()) {
            return;
        }
        postJsonWithCsrf(urls.claimUrl, {
            hold_public_id: slotHoldState.holdPublicId,
            hold_session_token: ensureSlotHoldSessionToken(),
        }).then(function () {}, function () {});
    }

    function bookingFetchJson(url, payload, csrfRetried, fetchOptions) {
        fetchOptions = fetchOptions || {};
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: !!fetchOptions.keepalive,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(payload || {}),
        }).then(function (r) {
            return r
                .json()
                .catch(function () {
                    return {};
                })
                .then(function (data) {
                    if (!r.ok) {
                        var errMsg = resolveFetchErrorMessage(r, data, t('request_failed'));
                        if (isBookingCsrfError(r.status, errMsg) && !csrfRetried) {
                            return refreshBookingCsrfToken().then(function (refreshed) {
                                if (refreshed) {
                                    return bookingFetchJson(url, payload, true, fetchOptions);
                                }
                                if (tryBookingAutoReloadOnSessionExpired()) {
                                    return new Promise(function () {});
                                }
                                var retryErr = new Error(errMsg);
                                retryErr.status = r.status;
                                throw retryErr;
                            });
                        }
                        var apiErr = new Error(errMsg);
                        apiErr.status = r.status;
                        apiErr.data = data || {};
                        if (data && data.retry_after_seconds != null && !isNaN(Number(data.retry_after_seconds))) {
                            apiErr.retry_after_seconds = Number(data.retry_after_seconds);
                        }
                        throw apiErr;
                    }
                    return data || {};
                });
        });
    }

    function postJsonWithCsrf(url, payload, fetchOptions) {
        return bookingFetchJson(url, payload, false, fetchOptions);
    }

    function setStripeInlineError(message) {
        var el = document.getElementById('booking-stripe-error');
        if (!el) {
            return;
        }
        el.textContent = message || '';
        el.classList.toggle('d-none', !message);
    }

    function resetCheckoutPaymentUi() {
        invalidateCheckoutPaymentIntent();
        var panel = document.getElementById('booking-payment-panel');
        if (panel) {
            panel.classList.add('d-none');
        }
        updateCheckoutPaymentPreview();
    }

    function formatHoldRemainingLabel(ms) {
        var total = Math.max(0, Math.ceil(ms / 1000));
        var mm = Math.floor(total / 60);
        var ss = total % 60;
        return mm + ':' + String(ss).padStart(2, '0');
    }

    function getCurrentSelectionForHold() {
        var dt = getDateTimeSelection();
        var tech = getTechnicianSelection();
        if (!dt || !dt.date || !dt.time || !tech || !tech.id || !state.items.length) {
            return null;
        }
        var services = buildServicesForSlotHoldPayload();
        if (!services.length) {
            return null;
        }
        return {
            date: dt.date,
            time: dt.time,
            agent_id: String(tech.id),
            services: services,
            servicesSignature: computeServicesSignature(services),
        };
    }

    function renderSlotHoldBanner() {
        if (!els.summarySlotHold || !els.summarySlotHoldTime) {
            return;
        }
        function renderMobileMetaLine(timerLabel) {
            if (!els.summaryTotalMobileMeta) {
                return;
            }
            var durationLabel = formatDurationPT(getTotalDurationMinutes());
            var priceLabel = formatMoneyEUR(getTotalAmount());
            var html = durationLabel
                + '<span class="booking-summary-total__sep" aria-hidden="true">•</span>'
                + priceLabel;
            if (timerLabel) {
                html += '<span class="booking-summary-total__sep" aria-hidden="true">•</span>' + timerLabel;
            }
            els.summaryTotalMobileMeta.innerHTML = html;
            els.summaryTotalMobileMeta.classList.toggle('d-none', !state.items.length);
        }
        if (slotHoldShowZeroDuringExpiredModal) {
            els.summarySlotHoldTime.textContent = '0:00';
            els.summarySlotHold.classList.remove('is-hidden');
            renderMobileMetaLine('0:00');
            return;
        }
        if (!slotHoldState.expiresAt || !slotHoldState.holdPublicId) {
            els.summarySlotHold.classList.add('is-hidden');
            renderMobileMetaLine('');
            return;
        }
        var remaining = new Date(slotHoldState.expiresAt).getTime() - Date.now();
        if (!Number.isFinite(remaining) || remaining <= 0) {
            els.summarySlotHoldTime.textContent = '0:00';
            els.summarySlotHold.classList.remove('is-hidden');
            renderMobileMetaLine('0:00');
            return;
        }
        var holdLabel = formatHoldRemainingLabel(remaining);
        els.summarySlotHoldTime.textContent = holdLabel;
        els.summarySlotHold.classList.remove('is-hidden');
        renderMobileMetaLine(holdLabel);
    }

    function stopSlotHoldTimer() {
        if (slotHoldTimer.intervalId) {
            clearInterval(slotHoldTimer.intervalId);
            slotHoldTimer.intervalId = null;
        }
    }

    function releaseSlotHold(reason, options) {
        options = options || {};
        var holdId = slotHoldState.holdPublicId;
        var token = ensureSlotHoldSessionToken();
        slotHoldShowZeroDuringExpiredModal = false;
        if (!holdId) {
            return Promise.resolve();
        }
        var urls = getSlotHoldUrls();
        stopSlotHoldTimer();
        if (!urls || !urls.releaseUrl) {
            clearSlotHoldState();
            renderSlotHoldBanner();
            return Promise.resolve();
        }
        return postJsonWithCsrf(
            urls.releaseUrl,
            {
                hold_public_id: holdId,
                hold_session_token: token,
                reason: reason || 'manual',
            },
            { keepalive: !!options.keepalive }
        )
            .then(function () {
                clearSlotHoldState();
                renderSlotHoldBanner();
            })
            .catch(function () {
                renderSlotHoldBanner();
                return null;
            });
    }

    function showSlotHoldExpiredModal() {
        if (slotHoldTimer.expiredModalShown) {
            return;
        }
        if (!els.slotHoldExpiredModal || !window.bootstrap || !window.bootstrap.Modal) {
            return;
        }
        var authModalEl = document.getElementById('booking-auth-modal');
        if (authModalEl && window.bootstrap && window.bootstrap.Modal) {
            var authModal = window.bootstrap.Modal.getInstance(authModalEl);
            if (authModalEl.classList.contains('show') && authModal) {
                authModal.hide();
            }
        }
        slotHoldTimer.expiredModalShown = true;
        if (els.slotHoldFeedback) {
            els.slotHoldFeedback.textContent = '';
            els.slotHoldFeedback.classList.add('d-none');
        }
        var modal = window.bootstrap.Modal.getOrCreateInstance(els.slotHoldExpiredModal, {
            backdrop: 'static',
            keyboard: false,
        });
        modal.show();
    }

    function setSlotHoldModalFeedback(message) {
        if (!els.slotHoldFeedback) {
            return;
        }
        var msg = String(message || '').trim();
        els.slotHoldFeedback.textContent = msg;
        els.slotHoldFeedback.classList.toggle('d-none', msg === '');
    }

    function onSlotHoldExpired() {
        stopSlotHoldTimer();
        slotHoldShowZeroDuringExpiredModal = true;
        if (slotHoldState.expiresAt) {
            slotHoldState.expiresAt = new Date().toISOString();
            persistSlotHoldState();
        }
        renderSlotHoldBanner();
        suppressSlotHoldUiErrors = false;
        showSlotHoldExpiredModal();
        renderSummary();
    }

    function startSlotHoldTimer() {
        stopSlotHoldTimer();
        slotHoldTimer.expiredModalShown = false;
        slotHoldShowZeroDuringExpiredModal = false;
        renderSlotHoldBanner();
        if (!slotHoldState.expiresAt || !slotHoldState.holdPublicId) {
            return;
        }
        slotHoldTimer.intervalId = setInterval(function () {
            renderSlotHoldBanner();
            var remaining = new Date(slotHoldState.expiresAt).getTime() - Date.now();
            if (!Number.isFinite(remaining) || remaining <= 0) {
                onSlotHoldExpired();
            }
        }, 1000);
    }

    function ensureSlotHoldForCurrentSelection() {
        if (slotHoldShowZeroDuringExpiredModal) {
            return Promise.resolve();
        }
        var selected = getCurrentSelectionForHold();
        if (!selected) {
            return releaseSlotHold('selection_cleared');
        }
        var selectionKey =
            String(selected.date) +
            '|' +
            String(selected.time) +
            '|' +
            String(selected.agent_id) +
            '|' +
            String(selected.servicesSignature);

        var sameSelection =
            slotHoldState.holdPublicId &&
            slotHoldState.date === selected.date &&
            slotHoldState.time === selected.time &&
            slotHoldState.agentId === selected.agent_id &&
            slotHoldState.servicesSignature === selected.servicesSignature &&
            new Date(slotHoldState.expiresAt).getTime() > Date.now() + 15000;
        if (sameSelection) {
            renderSlotHoldBanner();
            return Promise.resolve();
        }

        if (slotHoldAcquirePromise) {
            if (slotHoldAcquireKey === selectionKey) {
                return slotHoldAcquirePromise;
            }
            return slotHoldAcquirePromise.finally(function () {
                return ensureSlotHoldForCurrentSelection();
            });
        }

        var urls = getSlotHoldUrls();
        if (!urls || !urls.acquireUrl) {
            return Promise.resolve();
        }
        var token = ensureSlotHoldSessionToken();
        slotHoldAcquireKey = selectionKey;
        slotHoldAcquirePromise = postJsonWithCsrf(urls.acquireUrl, {
            date: selected.date,
            time: selected.time,
            agent_id: selected.agent_id,
            services: selected.services,
            hold_session_token: token,
        }).then(function (res) {
            slotHoldState.holdPublicId = res.hold_public_id || '';
            slotHoldState.expiresAt = res.expires_at || '';
            slotHoldState.date = selected.date;
            slotHoldState.time = selected.time;
            slotHoldState.agentId = selected.agent_id;
            slotHoldState.servicesSignature = selected.servicesSignature;
            persistSlotHoldState();
            startSlotHoldTimer();
            renderSummary();
        }).catch(function (err) {
            releaseSlotHold('acquire_failed');
            var conflictMsg =
                err && err.message
                    ? err.message
                    : t('slot_conflict');
            if (!suppressSlotHoldUiErrors) {
                setDateTimeSlotsNotice('error', conflictMsg);
            }
            saveDateTimeSelection({ date: selected.date, time: '' });
            if (syncBookingDateTimeSlotFromStorage) {
                syncBookingDateTimeSlotFromStorage();
            }
            renderSummary();
            if (bookingRefreshDateTimeSlotsFn) {
                pendingDateTimeSlotsErrorNotice = conflictMsg;
                bookingRefreshDateTimeSlotsFn();
            }
        }).finally(function () {
            slotHoldAcquirePromise = null;
            slotHoldAcquireKey = '';
        });
        return slotHoldAcquirePromise;
    }

    function bindSlotHoldExpiredModal() {
        if (!els.slotHoldExpiredModal || !window.bootstrap || !window.bootstrap.Modal) {
            return;
        }
        var modalOptions = { backdrop: 'static', keyboard: false };
        var modal = window.bootstrap.Modal.getOrCreateInstance(els.slotHoldExpiredModal, modalOptions);

        els.slotHoldExpiredModal.addEventListener('hidden.bs.modal', function () {
            if (!slotHoldShowZeroDuringExpiredModal) {
                return;
            }
            window.requestAnimationFrame(function () {
                window.bootstrap.Modal.getOrCreateInstance(els.slotHoldExpiredModal, modalOptions).show();
            });
        });

        if (els.slotHoldRestartBtn) {
            els.slotHoldRestartBtn.addEventListener('click', function () {
                setSlotHoldModalFeedback('');
                suppressSlotHoldUiErrors = true;
                slotHoldShowZeroDuringExpiredModal = false;
                releaseSlotHold('expired_restart').finally(function () {
                    clearTechnicianSelection();
                    saveDateTimeSelection({ date: '', time: '' });
                    modal.hide();
                    window.location.href = document.body.getAttribute('data-booking-index-url')
                        || ('/booking/' + encodeURIComponent(BOOKING_STORE_SLUG));
                });
            });
        }
        if (els.slotHoldExtendBtn) {
            els.slotHoldExtendBtn.addEventListener('click', function () {
                var urls = getSlotHoldUrls();
                var holdId = slotHoldState.holdPublicId;
                var token = ensureSlotHoldSessionToken();
                if (!urls || !urls.extendUrl || !holdId) {
                    setSlotHoldModalFeedback(t('slot_extend_failed_now'));
                    return;
                }
                setSlotHoldModalFeedback('');
                els.slotHoldExtendBtn.disabled = true;
                postJsonWithCsrf(urls.extendUrl, {
                    hold_public_id: holdId,
                    hold_session_token: token,
                }).then(function (res) {
                    slotHoldShowZeroDuringExpiredModal = false;
                    slotHoldState.expiresAt = res.expires_at || slotHoldState.expiresAt;
                    persistSlotHoldState();
                    startSlotHoldTimer();
                    modal.hide();
                }).catch(function (err) {
                    var msg = resolveSlotHoldExtendError(err, t('slot_extend_failed'));
                    var slotTakenMsg = slotTakenMessageFromErrorData(err && err.data);
                    var slotTakenByOther = slotTakenMsg !== ''
                        || msg.indexOf(t('slot_taken_by_other')) !== -1;
                    if (slotTakenByOther) {
                        modal.hide();
                        returnToDateTimeAfterSlotTaken(slotTakenMsg || msg);
                    } else {
                        setSlotHoldModalFeedback(msg);
                    }
                }).finally(function () {
                    els.slotHoldExtendBtn.disabled = false;
                });
            });
        }
    }

    function mountStripePaymentElement() {
        if (!checkoutPaymentState.clientSecret || !checkoutPaymentState.publishableKey) {
            return;
        }
        if (walletCoversFullDeposit()) {
            return;
        }
        var mount = document.getElementById('booking-stripe-mount');
        if (!mount) {
            return;
        }

        function tryMountOnce() {
            if (typeof window.Stripe !== 'function') {
                return false;
            }
            try {
                mount.innerHTML = '';
                checkoutPaymentState.elements = null;
                if (!checkoutPaymentState.stripe) {
                    checkoutPaymentState.stripe = window.Stripe(checkoutPaymentState.publishableKey, {
                        locale: stripeLocale(),
                    });
                }
                var elements = checkoutPaymentState.stripe.elements({
                    clientSecret: checkoutPaymentState.clientSecret,
                    appearance: { theme: 'stripe' },
                    loader: 'auto',
                    customerSessionClientSecret: checkoutPaymentState.customerSessionClientSecret || undefined,
                });
                checkoutPaymentState.elements = elements;
                var paymentEl = elements.create('payment', {
                    layout: {
                        type: 'accordion',
                        defaultCollapsed: false,
                        radios: true,
                    },
                    // Apple Pay / Google Pay vêm com o tipo `card`; os métodos são só os ligados no CRM.
                    wallets: { applePay: 'never', googlePay: 'never' },
                });
                paymentEl.mount(mount);
                paymentEl.on('ready', function () {
                    setStripeInlineError('');
                });
                return true;
            } catch (e) {
                var errMsg = e && e.message ? e.message : t('stripe_init_error');
                setStripeInlineError(errMsg);
                return true;
            }
        }

        if (tryMountOnce()) {
            return;
        }

        var attempts = 0;
        var iv = setInterval(function () {
            attempts += 1;
            if (tryMountOnce() || attempts >= 80) {
                clearInterval(iv);
                if (typeof window.Stripe !== 'function') {
                    setStripeInlineError(
                        t('stripe_script_unavailable')
                    );
                }
            }
        }, 50);
    }

    function confirmStripePayment() {
        if (!checkoutIntentMatchesWalletPreference()) {
            detachCheckoutPaymentIntent();
            ensureCheckoutPaymentIntent();
            setStripeInlineError(t('preparing_payment_amounts'));
            setCheckoutNextBtnLoading(false, t('payment'));
            return;
        }
        if (!checkoutPaymentState.stripe || !checkoutPaymentState.elements) {
            setStripeInlineError(t('restart_payment'));
            setCheckoutNextBtnLoading(false, checkoutDefaultNextLabel());
            return;
        }
        setCheckoutNextBtnLoading(true, t('confirming_payment'));
        setStripeInlineError('');
        recordBookingTermsAcceptance(checkoutPaymentState.bookingPublicId, true).then(
            function () {
                return recheckSlotHoldBeforeCharge().then(function (slotStillFree) {
                    if (slotStillFree) {
                        confirmStripePaymentAfterTerms();
                    }
                });
            },
            function (err) {
                if (!err || err.message === 'terms' || !isBookingTermsAccepted()) {
                    showBookingTermsRequired();
                    setCheckoutNextBtnLoading(false, t('confirm'));
                    return;
                }
                // Prepara um pagamento novo; a cliente só tem de voltar a confirmar.
                clearCheckoutIntentCacheStorage();
                detachCheckoutPaymentIntent();
                if (wantsWalletApplied()) {
                    ensureCheckoutPaymentIntent();
                } else {
                    prepareStripeCheckoutIntent();
                }
                setStripeInlineError(err.userMessage || t('restart_payment'));
                setCheckoutNextBtnLoading(false, t('confirm'));
            }
        );
    }

    function confirmStripePaymentAfterTerms() {
        var contact = getCheckoutContactPayload() || {};
        var baseUrl = window.location.href.split('#')[0].split('?')[0];
        checkoutPaymentState.stripe
            .confirmPayment({
                elements: checkoutPaymentState.elements,
                confirmParams: {
                    return_url: baseUrl,
                    payment_method_data: {
                        billing_details: {
                            name: contact.name || undefined,
                            email: contact.email || undefined,
                            phone: contact.phone || undefined,
                        },
                    },
                },
                redirect: 'if_required',
            })
            .then(function (result) {
                if (result.error) {
                    setStripeInlineError(result.error.message || t('payment_declined'));
                    setCheckoutNextBtnLoading(false, t('confirm'));
                    return;
                }
                var pi = result.paymentIntent;
                if (pi && pi.status === 'succeeded' && checkoutPaymentState.bookingPublicId) {
                    finalizeBookingAfterPayment(checkoutPaymentState.bookingPublicId, pi.id);
                } else {
                    setCheckoutNextBtnLoading(false, t('confirm'));
                }
            })
            .catch(function () {
                setStripeInlineError(t('payment_confirm_error'));
                setCheckoutNextBtnLoading(false, t('confirm'));
            });
    }

    function finalizeBookingAfterPayment(bookingPublicId, paymentIntentId) {
        recordBookingTermsAcceptance(bookingPublicId, false).then(function () {
            finalizeBookingAfterPaymentNow(bookingPublicId, paymentIntentId);
        });
    }

    function finalizeBookingAfterPaymentNow(bookingPublicId, paymentIntentId) {
        var urls = getBookingPaymentUrls();
        if (!urls || !urls.completeUrl) {
            setCheckoutError(t('booking_unavailable'));
            setCheckoutNextBtnLoading(false, t('confirm'));
            return;
        }
        var ac = new AbortController();
        var tid = setTimeout(function () {
            ac.abort();
        }, 45000);
        fetch(urls.completeUrl, {
            method: 'POST',
            credentials: 'same-origin',
            signal: ac.signal,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(
                (function () {
                    var inv = getInvoiceOptsForCompleteRequest(bookingPublicId);
                    var body = {
                        booking_public_id: bookingPublicId,
                        payment_intent_id: paymentIntentId || null,
                        send_invoice_email: inv.send_invoice_email,
                        want_invoice_with_nif: inv.want_invoice_with_nif,
                        billing_nif: inv.billing_nif || null,
                        invoice_email: inv.invoice_email || null,
                    };
                    if (wantsWalletApplied()) {
                        body.wallet_apply = true;
                        body.wallet_apply_cents = getWalletApplyCentsForCheckout();
                    }
                    return body;
                })(),
            ),
        })
            .then(function (r) {
                return r
                    .json()
                    .catch(function () {
                        return {};
                    })
                    .then(function (data) {
                        return { ok: r.ok, status: r.status, data: data };
                    });
            })
            .then(function (res) {
                if (res.ok && res.data && res.data.redirect) {
                    try {
                        bookingStorage.removeItem(STORAGE_KEY);
                        bookingStorage.removeItem(TECH_STORAGE_KEY);
                        bookingStorage.removeItem(DATETIME_STORAGE_KEY);
                        bookingStorage.removeItem(CONTACT_STORAGE_KEY);
                        bookingStorage.removeItem(STRIPE_CHECKOUT_PUBLIC_ID_KEY);
                        bookingStorage.removeItem(BOOKING_CHECKOUT_INVOICE_OPTS_KEY);
                        bookingStorage.removeItem(SLOT_HOLD_STORAGE_KEY);
                        if (window.location.search.indexOf('payment_intent=') !== -1) {
                            window.history.replaceState({}, '', window.location.pathname);
                        }
                    } catch (e) {
                        /* ignore */
                    }
                    stopSlotHoldTimer();
                    clearSlotHoldState();
                    resetCheckoutPaymentUi();
                    window.location.href = res.data.redirect;
                    return;
                }
                var completeSlotTakenMsg = !res.ok ? slotTakenMessageFromErrorData(res.data) : '';
                if (completeSlotTakenMsg) {
                    setCheckoutNextBtnLoading(false, t('confirm'));
                    returnToDateTimeAfterSlotTaken(completeSlotTakenMsg);
                    return;
                }
                var msg = t('checkout_complete_failed');
                if (res.data && res.data.message) {
                    msg = res.data.message;
                }
                if (res.data && res.data.errors && typeof res.data.errors === 'object') {
                    var lines = [];
                    Object.keys(res.data.errors).forEach(function (k) {
                        var arr = res.data.errors[k];
                        if (Array.isArray(arr)) {
                            arr.forEach(function (t) {
                                lines.push(t);
                            });
                        }
                    });
                    if (lines.length) {
                        msg = lines.join(' ');
                    }
                }
                setCheckoutError(msg);
                setCheckoutNextBtnLoading(false, t('confirm'));
                renderSummary();
            })
            .catch(function () {
                setCheckoutError(t('network_error'));
                setCheckoutNextBtnLoading(false, t('confirm'));
                renderSummary();
            })
            .finally(function () {
                clearTimeout(tid);
            });
    }

    function tryResumeStripeRedirectOnCheckout() {
        if (!isCheckoutPaymentRequired()) {
            return;
        }
        var urls = getBookingPaymentUrls();
        if (!urls || !urls.completeUrl) {
            return;
        }
        var params = new URLSearchParams(window.location.search);
        var pi = params.get('payment_intent');
        var status = params.get('redirect_status');
        var storedId = null;
        try {
            storedId = bookingStorage.getItem(STRIPE_CHECKOUT_PUBLIC_ID_KEY);
        } catch (e) {
            /* ignore */
        }
        if (!pi || status !== 'succeeded' || !storedId) {
            return;
        }
        setCheckoutNextBtnLoading(true, t('preparing_payment'));
        finalizeBookingAfterPayment(storedId, pi);
    }

    function handleConfirmWithoutPaymentResponse(res) {
        var noPaySlotTakenMsg = res && !res.ok ? slotTakenMessageFromErrorData(res.data) : '';
        if (noPaySlotTakenMsg) {
            setCheckoutNextBtnLoading(false, t('book'));
            returnToDateTimeAfterSlotTaken(noPaySlotTakenMsg);
            return;
        }
        if (res.ok && res.data && res.data.redirect) {
            try {
                bookingStorage.removeItem(STORAGE_KEY);
                bookingStorage.removeItem(TECH_STORAGE_KEY);
                bookingStorage.removeItem(DATETIME_STORAGE_KEY);
                bookingStorage.removeItem(CONTACT_STORAGE_KEY);
                bookingStorage.removeItem(STRIPE_CHECKOUT_PUBLIC_ID_KEY);
                bookingStorage.removeItem(BOOKING_CHECKOUT_INVOICE_OPTS_KEY);
                bookingStorage.removeItem(SLOT_HOLD_STORAGE_KEY);
            } catch (e) {
                /* ignore */
            }
            stopSlotHoldTimer();
            clearSlotHoldState();
            resetCheckoutPaymentUi();
            window.location.href = res.data.redirect;
            return;
        }
        var msg = t('checkout_complete_failed');
        if (res.data && res.data.message) {
            msg = res.data.message;
        }
        if (res.data && res.data.errors && typeof res.data.errors === 'object') {
            var lines = [];
            Object.keys(res.data.errors).forEach(function (k) {
                var arr = res.data.errors[k];
                if (Array.isArray(arr)) {
                    arr.forEach(function (t) {
                        lines.push(t);
                    });
                }
            });
            if (lines.length) {
                msg = lines.join(' ');
            }
        }
        setCheckoutError(msg);
        if (res.status === 422 && checkoutPaymentState.serverRequirement) {
            // A regra mudou (ex.: outro contacto): voltar a preparar o pagamento.
            resetServerDepositRequirement();
            resetCheckoutPaymentUi();
            ensureCheckoutPaymentIntent();
        }
        var btnFinal = isCheckoutPaymentRequired() ? t('confirm') : t('book');
        setCheckoutNextBtnLoading(false, btnFinal);
        renderSummary();
    }

    function submitBookingConfirmWithoutPayment(postUrl, payload) {
        if (els.nextBtn) {
            els.nextBtn.disabled = true;
        }
        fetch(postUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(payload),
        })
            .then(function (r) {
                return r
                    .json()
                    .catch(function () {
                        return {};
                    })
                    .then(function (data) {
                        return { ok: r.ok, status: r.status, data: data };
                    });
            })
            .then(function (res) {
                handleConfirmWithoutPaymentResponse(res);
            })
            .catch(function () {
                setCheckoutError(t('network_error'));
                setCheckoutNextBtnLoading(false, t('book'));
                renderSummary();
            });
    }

    function submitBookingCheckout() {
        var urls = getBookingPaymentUrls();
        var noPayUrl = getBookingConfirmWithoutPaymentUrl();
        if (isCheckoutPaymentRequired()) {
            if (!urls || !urls.intentUrl || !urls.completeUrl) {
                setCheckoutError(t('booking_unavailable'));
                setCheckoutNextBtnLoading(false, checkoutDefaultNextLabel());
                return;
            }
        } else if (!noPayUrl) {
            setCheckoutError(t('booking_unavailable'));
            setCheckoutNextBtnLoading(false, checkoutDefaultNextLabel());
            return;
        }
        if (!slotHoldState.holdPublicId || !slotHoldState.expiresAt || new Date(slotHoldState.expiresAt).getTime() <= Date.now()) {
            setCheckoutError(t('slot_hold_expired_checkout'));
            onSlotHoldExpired();
            setCheckoutNextBtnLoading(false, checkoutDefaultNextLabel());
            return;
        }
        hideCheckoutError();
        setStripeInlineError('');

        var built = buildCheckoutSubmissionPayload(true);
        if (!built.valid) {
            setCheckoutError(t('checkout_missing_info'));
            setCheckoutNextBtnLoading(false, checkoutDefaultNextLabel());
            return;
        }
        if (!isClientFullNameValid(built.payload.name)) {
            setCheckoutError(t('name_full_required'));
            setCheckoutNextBtnLoading(false, checkoutDefaultNextLabel());
            return;
        }
        if (!isBookingTermsAccepted()) {
            showBookingTermsRequired();
            setCheckoutNextBtnLoading(false, checkoutDefaultNextLabel());
            return;
        }
        var payload = built.payload;

        if (!isCheckoutPaymentRequired()) {
            setCheckoutNextBtnLoading(true, t('confirming_booking'));
            submitBookingConfirmWithoutPayment(noPayUrl, payload);
            return;
        }

        if (walletCoversFullDeposit()) {
            if (checkoutPaymentState.bookingPublicId) {
                setCheckoutNextBtnLoading(true, t('confirming_booking'));
                finalizeBookingAfterPayment(checkoutPaymentState.bookingPublicId, null);
                return;
            }
        } else if (checkoutPaymentState.clientSecret) {
            if (!checkoutIntentMatchesWalletPreference()) {
                detachCheckoutPaymentIntent();
                ensureCheckoutPaymentIntent();
                setCheckoutNextBtnLoading(false, t('payment'));
                return;
            }
            confirmStripePayment();
            return;
        } else if (!wantsWalletApplied()) {
            prepareStripeCheckoutIntent();
            return;
        } else {
            ensureCheckoutPaymentIntent();
            setCheckoutNextBtnLoading(false, t('payment'));
            return;
        }

        try {
            bookingStorage.removeItem(BOOKING_CHECKOUT_INVOICE_OPTS_KEY);
        } catch (e) {
            /* ignore */
        }

        setCheckoutNextBtnLoading(true, t('confirming_booking'));
        fetch(urls.intentUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(payload),
        })
            .then(function (r) {
                return r
                    .json()
                    .catch(function () {
                        return {};
                    })
                    .then(function (data) {
                        return { ok: r.ok, status: r.status, data: data };
                    });
            })
            .then(function (res) {
                if (res.ok && res.data && res.data.payment_required === false) {
                    applyNoPaymentRequirement(res.data.requirement);
                    var noPayUrlNow = getBookingConfirmWithoutPaymentUrl();
                    if (noPayUrlNow) {
                        setCheckoutNextBtnLoading(true, t('confirming_booking'));
                        submitBookingConfirmWithoutPayment(noPayUrlNow, payload);
                    }
                    return;
                }
                if (res.ok && res.data && res.data.requirement) {
                    checkoutPaymentState.serverRequirement = res.data.requirement;
                }
                var submitSlotTakenMsg = !res.ok ? slotTakenMessageFromErrorData(res.data) : '';
                if (submitSlotTakenMsg) {
                    setCheckoutNextBtnLoading(false, t('payment'));
                    returnToDateTimeAfterSlotTaken(submitSlotTakenMsg);
                    return;
                }
                if (!res.ok || !res.data || (!res.data.client_secret && !res.data.wallet_only)) {
                    var msg = t('payment_start_failed');
                    if (res.data && res.data.message) {
                        msg = res.data.message;
                    }
                    if (res.data && res.data.errors && typeof res.data.errors === 'object') {
                        var lines = [];
                        Object.keys(res.data.errors).forEach(function (k) {
                            var arr = res.data.errors[k];
                            if (Array.isArray(arr)) {
                                arr.forEach(function (t) {
                                    lines.push(t);
                                });
                            }
                        });
                        if (lines.length) {
                            msg = lines.join(' ');
                        }
                    }
                    setCheckoutError(msg);
                    setCheckoutNextBtnColor(false);
                    setCheckoutNextBtnLoading(false, t('payment'));
                    renderSummary();
                    return;
                }
                var d = res.data;
                if (d.wallet_only && d.booking_public_id) {
                    cacheCheckoutIntentResponse(d);
                    applyStripeIntentSnapshot(snapshotFromIntentResponse(d));
                    updateBookingDepositAmountDisplay();
                    setCheckoutNextBtnLoading(true, t('confirming_booking'));
                    finalizeBookingAfterPayment(d.booking_public_id, null);
                    return;
                }
                applyStripeIntentResponse(d);
                renderSummary();
            })
            .catch(function () {
                setCheckoutError(t('network_error'));
                setCheckoutNextBtnColor(false);
                setCheckoutNextBtnLoading(false, t('payment'));
                renderSummary();
            });
    }

    function syncSummaryScrollPlacement() {
        var scroll = document.getElementById('booking-summary-scroll');
        var drawer = document.getElementById('booking-summary-mobile-drawer');
        var cardBody = document.querySelector('.booking-summary-card__body');
        var footer = document.querySelector('.booking-summary-footer');
        if (!scroll || !drawer || !cardBody || !footer) {
            return;
        }
        var mobile = window.matchMedia('(max-width: 991.98px)').matches;
        if (mobile) {
            if (scroll.parentElement !== drawer) {
                drawer.appendChild(scroll);
            }
        } else if (scroll.parentElement === drawer) {
            cardBody.insertBefore(scroll, footer);
        }
    }

    function closeSummaryDrawer() {
        var footer = document.querySelector('.booking-summary-footer');
        var drawer = document.getElementById('booking-summary-mobile-drawer');
        var btn = document.getElementById('booking-summary-total');
        var overlay = document.getElementById('booking-summary-mobile-overlay');
        if (footer) {
            footer.classList.remove('is-drawer-open');
        }
        if (drawer) {
            drawer.setAttribute('aria-hidden', 'true');
        }
        if (btn) {
            btn.setAttribute('aria-expanded', 'false');
        }
        if (overlay) {
            overlay.classList.remove('is-visible');
            overlay.setAttribute('aria-hidden', 'true');
        }
    }

    function bindSummaryDrawerToggle() {
        var btn = document.getElementById('booking-summary-total');
        var footer = document.querySelector('.booking-summary-footer');
        var drawer = document.getElementById('booking-summary-mobile-drawer');
        var overlay = document.getElementById('booking-summary-mobile-overlay');
        if (!btn || !footer || !drawer || !overlay) {
            return;
        }
        function setDrawerState(open) {
            footer.classList.toggle('is-drawer-open', open);
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            drawer.setAttribute('aria-hidden', open ? 'false' : 'true');
            overlay.classList.toggle('is-visible', open);
            overlay.setAttribute('aria-hidden', open ? 'false' : 'true');
        }
        function toggleDrawer() {
            if (!window.matchMedia('(max-width: 991.98px)').matches) {
                return;
            }
            var open = !footer.classList.contains('is-drawer-open');
            setDrawerState(open);
        }
        btn.addEventListener('click', toggleDrawer);
        btn.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' || ev.key === ' ') {
                ev.preventDefault();
                toggleDrawer();
            }
        });
        overlay.addEventListener('click', function () {
            setDrawerState(false);
        });
        // Botão de fechar dentro do resumo (tema Minimal)
        drawer.querySelectorAll('[data-booking-summary-close]').forEach(function (closeBtn) {
            closeBtn.addEventListener('click', function () {
                setDrawerState(false);
            });
        });
    }

    /**
     * Barra fixa do resumo (mobile): manter sempre colada ao fundo do ecrã.
     */
    function syncBookingSummaryFooterVisualBottom() {
        var footer = document.querySelector('.booking-summary-footer');
        if (!footer) {
            return;
        }
        if (!window.matchMedia('(max-width: 991.98px)').matches) {
            footer.style.removeProperty('bottom');
            return;
        }
        footer.style.bottom = '0px';
    }

    var bookingFooterVvRaf = 0;
    function scheduleBookingSummaryFooterVisualBottom() {
        if (bookingFooterVvRaf) {
            return;
        }
        bookingFooterVvRaf = window.requestAnimationFrame(function () {
            bookingFooterVvRaf = 0;
            syncBookingSummaryFooterVisualBottom();
        });
    }

    function bindBookingSummaryFooterVisualViewport() {
        syncBookingSummaryFooterVisualBottom();
        if (!window.visualViewport) {
            return;
        }
        var vv = window.visualViewport;
        vv.addEventListener('resize', scheduleBookingSummaryFooterVisualBottom);
        vv.addEventListener('scroll', scheduleBookingSummaryFooterVisualBottom);
    }

    function bindSummaryLayoutResize() {
        var resizeTimer;
        window.addEventListener('resize', function () {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(function () {
                var footer = document.querySelector('.booking-summary-footer');
                var wasDrawerOpen = footer && footer.classList.contains('is-drawer-open');
                syncSummaryScrollPlacement();
                if (wasDrawerOpen && !window.matchMedia('(max-width: 991.98px)').matches) {
                    closeSummaryDrawer();
                }
                syncBookingSummaryFooterVisualBottom();
            }, 120);
        });
    }

    function bindCategoryChipsScroll() {
        var nav = document.querySelector('.booking-category-chips');
        if (!nav) {
            return;
        }
        var scroll = nav.querySelector('.booking-category-chips__scroll');
        if (!scroll) {
            return;
        }
        var arrowLeft = nav.querySelector('.booking-category-chips__arrow--left');
        var arrowRight = nav.querySelector('.booking-category-chips__arrow--right');
        var scrollByArrow = function (direction) {
            var distance = Math.max(140, Math.round(scroll.clientWidth * 0.6));
            scroll.scrollBy({
                left: direction * distance,
                behavior: 'smooth',
            });
            window.setTimeout(updateHints, 240);
        };

        var updateHints = function () {
            var maxScroll = Math.max(0, scroll.scrollWidth - scroll.clientWidth);
            var threshold = 2;
            var hasOverflow = maxScroll > threshold;
            var canScrollLeft = scroll.scrollLeft > threshold;
            var canScrollRight = scroll.scrollLeft < (maxScroll - threshold);

            nav.classList.toggle('has-overflow', hasOverflow);
            nav.classList.toggle('can-scroll-left', hasOverflow && canScrollLeft);
            nav.classList.toggle('can-scroll-right', hasOverflow && canScrollRight);
        };

        scroll.addEventListener('scroll', updateHints, { passive: true });
        window.addEventListener('resize', updateHints);
        window.addEventListener('orientationchange', updateHints);
        window.setTimeout(updateHints, 0);

        nav.addEventListener('click', function (ev) {
            var arrow = ev.target.closest('.booking-category-chips__arrow');
            if (arrow && nav.contains(arrow)) {
                if (arrow.classList.contains('booking-category-chips__arrow--left')) {
                    scrollByArrow(-1);
                } else if (arrow.classList.contains('booking-category-chips__arrow--right')) {
                    scrollByArrow(1);
                }
                return;
            }
            var chip = ev.target.closest('.booking-category-chip');
            if (!chip || !nav.contains(chip)) {
                return;
            }
            var targetId = chip.getAttribute('data-scroll-target');
            if (!targetId) {
                return;
            }
            var section = document.getElementById(targetId);
            if (!section) {
                return;
            }
            section.scrollIntoView({ behavior: 'smooth', block: 'start' });
            window.setTimeout(updateHints, 220);
        });

        if (arrowLeft) {
            arrowLeft.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter' || ev.key === ' ') {
                    ev.preventDefault();
                    scrollByArrow(-1);
                }
            });
        }
        if (arrowRight) {
            arrowRight.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter' || ev.key === ' ') {
                    ev.preventDefault();
                    scrollByArrow(1);
                }
            });
        }
    }

    function initBookingAuthModal() {
        var authRoot = document.body;
        var modalEl = document.getElementById('booking-auth-modal');
        if (!authRoot || !modalEl || !window.bootstrap || !window.bootstrap.Modal) {
            return null;
        }
        var requestCodeUrl = authRoot.getAttribute('data-booking-auth-request-code-url') || '';
        var verifyCodeUrl = authRoot.getAttribute('data-booking-auth-verify-code-url') || '';
        var completeRegistrationUrl = authRoot.getAttribute('data-booking-auth-complete-registration-url') || '';
        var isAuthed = authRoot.getAttribute('data-booking-authenticated-client') === '1';
        var reloadAfterAuthSuccess = false;
        if (!requestCodeUrl || !verifyCodeUrl || !completeRegistrationUrl) {
            return null;
        }

        var modal = new window.bootstrap.Modal(modalEl);
        var stepIdent = document.getElementById('booking-auth-step-ident');
        var stepCode = document.getElementById('booking-auth-step-code');
        var errorBox = document.getElementById('booking-auth-modal-error');
        var modalBackBtn = document.getElementById('booking-auth-modal-back');
        var modalTitle = document.getElementById('booking-auth-modal-title');
        var modalSubtitle = document.getElementById('booking-auth-modal-subtitle');
        var tabPhoneBtn = document.getElementById('booking-auth-tab-phone');
        var tabEmailBtn = document.getElementById('booking-auth-tab-email');
        var panelPhone = document.getElementById('booking-auth-panel-phone');
        var panelEmail = document.getElementById('booking-auth-panel-email');
        var loginEmailInput = document.getElementById('booking-auth-login-email');
        var loginPhoneInput = document.getElementById('booking-auth-login-phone');
        var emailNextBtn = document.getElementById('booking-auth-email-next');
        var codeInput = document.getElementById('booking-auth-code');
        var codeDigitInputs = Array.prototype.slice.call(document.querySelectorAll('.js-booking-auth-code-digit'));
        var codeSubmitBtn = document.getElementById('booking-auth-code-submit');
        var codeResendBtn = document.getElementById('booking-auth-code-resend');
        var codeStatus = document.getElementById('booking-auth-code-status');
        var stepRegister = document.getElementById('booking-auth-step-register');
        var registerNameInput = document.getElementById('booking-auth-register-name');
        var registerEmailWrap = document.getElementById('booking-auth-register-email-wrap');
        var registerEmailInput = document.getElementById('booking-auth-register-email');
        var registerPhoneWrap = document.getElementById('booking-auth-register-phone-wrap');
        var registerPhoneInput = document.getElementById('booking-auth-register-phone');
        var registerTermsCheckbox = document.getElementById('booking-auth-register-terms');
        var registerSubmitBtn = document.getElementById('booking-auth-register-submit');

        if (!stepIdent || !stepCode || !stepRegister || !errorBox || !modalBackBtn || !modalTitle || !modalSubtitle || !tabPhoneBtn || !tabEmailBtn || !panelPhone || !panelEmail || !loginEmailInput || !loginPhoneInput || !emailNextBtn || !codeInput || !codeSubmitBtn || !codeResendBtn || !codeStatus || !registerNameInput || !registerEmailWrap || !registerEmailInput || !registerPhoneWrap || !registerPhoneInput || !registerTermsCheckbox || !registerSubmitBtn || codeDigitInputs.length !== 6) {
            return null;
        }

        var activeAuthTab = 'phone';
        var authIntlReady = false;
        var currentAuthIdentifier = '';
        var currentAuthChannel = 'email';
        var submittedResolver = null;
        var currentStep = 'ident';
        var lastCodeRequestAt = 0;
        var lastSuccessfulCodeTarget = '';
        var otpCooldownEndAt = 0;
        var resendCooldownSeconds = 30;
        var resendCooldownTimerId = null;
        var isSubmittingCode = false;

        function showError(msg) {
            errorBox.textContent = msg || '';
            errorBox.classList.toggle('d-none', !msg);
        }
        function setLoading(btn, loading, labelLoading, labelDefault) {
            if (!btn) return;
            if (loading) {
                btn.disabled = true;
                btn.setAttribute('data-prev-text', btn.textContent || '');
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>' + (labelLoading || t('processing'));
            } else {
                btn.disabled = false;
                btn.textContent = labelDefault || btn.getAttribute('data-prev-text') || t('next');
            }
        }
        function ensureAuthIntlInputs() {
            if (authIntlReady) {
                return Promise.resolve();
            }
            return Promise.all([
                initBookingIntlTelInput(loginPhoneInput),
                initBookingIntlTelInput(registerPhoneInput),
            ]).then(function () {
                authIntlReady = true;
            });
        }

        function setAuthTab(channel) {
            activeAuthTab = channel === 'email' ? 'email' : 'phone';
            tabPhoneBtn.classList.toggle('is-active', activeAuthTab === 'phone');
            tabEmailBtn.classList.toggle('is-active', activeAuthTab === 'email');
            tabPhoneBtn.setAttribute('aria-selected', activeAuthTab === 'phone' ? 'true' : 'false');
            tabEmailBtn.setAttribute('aria-selected', activeAuthTab === 'email' ? 'true' : 'false');
            panelPhone.classList.toggle('d-none', activeAuthTab !== 'phone');
            panelEmail.classList.toggle('d-none', activeAuthTab !== 'email');
        }

        function setStep(mode) {
            currentStep = mode;
            stepIdent.classList.toggle('d-none', mode !== 'ident');
            stepCode.classList.toggle('d-none', mode !== 'code');
            stepRegister.classList.toggle('d-none', mode !== 'register');
            modalBackBtn.classList.toggle('d-none', mode === 'ident');
            errorBox.classList.add('d-none');
            errorBox.textContent = '';
            if (mode === 'ident') {
                modalTitle.textContent = t('auth_title_login_register');
                modalSubtitle.textContent = t('auth_subtitle_otp');
            } else if (mode === 'code') {
                modalTitle.textContent = t('auth_title_code');
                modalSubtitle.textContent = t('auth_subtitle_code_sent', { identifier: currentAuthIdentifier });
            } else if (mode === 'register') {
                modalTitle.textContent = t('auth_title_register');
                modalSubtitle.textContent = t('auth_subtitle_register');
                updateRegisterSubmitState();
            }
        }
        function updateRegisterSubmitState() {
            registerSubmitBtn.disabled = !registerTermsCheckbox.checked;
        }
        function clearRegistrationFieldLocks() {
            registerNameInput.readOnly = false;
            registerEmailInput.readOnly = false;
            registerPhoneInput.readOnly = false;
            registerPhoneInput.disabled = false;
        }
        function applyRegistrationPrefill(prefill, channel) {
            if (!prefill) {
                return;
            }
            if (prefill.name) {
                registerNameInput.value = prefill.name;
            }
            registerNameInput.readOnly = !!prefill.name_readonly;
            if (channel === 'phone') {
                if (prefill.email) {
                    registerEmailInput.value = prefill.email;
                }
                registerEmailInput.readOnly = !!prefill.email_readonly;
                return;
            }
            ensureAuthIntlInputs().then(function () {
                if (prefill.phone) {
                    var iti = window.intlTelInput && window.intlTelInput.getInstance(registerPhoneInput);
                    if (iti && typeof iti.setNumber === 'function') {
                        iti.setNumber(prefill.phone);
                    }
                }
                if (prefill.phone_readonly) {
                    registerPhoneInput.readOnly = true;
                    registerPhoneInput.disabled = true;
                }
            });
        }
        function setRegisterMode(channel, prefill) {
            var byPhone = channel === 'phone';
            registerEmailWrap.classList.toggle('d-none', !byPhone);
            registerPhoneWrap.classList.toggle('d-none', byPhone);
            clearRegistrationFieldLocks();
            registerEmailInput.value = '';
            registerPhoneInput.value = '';
            registerNameInput.value = '';
            registerTermsCheckbox.checked = false;
            applyRegistrationPrefill(prefill, channel);
            updateRegisterSubmitState();
            if (!byPhone) {
                ensureAuthIntlInputs().then(function () {
                    if (prefill && prefill.phone) {
                        return;
                    }
                    var iti = window.intlTelInput && window.intlTelInput.getInstance(registerPhoneInput);
                    if (iti && typeof iti.setNumber === 'function') {
                        iti.setNumber('');
                    }
                });
            }
        }
        function postJson(url, payload) {
            return bookingFetchJson(url, payload, false);
        }
        function showCodeStatus(message) {
            codeStatus.textContent = message || '';
            codeStatus.classList.toggle('d-none', !message);
        }
        function clearResendCooldownTimer() {
            if (resendCooldownTimerId) {
                clearInterval(resendCooldownTimerId);
                resendCooldownTimerId = null;
            }
            otpCooldownEndAt = 0;
        }
        function getOtpCooldownSecondsLeft() {
            if (!otpCooldownEndAt) {
                return 0;
            }
            return Math.max(0, Math.ceil((otpCooldownEndAt - Date.now()) / 1000));
        }
        function getAuthRequestPayload() {
            if (activeAuthTab === 'email') {
                var email = String(loginEmailInput.value || '').trim().toLowerCase();
                if (!email) {
                    return { error: t('auth_email_required') };
                }
                if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                    return { error: t('auth_email_invalid') };
                }
                return { channel: 'email', identifier: email, payload: { email: email } };
            }
            var phoneE164 = getBookingIntlE164(loginPhoneInput);
            if (!phoneE164) {
                if (loginPhoneInput.value.trim() === '') {
                    return { error: t('auth_phone_required') };
                }
                return { error: t('auth_phone_invalid_pt') };
            }
            return { channel: 'phone', identifier: phoneE164, payload: { phone: phoneE164 } };
        }

        function emailSendMatchesCooldownTarget() {
            if (!lastSuccessfulCodeTarget) {
                return false;
            }
            var typed = getAuthRequestPayload();
            if (!typed || typed.error) {
                return false;
            }
            return typed.identifier === lastSuccessfulCodeTarget;
        }
        function applyOtpCooldownUi() {
            var left = getOtpCooldownSecondsLeft();
            var emailBusy = emailNextBtn.querySelector('.spinner-border');
            if (left <= 0) {
                clearResendCooldownTimer();
                codeResendBtn.disabled = false;
                codeResendBtn.textContent = t('auth_resend_code');
                if (currentStep === 'ident' && !emailBusy) {
                    emailNextBtn.disabled = false;
                    emailNextBtn.textContent = t('auth_receive_code');
                }
                return;
            }
            codeResendBtn.disabled = true;
            codeResendBtn.textContent = t('auth_resend_code_countdown', { seconds: left });
            if (currentStep === 'ident' && emailSendMatchesCooldownTarget() && !emailBusy) {
                emailNextBtn.disabled = true;
                emailNextBtn.textContent = t('auth_receive_code_countdown', { seconds: left });
            } else if (currentStep === 'ident' && !emailBusy) {
                emailNextBtn.disabled = false;
                emailNextBtn.textContent = t('auth_receive_code');
            }
        }
        function startResendCooldownFromNow() {
            clearResendCooldownTimer();
            var total = Math.max(0, parseInt(String(resendCooldownSeconds), 10) || 0);
            if (total <= 0) {
                applyOtpCooldownUi();
                return;
            }
            otpCooldownEndAt = Date.now() + total * 1000;
            function tick() {
                applyOtpCooldownUi();
                if (getOtpCooldownSecondsLeft() <= 0) {
                    clearResendCooldownTimer();
                    applyOtpCooldownUi();
                }
            }
            tick();
            resendCooldownTimerId = setInterval(tick, 500);
        }
        function submitOtpCode() {
            if (isSubmittingCode) {
                return;
            }
            var code = getOtpCode();
            if (code.length !== 6) {
                showError(t('auth_code_required'));
                return;
            }
            if (!currentAuthIdentifier) {
                setStep('ident');
                return;
            }
            isSubmittingCode = true;
            setLoading(codeSubmitBtn, true, t('auth_validating'), t('auth_enter'));
            postJson(verifyCodeUrl, currentAuthChannel === 'email'
                ? { email: currentAuthIdentifier, code: code }
                : { phone: currentAuthIdentifier, code: code })
                .then(function (res) {
                    if (res && res.requires_registration) {
                        setRegisterMode(currentAuthChannel, res.registration_prefill || null);
                        setStep('register');
                        registerNameInput.focus();
                        return;
                    }
                    var doReload = reloadAfterAuthSuccess;
                    modal.hide();
                    if (submittedResolver) submittedResolver(true);
                    if (doReload) {
                        window.location.reload();
                    }
                })
                .catch(function (err) {
                    showError(err && err.message ? err.message : t('auth_code_invalid'));
                })
                .finally(function () {
                    isSubmittingCode = false;
                    setLoading(codeSubmitBtn, false, '', t('auth_enter'));
                });
        }
        function getOtpCode() {
            return codeDigitInputs.map(function (input) {
                return String(input.value || '').replace(/\D/g, '').slice(0, 1);
            }).join('');
        }
        function setOtpCode(rawCode) {
            var clean = String(rawCode || '').replace(/\D/g, '').slice(0, 6);
            codeDigitInputs.forEach(function (input, idx) {
                input.value = clean[idx] || '';
            });
            codeInput.value = clean;
            return clean;
        }
        function clearOtpCode() {
            setOtpCode('');
        }
        function buildResendPayload() {
            if (!currentAuthIdentifier) {
                return null;
            }
            return {
                channel: currentAuthChannel,
                identifier: currentAuthIdentifier,
                payload: currentAuthChannel === 'email'
                    ? { email: currentAuthIdentifier }
                    : { phone: currentAuthIdentifier },
            };
        }

        function requestCode(parsedOverride) {
            var parsed = parsedOverride || getAuthRequestPayload();
            if (!parsed) {
                showError(t('auth_identifier_required'));
                return Promise.reject(new Error('invalid_login'));
            }
            if (parsed.error) {
                showError(parsed.error);
                return Promise.reject(new Error('invalid_login'));
            }

            var minMs = Math.max(0, parseInt(String(resendCooldownSeconds), 10) || 0) * 1000;
            if (
                lastSuccessfulCodeTarget &&
                parsed.identifier === lastSuccessfulCodeTarget &&
                minMs > 0 &&
                Date.now() - lastCodeRequestAt < minMs
            ) {
                var waitSec = Math.max(1, Math.ceil((minMs - (Date.now() - lastCodeRequestAt)) / 1000));
                showError(t('auth_resend_wait', { seconds: waitSec }));
                return Promise.reject(new Error('invalid_login'));
            }

            currentAuthIdentifier = parsed.identifier;
            currentAuthChannel = parsed.channel;
            setLoading(emailNextBtn, true, t('auth_sending'), t('auth_receive_code'));
            setLoading(codeResendBtn, true, t('auth_sending'), t('auth_resend_code'));
            return postJson(requestCodeUrl, parsed.payload)
                .then(function (res) {
                    if (res && res.identifier) {
                        currentAuthIdentifier = String(res.identifier).trim();
                    }
                    if (res && res.channel) {
                        currentAuthChannel = String(res.channel).trim();
                    }
                    lastSuccessfulCodeTarget = currentAuthIdentifier;
                    lastCodeRequestAt = Date.now();
                    if (res && res.resend_cooldown_seconds != null && !isNaN(Number(res.resend_cooldown_seconds))) {
                        resendCooldownSeconds = Math.max(0, Number(res.resend_cooldown_seconds));
                    }
                    showCodeStatus('');
                    setStep('code');
                    clearOtpCode();
                    codeDigitInputs[0].focus();
                    window.setTimeout(function () {
                        startResendCooldownFromNow();
                    }, 0);
                    return res;
                })
                .finally(function () {
                    setLoading(emailNextBtn, false, '', t('auth_receive_code'));
                    setLoading(codeResendBtn, false, '', t('auth_resend_code'));
                });
        }

        function focusActiveAuthInput() {
            if (activeAuthTab === 'email') {
                loginEmailInput.focus();
            } else {
                loginPhoneInput.focus();
            }
        }

        function resetModal() {
            reloadAfterAuthSuccess = false;
            currentAuthIdentifier = '';
            currentAuthChannel = 'email';
            lastSuccessfulCodeTarget = '';
            loginEmailInput.value = '';
            loginPhoneInput.value = '';
            clearOtpCode();
            registerNameInput.value = '';
            registerEmailInput.value = '';
            registerPhoneInput.value = '';
            clearRegistrationFieldLocks();
            showCodeStatus('');
            clearResendCooldownTimer();
            applyOtpCooldownUi();
            setAuthTab('phone');
            setStep('ident');
        }

        modalEl.addEventListener('shown.bs.modal', function () {
            ensureAuthIntlInputs().then(function () {
                focusActiveAuthInput();
            });
        });

        modalBackBtn.addEventListener('click', function () {
            if (currentStep === 'code') {
                setStep('ident');
                applyOtpCooldownUi();
                focusActiveAuthInput();
            } else if (currentStep === 'register') {
                setStep('code');
                codeDigitInputs[0].focus();
            }
        });

        tabPhoneBtn.addEventListener('click', function () {
            setAuthTab('phone');
            showError('');
            loginPhoneInput.focus();
        });
        tabEmailBtn.addEventListener('click', function () {
            setAuthTab('email');
            showError('');
            loginEmailInput.focus();
        });

        function onAuthIdentInputChange() {
            if (getOtpCooldownSecondsLeft() > 0) {
                applyOtpCooldownUi();
            }
        }
        loginEmailInput.addEventListener('input', onAuthIdentInputChange);
        loginPhoneInput.addEventListener('input', onAuthIdentInputChange);

        function submitAuthIdentStep() {
            ensureAuthIntlInputs()
                .then(function () {
                    return requestCode();
                })
                .catch(function (err) {
                    if (err && err.message && err.message !== 'invalid_login') {
                        showError(err.message);
                    }
                });
        }

        emailNextBtn.addEventListener('click', submitAuthIdentStep);
        loginEmailInput.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                submitAuthIdentStep();
            }
        });
        loginPhoneInput.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                submitAuthIdentStep();
            }
        });

        codeSubmitBtn.addEventListener('click', function () {
            submitOtpCode();
        });
        registerTermsCheckbox.addEventListener('change', updateRegisterSubmitState);

        registerSubmitBtn.addEventListener('click', function () {
            if (!registerTermsCheckbox.checked) {
                showError(t('auth_terms_required'));
                return;
            }
            var payload = {
                name: String(registerNameInput.value || '').trim(),
                terms_accepted: true,
            };
            if (!isClientFullNameValid(payload.name)) {
                showError(t('name_full_required'));
                return;
            }
            if (currentAuthChannel === 'phone') {
                payload.email = String(registerEmailInput.value || '').trim().toLowerCase();
            } else {
                var regPhone = getBookingIntlE164(registerPhoneInput);
                if (!regPhone) {
                    showError(t('auth_phone_register_invalid'));
                    return;
                }
                payload.phone = regPhone;
            }

            setLoading(registerSubmitBtn, true, t('auth_creating'), t('auth_create_account'));
            postJson(completeRegistrationUrl, payload)
                .then(function () {
                    var doReload = reloadAfterAuthSuccess;
                    modal.hide();
                    if (submittedResolver) submittedResolver(true);
                    if (doReload) {
                        window.location.reload();
                    }
                })
                .catch(function (err) {
                    showError(err && err.message ? err.message : t('auth_register_failed'));
                })
                .finally(function () {
                    setLoading(registerSubmitBtn, false, '', t('auth_create_account'));
                    updateRegisterSubmitState();
                });
        });

        codeResendBtn.addEventListener('click', function () {
            if (!currentAuthIdentifier) {
                setStep('ident');
                return;
            }
            var minMs = Math.max(0, parseInt(String(resendCooldownSeconds), 10) || 0) * 1000;
            if (minMs > 0 && Date.now() - lastCodeRequestAt < minMs) {
                var waitSec = Math.max(1, Math.ceil((minMs - (Date.now() - lastCodeRequestAt)) / 1000));
                showCodeStatus(t('auth_resend_wait', { seconds: waitSec }));
                return;
            }
            var resendParsed = buildResendPayload();
            if (!resendParsed) {
                setStep('ident');
                return;
            }
            requestCode(resendParsed)
                .catch(function (err) {
                    if (err && err.message && err.message !== 'invalid_login') {
                        showError(err.message);
                        if (err.retry_after_seconds != null && !isNaN(Number(err.retry_after_seconds))) {
                            resendCooldownSeconds = Math.max(resendCooldownSeconds, Number(err.retry_after_seconds));
                            lastCodeRequestAt = Date.now();
                            window.setTimeout(function () {
                                startResendCooldownFromNow();
                            }, 0);
                        }
                    }
                });
        });

        if (codeDigitInputs[0]) {
            // iOS OTP autofill may inject all digits into first field.
            codeDigitInputs[0].setAttribute('maxlength', '6');
        }

        codeDigitInputs.forEach(function (input, idx) {
            input.addEventListener('input', function () {
                var clean = String(input.value || '').replace(/\D/g, '');
                if (clean.length > 1) {
                    var merged = getOtpCode();
                    merged = merged.slice(0, idx) + clean + merged.slice(idx + 1);
                    setOtpCode(merged);
                    var focusPos = Math.min(5, idx + clean.length - 1);
                    codeDigitInputs[focusPos].focus();
                } else {
                    input.value = clean;
                    codeInput.value = getOtpCode();
                    if (clean && idx < 5) {
                        codeDigitInputs[idx + 1].focus();
                    }
                }
                if (getOtpCode().length === 6) {
                    submitOtpCode();
                }
            });
            input.addEventListener('keydown', function (ev) {
                if (ev.key === 'Backspace') {
                    if (input.value === '' && idx > 0) {
                        codeDigitInputs[idx - 1].focus();
                        codeDigitInputs[idx - 1].value = '';
                        codeInput.value = getOtpCode();
                        ev.preventDefault();
                    }
                    return;
                }
                if (ev.key === 'ArrowLeft' && idx > 0) {
                    codeDigitInputs[idx - 1].focus();
                    ev.preventDefault();
                } else if (ev.key === 'ArrowRight' && idx < 5) {
                    codeDigitInputs[idx + 1].focus();
                    ev.preventDefault();
                }
            });
            input.addEventListener('paste', function (ev) {
                var txt = (ev.clipboardData || window.clipboardData).getData('text') || '';
                var clean = txt.replace(/\D/g, '').slice(0, 6);
                if (!clean) {
                    return;
                }
                ev.preventDefault();
                setOtpCode(clean);
                codeDigitInputs[Math.min(5, clean.length - 1)].focus();
                if (clean.length === 6) {
                    submitOtpCode();
                }
            });
        });

        modalEl.addEventListener('hidden.bs.modal', function () {
            if (submittedResolver) {
                submittedResolver(false);
                submittedResolver = null;
            }
            resetModal();
        });

        return {
            ensureAuth: function () {
                if (isAuthed) {
                    return Promise.resolve(true);
                }
                resetModal();
                modal.show();
                return new Promise(function (resolve) {
                    submittedResolver = function (ok) {
                        submittedResolver = null;
                        if (ok) {
                            isAuthed = true;
                        }
                        resolve(ok);
                    };
                });
            },
            openLoginModal: function (opts) {
                opts = opts || {};
                if (isAuthed) {
                    return;
                }
                resetModal();
                if (opts.email) {
                    setAuthTab('email');
                    loginEmailInput.value = opts.email;
                }
                reloadAfterAuthSuccess = opts.reloadOnSuccess !== false;
                modal.show();
            },
            isAuthed: function () {
                return isAuthed;
            },
        };
    }

    var bookingAuthModalApiCache;

    function getBookingAuthModal() {
        if (bookingAuthModalApiCache === undefined) {
            bookingAuthModalApiCache = initBookingAuthModal();
        }
        return bookingAuthModalApiCache || null;
    }

    function initBookingNavbarAuth(authApi) {
        if (!authApi || typeof authApi.openLoginModal !== 'function') {
            return;
        }
        document.querySelectorAll('.js-booking-open-auth-modal').forEach(function (btn) {
            btn.addEventListener('click', function () {
                authApi.openLoginModal({});
                var oc = document.getElementById('bookingStoreDetails');
                if (oc && window.bootstrap && window.bootstrap.Offcanvas) {
                    var inst = window.bootstrap.Offcanvas.getInstance(oc);
                    if (inst) {
                        inst.hide();
                    }
                }
            });
        });
    }

    function tryOpenBookingAuthFromUrl(authApi) {
        if (!authApi || typeof authApi.openLoginModal !== 'function' || authApi.isAuthed()) {
            return;
        }
        try {
            var u = new URL(window.location.href);
            if (u.searchParams.get('open_auth') !== '1') {
                return;
            }
            var email = u.searchParams.get('email') || '';
            // Recarregar após login para a navbar e o body refletirem a sessão (Blade usa auth() no servidor).
            authApi.openLoginModal({ email: email, reloadOnSuccess: true });
            u.searchParams.delete('open_auth');
            u.searchParams.delete('email');
            var qs = u.searchParams.toString();
            var newUrl = u.pathname + (qs ? '?' + qs : '') + u.hash;
            var cur = window.location.pathname + window.location.search + window.location.hash;
            if (newUrl !== cur) {
                window.history.replaceState({}, '', newUrl);
            }
        } catch (e) {
            /* ignore */
        }
    }

    function bindNext() {
        if (!els.nextBtn) {
            return;
        }
        var authModalFlow = getBookingAuthModal();
        els.nextBtn.addEventListener('click', function () {
            if (state.items.length === 0) {
                return;
            }
            var requirement = els.nextBtn.getAttribute('data-next-requires');
            if (requirement === 'checkout') {
                var checkoutForm = document.getElementById('booking-checkout-form');
                var phoneInput = document.getElementById('booking-contact-phone');
                if (!validateBookingInvoiceOptions()) {
                    return;
                }
                if (checkoutForm && !checkoutForm.reportValidity()) {
                    return;
                }
                if (phoneInput && typeof window.intlTelInput === 'function' && phoneInput.value.trim() !== '') {
                    var iti = window.intlTelInput.getInstance(phoneInput);
                    if (iti && !iti.isValidNumber()) {
                        phoneInput.setCustomValidity(t('phone_invalid_country'));
                        phoneInput.reportValidity();
                        return;
                    }
                    phoneInput.setCustomValidity('');
                }
                flushGuestContactFromDomToStorage();
                persist();
                if (walletCoversFullDeposit()) {
                    setCheckoutNextBtnLoading(true, t('confirming_booking'));
                } else if (!checkoutPaymentState.clientSecret) {
                    setCheckoutNextBtnLoading(true, t('preparing_payment'));
                }
                submitBookingCheckout();
                return;
            }
            var url = els.nextBtn.getAttribute('data-next-url');
            if (requirement === 'datetime' && authModalFlow) {
                authModalFlow.ensureAuth().then(function (ok) {
                    if (!ok) {
                        return;
                    }
                    persist();
                    if (url && url !== '#') {
                        window.location.href = url;
                    }
                });
                return;
            }
            persist();
            if (url && url !== '#') {
                window.location.href = url;
            }
        });
    }

    function init() {
        clearBookingSessionReloadFlag();
        cacheElements();
        startBookingSessionKeepAlive();
        loadSlotHoldState();
        syncSummaryScrollPlacement();
        loadFromStorage();
        reconcileCartWithCatalog();
        initPresetAgentFromDom();
        loadCheckoutIntentCacheFromStorage();
        renderSummary();
        renderAccountResumeCard();
        initTechnicianStep();
        initDateTimeStep();
        initCheckoutStep();
        bindServiceButtons();
        bindModal();
        bindCategoryChipsScroll();
        initBookingNavbarAuth(getBookingAuthModal());
        tryOpenBookingAuthFromUrl(getBookingAuthModal());
        bindSlotHoldExpiredModal();
        startSlotHoldTimer();
        claimSlotHoldForClient();
        ensureSlotHoldForCurrentSelection();
        applyPresetAgentNavLinks();
        bindNext();
        bindSummaryDrawerToggle();
        bindSummaryLayoutResize();
        bindBookingSummaryFooterVisualViewport();
        if (document.body && document.body.classList.contains('booking-page--step3')) {
            tryResumeStripeRedirectOnCheckout();
        }
        checkPreviousCheckoutStatus();
    }

    /**
     * A cliente pagou e fechou a página antes do passo final: a marcação é criada no servidor (tarefa agendada)
     * e este browser nunca soube. Ao voltar ao booking, pergunta pelo pagamento guardado:
     * confirmed → limpa o resumo e mostra a confirmação; processing → aviso e volta a perguntar; pending → nada.
     */
    var previousCheckoutStatusChecks = 0;

    function checkPreviousCheckoutStatus() {
        var url = document.body ? document.body.getAttribute('data-booking-payment-status-url') : '';
        if (!url) {
            return;
        }
        // Regresso do Stripe (MB WAY/3D Secure com redirect): o passo final normal trata disso.
        if (new URLSearchParams(window.location.search).get('payment_intent')) {
            return;
        }
        var storedId = null;
        try {
            storedId = bookingStorage.getItem(STRIPE_CHECKOUT_PUBLIC_ID_KEY);
        } catch (e) {
            /* ignore */
        }
        if (!storedId) {
            return;
        }
        previousCheckoutStatusChecks++;
        fetch(url + '?booking_public_id=' + encodeURIComponent(storedId), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                if (!data) {
                    return;
                }
                if (data.state === 'confirmed' && data.redirect) {
                    clearPersistedBookingSelection();
                    stopSlotHoldTimer();
                    clearSlotHoldState();
                    window.location.href = data.redirect;
                    return;
                }
                if (data.state === 'closed') {
                    try {
                        bookingStorage.removeItem(STRIPE_CHECKOUT_PUBLIC_ID_KEY);
                    } catch (e) {
                        /* ignore */
                    }
                    return;
                }
                if (data.state === 'needs_attention') {
                    // Pagamento recebido mas a marcação não foi criada: não deixar pagar outra vez; a loja contacta a cliente.
                    clearPersistedBookingSelection();
                    stopSlotHoldTimer();
                    clearSlotHoldState();
                    showPaymentProcessingNotice(true);
                    return;
                }
                if (data.state === 'processing') {
                    showPaymentProcessingNotice();
                    // A marcação é criada uns minutos depois do pagamento: volta a perguntar (até ~6 min).
                    if (previousCheckoutStatusChecks < 18) {
                        window.setTimeout(checkPreviousCheckoutStatus, 20000);
                    }
                }
            })
            .catch(function () { /* ignore */ });
    }

    function showPaymentProcessingNotice(needsAttention) {
        var existing = document.getElementById('booking-payment-processing-notice');
        if (existing) {
            existing.remove();
        }
        var notice = document.createElement('div');
        notice.id = 'booking-payment-processing-notice';
        notice.className = 'booking-payment-processing-notice';
        notice.setAttribute('role', 'status');
        notice.innerHTML = (needsAttention
            ? '<i class="bi bi-info-circle" aria-hidden="true"></i>'
            : '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>')
            + '<div><strong></strong><span></span></div>';
        notice.querySelector('strong').textContent = t(needsAttention ? 'payment_attention_title' : 'payment_processing_title');
        notice.querySelector('div span').textContent = t(needsAttention ? 'payment_attention_body' : 'payment_processing_body');
        document.body.appendChild(notice);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
