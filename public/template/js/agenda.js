var C = window.AGENDA_CONFIG || {};
var cashRegisterOpenGlobal = C.cashRegisterOpen !== false;

function agendaCashRegisterOpenFromData(data) {
    if (data && data.cash_register_open === false) {
        return false;
    }
    if (data && data.cash_register_open === true) {
        return true;
    }
    return cashRegisterOpenGlobal;
}

function agendaCashRegisterClosedMessage() {
    return 'Abra o dia na caixa antes de cobrar.';
}

function agendaApiErrorMessage(response, data, fallback) {
    var status = response && response.status ? response.status : 0;
    if (typeof window.HttpFriendlyErrors !== 'undefined' && window.HttpFriendlyErrors.resolveError) {
        return window.HttpFriendlyErrors.resolveError(status, data, fallback);
    }
    if (data && data.message) {
        return data.message;
    }
    if (status === 419) {
        return 'A sua sessão expirou ou a página ficou aberta demasiado tempo. Atualize a página e tente novamente.';
    }
    return fallback || (response && response.statusText) || 'Não foi possível processar o pedido.';
}

document.addEventListener('DOMContentLoaded', function() {
    const $id = function(id) { return document.getElementById(id); };
    const $ = function(sel) { return document.querySelector(sel); };
    const $$ = function(sel) { return document.querySelectorAll(sel); };
    /** Faixa do total no rodapé do offcanvas editar (#eventDetailTotalRow). */
    function agendaMarcacaoTotalStrip(priceId) {
        var el = $id(priceId);
        if (!el) return null;
        return el.closest('.nova-marcacao-modal-total-strip')
            || el.closest('#eventDetailTotalRow')
            || el.closest('#agendaOcTotalRow')
            || null;
    }

    /** Painel scrollável do offcanvas «Ver / editar marcação» (âncora para quick menus). */
    function agendaEventDetailEditHostEl() {
        return document.querySelector('#eventDetailEditModal .agenda-oc-shell__right-body')
            || $id('eventDetailEditPanel');
    }

    const calendarEl = $id('calendar');
    const eventsUrl = C.eventsUrl || '';
    const resourcesUrl = C.resourcesUrl || '';
    const clientesBaseUrl = C.clientesBaseUrl || '';
    const csrf = (C.csrf || "");
    const currentUserIsAdmin = !!C.currentUserIsAdmin;

    /*
     * Reservas online (booking) ao gravar na agenda — um só ponto para todos os pedidos de gravar marcações:
     * - booking_hold_active (cliente ainda a escolher): pergunta «Marcar na mesma?»; se sim, repete com confirm_hold_override;
     * - booking_hold_in_payment (cliente já a pagar) ou cancelado: devolve 200 { success:false, message } para cada
     *   ecrã mostrar a mensagem e reverter como faz com qualquer outro erro.
     */
    (function installAgendaBookingHoldFetchGuard() {
        if (!window.fetch || window.__agendaBookingHoldGuard) return;
        window.__agendaBookingHoldGuard = true;
        var nativeFetch = window.fetch.bind(window);
        var savePathRe = /\/agenda\/events(\/\d+(\/update)?)?\/?$/;

        function isSaveRequest(input, init) {
            var method = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
            if (method !== 'POST' && method !== 'PUT') return false;
            var url = typeof input === 'string' ? input : (input && input.url) || '';
            try {
                return savePathRe.test(new URL(url, window.location.href).pathname);
            } catch (e) {
                return false;
            }
        }

        function withOverride(init) {
            var next = Object.assign({}, init);
            var body = init && init.body;
            if (typeof body === 'string') {
                try {
                    var obj = JSON.parse(body);
                    obj.confirm_hold_override = true;
                    next.body = JSON.stringify(obj);
                } catch (e) {
                    return null;
                }
            } else if (typeof FormData !== 'undefined' && body instanceof FormData) {
                var fd = new FormData();
                body.forEach(function(v, k) { fd.append(k, v); });
                fd.append('confirm_hold_override', '1');
                next.body = fd;
            } else {
                return null;
            }
            return next;
        }

        function softFailure(message) {
            return new Response(JSON.stringify({ success: false, message: message }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            });
        }

        window.fetch = function(input, init) {
            if (!isSaveRequest(input, init)) {
                return nativeFetch(input, init);
            }
            return nativeFetch(input, init).then(function(res) {
                if (res.status !== 409) return res;
                return res.clone().json().then(function(data) {
                    var code = data && data.code;
                    if (code === 'booking_hold_in_payment') {
                        refreshAgendaBookingHolds();
                        return softFailure(data.message || 'Uma cliente está a pagar este horário no booking online.');
                    }
                    if (code !== 'booking_hold_active') return res;
                    var retryInit = withOverride(init);
                    if (!retryInit) return res;
                    return agendaAskBookingHoldOverride(data.message || '').then(function(ok) {
                        if (!ok) {
                            return softFailure('Não foi gravado: o horário está reservado por uma cliente no booking online.');
                        }
                        return nativeFetch(input, retryInit).then(function(res2) {
                            refreshAgendaBookingHolds();
                            if (res2.status !== 409) return res2;
                            return res2.clone().json().then(function(d2) {
                                return softFailure((d2 && d2.message) || 'Não foi possível gravar neste horário.');
                            }, function() { return res2; });
                        });
                    });
                }, function() { return res; });
            });
        };
    })();

    /** Confirmação própria (por cima de modais/offcanvas abertos). Resolve true = marcar na mesma. */
    function agendaAskBookingHoldOverride(message) {
        return new Promise(function(resolve) {
            var overlay = document.createElement('div');
            overlay.className = 'agenda-hold-confirm';
            overlay.setAttribute('role', 'alertdialog');
            overlay.setAttribute('aria-modal', 'true');
            overlay.innerHTML =
                '<div class="agenda-hold-confirm__box card shadow">' +
                    '<div class="card-body">' +
                        '<h6 class="fw-semibold mb-2"><i class="ph-duotone ph-globe-hemisphere-west me-1"></i>Reserva online em curso</h6>' +
                        '<p class="small mb-3 agenda-hold-confirm__msg"></p>' +
                        '<div class="d-flex justify-content-end gap-2">' +
                            '<button type="button" class="btn btn-sm btn-outline-secondary" data-hold-answer="no">Cancelar</button>' +
                            '<button type="button" class="btn btn-sm btn-warning" data-hold-answer="yes">Marcar na mesma</button>' +
                        '</div>' +
                    '</div>' +
                '</div>';
            overlay.querySelector('.agenda-hold-confirm__msg').textContent = message || 'Este horário está reservado por uma cliente no booking online.';
            function done(answer) {
                document.removeEventListener('keydown', onKey, true);
                overlay.remove();
                resolve(answer);
            }
            function onKey(e) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    done(false);
                }
            }
            overlay.addEventListener('click', function(e) {
                var btn = e.target.closest('[data-hold-answer]');
                if (btn) {
                    done(btn.getAttribute('data-hold-answer') === 'yes');
                } else if (e.target === overlay) {
                    done(false);
                }
            });
            document.addEventListener('keydown', onKey, true);
            document.body.appendChild(overlay);
            var yes = overlay.querySelector('[data-hold-answer="yes"]');
            if (yes) yes.focus();
        });
    }

    /** Reservas online na vista: fonte de eventos própria, atualizada a cada 20 s (só com o separador visível). */
    var AGENDA_HOLDS_POLL_MS = 20000;
    var agendaHoldsPollTimer = null;
    var agendaHoldsExpiryTimer = null;
    /**
     * Reservas da última leitura (mesma vista), id → expira (ms). Se uma some antes de expirar, foi marcada
     * (ou trocada/libertada) no booking: recarrega logo as marcações em vez de esperar pelo ciclo de 2,5 min.
     */
    var agendaHoldsLastRangeKey = '';
    var agendaHoldsLastExpiry = {};

    function refreshAgendaBookingHolds() {
        try {
            if (!calendar || typeof calendar.getEventSourceById !== 'function') return;
            var src = calendar.getEventSourceById('agenda-booking-holds');
            if (src) src.refetch();
        } catch (e) {
            /* calendário ainda não criado */
        }
    }

    function scheduleAgendaHoldsExpiryRefresh(events) {
        if (agendaHoldsExpiryTimer) {
            clearTimeout(agendaHoldsExpiryTimer);
            agendaHoldsExpiryTimer = null;
        }
        var next = null;
        (events || []).forEach(function(ev) {
            var t = Date.parse((ev.extendedProps && ev.extendedProps.expires_at) || '');
            if (!isNaN(t) && (next === null || t < next)) next = t;
        });
        if (next === null) return;
        var wait = Math.max(1000, next - Date.now() + 1000);
        if (wait > AGENDA_HOLDS_POLL_MS) return;
        agendaHoldsExpiryTimer = setTimeout(refreshAgendaBookingHolds, wait);
    }

    function fetchAgendaBookingHolds(info, successCallback) {
        if (!C.holdsUrl) {
            successCallback([]);
            return;
        }
        var params = new URLSearchParams({ start: info.startStr, end: info.endStr });
        fetch(C.holdsUrl + '?' + params.toString(), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then(function(r) { return r.ok ? r.json() : []; })
            .then(function(list) {
                var events = Array.isArray(list) ? list : [];
                var vt = calendar && calendar.view ? calendar.view.type : '';
                if (!isResourceTimeGridDayView(vt) && consultantFilterIds.length > 0) {
                    var allowed = consultantFilterIds.map(String);
                    events = events.filter(function(ev) {
                        return allowed.indexOf(String(ev.extendedProps && ev.extendedProps.user_id)) !== -1;
                    });
                }
                scheduleAgendaHoldsExpiryRefresh(events);
                var rangeKey = info.startStr + '|' + info.endStr;
                var nowMs = Date.now();
                var nextExpiry = {};
                events.forEach(function(ev) {
                    nextExpiry[String(ev.id)] = Date.parse((ev.extendedProps && ev.extendedProps.expires_at) || '') || 0;
                });
                var holdReleasedEarly = rangeKey === agendaHoldsLastRangeKey && Object.keys(agendaHoldsLastExpiry).some(function(id) {
                    return !(id in nextExpiry) && agendaHoldsLastExpiry[id] > nowMs + 2000;
                });
                agendaHoldsLastRangeKey = rangeKey;
                agendaHoldsLastExpiry = nextExpiry;
                successCallback(events);
                if (holdReleasedEarly) {
                    if (agendaSoftRefreshCriticalUiOpen()) {
                        // Com um modal/offcanvas aberto não recarrega por baixo: fica para o ciclo normal de versão.
                        agendaVersionPingTick();
                    } else {
                        calendar.refetchEvents();
                    }
                }
            })
            .catch(function() { successCallback([]); });
    }

    function agendaHoldsPollStart() {
        if (agendaHoldsPollTimer || !C.holdsUrl) return;
        agendaHoldsPollTimer = setInterval(function() {
            if (document.visibilityState === 'visible') refreshAgendaBookingHolds();
        }, AGENDA_HOLDS_POLL_MS);
    }

    function agendaHoldsPollStop() {
        if (agendaHoldsPollTimer) {
            clearInterval(agendaHoldsPollTimer);
            agendaHoldsPollTimer = null;
        }
    }

    function agendaHoldTimeLabel(iso) {
        var d = new Date(iso);
        if (isNaN(d.getTime())) return '';
        return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    }

    /** Botão «Pago» → «Ver pagamento»: modal com o que foi pago na marcação (só leitura). */
    function agendaOpenPaymentDetails(eventId) {
        if (!eventId || !C.agendaEventPaymentDetailsUrl) return;
        var modalEl = document.getElementById('agendaPaymentDetailsModal');
        if (!modalEl) {
            modalEl = document.createElement('div');
            modalEl.className = 'modal fade';
            modalEl.id = 'agendaPaymentDetailsModal';
            modalEl.tabIndex = -1;
            modalEl.setAttribute('aria-labelledby', 'agendaPaymentDetailsTitle');
            modalEl.setAttribute('aria-hidden', 'true');
            modalEl.innerHTML =
                '<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">' +
                    '<div class="modal-content">' +
                        '<div class="modal-header">' +
                            '<h5 class="modal-title" id="agendaPaymentDetailsTitle">Pagamento da marcação</h5>' +
                            '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>' +
                        '</div>' +
                        '<div class="modal-body" id="agendaPaymentDetailsBody"></div>' +
                    '</div>' +
                '</div>';
            document.body.appendChild(modalEl);
        }
        var body = document.getElementById('agendaPaymentDetailsBody');
        body.innerHTML = '<div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm me-2"></span>A carregar…</div>';
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        fetch(C.agendaEventPaymentDetailsUrl.replace('__EVENT_ID__', encodeURIComponent(eventId)), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then(function(r) { return r.json().then(function(d) { return { ok: r.ok, data: d }; }); })
            .then(function(res) {
                if (!res.ok || !res.data || !res.data.html) throw new Error('fail');
                body.innerHTML = res.data.html;
            })
            .catch(function() {
                body.innerHTML = '<div class="text-danger small">Não foi possível carregar o pagamento. Tente de novo.</div>';
            });
    }

    /** «Pago» → «Anular pagamento» (só admin): confirma o que vai ser desfeito e anula. */
    function agendaEscapeHtml(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function agendaFmtEur(v) {
        return (Math.round((parseFloat(v) || 0) * 100) / 100).toFixed(2).replace('.', ',') + ' €';
    }
    function agendaReloadEventDetail(eventId) {
        if (typeof calendar !== 'undefined') calendar.refetchEvents();
        if (!eventId) return;
        eventDetailModalLoading = true;
        fetch((C.urlEvents || '') + '/' + eventId, { headers: { 'Accept': 'application/json' } })
            .then(function(r) { return r.json(); })
            .then(function(data) { populateEventDetailEditModal(data); })
            .finally(function() {
                if (!eventDetailOcHydrating) eventDetailModalLoading = false;
            });
    }
    function agendaOpenAnnulPayment(eventId) {
        if (!eventId || !C.agendaEventAnnulPaymentUrl) return;
        var url = C.agendaEventAnnulPaymentUrl.replace('__EVENT_ID__', encodeURIComponent(eventId));
        fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r) { return r.json().then(function(d) { return { ok: r.ok, data: d }; }); })
            .then(function(res) {
                if (!res.ok || !res.data || !res.data.success) {
                    showToast((res.data && (res.data.error || res.data.message)) || 'Não foi possível preparar a anulação.', 'error');
                    return;
                }
                agendaShowAnnulPaymentModal(eventId, url, res.data);
            })
            .catch(function() { showToast('Erro de ligação.', 'error'); });
    }
    function agendaShowAnnulPaymentModal(eventId, url, plan) {
        var old = document.getElementById('agendaAnnulPaymentModal');
        if (old) { var inst = bootstrap.Modal.getInstance(old); if (inst) inst.dispose(); old.remove(); }
        var rows = (plan.items || []).map(function(it) {
            var note = it.kind === 'stripe'
                ? 'Stripe — pode ser reembolsado automaticamente'
                : (it.kind === 'stripe_missing'
                    ? 'Cobrança não encontrada no Stripe'
                    : (it.kind === 'creditos' ? 'Pago com créditos — voltam para a cliente' : 'Devolver à mão'));
            return '<li class="d-flex justify-content-between gap-2 py-1">' +
                '<span>' + agendaEscapeHtml(it.metodo) + (it.fatura ? ' · <span class="text-muted">' + agendaEscapeHtml(it.fatura) + '</span>' : '') +
                '<small class="d-block text-muted">' + note + '</small></span>' +
                '<strong class="text-nowrap">' + agendaFmtEur(it.valor) + '</strong></li>';
        }).join('');
        var alerts = '';
        if (plan.pre_pagamento > 0) {
            alerts += '<div class="alert alert-info py-2 small mb-2"><strong>O pré-pagamento mantém-se (' + agendaFmtEur(plan.pre_pagamento) + ').</strong> ' +
                'Foi pago pela cliente para esta marcação e não é anulado: depois de anular, a marcação fica a dever só o resto, como antes de ir à caixa.</div>';
        }
        if (plan.manual_total > 0) {
            alerts += '<div class="alert alert-warning py-2 small mb-2"><strong>Devolva ' + agendaFmtEur(plan.manual_total) + ' à cliente à mão</strong> (dinheiro, TPA ou transferência). O CRM não movimenta esse dinheiro.</div>';
        }
        if (plan.stripe_missing_total > 0) {
            alerts += '<div class="alert alert-warning py-2 small mb-2"><strong>Não encontrei no Stripe a cobrança de ' + agendaFmtEur(plan.stripe_missing_total) + ' com cartão guardado.</strong> ' +
                'Pode ter sido registada antes de o cartão guardado ser cobrado de facto no Stripe. Confirme no painel do Stripe e, se houver cobrança, reembolse-a lá.</div>';
        }
        if ((plan.caixas_fechadas || []).length) {
            alerts += '<div class="alert alert-warning py-2 small mb-2"><strong>Caixa já fechada (' + agendaEscapeHtml(plan.caixas_fechadas.join(', ')) + ').</strong> ' +
                'A anulação aparece na caixa de hoje, não na desse dia.</div>';
        }
        var stripeBox = plan.stripe_total > 0
            ? '<div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="annulPaymentRefundStripe" checked>' +
                '<label class="form-check-label" for="annulPaymentRefundStripe">Reembolsar <strong>' + agendaFmtEur(plan.stripe_total) + '</strong> no Stripe à cliente</label></div>'
            : '';
        var el = document.createElement('div');
        el.className = 'modal fade';
        el.id = 'agendaAnnulPaymentModal';
        el.tabIndex = -1;
        el.setAttribute('aria-hidden', 'true');
        el.innerHTML =
            '<div class="modal-dialog modal-dialog-centered"><div class="modal-content">' +
                '<div class="modal-header"><h5 class="modal-title">Anular pagamento</h5>' +
                    '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>' +
                '<div class="modal-body small">' +
                    '<p class="mb-2">Vai ser anulado o pagamento feito na loja:</p>' +
                    '<ul class="list-unstyled border rounded px-3 py-1 mb-2">' + rows + '</ul>' +
                    '<ul class="mb-3 ps-3 text-muted">' +
                        '<li>As faturas são anuladas com nota de crédito.</li>' +
                        (plan.creditos_total > 0 ? '<li>' + agendaFmtEur(plan.creditos_total) + ' em créditos voltam para a cliente.</li>' : '') +
                        '<li>A marcação volta a «por pagar».</li>' +
                        '<li>Fica registado no histórico.</li>' +
                    '</ul>' +
                    alerts + stripeBox +
                    '<label class="form-label" for="annulPaymentReason">Motivo <span class="text-danger">*</span></label>' +
                    '<textarea class="form-control" id="annulPaymentReason" rows="2" maxlength="1000" placeholder="Ex.: pagamento registado na marcação errada"></textarea>' +
                '</div>' +
                '<div class="modal-footer">' +
                    '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>' +
                    '<button type="button" class="btn btn-danger" id="annulPaymentConfirmBtn">Anular pagamento</button>' +
                '</div>' +
            '</div></div>';
        document.body.appendChild(el);
        var modal = bootstrap.Modal.getOrCreateInstance(el);
        el.addEventListener('hidden.bs.modal', function() { modal.dispose(); el.remove(); });
        el.querySelector('#annulPaymentConfirmBtn').addEventListener('click', function() {
            var btn = this;
            var reason = String(el.querySelector('#annulPaymentReason').value || '').trim();
            if (!reason) {
                showToast('Indique o motivo da anulação.', 'error');
                el.querySelector('#annulPaymentReason').focus();
                return;
            }
            var refundBox = el.querySelector('#annulPaymentRefundStripe');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>A anular...';
            fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ reason: reason, refund_stripe: !!(refundBox && refundBox.checked) })
            })
                .then(function(r) { return r.json().then(function(d) { return { ok: r.ok, data: d }; }); })
                .then(function(res) {
                    if (!res.ok || !res.data || !res.data.success) {
                        btn.disabled = false;
                        btn.textContent = 'Anular pagamento';
                        showToast((res.data && (res.data.error || res.data.message)) || 'Não foi possível anular o pagamento.', 'error');
                        return;
                    }
                    modal.hide();
                    showToast(res.data.message || 'Pagamento anulado.', 'success');
                    (res.data.warnings || []).forEach(function(w) { showToast(w, 'warning'); });
                    agendaReloadEventDetail(eventId);
                })
                .catch(function() {
                    btn.disabled = false;
                    btn.textContent = 'Anular pagamento';
                    showToast('Erro de ligação.', 'error');
                });
        });
        modal.show();
    }

    document.addEventListener('click', function(e) {
        var btn = e.target.closest && e.target.closest('#eventDetailAnnulPaymentBtn');
        if (!btn) return;
        e.preventDefault();
        var idEl = document.getElementById('eventDetailEditId');
        agendaOpenAnnulPayment(idEl ? idEl.value : '');
    });

    document.addEventListener('click', function(e) {
        var btn = e.target.closest && e.target.closest('#eventDetailPaymentDetailsBtn');
        if (!btn) return;
        e.preventDefault();
        var idEl = document.getElementById('eventDetailEditId');
        agendaOpenPaymentDetails(idEl ? idEl.value : '');
    });

    function agendaIsBookingHoldEvent(ev) {
        return !!(ev && ev.extendedProps && ev.extendedProps.is_booking_hold);
    }

    /** Nome da cliente da reserva online; sem sessão iniciada no booking ainda não é conhecida. */
    function agendaHoldClientLabel(hp) {
        var name = String((hp && hp.client_name) || '').trim();
        return name || 'Cliente convidado(a)';
    }

    function agendaEscapeHoldText(s) {
        return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    /** Detalhe da reserva online com ligação para a ficha da cliente (só receção e admin recebem client_url). */
    function agendaShowBookingHoldInfo(hp) {
        var overlay = document.createElement('div');
        overlay.className = 'agenda-hold-confirm';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        var state = hp.in_payment
            ? 'Está a pagar este horário no booking online. Não é possível marcar por cima.'
            : 'Está a reservar este horário no booking online (até às ' + agendaHoldTimeLabel(hp.expires_at) + ').';
        overlay.innerHTML =
            '<div class="agenda-hold-confirm__box card shadow">' +
                '<div class="card-body">' +
                    '<h6 class="fw-semibold mb-1"><i class="ph-duotone ph-globe-hemisphere-west me-1"></i>Reserva online em curso</h6>' +
                    '<div class="fw-semibold mb-2">' + agendaEscapeHoldText(agendaHoldClientLabel(hp)) + '</div>' +
                    '<p class="small mb-1">' + agendaEscapeHoldText(state) + '</p>' +
                    (hp.service_name ? '<p class="small text-muted mb-3">' + agendaEscapeHoldText(hp.service_name) + '</p>' : '<div class="mb-3"></div>') +
                    '<div class="d-flex justify-content-end gap-2">' +
                        '<button type="button" class="btn btn-sm btn-outline-secondary" data-hold-close>Fechar</button>' +
                        '<a class="btn btn-sm btn-primary" target="_blank" rel="noopener" href="' + agendaEscapeHoldText(hp.client_url) + '">' +
                            '<i class="ph ph-user me-1"></i>Ver ficha</a>' +
                    '</div>' +
                '</div>' +
            '</div>';
        function close() {
            document.removeEventListener('keydown', onKey, true);
            overlay.remove();
        }
        function onKey(e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                close();
            }
        }
        overlay.addEventListener('click', function(e) {
            if (e.target === overlay || e.target.closest('[data-hold-close]') || e.target.closest('a')) close();
        });
        document.addEventListener('keydown', onKey, true);
        document.body.appendChild(overlay);
    }
    const agendaPerms = C.permissions || {};
    const isPrestadorStaff = !!agendaPerms.isPrestador;
    if (isPrestadorStaff && calendarEl) {
        calendarEl.classList.add('agenda-calendar--prestador');
    }
    // Classe no body: CSS mobile esconde «Prestador(a)» só neste papel (receção / posto mantém).
    if (isPrestadorStaff && document.body) {
        document.body.classList.add('agenda-role-prestador');
    }
    const canProcessPayments = agendaPerms.canProcessPayments !== false;
    const canUsePaymentDraft = agendaPerms.canUsePaymentDraft !== false;
    const canCreateMarcacao = agendaPerms.canCreateMarcacao !== false;
    const canCreateMarcacaoInPast = agendaPerms.canCreateMarcacaoInPast === true || !!C.currentUserIsAdmin;
    const personalTimeLimitStoreHours = C.personalTimeLimitStoreHours === true;
    const pastCreateGraceMinutesRaw = Number(C.pastCreateGraceMinutes);
    const PAST_CREATE_GRACE_MINUTES = Number.isFinite(pastCreateGraceMinutesRaw) && pastCreateGraceMinutesRaw >= 0
        ? pastCreateGraceMinutesRaw
        : 20;
    const canViewClientContacts = agendaPerms.canViewClientContacts !== false;
    const canViewClientProfile = agendaPerms.canViewClientProfile !== false;
    const crmPrivacyLockedUi = !!(document.body && document.body.classList.contains('crm-privacy-locked'));
    // Prestador: vê/edita (mascarado). Posto bloqueado: canViewClientContacts vem false do servidor,
    // mas no offcanvas deve ver/editar como o prestador (display mascarado + *_for_edit).
    const showClientProfileFields = canViewClientContacts || isPrestadorStaff || crmPrivacyLockedUi;
    const canEditClientContacts = canViewClientContacts || isPrestadorStaff || crmPrivacyLockedUi;
    const canViewInvoices = agendaPerms.canViewInvoices !== false;
    const canReassignMarcacao = agendaPerms.canReassignMarcacao !== false;
    const canChangeMarcacaoClient = agendaPerms.canChangeMarcacaoClient !== false;
    const canCancelOrMarkMarcacaoFalta = agendaPerms.canCancelOrMarkMarcacaoFalta !== false;
    const terminalReasons = C.terminalReasons || { faltou: [], cancelado: [] };
    const prestadorAllowedStatuses = Array.isArray(agendaPerms.prestadorAllowedStatuses)
        ? agendaPerms.prestadorAllowedStatuses
        : ['chegou', 'iniciado'];
    const prestadorEditableStatuses = Array.isArray(agendaPerms.prestadorEditableStatuses)
        ? agendaPerms.prestadorEditableStatuses
        : ['agendado', 'notificado', 'confirmado', 'chegou', 'iniciado'];

    function applyAgendaClientPrivacyUi(prefix) {
        var phoneEl = $id(prefix + 'ClientSelectedPhone');
        if (phoneEl) {
            phoneEl.classList.toggle('d-none', !showClientProfileFields);
        }
        var heroPhone = $id(prefix + 'ClientHeroPhone');
        if (heroPhone) {
            heroPhone.classList.toggle('d-none', !showClientProfileFields);
        }
        var phoneField = $id(prefix + 'ClientPhoneViewField');
        if (phoneField) {
            phoneField.classList.toggle('d-none', !showClientProfileFields);
        }
        var nifRow = document.querySelector('#' + prefix + 'ClientSelectedCard .agenda-oc-client-nif-row');
        if (nifRow) {
            nifRow.classList.toggle('d-none', !showClientProfileFields);
        }
        var nifEdit = $id(prefix + 'ClientNifEditBtn');
        if (nifEdit) {
            // No painel vertical o NIF edita-se via «Editar dados» / «Adicionar»; este botão é só legado inline.
            var card = $id(prefix + 'ClientSelectedCard');
            var isPanel = !!(card && card.classList.contains('agenda-oc-client-selected-card--panel'));
            if (isPanel) {
                nifEdit.classList.add('d-none');
            } else {
                nifEdit.classList.toggle('d-none', !canEditClientContacts);
            }
        }
        var nifInput = $id(prefix + 'ClientNifInput');
        if (nifInput) {
            // Valores mascarados (***123) quebram pattern=[0-9]* em campos hidden → "invalid form control is not focusable"
            if (!canEditClientContacts) {
                nifInput.value = '';
                nifInput.disabled = true;
            } else {
                nifInput.disabled = false;
            }
        }
        var nifSave = $id(prefix + 'ClientNifSaveBtn');
        if (nifSave) {
            nifSave.disabled = !canEditClientContacts;
        }
        var emailInput = $id(prefix + 'ClientEmailInput');
        if (emailInput) {
            if (!canEditClientContacts) {
                emailInput.value = '';
                emailInput.disabled = true;
            } else {
                emailInput.disabled = false;
            }
        }
        var phoneInput = $id(prefix + 'ClientPhoneInput');
        if (phoneInput) {
            if (!canEditClientContacts) {
                phoneInput.value = '';
                phoneInput.disabled = true;
            } else {
                phoneInput.disabled = false;
            }
        }
        var emailSave = $id(prefix + 'ClientEmailSaveBtn');
        if (emailSave) {
            emailSave.disabled = !canEditClientContacts;
        }
        var birthInput = $id(prefix + 'ClientBirthDateInput');
        if (birthInput) {
            if (!canEditClientContacts) {
                birthInput.value = '';
                birthInput.disabled = true;
            } else {
                birthInput.disabled = false;
            }
        }
        var birthSave = $id(prefix + 'ClientBirthDateSaveBtn');
        if (birthSave) {
            birthSave.disabled = !canEditClientContacts;
        }
        var emailField = $id(prefix + 'ClientEmailViewField')
            || (emailInput && emailInput.closest('.agenda-oc-client-panel__field'));
        if (emailField) {
            emailField.classList.toggle('d-none', !showClientProfileFields);
        }
        var birthField = $id(prefix + 'ClientBirthDateViewField')
            || (birthInput && birthInput.closest('.agenda-oc-client-panel__field'));
        if (birthField) {
            birthField.classList.toggle('d-none', !showClientProfileFields);
        }
        var origemField = $id(prefix + 'ClientOrigemViewField');
        if (origemField) {
            origemField.classList.toggle('d-none', !showClientProfileFields);
        }
        var profissaoField = $id(prefix + 'ClientProfissaoViewField');
        if (profissaoField) {
            profissaoField.classList.toggle('d-none', !showClientProfileFields);
        }
        var allergiesField = $id(prefix + 'ClientAllergiesViewField');
        if (allergiesField) {
            allergiesField.classList.toggle('d-none', !showClientProfileFields);
        }
        var nationalityField = $id(prefix + 'ClientNationalityViewField');
        if (nationalityField) {
            nationalityField.classList.toggle('d-none', !showClientProfileFields);
        }
        var preferredScheduleField = $id(prefix + 'ClientPreferredScheduleViewField');
        if (preferredScheduleField) {
            preferredScheduleField.classList.toggle('d-none', !showClientProfileFields);
        }
        [
            prefix + 'ClientPhoneAddBtn',
            prefix + 'ClientEmailAddBtn',
            prefix + 'ClientBirthDateAddBtn',
            prefix + 'ClientNifAddBtn',
            prefix + 'ClientOrigemAddBtn',
            prefix + 'ClientProfissaoAddBtn',
            prefix + 'ClientNationalityAddBtn',
            prefix + 'ClientPreferredScheduleAddBtn',
            prefix + 'ClientAllergiesAddBtn'
        ].forEach(function(id) {
            var btn = $id(id);
            if (!btn) return;
            var fieldKey = null;
            if (id.indexOf('Phone') !== -1) fieldKey = 'phone';
            else if (id.indexOf('Email') !== -1) fieldKey = 'email';
            else if (id.indexOf('BirthDate') !== -1) fieldKey = 'birth_date';
            else if (id.indexOf('Nif') !== -1) fieldKey = 'nif';
            else if (id.indexOf('Origem') !== -1) fieldKey = 'origem';
            else if (id.indexOf('Profissao') !== -1) fieldKey = 'profissao';
            else if (id.indexOf('Nationality') !== -1) fieldKey = 'nationality';
            else if (id.indexOf('PreferredSchedule') !== -1) fieldKey = 'preferred_schedule';
            else if (id.indexOf('Allergies') !== -1) fieldKey = 'allergies';
            var editable = fieldKey ? agendaOcProfileFieldEditable(fieldKey) : canEditClientContacts;
            btn.disabled = !editable;
            if (!editable) {
                btn.classList.add('d-none');
            }
            // Com permissão, a visibilidade «Adicionar» vs valor fica a cargo do fill/display.
        });
        AGENDA_OC_PROFILE_FIELD_KEYS.forEach(function(fieldKey) {
            var textEl = $id(prefix + 'ClientSelected' + agendaOcProfileFieldSuffix(fieldKey));
            if (!textEl) return;
            var locked = !agendaOcProfileFieldEditable(fieldKey);
            textEl.classList.toggle('agenda-oc-client-panel__value-text--readonly', locked);
            textEl.tabIndex = locked ? -1 : 0;
            if (locked) {
                textEl.removeAttribute('role');
            } else {
                textEl.setAttribute('role', 'button');
            }
        });
        if (!canEditClientContacts) {
            agendaOcExitAllProfileInlineEdits(prefix);
        }
        [
            prefix + 'ClientPhoneInput',
            prefix + 'ClientEmailInput',
            prefix + 'ClientOrigemInput',
            prefix + 'ClientProfissaoInput',
            prefix + 'ClientNationalityInput',
            prefix + 'ClientPreferredScheduleInput',
            prefix + 'ClientAllergiesInput'
        ].forEach(function(id) {
            var el = $id(id);
            if (!el) return;
            if (!canEditClientContacts) {
                if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') {
                    el.value = '';
                }
                el.disabled = true;
            } else {
                el.disabled = false;
            }
        });
        var profileFooter = null;
        var profile = $id(prefix + 'ClientProfileLink');
        if (profile) {
            profile.classList.toggle('d-none', crmPrivacyLockedUi || !canViewClientProfile);
            profileFooter = profile.closest('.agenda-oc-client-panel__profile-footer');
            if (profileFooter) {
                profileFooter.classList.toggle('d-none', crmPrivacyLockedUi || !canViewClientProfile);
            }
        }
        var marcacoes = $id(prefix + 'ClientMarcacoesLink');
        if (marcacoes) {
            marcacoes.classList.add('d-none');
        }
        agendaSetClientProfileLinks(prefix, agendaCurrentClientIdForPrefix(prefix));
        agendaOcSyncPrestadorClientActionButtons(prefix);
        // Prestador: telm/email só leitura no painel.
        if (isPrestadorStaff) {
            [prefix + 'ClientPhoneInput', prefix + 'ClientEmailInput'].forEach(function(id) {
                var el = $id(id);
                if (!el) return;
                el.disabled = true;
                el.classList.add('d-none');
            });
        }
    }

    function agendaNifInputValue(raw) {
        var s = String(raw || '').trim();
        if (!s || s.indexOf('*') !== -1) return '';
        return s.replace(/\D+/g, '');
    }
    /** NIF real para o input de edição (nif_for_payment se mascarado na UI). */
    function agendaNifEditValue(client) {
        if (!client) return '';
        var real = agendaNifInputValue(client.nif_for_payment);
        if (real) return real;
        return agendaNifInputValue(client.nif);
    }
    /** Telemóvel real para edição (phone_for_payment se mascarado). */
    function agendaPhoneEditValue(client) {
        if (!client) return '';
        var real = String(client.phone_for_payment || '').trim();
        if (real && real.indexOf('*') === -1) return real;
        var phone = String(client.phone || '').trim();
        if (phone && phone.indexOf('*') === -1) return phone;
        return '';
    }
    /** Email real para edição (email_for_edit se mascarado). */
    function agendaEmailEditValue(client) {
        if (!client) return '';
        var real = String(client.email_for_edit || '').trim();
        if (real && real.indexOf('*') === -1) return real;
        var email = String(client.email || '').trim();
        if (email && email.indexOf('*') === -1) return email;
        return '';
    }
    function agendaOcProfileFieldEditable(fieldKey) {
        // Prestador: vê telm/email mascarados e o nome, sem os editar.
        if (isPrestadorStaff && (fieldKey === 'phone' || fieldKey === 'email' || fieldKey === 'name')) {
            return false;
        }
        return !!canEditClientContacts;
    }

    /** Prestador: sem «ver ficha» nem «trocar cliente». */
    function agendaOcSyncPrestadorClientActionButtons(prefix) {
        if (!isPrestadorStaff) return;
        var profileIcon = $id(prefix + 'ClientProfileIconLink');
        var profileLink = $id(prefix + 'ClientProfileLink');
        var changeBtn = $id(prefix + 'ClientEditBtn');
        if (profileIcon) profileIcon.classList.add('d-none');
        if (profileLink) profileLink.classList.add('d-none');
        if (changeBtn) changeBtn.classList.add('d-none');
        var profileFooter = profileLink && profileLink.closest('.agenda-oc-client-panel__profile-footer');
        if (profileFooter) profileFooter.classList.add('d-none');
    }

    function agendaCurrentClientIdForPrefix(prefix) {
        if (prefix === 'agendaOc' && agendaOcSelectedClient) {
            return String(agendaOcSelectedClient.id || '');
        }
        if (prefix === 'eventDetailOc' && eventDetailSelectedClient) {
            return String(eventDetailSelectedClient.id || '');
        }
        return '';
    }

    function agendaSetClientProfileLinks(prefix, clientId) {
        var id = String(clientId || '').trim();
        var base = String(clientesBaseUrl || '').replace(/\/$/, '');
        var url = (base && id) ? (base + '/' + encodeURIComponent(id)) : '';
        var marcacoesUrl = url ? (url + '#tab-marcacoes') : '';
        var canLink = !crmPrivacyLockedUi && !isPrestadorStaff && canViewClientProfile && !!url;
        var hideProfileButton = crmPrivacyLockedUi || isPrestadorStaff || !canViewClientProfile;
        // Mobile: novo separador evita bfcache/reload que esvazia data/hora/cliente no offcanvas.
        var openInNewTab = false;
        try {
            openInNewTab = !!(window.matchMedia && window.matchMedia('(max-width: 991.98px)').matches);
        } catch (e) { openInNewTab = false; }

        [
            prefix + 'ClientProfileLink',
            prefix + 'ClientProfileIconLink',
            prefix + 'ClientMarcacoesLink',
            prefix + 'ClientProfileAvatarLink'
        ].forEach(function(elementId) {
            var el = $id(elementId);
            if (!el) return;

            if (
                elementId === prefix + 'ClientProfileLink'
                || elementId === prefix + 'ClientProfileIconLink'
                || elementId === prefix + 'ClientMarcacoesLink'
            ) {
                if (canLink) {
                    el.setAttribute('href', elementId === prefix + 'ClientMarcacoesLink' ? marcacoesUrl : url);
                    if (openInNewTab) {
                        el.setAttribute('target', '_blank');
                        el.setAttribute('rel', 'noopener noreferrer');
                    } else {
                        el.removeAttribute('target');
                        el.removeAttribute('rel');
                    }
                } else {
                    el.removeAttribute('href');
                    el.removeAttribute('target');
                    el.removeAttribute('rel');
                }
                el.classList.toggle('d-none', hideProfileButton);
                return;
            }

            if (canLink) {
                el.setAttribute('href', url);
                if (openInNewTab) {
                    el.setAttribute('target', '_blank');
                    el.setAttribute('rel', 'noopener noreferrer');
                } else {
                    el.removeAttribute('target');
                    el.removeAttribute('rel');
                }
                el.classList.remove('agenda-oc-client-card__profile-link--static');
                el.removeAttribute('aria-disabled');
                el.setAttribute('title', 'Ver ficha do cliente');
            } else {
                el.removeAttribute('href');
                el.removeAttribute('target');
                el.removeAttribute('rel');
                el.classList.add('agenda-oc-client-card__profile-link--static');
                el.setAttribute('aria-disabled', 'true');
                el.removeAttribute('title');
            }
        });
    }

    function eventDetailHasPersistedId() {
        var fromInput = $id('eventDetailEditId') && $id('eventDetailEditId').value;
        var fromData = eventDetailCurrentData && eventDetailCurrentData.id;
        return !!String(fromInput || fromData || '').trim();
    }

    function eventDetailMarcacaoClientLocked() {
        return !canChangeMarcacaoClient && eventDetailHasPersistedId();
    }

    function lockAgendaMemberSelectIfNeeded(selectEl, choicesInstance) {
        if (!selectEl || canReassignMarcacao) {
            return;
        }
        selectEl.disabled = true;
        if (choicesInstance && typeof choicesInstance.disable === 'function') {
            choicesInstance.disable();
        }
        if (selectEl.nextElementSibling && selectEl.nextElementSibling.classList && selectEl.nextElementSibling.classList.contains('choices')) {
            selectEl.nextElementSibling.style.pointerEvents = 'none';
            selectEl.nextElementSibling.style.opacity = '0.7';
        }
    }

    let allResources = [];
    let consultantFilterIds = [];
    let currentViewMode = 'consultant';
    let selectedConsultantId = '';
    let eventDetailModalLoading = false;
    /** Offcanvas ainda a preencher (API + serviços do prestador). */
    var eventDetailOcHydrating = false;
    var eventDetailOcHydrateGeneration = 0;
    var eventDetailOcServicesRequestSeq = 0;

    function eventDetailOffcanvasIsVisible() {
        var el = $id('eventDetailEditModal');
        return !!(el && el.classList.contains('show'));
    }

    function eventDetailIsStillHydrating() {
        return eventDetailOcHydrating || eventDetailModalLoading;
    }

    function eventDetailBeginOcHydrate() {
        eventDetailOcHydrating = true;
        eventDetailOcHydrateGeneration += 1;
        return eventDetailOcHydrateGeneration;
    }

    function eventDetailAbortOcHydrate() {
        eventDetailOcHydrateGeneration += 1;
        eventDetailOcServicesRequestSeq += 1;
        eventDetailOcHydrating = false;
        eventDetailModalLoading = false;
    }

    function eventDetailCancelPendingEventLoads() {
        eventDetailAbortOcHydrate();
    }

    function eventDetailFinishOcHydrate(generation) {
        if (generation !== eventDetailOcHydrateGeneration) {
            return false;
        }
        if (!eventDetailOffcanvasIsVisible()) {
            eventDetailOcHydrating = false;
            eventDetailModalLoading = false;
            return false;
        }
        eventDetailOcHydrating = false;
        eventDetailModalLoading = false;
        return true;
    }
    /** Pendente após revert no arrastar/redimensionar (marcação com cliente → modal de confirmação). */
    let agendaDragPending = null;
    /** true quando o modal de confirmação fechou após Guardar/Atualizar com sucesso — evita revert ao arrastar. */
    let agendaDragConfirmSucceeded = false;
    /** Tipo da vista atual; usado em callbacks do FullCalendar que correm antes de `calendar` existir (evita TDZ). */
    let agendaCurrentViewType = 'resourceTimeGridDay';

    const AGENDA_SLOT_STORAGE_KEY = 'agendaSlot24h';
    function readAgendaSlot24hPreference() {
        try {
            return localStorage.getItem(AGENDA_SLOT_STORAGE_KEY) === '1';
        } catch (e) {
            return false;
        }
    }
    var STORE_WEEKLY_SCHEDULE = C.storeWeeklySchedule || null;
    var DEFAULT_STORE_DAY = { enabled: true, start: '09:00', end: '20:00' };
    /** Alinhado com PHP filter_var(FILTER_VALIDATE_BOOLEAN) — evita tratar "0" como ativo. */
    function parseScheduleDayEnabled(raw) {
        if (raw === false || raw === 0 || raw === '0' || raw === 'false' || raw === 'off' || raw === 'no') {
            return false;
        }
        if (raw === true || raw === 1 || raw === '1' || raw === 'true' || raw === 'on' || raw === 'yes') {
            return true;
        }
        if (raw === null || raw === undefined || raw === '') {
            return false;
        }

        return !!raw;
    }
    function getStoreDayConfig(d) {
        if (!(d instanceof Date) || isNaN(d.getTime())) return DEFAULT_STORE_DAY;
        var key = weekKeyFromDate(d);
        var cfg = STORE_WEEKLY_SCHEDULE && STORE_WEEKLY_SCHEDULE[key];
        if (!cfg || typeof cfg !== 'object') {
            if (key === 'sun') return { enabled: false, start: '09:00', end: '20:00' };
            return DEFAULT_STORE_DAY;
        }
        return {
            enabled: parseScheduleDayEnabled(cfg.enabled),
            start: cfg.start || DEFAULT_STORE_DAY.start,
            end: cfg.end || DEFAULT_STORE_DAY.end
        };
    }
    function agendaVisibleSlotTimeBounds() {
        var r = getAgendaSlotRange(agendaSlot24hEnabled);
        var start = String(r.min || '09:00:00').slice(0, 5);
        var end = String(r.max || '20:00:00').slice(0, 5);

        return { start: start, end: end };
    }
    function getStoreDayWindowStrings(d) {
        var cfg = getStoreDayConfig(d);
        if (!cfg.enabled) return null;
        return { start: cfg.start, end: cfg.end };
    }
    function tempoPessoalSelectedDate() {
        var dateStr = ($id('tempoPessoalDateInput')?.value || '').trim();
        if (dateStr) {
            return parseAgendaLocalDate(dateStr);
        }
        var startStr = $id('tempoPessoalStart')?.value || '';
        if (startStr) {
            var d = parseAgendaLocalDateTime(startStr);
            if (d && !isNaN(d.getTime())) return d;
        }
        return null;
    }
    function tempoPessoalStoreHoursOptionBounds(isEndTime) {
        if (!personalTimeLimitStoreHours) return null;
        var d = tempoPessoalSelectedDate();
        if (!d || isNaN(d.getTime())) return null;
        var window = getStoreDayWindowStrings(d);
        if (!window) return { closed: true };
        var minM = timeStrToMinutes(window.start);
        var maxM = timeStrToMinutes(window.end);
        if (isEndTime) {
            var startLabel = ($id('tempoPessoalStartTimeToggle')?.textContent || '').trim();
            if (startLabel && startLabel !== '…') {
                minM = Math.max(minM, timeStrToMinutes(startLabel) + 15);
            }
        }
        return { minMinutes: minM, maxMinutes: maxM };
    }
    function tempoPessoalClampTimesToStoreHours() {
        if (!personalTimeLimitStoreHours) return;
        TempoPessoal.syncHiddenFromInputs();
        var d = tempoPessoalSelectedDate();
        if (!d || isNaN(d.getTime())) return;
        var window = getStoreDayWindowStrings(d);
        if (!window) return;
        var minM = timeStrToMinutes(window.start);
        var maxM = timeStrToMinutes(window.end);
        var startStr = $id('tempoPessoalStart')?.value || '';
        var endStr = $id('tempoPessoalEnd')?.value || '';
        if (!startStr) return;
        var start = parseAgendaLocalDateTime(startStr);
        var end = endStr ? parseAgendaLocalDateTime(endStr) : null;
        if (!start || isNaN(start.getTime())) return;
        var startM = start.getHours() * 60 + start.getMinutes();
        var endM = end && !isNaN(end.getTime()) ? (end.getHours() * 60 + end.getMinutes()) : (startM + 60);
        if (startM < minM) startM = minM;
        if (startM > maxM) startM = maxM;
        if (endM < startM + 15) endM = Math.min(maxM, startM + 15);
        if (endM > maxM) endM = maxM;
        if (endM <= startM) endM = Math.min(maxM, startM + 15);
        var pad = function(n) { return String(n).padStart(2, '0'); };
        var ymd = start.getFullYear() + '-' + pad(start.getMonth() + 1) + '-' + pad(start.getDate());
        var st = minutesToTimeStr(startM);
        var et = minutesToTimeStr(endM);
        $id('tempoPessoalStart').value = ymd + 'T' + st;
        $id('tempoPessoalEnd').value = ymd + 'T' + et;
        $id('tempoPessoalStartTimeToggle').textContent = st;
        $id('tempoPessoalEndTimeToggle').textContent = et;
    }
    function getAgendaSlotRange(is24h) {
        if (is24h) {
            return { min: '00:00:00', max: '24:00:00' };
        }
        var minStr = C.agendaSlotMin || '09:00';
        var maxStr = C.agendaSlotMax || '20:00';
        return { min: minStr + ':00', max: maxStr + ':00' };
    }
    let agendaSlot24hEnabled = readAgendaSlot24hPreference();
    var initialAgendaSlots = getAgendaSlotRange(agendaSlot24hEnabled);
    function isAgendaMobileViewport() {
        return window.matchMedia('(max-width: 991.98px)').matches;
    }

    function viewSupportsConsultantFilter(viewType) {
        return viewType === 'resourceTimeGridDay' || viewType === 'timeGridWeek' || viewType === 'timeGridThreeDay';
    }
    function isResourceTimeGridDayView(viewType) {
        return viewType === 'resourceTimeGridDay';
    }

    /** Primeiro nome (primeira palavra) para cabeçalhos de coluna das técnicas. */
    function agendaTechnicianFirstName(fullName) {
        if (fullName == null || typeof fullName !== 'string') return '';
        var t = fullName.trim();
        if (!t) return '';
        var parts = t.split(/\s+/u);
        return parts[0] || t;
    }

    const DAYS_SHORT = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
    const DAYS_LONG = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
    const MONTHS_SHORT = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
    const MONTHS_LONG = ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];

    const STATUS_LABELS = {
        agendado: 'Agendado',
        notificado: 'Notificado',
        confirmado: 'Confirmado',
        chegou: 'Chegou',
        iniciado: 'Iniciado',
        terminado: 'Terminado',
        faltou: 'Faltou',
        cancelado: 'Cancelado',
        anulado: 'Anulado',
        completo: 'Pago'
    };
    /** Remix Icon fill (sólido); carregar remixicon.css na vista agenda. */
    const STATUS_ICONS = {
        agendado: 'ri-time-fill agenda-status-icon-agendado',
        notificado: 'ri-notification-3-fill agenda-status-icon-notificado',
        confirmado: 'ri-notification-3-fill agenda-status-icon-confirmado',
        chegou: 'ri-map-pin-fill agenda-status-icon-chegou',
        iniciado: 'ri-play-fill agenda-status-icon-iniciado',
        terminado: 'ri-checkbox-circle-fill agenda-status-icon-confirmado',
        faltou: 'ri-forbid-fill',
        cancelado: 'ri-close-circle-fill',
        anulado: 'ri-close-circle-fill',
        completo: 'ri-checkbox-circle-fill agenda-status-icon-confirmado'
    };

    /**
     * Sync UI do select de estado (nova marcação / detalhe).
     * @param {string} prefix 'eventDetail' | 'agendaOc'
     * @param {string} statusVal
     * @param {{ allowTerminal?: boolean }} [opts]
     */
    function marcacaoSyncStatusSelect(prefix, statusVal, opts) {
        opts = opts || {};
        var allowTerminal = opts.allowTerminal !== false;
        var statusInput = $id(prefix + 'Status');
        var labelEl = $id(prefix + 'StatusLabel');
        var iconEl = $id(prefix + 'StatusIcon');
        var toggleBtn = $id(prefix + 'StatusDropdownBtn');
        var menu = $id(prefix + 'StatusMenu');
        var status = String(statusVal || 'agendado');
        var locked = (status === 'completo' || status === 'faltou' || status === 'cancelado' || status === 'anulado');
        if (statusInput) statusInput.value = status;
        if (labelEl) labelEl.textContent = STATUS_LABELS[status] || status;
        if (iconEl) {
            var ic = iconEl.querySelector('i');
            if (ic) ic.className = STATUS_ICONS[status] || 'ri-time-fill agenda-status-icon-agendado';
        }
        if (toggleBtn) {
            toggleBtn.disabled = !!locked;
            toggleBtn.classList.toggle('is-locked', !!locked);
            if (locked) toggleBtn.dataset.statusLocked = '1';
            else delete toggleBtn.dataset.statusLocked;
        }
        if (menu) {
            menu.querySelectorAll('.event-detail-status-opt').forEach(function(opt) {
                var val = opt.getAttribute('data-status') || '';
                var isTerminalAction = opt.getAttribute('data-terminal-action') === '1';
                var hide = false;
                if (locked) {
                    hide = true;
                } else if (isTerminalAction) {
                    hide = !allowTerminal || !canCancelOrMarkMarcacaoFalta;
                } else if (isPrestadorStaff && prestadorAllowedStatuses.indexOf(val) === -1) {
                    hide = true;
                }
                var li = opt.closest('li');
                if (li) li.classList.toggle('d-none', hide);
                else opt.classList.toggle('d-none', hide);
            });
            var divider = menu.querySelector('.dropdown-divider');
            if (divider && divider.closest('li')) {
                var anyTerminalVisible = Array.prototype.some.call(
                    menu.querySelectorAll('.event-detail-status-opt[data-terminal-action="1"]'),
                    function(o) { return !o.closest('li')?.classList.contains('d-none'); }
                );
                divider.closest('li').classList.toggle('d-none', !anyTerminalVisible || locked);
            }
        }
    }

    /** Hora de chegada (registada pelo servidor ao passar a «Chegou»). */
    function eventDetailSyncArrivedAt(iso) {
        var el = $id('eventDetailArrivedAt');
        if (!el) return;
        var d = iso ? new Date(iso) : null;
        if (!d || isNaN(d.getTime())) {
            el.textContent = '';
            el.classList.add('d-none');
            return;
        }
        var hh = String(d.getHours()).padStart(2, '0');
        var mm = String(d.getMinutes()).padStart(2, '0');
        var dd = String(d.getDate()).padStart(2, '0');
        var mo = String(d.getMonth() + 1).padStart(2, '0');
        el.textContent = 'Chegou às ' + hh + ':' + mm + ' (' + dd + '/' + mo + ')';
        el.classList.remove('d-none');
    }

    /** Cancelada / falta: motivo por baixo do estado (CalendarController::terminalInfo). */
    function eventDetailSyncTerminalInfo(info) {
        var box = $id('eventDetailTerminalInfo');
        if (!box) return;
        if (!info) {
            box.classList.add('d-none');
            return;
        }
        var set = function(id, text) {
            var el = $id(id);
            if (!el) return;
            el.textContent = text || '';
            el.classList.toggle('d-none', !text);
        };
        $id('eventDetailTerminalReason').textContent = info.reason || 'Sem motivo registado';
        set('eventDetailTerminalMeta', (info.meta || []).join(' · '));
        set('eventDetailTerminalNotes', info.notes ? 'Nota: ' + info.notes : '');
        box.classList.remove('d-none');
    }

    function eventDetailSyncStatusSelect(statusVal) {
        marcacaoSyncStatusSelect('eventDetail', statusVal, { allowTerminal: true });
    }

    function agendaOcSyncStatusSelect(statusVal) {
        marcacaoSyncStatusSelect('agendaOc', statusVal, { allowTerminal: false });
    }

    /** Ícone no cartão da grelha: terminado/completo → euro ou ficheiro conforme pagamento/fatura. */
    function agendaResolveEventStatusIcon(extProps) {
        var props = extProps || {};
        if ((props.event_type || '') === 'tempo_pessoal') {
            return props.personal_time_type?.icon ? ('ph ' + props.personal_time_type.icon) : 'ph ph-clock';
        }
        var status = String(props.status || 'agendado').toLowerCase();
        var baseIcon = props.status_icon || STATUS_ICONS[status] || 'ri-time-fill agenda-status-icon-agendado';
        if (status !== 'terminado' && status !== 'completo') {
            return baseIcon;
        }
        if (!!props.invoice_settled) {
            return 'ri-money-euro-circle-fill agenda-status-icon-pago';
        }
        return 'ri-money-euro-circle-fill agenda-status-icon-por-pagar';
    }

    function agendaFcEventPaymentIconsHtml(extProps, locked) {
        var invoiceSettled = !!extProps.invoice_settled;
        var pendingFinal = !!extProps.pending_final_invoice;
        var paymentIcon = agendaResolveEventStatusIcon(extProps);
        var paymentTitle = agendaPaymentStatusIconTitle(extProps).replace(/"/g, '&quot;');
        var btnClass = locked
            ? 'agenda-event-status-icon-btn fc-event-status-locked'
            : 'agenda-event-status-icon-btn';
        var btnAttrs = locked ? '' : ' role="button" tabindex="-1"';
        var html = '<span class="agenda-fc-event-payment-icons d-inline-flex align-items-center flex-shrink-0">';
        html += '<span class="' + btnClass + '"' + btnAttrs + ' title="' + paymentTitle + '">';
        html += '<i class="' + paymentIcon + ' fc-event-status-icon" aria-hidden="true"></i></span>';
        if (invoiceSettled && pendingFinal) {
            html += '<span class="agenda-fc-event-pending-invoice-wrap" title="Falta emitir fatura final" aria-hidden="true">';
            html += '<i class="ri-error-warning-fill agenda-fc-event-pending-invoice-icon" aria-hidden="true"></i></span>';
        }
        html += '</span>';
        return html;
    }

    function agendaPaymentStatusIconTitle(extProps) {
        var props = extProps || {};
        if (!props.invoice_settled) {
            return 'Por pagar';
        }
        if (props.pending_final_invoice) {
            return 'Falta emitir fatura final';
        }
        return 'Pago';
    }

    const HOLIDAYS_PT_NAMES = (function() {
        var map = {};
        var named = C.nationalHolidayNamesPt || {};
        Object.keys(named).forEach(function(k) {
            var ymd = String(k || '').slice(0, 10);
            if (ymd) map[ymd] = String(named[k] || '');
        });
        (C.nationalHolidaysPt || []).forEach(function(d) {
            var ymd = String(d || '').slice(0, 10);
            if (ymd && !map[ymd]) map[ymd] = '';
        });
        return map;
    })();
    const HOLIDAYS_PT_SET = new Set(Object.keys(HOLIDAYS_PT_NAMES));
    function agendaDateToYmdLocal(d) {
        if (!(d instanceof Date) || isNaN(d.getTime())) return '';
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    function isNationalHolidayPtAtDate(d) {
        var ymd = agendaDateToYmdLocal(d);
        return !!(ymd && HOLIDAYS_PT_SET.has(ymd));
    }
    function nationalHolidayNameForYmd(ymd) {
        var key = String(ymd || '').slice(0, 10);
        return key && HOLIDAYS_PT_NAMES[key] ? HOLIDAYS_PT_NAMES[key] : '';
    }
    function agendaParseDayHeaderDate(arg) {
        if (!arg || !arg.date) return null;
        var dateObj = arg.date;
        var d = null;
        if (dateObj.marker) {
            d = new Date(dateObj.marker);
        } else if (dateObj.year !== undefined && dateObj.month !== undefined && dateObj.day !== undefined) {
            d = new Date(dateObj.year, dateObj.month, dateObj.day);
        } else if (dateObj instanceof Date) {
            d = dateObj;
        }
        if (!d || isNaN(d.getTime())) return null;
        return d;
    }
    function agendaFormatDayHeaderLabel(arg) {
        var days = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        var daysLong = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
        var d = agendaParseDayHeaderDate(arg);
        if (!d) return '';
        var dayIndex = d.getDay();
        var currentView = (arg && arg.view && arg.view.type) || agendaCurrentViewType;
        if (currentView === 'dayGridMonth') {
            return dayIndex >= 0 && dayIndex <= 6 ? days[dayIndex] : '';
        }
        var dayNumber = d.getDate();
        if (dayIndex >= 0 && dayIndex <= 6 && dayNumber >= 1 && dayNumber <= 31) {
            return daysLong[dayIndex] + ' ' + dayNumber;
        }
        return '';
    }
    function applyHolidayClassesToTimeGridColumns() {
        if (!calendarEl) return;
        calendarEl.querySelectorAll('.fc-timegrid-col[data-date]').forEach(function(col) {
            var ymd = String(col.getAttribute('data-date') || '').slice(0, 10);
            if (ymd && HOLIDAYS_PT_SET.has(ymd)) {
                col.classList.add('agenda-day-holiday');
            } else {
                col.classList.remove('agenda-day-holiday');
            }
        });
    }
    /** Faixa fina acima da grelha (vista Dia com técnicas) com o nome do feriado. */
    function syncAgendaHolidayBanner() {
        if (!calendarEl || !calendar || !calendar.view) return;
        var harness = calendarEl.querySelector('.fc-view-harness');
        if (!harness || !harness.parentNode) return;

        var banner = calendarEl.querySelector('.agenda-holiday-banner');
        if (!banner) {
            banner = document.createElement('div');
            banner.className = 'agenda-holiday-banner';
            banner.setAttribute('role', 'status');
            banner.setAttribute('hidden', '');
            banner.innerHTML = '<span class="agenda-holiday-banner__eyebrow">Feriado</span>'
                + '<span class="agenda-holiday-banner__name"></span>';
            harness.parentNode.insertBefore(banner, harness);
        }

        var view = calendar.view;
        var show = false;
        var name = '';
        if (view.type === 'resourceTimeGridDay') {
            var ymd = agendaDateToYmdLocal(view.currentStart || view.activeStart);
            name = nationalHolidayNameForYmd(ymd);
            show = !!name;
        }

        var nameEl = banner.querySelector('.agenda-holiday-banner__name');
        if (nameEl) nameEl.textContent = name;
        banner.hidden = !show;
        banner.classList.toggle('is-visible', show);
        calendarEl.classList.toggle('agenda-has-holiday-banner', show);
    }
    /** Fora do horário efetivo do membro (loja + extensão do horário da técnica). */
    function isMemberUnavailableSlotAt(date, userId) {
        if (!userId || !(date instanceof Date) || isNaN(date.getTime())) return false;

        return isOutsideEffectiveHoursAtDate(date, userId);
    }
    function applyMemberUnavailableClassesToTimeGridSlots() {
        if (!calendarEl) return;
        calendarEl.querySelectorAll('[data-slot-date]').forEach(function(slotEl) {
            // Em vista por recurso, o slot/célula costuma trazer data-resource-id.
            // Em vistas sem recurso, usa o consultor filtrado (se existir).
            var host = slotEl.closest('[data-resource-id]');
            var uid = host && host.getAttribute ? String(host.getAttribute('data-resource-id') || '') : '';
            if (!uid) uid = selectedConsultantId || '';
            var dt = slotEl.getAttribute('data-slot-date');
            var d = dt ? new Date(dt) : null;
            slotEl.classList.toggle('agenda-slot-member-unavailable', isMemberUnavailableSlotAt(d, uid));
        });
    }
    var agendaMemberSlotClassRaf = null;
    function scheduleApplyMemberUnavailableClasses() {
        if (agendaMemberSlotClassRaf != null) return;
        agendaMemberSlotClassRaf = requestAnimationFrame(function() {
            agendaMemberSlotClassRaf = null;
            applyMemberUnavailableClassesToTimeGridSlots();
        });
    }
    function pad2(n) {
        return String(n).padStart(2, '0');
    }
    /** Rótulos da coluna de horas: 13:00, :15, :30, :45 */
    function agendaSlotLabelContent(arg) {
        if (!arg || !arg.date) {
            return { html: '' };
        }
        var mins = arg.date.getMinutes();
        var text = mins === 0
            ? pad2(arg.date.getHours()) + ':00'
            : ':' + pad2(mins);
        var cls = mins === 0 ? 'agenda-slot-label-hour' : 'agenda-slot-label-quarter';

        return { html: '<span class="agenda-slot-label ' + cls + '">' + text + '</span>' };
    }
    function formatLocalYmd(d) {
        return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
    }
    function addDaysLocal(d, days) {
        var x = new Date(d.getTime());
        x.setDate(x.getDate() + days);

        return x;
    }
    /**
     * Membro fora do horário efetivo (pode ultrapassar o fecho da loja se a técnica trabalhar mais tarde).
     */
    function generateMemberUnavailableBackgroundEvents(info, viewType) {
        if (!C.memberWeeklySchedules) return [];
        if (!(viewType.indexOf('timeGrid') !== -1 || viewType.indexOf('resourceTimeGrid') !== -1)) return [];

        var out = [];
        var start = new Date(info.start);
        var end = new Date(info.end);
        if (isNaN(start.getTime()) || isNaN(end.getTime())) return out;
        start.setHours(0, 0, 0, 0);
        end.setHours(0, 0, 0, 0);

        var memberIds = [];
        if (viewType === 'resourceTimeGridDay') {
            memberIds = Object.keys(C.memberWeeklySchedules || {});
        } else if (selectedConsultantId) {
            memberIds = [String(selectedConsultantId)];
        } else {
            return out;
        }

        function clipMemberBgSegment(segStart, segEnd) {
            var s = segStart < grid.start ? grid.start : segStart;
            var e = segEnd > grid.end ? grid.end : segEnd;
            if (s >= e) return null;

            return { start: s, end: e };
        }

        function pushMemberBg(uid, ymd, segmentKey, segStart, segEnd) {
            var clipped = clipMemberBgSegment(segStart, segEnd);
            if (!clipped) return;
            out.push({
                id: 'member-unavail|' + uid + '|' + ymd + '|' + segmentKey,
                start: ymd + 'T' + clipped.start + ':00',
                end: ymd + 'T' + clipped.end + ':00',
                display: 'background',
                className: ['agenda-member-unavailable-bg'],
                resourceId: viewType === 'resourceTimeGridDay' ? String(uid) : undefined,
            });
        }

        var grid = agendaVisibleSlotTimeBounds();

        memberIds.forEach(function(uid) {
            var sched = C.memberWeeklySchedules[String(uid)];
            if (!sched) return;
            var day = new Date(start.getTime());
            while (day < end) {
                var key = weekKeyFromDate(day);
                var cfg = sched[key];
                var ymd = formatLocalYmd(day);

                if (!cfg || !parseScheduleDayEnabled(cfg.enabled)) {
                    pushMemberBg(uid, ymd, 'all', grid.start, grid.end);
                } else {
                    var startTime = String(cfg.start || '00:00');
                    var endTime = String(cfg.end || '24:00');
                    if (startTime > grid.start) {
                        pushMemberBg(uid, ymd, 'before', grid.start, startTime);
                    }
                    if (endTime < grid.end) {
                        pushMemberBg(uid, ymd, 'after', endTime, grid.end);
                    }
                }
                day = addDaysLocal(day, 1);
            }
        });

        return out;
    }

    /**
     * Loja fechada / fora do horário da loja (eventos de fundo em todas as colunas).
     * Não coincide no tempo com os do membro (estes só existem dentro do horário aberto da loja).
     */
    function generateStoreUnavailableBackgroundEvents(info, viewType) {
        if (!(viewType.indexOf('timeGrid') !== -1 || viewType.indexOf('resourceTimeGrid') !== -1)) {
            return [];
        }

        var out = [];
        var start = new Date(info.start);
        var end = new Date(info.end);
        if (isNaN(start.getTime()) || isNaN(end.getTime())) {
            return out;
        }
        start.setHours(0, 0, 0, 0);
        end.setHours(0, 0, 0, 0);

        var grid = agendaVisibleSlotTimeBounds();
        var day = new Date(start.getTime());

        while (day < end) {
            var cfg = getStoreDayConfig(day);
            var ymd = formatLocalYmd(day);
            var baseId = 'store-unavail|' + ymd;

            if (!cfg.enabled) {
                out.push({
                    id: baseId + '|closed',
                    start: ymd + 'T' + grid.start + ':00',
                    end: ymd + 'T' + grid.end + ':00',
                    display: 'background',
                    className: ['agenda-store-unavailable-bg'],
                });
            } else {
                if (cfg.start && cfg.start > grid.start) {
                    out.push({
                        id: baseId + '|before',
                        start: ymd + 'T' + grid.start + ':00',
                        end: ymd + 'T' + cfg.start + ':00',
                        display: 'background',
                        className: ['agenda-store-unavailable-bg'],
                    });
                }
                var skipStoreAfter = viewType === 'resourceTimeGridDay';
                if (!skipStoreAfter && selectedConsultantId) {
                    var eff = getEffectiveMemberDayWindow(day, selectedConsultantId);
                    if (eff && timeStrToMinutes(eff.end) > timeStrToMinutes(cfg.end)) {
                        skipStoreAfter = true;
                    }
                }
                if (!skipStoreAfter && cfg.end && cfg.end < grid.end) {
                    out.push({
                        id: baseId + '|after',
                        start: ymd + 'T' + cfg.end + ':00',
                        end: ymd + 'T' + grid.end + ':00',
                        display: 'background',
                        className: ['agenda-store-unavailable-bg'],
                    });
                }
            }

            day = addDaysLocal(day, 1);
        }

        return out;
    }
    function getMinutesFromDate(d) {
        return (d.getHours() * 60) + d.getMinutes();
    }
    function isOutsideStoreHoursAtDate(d) {
        if (!(d instanceof Date) || isNaN(d.getTime())) return false;
        var win = getStoreDayWindowStrings(d);
        if (!win) return true;
        var mins = getMinutesFromDate(d);
        return mins < timeStrToMinutes(win.start) || mins >= timeStrToMinutes(win.end);
    }
    /** Parse YYYY-MM-DD como dia local (meio-dia evita ambiguidades de DST). */
    function parseAgendaLocalDate(str) {
        if (!str || typeof str !== 'string') return null;
        var m = str.trim().match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (!m) return null;
        var d = new Date(parseInt(m[1], 10), parseInt(m[2], 10) - 1, parseInt(m[3], 10), 12, 0, 0, 0);
        return isNaN(d.getTime()) ? null : d;
    }

    /** Parse YYYY-MM-DDTHH:mm (sem timezone) como hora local — evita bugs de new Date() em alguns browsers. */
    function parseAgendaLocalDateTime(str) {
        if (!str || typeof str !== 'string') return null;
        var t = str.trim();
        if (t.endsWith('Z') || /[+-]\d{2}:?\d{2}$/.test(t)) {
            var dz = new Date(t);
            return isNaN(dz.getTime()) ? null : dz;
        }
        var m = t.match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{1,2}):(\d{2})/);
        if (!m) {
            var d = new Date(str);
            return isNaN(d.getTime()) ? null : d;
        }
        return new Date(
            parseInt(m[1], 10),
            parseInt(m[2], 10) - 1,
            parseInt(m[3], 10),
            parseInt(m[4], 10),
            parseInt(m[5], 10),
            0,
            0
        );
    }

    /** Início/fim do modal de edição: sempre hora local YYYY-MM-DDTHH:mm (evita misturar ISO Z num campo e local noutro). */
    function agendaFormatLocalDateTimeForInput(d) {
        if (!(d instanceof Date) || isNaN(d.getTime())) return '';
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0') + 'T' + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    }

    /**
     * Valor do input local (sem Z) → ISO UTC para o Laravel.
     * Sem isto, strings tipo "2025-08-15T18:00" podem ser interpretadas como UTC no servidor e o evento salta +1h na hora local (ex.: Portugal no verão).
     */
    function agendaLocalInputToUtcIso(str) {
        if (!str || typeof str !== 'string') return str;
        var d = parseAgendaLocalDateTime(str);
        if (!d || isNaN(d.getTime())) {
            d = new Date(str);
            if (isNaN(d.getTime())) return str;
        }
        return d.toISOString();
    }
    function intersectsOutsideStoreHours(start, end) {
        if (!(start instanceof Date) || isNaN(start.getTime())) return false;
        if (!(end instanceof Date) || isNaN(end.getTime())) {
            return isOutsideStoreHoursAtDate(start);
        }
        /* Fim antes do início: intervalo inválido — manter aviso */
        if (end.getTime() < start.getTime()) return true;
        /* Fim = início (duração 0, ex. ainda sem serviços): só o instante de início importa */
        if (end.getTime() === start.getTime()) {
            return isOutsideStoreHoursAtDate(start);
        }
        if (start.toDateString() !== end.toDateString()) return true;
        var win = getStoreDayWindowStrings(start);
        if (!win) return true;
        var startM = getMinutesFromDate(start);
        var endM = getMinutesFromDate(end);
        return startM < timeStrToMinutes(win.start) || endM > timeStrToMinutes(win.end);
    }
    var WEEKDAY_KEYS_JS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
    function weekKeyFromDate(d) {
        if (!(d instanceof Date) || isNaN(d.getTime())) return '';
        return WEEKDAY_KEYS_JS[d.getDay()];
    }
    function timeStrToMinutes(str) {
        var p = String(str || '').split(':');
        if (p.length < 2) return 0;
        return parseInt(p[0], 10) * 60 + parseInt(p[1], 10);
    }
    function minutesToTimeStr(mins) {
        var h = Math.floor(mins / 60);
        var m = mins % 60;
        return pad2(h) + ':' + pad2(m);
    }
    function getMemberDayConfig(d, userId) {
        if (!userId || !C.memberWeeklySchedules) return null;
        var sched = C.memberWeeklySchedules[String(userId)];
        if (!sched) return null;
        if (!(d instanceof Date) || isNaN(d.getTime())) return null;
        var key = weekKeyFromDate(d);
        var cfg = sched[key];
        if (!cfg || !parseScheduleDayEnabled(cfg.enabled)) return null;

        return {
            start: cfg.start || DEFAULT_STORE_DAY.start,
            end: cfg.end || DEFAULT_STORE_DAY.end,
        };
    }
    function getEffectiveMemberDayWindow(d, userId) {
        var storeWin = getStoreDayWindowStrings(d);
        var memberCfg = getMemberDayConfig(d, userId);
        if (!storeWin) return null;
        if (!memberCfg) return storeWin;
        var storeStartM = timeStrToMinutes(storeWin.start);
        var storeEndM = timeStrToMinutes(storeWin.end);
        var memberStartM = timeStrToMinutes(memberCfg.start);
        var memberEndM = timeStrToMinutes(memberCfg.end);
        var startM = Math.max(storeStartM, memberStartM);
        var endM = memberEndM > storeEndM ? memberEndM : Math.min(storeEndM, memberEndM);

        return {
            start: minutesToTimeStr(startM),
            end: minutesToTimeStr(endM),
        };
    }
    function isOutsideEffectiveHoursAtDate(d, userId) {
        if (!(d instanceof Date) || isNaN(d.getTime())) return false;
        if (!userId || !C.memberWeeklySchedules || !C.memberWeeklySchedules[String(userId)]) {
            return isOutsideStoreHoursAtDate(d);
        }
        var eff = getEffectiveMemberDayWindow(d, userId);
        if (!eff) return true;
        var mins = getMinutesFromDate(d);

        return mins < timeStrToMinutes(eff.start) || mins >= timeStrToMinutes(eff.end);
    }
    function isOutsideMemberWindowAtInstant(d, userId) {
        if (!userId || !C.memberWeeklySchedules) return false;
        var sched = C.memberWeeklySchedules[String(userId)];
        if (!sched) return false;
        if (!(d instanceof Date) || isNaN(d.getTime())) return false;
        var key = weekKeyFromDate(d);
        var day = sched[key];
        if (!day || !parseScheduleDayEnabled(day.enabled)) return true;
        var mins = getMinutesFromDate(d);
        var sm = timeStrToMinutes(day.start);
        var em = timeStrToMinutes(day.end);
        return mins < sm || mins >= em;
    }
    function resolveSlotUserId(arg) {
        var uid = '';
        if (arg && arg.resource && arg.resource.id != null) {
            uid = String(arg.resource.id);
        }
        var rootEl = arg && arg.el;
        if (!rootEl && arg && arg.jsEvent && arg.jsEvent.target && arg.jsEvent.target.closest) {
            rootEl = arg.jsEvent.target;
        }
        if (!uid && rootEl && typeof rootEl.closest === 'function') {
            var col = rootEl.closest('[data-resource-id]');
            if (col && col.getAttribute) {
                uid = String(col.getAttribute('data-resource-id') || '');
            }
        }
        if (!uid && calendar && viewSupportsConsultantFilter(calendar.view.type) && selectedConsultantId) {
            uid = String(selectedConsultantId);
        }

        return uid;
    }
    function intersectsOutsideMemberHours(start, end, userId) {
        if (!userId || !C.memberWeeklySchedules) return false;
        var sched = C.memberWeeklySchedules[String(userId)];
        if (!sched) return false;
        if (!(start instanceof Date) || isNaN(start.getTime())) return false;
        if (!(end instanceof Date) || isNaN(end.getTime())) {
            return isOutsideMemberWindowAtInstant(start, userId);
        }
        if (end.getTime() < start.getTime()) return true;
        if (start.toDateString() !== end.toDateString()) return true;
        if (end.getTime() === start.getTime()) {
            return isOutsideMemberWindowAtInstant(start, userId);
        }
        var key = weekKeyFromDate(start);
        var day = sched[key];
        if (!day || !parseScheduleDayEnabled(day.enabled)) return true;
        var sm = timeStrToMinutes(day.start);
        var em = timeStrToMinutes(day.end);
        var startM = getMinutesFromDate(start);
        var endM = getMinutesFromDate(end);
        return startM < sm || endM > em;
    }
    function intersectsOutsideEffectiveHours(start, end, userId) {
        if (!(start instanceof Date) || isNaN(start.getTime())) return false;
        if (!(end instanceof Date) || isNaN(end.getTime())) {
            return isOutsideEffectiveHoursAtDate(start, userId);
        }
        if (end.getTime() < start.getTime()) return true;
        if (start.toDateString() !== end.toDateString()) return true;
        if (end.getTime() === start.getTime()) {
            return isOutsideEffectiveHoursAtDate(start, userId);
        }
        var eff = getEffectiveMemberDayWindow(start, userId);
        if (!eff) return true;
        var startM = getMinutesFromDate(start);
        var endM = getMinutesFromDate(end);

        return startM < timeStrToMinutes(eff.start) || endM > timeStrToMinutes(eff.end);
    }
    function shouldWarnOutOfHours(start, end, userId) {
        if (!(start instanceof Date) || isNaN(start.getTime())) return false;
        var endUse = (end instanceof Date) && !isNaN(end.getTime()) ? end : start;
        if (userId && C.memberWeeklySchedules && C.memberWeeklySchedules[String(userId)]) {
            return intersectsOutsideEffectiveHours(start, endUse, userId);
        }

        return intersectsOutsideStoreHours(start, endUse);
    }
    function agendaOcReadDateStr(dateInputId, fpInstance) {
        var dateIn = $id(dateInputId);
        if (!dateIn) return '';
        if (fpInstance && fpInstance.selectedDates && fpInstance.selectedDates[0]) {
            var d = fpInstance.selectedDates[0];
            return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        }

        return (dateIn.value || '').trim();
    }
    function agendaOcDurationMinutesFromServices(services) {
        if (!services || !services.length) return 60;
        var total = services.reduce(function(sum, s) {
            var base = parseInt(s.duration, 10) || 0;
            var ex = (s.extras || []).reduce(function(s2, e) { return s2 + (parseInt(e.duration, 10) || 0); }, 0);
            return sum + base + ex;
        }, 0);

        return total > 0 ? total : 60;
    }
    function readEventDetailStartEndForWarning() {
        var marcacaoSection = $id('eventDetailOcMarcacaoSection');
        var usePickers = marcacaoSection && !marcacaoSection.classList.contains('agenda-oc-shell__grid--visit');
        if (usePickers) {
            var dStr = agendaOcReadDateStr('eventDetailOcDate', eventDetailOcDateFlatpickr);
            var tStr = ($id('eventDetailOcTime') && $id('eventDetailOcTime').value) || '';
            if (dStr && tStr) {
                var pickerStart = parseAgendaLocalDateTime(dStr + 'T' + tStr);
                if (pickerStart && !isNaN(pickerStart.getTime())) {
                    var dur = eventDetailEffectiveDurationMinutes();
                    if (dur < 1) dur = 60;

                    return {
                        start: pickerStart,
                        end: new Date(pickerStart.getTime() + dur * 60000),
                    };
                }
            }
        }
        var startStr = $id('eventDetailEditStart')?.value || '';
        var endStr = $id('eventDetailEditEnd')?.value || '';
        var start = startStr ? parseAgendaLocalDateTime(startStr) : null;
        var end = endStr ? parseAgendaLocalDateTime(endStr) : null;
        if ((!start || isNaN(start.getTime())) || (!end || isNaN(end.getTime()))) {
            var dStrFb = agendaOcReadDateStr('eventDetailOcDate', eventDetailOcDateFlatpickr);
            var tStrFb = ($id('eventDetailOcTime') && $id('eventDetailOcTime').value) || '';
            if (dStrFb && tStrFb) {
                var rebuiltStart = parseAgendaLocalDateTime(dStrFb + 'T' + tStrFb);
                if (rebuiltStart && !isNaN(rebuiltStart.getTime())) {
                    start = rebuiltStart;
                    if (!end || isNaN(end.getTime())) {
                        var totalDur = eventDetailEffectiveDurationMinutes();
                        if (totalDur < 1) totalDur = 60;
                        end = new Date(start.getTime() + totalDur * 60000);
                    }
                }
            }
        }

        return { start: start, end: end };
    }
    function readAgendaOcStartEndForWarning() {
        var dStr = agendaOcReadDateStr('agendaOcDate', agendaOcDateFlatpickr);
        var tStr = ($id('agendaOcTime') && $id('agendaOcTime').value) || '';
        if (!dStr || !tStr) return { start: null, end: null };
        var start = parseAgendaLocalDateTime(dStr + 'T' + tStr);
        if (!start || isNaN(start.getTime())) return { start: null, end: null };
        var totalDur = agendaOcDurationMinutesFromServices(agendaOcSelectedServices);

        return { start: start, end: new Date(start.getTime() + totalDur * 60000) };
    }
    /** Aviso «fora do período habitual» — desativado temporariamente; mudar para true para voltar a mostrar. */
    var agendaShowOutOfHoursWarning = false;

    function toggleOutOfHoursWarning(elId, isOutside, wrapId) {
        if (!agendaShowOutOfHoursWarning) isOutside = false;
        var el = $id(elId);
        if (!el) return;
        if (isOutside) {
            el.classList.remove('d-none');
        } else {
            el.classList.add('d-none');
        }
        if (wrapId) {
            var wrap = $id(wrapId);
            if (wrap) {
                if (isOutside) wrap.classList.remove('d-none');
                else wrap.classList.add('d-none');
            }
        }
    }
    function updateTempoPessoalOutOfHoursWarning() {
        var startStr = $id('tempoPessoalStart')?.value || '';
        var endStr = $id('tempoPessoalEnd')?.value || '';
        var start = startStr ? parseAgendaLocalDateTime(startStr) : null;
        var end = endStr ? parseAgendaLocalDateTime(endStr) : null;
        var memberId = $id('tempoPessoalMembro')?.value || '';
        if (!memberId && !currentUserIsAdmin) {
            memberId = String(C.authId || '');
        }
        toggleOutOfHoursWarning('tempoPessoalHorarioAviso', shouldWarnOutOfHours(start, end, memberId));
    }
    function updateEventDetailOutOfHoursWarning() {
        var range = readEventDetailStartEndForWarning();
        var userId = String($id('eventDetailEditUserId')?.value || $id('eventDetailOcMember')?.value || '').trim();
        toggleOutOfHoursWarning(
            'eventDetailHorarioAviso',
            shouldWarnOutOfHours(range.start, range.end, userId),
            'eventDetailHorarioAvisoWrap'
        );
    }
    function updateAgendaOcOutOfHoursWarning() {
        var range = readAgendaOcStartEndForWarning();
        var userId = String($id('agendaOcMember')?.value || '').trim();
        toggleOutOfHoursWarning(
            'agendaOcHorarioAviso',
            shouldWarnOutOfHours(range.start, range.end, userId),
            'agendaOcHorarioAvisoWrap'
        );
        updateAgendaOcPastStartGuard();
    }

    /**
     * Agora (relógio de parede) no fuso da loja — YYYY-MM-DD + HH:mm.
     */
    function agendaStoreNowWallClock() {
        return agendaWallClockFromDate(new Date());
    }

    /** Relógio de parede no fuso da loja para um instante (Date ou parseável). */
    function agendaWallClockFromDate(dateLike) {
        var tz = C.storeTimezone || 'Europe/Lisbon';
        var d = dateLike instanceof Date ? dateLike : new Date(dateLike);
        if (isNaN(d.getTime())) {
            d = new Date();
        }
        try {
            var parts = {};
            new Intl.DateTimeFormat('en-GB', {
                timeZone: tz,
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
                hour: '2-digit',
                minute: '2-digit',
                hour12: false,
            }).formatToParts(d).forEach(function (p) {
                if (p.type !== 'literal') parts[p.type] = p.value;
            });
            var hour = parts.hour === '24' ? '00' : parts.hour;
            return {
                ymd: parts.year + '-' + parts.month + '-' + parts.day,
                hm: hour + ':' + parts.minute,
            };
        } catch (e) {
            return {
                ymd: d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'),
                hm: String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0'),
            };
        }
    }

    /** Corte «passado» com margem (agora − PAST_CREATE_GRACE_MINUTES) no fuso da loja. */
    function agendaPastCutoffWallClock() {
        return agendaWallClockFromDate(new Date(Date.now() - PAST_CREATE_GRACE_MINUTES * 60 * 1000));
    }

    function agendaWallClockIsBefore(a, b) {
        if (a.ymd < b.ymd) return true;
        if (a.ymd > b.ymd) return false;
        return a.hm < b.hm;
    }

    /** Instantâneo já passou no fuso da loja (com margem)? Admin (canCreateMarcacaoInPast) ignora. */
    function agendaInstantIsPastInStore(dateLike) {
        if (canCreateMarcacaoInPast) return false;
        if (!dateLike) return false;
        var d = dateLike instanceof Date ? dateLike : new Date(dateLike);
        if (isNaN(d.getTime())) return false;
        return agendaWallClockIsBefore(agendaWallClockFromDate(d), agendaPastCutoffWallClock());
    }

    function agendaInstantHasStartedInStore(dateLike) {
        if (!dateLike) return false;
        var d = dateLike instanceof Date ? dateLike : new Date(dateLike);
        if (isNaN(d.getTime())) return false;
        var start = agendaWallClockFromDate(d);
        var now = agendaStoreNowWallClock();
        if (start.ymd > now.ymd) return false;
        if (start.ymd < now.ymd) return true;
        return start.hm <= now.hm;
    }

    function populateCancelMarcacaoReasonOptions(mode) {
        var select = $id('cancelMarcacaoReason');
        if (!select) return;
        var list = Array.isArray(terminalReasons[mode]) ? terminalReasons[mode] : [];
        select.innerHTML = '<option value="">Selecionar motivo</option>';
        // Motivos das Definições: { label, waives (não conta como falta), correction (correção da agenda) }.
        list.forEach(function(item) {
            var r = typeof item === 'string' ? { label: item } : (item || {});
            var opt = document.createElement('option');
            opt.value = r.label || '';
            opt.textContent = r.label || '';
            if (r.waives) opt.setAttribute('data-waives', '1');
            if (r.correction) opt.setAttribute('data-correction', '1');
            select.appendChild(opt);
        });
    }

    /** Motivo escolhido no modal, com as regras das Definições. */
    function cancelMarcacaoSelectedReason() {
        var select = $id('cancelMarcacaoReason');
        var opt = select && select.selectedIndex >= 0 ? select.options[select.selectedIndex] : null;
        if (!opt || !opt.value) return null;
        return {
            label: opt.value,
            waives: opt.getAttribute('data-waives') === '1',
            correction: opt.getAttribute('data-correction') === '1'
        };
    }

    function openMarcacaoTerminalModal(mode, eventId, context, eventStart, totalPrice) {
        if (!canCancelOrMarkMarcacaoFalta) return;
        if (mode === 'faltou' && eventStart && !agendaInstantHasStartedInStore(eventStart)) {
            showToast('Só é possível registar falta depois do horário de início da marcação.', 'error');
            return;
        }
        window._cancelMarcacaoConfirmed = false;
        window._cancelMarcacaoContext = context || 'quick';
        window._cancelMarcacaoPreviousStatus = window._cancelMarcacaoPreviousStatus || 'agendado';
        window._cancelMarcacaoClientId = null;
        window._cancelMarcacaoClientName = null;
        if ((context || 'quick') === 'edit') {
            window._cancelMarcacaoClientId = (eventDetailSelectedClient && eventDetailSelectedClient.id)
                || (eventDetailCurrentData && eventDetailCurrentData.client_id)
                || null;
            window._cancelMarcacaoClientName = (eventDetailSelectedClient && eventDetailSelectedClient.name)
                || (eventDetailCurrentData && eventDetailCurrentData.client_name)
                || '';
        } else if (eventId && typeof calendar !== 'undefined') {
            var termEv = calendar.getEventById(eventId);
            var termExt = termEv && termEv.extendedProps ? termEv.extendedProps : {};
            window._cancelMarcacaoClientId = termExt.client_id || null;
            window._cancelMarcacaoClientName = termExt.client_name || '';
        }
        var modeEl = $id('cancelMarcacaoMode');
        if (modeEl) modeEl.value = mode;
        $id('cancelMarcacaoEventId').value = eventId || '';
        populateCancelMarcacaoReasonOptions(mode);
        $id('cancelMarcacaoReason').value = '';
        $id('cancelMarcacaoOutraTexto').value = '';
        $id('cancelMarcacaoNotes').value = '';
        $id('cancelMarcacaoNotesWrap').classList.add('d-none');
        $id('cancelMarcacaoNotesToggle').classList.remove('d-none');
        $id('cancelMarcacaoNotesToggle').setAttribute('aria-expanded', 'false');
        $id('cancelMarcacaoOutraWrap').classList.add('d-none');
        $id('cancelMarcacaoNotifyClient').checked = false;
        var cancelSw = $id('cancelAgendarNovaMarcacao');
        if (cancelSw) {
            cancelSw.checked = false;
        }
        var cancelSwWrap = $id('cancelAgendarNovaMarcacaoWrap');
        if (cancelSwWrap) {
            cancelSwWrap.classList.toggle('d-none', !window._cancelMarcacaoClientId);
        }

        var isFaltou = mode === 'faltou';
        var titleEl = $id('cancelMarcacaoModalLabel');
        var confirmBtn = $id('cancelMarcacaoConfirmBtn');
        var dismissBtn = $id('cancelMarcacaoDismissBtn');
        var notifyWrap = $id('cancelMarcacaoNotifyWrap');
        if (titleEl) titleEl.textContent = isFaltou ? 'Registar falta' : 'Cancelar marcação';
        if (confirmBtn) confirmBtn.textContent = isFaltou ? 'Registar falta' : 'Cancelar marcação';
        if (dismissBtn) dismissBtn.textContent = isFaltou ? 'Fechar' : 'Não cancelar';
        // Nas faltas o cliente não é avisado: a opção só existe no cancelamento.
        if (notifyWrap) notifyWrap.classList.toggle('d-none', isFaltou);
        // Quem cancelou + correção do prazo (só no cancelamento; a falta não tem estas opções).
        window._cancelMarcacaoPreview = null;
        var byWrap = $id('cancelMarcacaoByWrap');
        if (byWrap) byWrap.classList.toggle('d-none', isFaltou);
        // Sem valor por omissão: a receção tem de escolher (evita faltas mal dadas).
        ['cancelMarcacaoByCliente', 'cancelMarcacaoByLoja'].forEach(function(id) {
            var radio = $id(id);
            if (radio) radio.checked = false;
        });
        var overrideCb = $id('cancelMarcacaoNoticeOverride');
        if (overrideCb) overrideCb.checked = false;
        var overrideWrap = $id('cancelMarcacaoNoticeOverrideWrap');
        if (overrideWrap) overrideWrap.classList.add('d-none');

        var total = typeof totalPrice === 'number' ? totalPrice : 0;
        $id('cancelMarcacaoTotalPrice').textContent = total > 0 ? (total.toFixed(2).replace('.', ',') + ' €') : '0,00 €';

        if (eventId) {
            loadCancelMarcacaoPolicyPreview(eventId);
        }

        bootstrap.Modal.getOrCreateInstance($id('cancelMarcacaoModal')).show();
    }

    /** Início seleccionado no offcanvas de criação é no passado (fuso loja)? Admin pode sempre. */
    function agendaOcSelectedStartIsPast() {
        if (canCreateMarcacaoInPast) return false;
        var dStr = agendaOcReadDateStr('agendaOcDate', agendaOcDateFlatpickr);
        var tStr = (($id('agendaOcTime') && $id('agendaOcTime').value) || '').trim();
        if (!dStr || !tStr) return false;
        var hm = tStr.length >= 5 ? tStr.slice(0, 5) : tStr;
        return agendaWallClockIsBefore({ ymd: dStr, hm: hm }, agendaPastCutoffWallClock());
    }

    function updateAgendaOcPastStartGuard() {
        var btn = $id('agendaOcSubmit');
        if (!btn) return;
        var past = agendaOcSelectedStartIsPast();
        var saving = !!(btn.querySelector && btn.querySelector('.spinner-border'));
        if (saving) return;
        if (past) {
            btn.disabled = true;
            btn.title = 'Não é possível criar marcações no passado.';
            btn.setAttribute('aria-disabled', 'true');
        } else {
            btn.disabled = false;
            btn.removeAttribute('title');
            btn.removeAttribute('aria-disabled');
        }
        var hint = $id('agendaOcPastStartHint');
        if (hint) {
            hint.classList.toggle('d-none', !past);
        }
    }

    function tempoPessoalSelectedStartIsPast() {
        if (canCreateMarcacaoInPast) return false;
        var dStr = ($id('tempoPessoalDateInput')?.value || '').trim();
        var tStr = ($id('tempoPessoalStartTimeToggle')?.textContent || '').trim();
        if (!dStr || !tStr || tStr === '…') return false;
        var hm = tStr.length >= 5 ? tStr.slice(0, 5) : tStr;
        return agendaWallClockIsBefore({ ymd: dStr, hm: hm }, agendaPastCutoffWallClock());
    }

    function updateTempoPessoalPastStartGuard() {
        var btn = $id('tempoPessoalSubmitBtn');
        var hint = $id('tempoPessoalPastStartHint');
        var eventId = ($id('tempoPessoalEventId')?.value || '').trim();
        var readonlyHint = $id('tempoPessoalPastReadonlyHint');
        var isReadonly = !!(readonlyHint && !readonlyHint.classList.contains('d-none'));
        if (isReadonly) {
            if (hint) hint.classList.add('d-none');
            return;
        }
        var past = !eventId && tempoPessoalSelectedStartIsPast();
        if (btn && !btn.classList.contains('d-none')) {
            var saving = !!(btn.querySelector && btn.querySelector('.spinner-border'));
            if (!saving) {
                btn.disabled = past;
                if (past) {
                    btn.title = 'Não é possível criar tempos pessoais no passado.';
                    btn.setAttribute('aria-disabled', 'true');
                } else {
                    btn.removeAttribute('title');
                    btn.removeAttribute('aria-disabled');
                }
            }
        }
        if (hint) hint.classList.toggle('d-none', !past);
    }

    function setTempoPessoalModalReadOnly(readOnly) {
        var hint = $id('tempoPessoalPastReadonlyHint');
        if (hint) hint.classList.toggle('d-none', !readOnly);
        $$('.tempo-pessoal-type-card').forEach(function(c) {
            c.disabled = !!readOnly;
            c.classList.toggle('disabled', !!readOnly);
            c.style.pointerEvents = readOnly ? 'none' : '';
            c.style.opacity = readOnly ? '0.75' : '';
        });
        ['tempoPessoalDateToggle', 'tempoPessoalStartTimeToggle', 'tempoPessoalEndTimeToggle'].forEach(function(id) {
            var el = $id(id);
            if (!el) return;
            if (readOnly) {
                el.removeAttribute('data-bs-toggle');
                el.style.pointerEvents = 'none';
                el.style.cursor = 'default';
            } else {
                el.setAttribute('data-bs-toggle', 'dropdown');
                el.style.pointerEvents = '';
                el.style.cursor = 'pointer';
            }
        });
        var membro = $id('tempoPessoalMembro');
        if (membro) membro.disabled = !!readOnly;
        var desc = $id('tempoPessoalDescricao');
        if (desc) desc.readOnly = !!readOnly;
        var titulo = $id('tempoPessoalTitulo');
        if (titulo) {
            titulo.readOnly = !!readOnly;
            if (readOnly) titulo.disabled = false;
        }
        var submit = $id('tempoPessoalSubmitBtn');
        if (submit) {
            submit.classList.toggle('d-none', !!readOnly);
            if (readOnly) {
                submit.disabled = true;
            }
        }
        var del = $id('tempoPessoalDeleteBtn');
        if (del && readOnly) del.style.display = 'none';
        var pastCreateHint = $id('tempoPessoalPastStartHint');
        if (pastCreateHint && readOnly) pastCreateHint.classList.add('d-none');
    }

    /** Na vista Dia (recursos), ao mudar o profissional no offcanvas, mover o evento para a coluna certa. */
    function syncEventDetailCalendarEventToSelectedMember() {
        if (typeof calendar === 'undefined' || !calendar) return;
        if (!isResourceTimeGridDayView(calendar.view.type)) return;
        var evId = $id('eventDetailEditId') && $id('eventDetailEditId').value;
        if (!evId) return;
        var ev = calendar.getEventById(evId);
        if (!ev) return;
        var extEv = ev.extendedProps || {};
        if ((extEv.event_type || '') !== 'marcacao') return;
        var uid = ($id('eventDetailOcMember') && $id('eventDetailOcMember').value || '').trim();
        if (eventDetailCurrentData) {
            eventDetailCurrentData.user_id = uid || null;
        }
        ev.setExtendedProp('user_id', uid || null);
        var newColor = null;
        var newName = null;
        if (uid && allResources && allResources.length) {
            var resObj = allResources.find(function(r) { return String(r.id) === String(uid); });
            if (resObj) {
                newColor = resObj.extendedProps ? resObj.extendedProps.color : null;
                newName = resObj.title || null;
            }
        }
        if (newName) ev.setExtendedProp('user_name', newName);
        if (typeof calendar.getResourceById === 'function' && typeof ev.setResources === 'function' && uid) {
            var rr = calendar.getResourceById(String(uid));
            if (rr) ev.setResources([rr]);
        }
        if (newColor) {
            ev.setProp('backgroundColor', newColor);
            var domEl = document.querySelector('[data-event-id="' + String(ev.id) + '"]');
            if (domEl) domEl.style.setProperty('background-color', newColor, 'important');
        }
        scheduleStackedEventClassRefresh();
    }

    // Formatar data para prev/next: "Qui 5 Fev"
    function formatDateShort(date) {
        const d = new Date(date);
        return DAYS_SHORT[d.getDay()] + ' ' + d.getDate() + ' ' + MONTHS_SHORT[d.getMonth()];
    }
    
    // Formatar data do botão currentDate conforme a vista
    function formatCurrentDateButton(viewType, startDate, endDate) {
        const start = new Date(startDate);
        const end = endDate ? new Date(endDate) : null;
        
        if (viewType === 'dayGridMonth') {
            return MONTHS_LONG[start.getMonth()] + ' ' + start.getFullYear();
        }
        
        if (viewType === 'resourceTimeGridDay') {
            return DAYS_LONG[start.getDay()] + ', ' + start.getDate() + ' ' + MONTHS_LONG[start.getMonth()] + ' ' + start.getFullYear();
        }
        
        if (viewType === 'timeGridWeek') {
            if (end && start.getTime() !== end.getTime()) {
                const lastDay = new Date(end);
                lastDay.setDate(lastDay.getDate() - 1);
                const startDay = start.getDate();
                const startMonth = MONTHS_SHORT[start.getMonth()];
                const endDay = lastDay.getDate();
                const endMonth = MONTHS_SHORT[lastDay.getMonth()];
                const year = start.getFullYear();
                
                return startDay + ' ' + startMonth + ' - ' + endDay + ' ' + endMonth + ', ' + year;
            } else {
                // Vista de dia único
                return start.getDate() + ' ' + MONTHS_SHORT[start.getMonth()] + ', ' + start.getFullYear();
            }
        }
        
        if (viewType === 'timeGridThreeDay') {
            if (end && start.getTime() !== end.getTime()) {
                const lastDay = new Date(end);
                lastDay.setDate(lastDay.getDate() - 1);
                const startDay = start.getDate();
                const startMonth = MONTHS_SHORT[start.getMonth()];
                const endDay = lastDay.getDate();
                const endMonth = MONTHS_SHORT[lastDay.getMonth()];
                const year = start.getFullYear();
                return startDay + ' ' + startMonth + ' - ' + endDay + ' ' + endMonth + ', ' + year;
            }
            return start.getDate() + ' ' + MONTHS_SHORT[start.getMonth()] + ', ' + start.getFullYear();
        }
        
        // Fallback: usar formato curto
        return formatDateShort(start);
    }

    var _agendaHighlight = { wrapper: null };
    var _agendaHoverHighlight = null;

    function clearAgendaHoverHighlight() {
        if (_agendaHoverHighlight) {
            _agendaHoverHighlight.remove();
            _agendaHoverHighlight = null;
        }
    }

    function clearAgendaCellHighlight() {
        var w = _agendaHighlight.wrapper;
        if (!w) return;
        if (w._isDayGrid && w._parent) {
            w._parent.classList.remove('agenda-cell-highlighted');
        } else if (w._isFullRow) {
            w.remove();
        } else if (w.remove) {
            w.remove();
        }
        _agendaHighlight.wrapper = null;
    }

    function createCellHighlightForColumn(slotTd, resourceId, timeLabel, clickClientX) {
        if (!slotTd) return null;
        var colEl = $('.fc-timegrid-col[data-resource-id="' + resourceId + '"]') ||
            $('[data-resource-id="' + resourceId + '"]');
        if (!colEl && clickClientX != null) {
            var cols = $$('.fc-timegrid-col');
            for (var i = 0; i < cols.length; i++) {
                var r = cols[i].getBoundingClientRect();
                if (clickClientX >= r.left && clickClientX <= r.right) { colEl = cols[i]; break; }
            }
        }
        if (!colEl) return null;
        var slotRect = slotTd.getBoundingClientRect();
        var colRect = colEl.getBoundingClientRect();
        if (colRect.width <= 0 || slotRect.height <= 0) return null;
        var wrapper = document.createElement('div');
        wrapper.className = 'agenda-cell-highlight agenda-cell-highlight-active';
        wrapper.style.position = 'fixed';
        wrapper.style.top = slotRect.top + 'px';
        wrapper.style.left = colRect.left + 'px';
        wrapper.style.width = 'calc(' + colRect.width + 'px - 6px)';
        wrapper.style.height = 'calc(' + slotRect.height + 'px - 4px)';
        wrapper.style.margin = '2px 2px 0 3px';
        wrapper.style.zIndex = '4';
        wrapper.style.pointerEvents = 'none';
        var timeSpan = document.createElement('span');
        timeSpan.className = 'agenda-cell-time-overlay';
        timeSpan.textContent = timeLabel;
        wrapper.appendChild(timeSpan);
        if (calendarEl) calendarEl.appendChild(wrapper);
        else document.body.appendChild(wrapper);
        return wrapper;
    }

    /** Enquanto o quick menu está aberto, o primeiro clique fora só fecha o menu (calendário não recebe a ação). */
    var agendaQuickMenuOutsideCaptureFn = null;
    var agendaQuickMenuSwallowUntil = 0;

    function detachAgendaQuickMenuOutsideCapture() {
        if (!agendaQuickMenuOutsideCaptureFn) return;
        document.removeEventListener('pointerdown', agendaQuickMenuOutsideCaptureFn, true);
        document.removeEventListener('click', agendaQuickMenuOutsideCaptureFn, true);
        document.removeEventListener('mousedown', agendaQuickMenuOutsideCaptureFn, true);
        agendaQuickMenuOutsideCaptureFn = null;
        agendaQuickMenuSwallowUntil = 0;
    }

    function attachAgendaQuickMenuOutsideCapture(hideFn) {
        detachAgendaQuickMenuOutsideCapture();
        agendaQuickMenuOutsideCaptureFn = function(e) {
            var menu = $id('agendaQuickMenu');
            var t = (typeof performance !== 'undefined' && performance.now) ? performance.now() : Date.now();
            if (e.type === 'click') {
                if (t < agendaQuickMenuSwallowUntil) {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                    agendaQuickMenuSwallowUntil = 0;
                    return;
                }
                if (!menu || !menu.classList.contains('is-open')) return;
                if (menu.contains(e.target)) return;
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                hideFn();
                return;
            }
            if (!menu || !menu.classList.contains('is-open')) return;
            if (menu.contains(e.target)) return;
            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();
            agendaQuickMenuSwallowUntil = t + 900;
            hideFn();
        };
        document.addEventListener('pointerdown', agendaQuickMenuOutsideCaptureFn, true);
        document.addEventListener('click', agendaQuickMenuOutsideCaptureFn, true);
        if (!window.PointerEvent) {
            document.addEventListener('mousedown', agendaQuickMenuOutsideCaptureFn, true);
        }
    }

    /**
     * Mostra o menu rápido (popup) na posição do rato com as opções dadas.
     * @param {number} clientX - posição X do rato (ex: info.jsEvent.clientX)
     * @param {number} clientY - posição Y do rato (ex: info.jsEvent.clientY)
     * @param {string} [headingText] - texto do primeiro li (data/hora); bold, fundo cinza; opcional
     * @param {Array<{label: string, action: function}>} options - lista de { label, action }
     */
    function showQuickMenu(clientX, clientY, headingText, options, messageText) {
        if (typeof headingText === 'object' && !Array.isArray(headingText) && headingText !== null) {
            messageText = options;
            options = headingText;
            headingText = null;
        }
        hideEventQuickview();
        var menu = $id('agendaQuickMenu');
        var hasOptions = options && options.length > 0;
        var hasMessage = !!(messageText && String(messageText).trim());
        if (!menu || (!hasOptions && !hasMessage)) return;

        function hideQuickMenu() {
            detachAgendaQuickMenuOutsideCapture();
            menu.classList.remove('is-open');
            window.removeEventListener('scroll', scrollHandler, true);
            document.removeEventListener('keydown', escHandler);
            clearAgendaCellHighlight();
        }

        function escHandler(e) {
            if (e.key === 'Escape') hideQuickMenu();
        }

        function scrollHandler() {
            hideQuickMenu();
        }

        menu.innerHTML = '';
        var header = document.createElement('div');
        header.className = 'quickaccess-header';
        var h6 = document.createElement('h6');
        h6.textContent = headingText || '';
        header.appendChild(h6);
        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'quickaccess-close';
        closeBtn.setAttribute('aria-label', 'Fechar');
        closeBtn.innerHTML = '<i class="bi bi-x-lg"></i>';
        closeBtn.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            hideQuickMenu();
        });
        header.appendChild(closeBtn);
        menu.appendChild(header);
        if (hasMessage) {
            var msg = document.createElement('div');
            msg.className = 'quickaccess-message';
            msg.setAttribute('role', 'status');
            msg.textContent = String(messageText).trim();
            menu.appendChild(msg);
        }
        if (hasOptions) {
            var grid = document.createElement('div');
            grid.className = 'quickaccess-grid';
            options.forEach(function(opt) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'quickaccess-item';
                btn.setAttribute('role', 'menuitem');
                var iconSpan = document.createElement('span');
                iconSpan.className = 'quickaccess-icon';
                var qaColor = opt.iconColor || 'var(--accent-color, #0d6efd)';
                iconSpan.style.setProperty('--qa-color', qaColor);
                var iconClass = opt.icon || 'bi bi-plus-circle';
                var icon = document.createElement('i');
                icon.className = iconClass;
                iconSpan.appendChild(icon);
                var labelSpan = document.createElement('span');
                labelSpan.className = 'quickaccess-label';
                labelSpan.textContent = opt.label;
                btn.appendChild(iconSpan);
                btn.appendChild(labelSpan);
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    hideQuickMenu();
                    if (typeof opt.action === 'function') opt.action();
                });
                grid.appendChild(btn);
            });
            menu.appendChild(grid);
        }

        var offset = 8;
        menu.style.left = (clientX + offset) + 'px';
        menu.style.top = (clientY + offset) + 'px';

        // Manter dentro da viewport
        requestAnimationFrame(function() {
            var rect = menu.getBoundingClientRect();
            var vw = window.innerWidth;
            var vh = window.innerHeight;
            var left = parseFloat(menu.style.left);
            var top = parseFloat(menu.style.top);
            if (left + rect.width > vw) menu.style.left = (vw - rect.width - 8) + 'px';
            if (top + rect.height > vh) menu.style.top = (vh - rect.height - 8) + 'px';
            if (top < 8) menu.style.top = '8px';
            if (left < 8) menu.style.left = '8px';
        });

        menu.classList.add('is-open');
        setTimeout(function() {
            attachAgendaQuickMenuOutsideCapture(hideQuickMenu);
            window.addEventListener('scroll', scrollHandler, true);
            document.addEventListener('keydown', escHandler);
        }, 0);
    }

    /**
     * Mostra menu dropdown (lista) para alterar estado do evento ao clicar no ícone de estado no fc-event.
     */
    function showEventStatusQuickMenu(event, clientX, clientY) {
        hideEventQuickview();
        var menu = $id('agendaQuickMenu');
        if (!menu) return;
        var ext = event.extendedProps || {};
        var currentStatus = ext.status || 'agendado';
        if (currentStatus === 'faltou' || currentStatus === 'cancelado' || currentStatus === 'anulado') {
            return;
        }
        if (isPrestadorStaff && prestadorEditableStatuses.indexOf(currentStatus) === -1) {
            return;
        }
        var statusOpts = [
            { status: 'agendado', label: 'Agendado', icon: 'ri-time-fill agenda-status-icon-agendado' },
            { status: 'notificado', label: 'Notificado', icon: 'ri-notification-3-fill agenda-status-icon-notificado' },
            { status: 'confirmado', label: 'Confirmado', icon: 'ri-notification-3-fill agenda-status-icon-confirmado' },
            { status: 'chegou', label: 'Chegou', icon: 'ri-map-pin-fill agenda-status-icon-chegou' },
            { status: 'iniciado', label: 'Iniciado', icon: 'ri-play-fill agenda-status-icon-iniciado' },
            { status: 'faltou', label: 'Faltou', icon: 'ph ph-x', isTerminalAction: true, terminalMode: 'faltou' },
            { status: 'cancelar', label: 'Cancelar', icon: 'ph ph-trash', isTerminalAction: true, terminalMode: 'cancelado' }
        ];
        function hideMenu() {
            detachAgendaQuickMenuOutsideCapture();
            menu.classList.remove('is-open');
            menu.classList.remove('agenda-status-dropdown');
            menu.innerHTML = '';
            document.removeEventListener('keydown', escHandler);
        }
        function escHandler(e) {
            if (e.key === 'Escape') hideMenu();
        }
        menu.innerHTML = '';
        menu.classList.add('agenda-status-dropdown');
        var list = document.createElement('div');
        list.className = 'agenda-status-dropdown-list';
        statusOpts.forEach(function(o) {
            if (o.isTerminalAction && (currentStatus === 'faltou' || currentStatus === 'cancelado' || currentStatus === 'anulado')) return;
            if (o.isTerminalAction && !canCancelOrMarkMarcacaoFalta) return;
            if (isPrestadorStaff && !o.isTerminalAction && prestadorAllowedStatuses.indexOf(o.status) === -1) {
                return;
            }
            if (!o.isTerminalAction && o.status === currentStatus) return;
            var a = document.createElement('a');
            a.href = '#';
            a.className = 'agenda-status-dropdown-item dropdown-item d-flex align-items-center gap-2' + (o.isTerminalAction ? ' text-danger' : '');
            a.innerHTML = '<i class="' + o.icon + '"></i><span>' + (o.label || o.status) + '</span>';
            a.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                hideMenu();
                if (o.isTerminalAction) {
                    window._cancelMarcacaoPreviousStatus = currentStatus;
                    var totalQuick = 0;
                    (ext.event_services || []).forEach(function(s) { totalQuick += parseFloat(s.price) || 0; });
                    openMarcacaoTerminalModal(o.terminalMode, event.id, 'quick', event.start, totalQuick);
                    return;
                }
                fetch((C.urlEvents || '') + '/' + event.id + '/status', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ status: o.status })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) {
                        var ev = typeof calendar !== 'undefined' ? calendar.getEventById(event.id) : null;
                        if (ev) {
                            ev.setExtendedProp('status', res.status);
                            ev.setExtendedProp('status_icon', res.status_icon);
                            ev.setExtendedProp('status_label', res.status_label);
                        }
                        var iconBtn = $('.fc-event[data-event-id="' + event.id + '"] .agenda-event-status-icon-btn i');
                        if (iconBtn && ev) {
                            iconBtn.className = agendaResolveEventStatusIcon(ev.extendedProps) + ' fc-event-status-icon';
                        }
                        showToast('Estado atualizado.', 'success');
                    } else {
                        showToast(res.message || 'Erro ao atualizar estado.', 'error');
                    }
                })
                .catch(function() {
                    showToast('Erro de ligação.', 'error');
                });
            });
            list.appendChild(a);
        });
        if (!list.children.length) return;
        menu.appendChild(list);
        var offset = 4;
        menu.style.left = (clientX + offset) + 'px';
        menu.style.top = (clientY + offset) + 'px';
        requestAnimationFrame(function() {
            var rect = menu.getBoundingClientRect();
            var vw = window.innerWidth;
            var vh = window.innerHeight;
            var left = parseFloat(menu.style.left);
            var top = parseFloat(menu.style.top);
            if (left + rect.width > vw) menu.style.left = (vw - rect.width - 8) + 'px';
            if (top + rect.height > vh) menu.style.top = (vh - rect.height - 8) + 'px';
            if (top < 8) menu.style.top = '8px';
            if (left < 8) menu.style.left = '8px';
        });
        menu.classList.add('is-open');
        setTimeout(function() {
            attachAgendaQuickMenuOutsideCapture(hideMenu);
            document.addEventListener('keydown', escHandler);
        }, 0);
    }

    var agendaEventQuickviewShowTimeout = null;
    var agendaEventQuickviewHideTimeout = null;
    var agendaEventQuickviewHoverId = null;

    function hideEventQuickview() {
        if (agendaEventQuickviewShowTimeout) {
            clearTimeout(agendaEventQuickviewShowTimeout);
            agendaEventQuickviewShowTimeout = null;
        }
        if (agendaEventQuickviewHideTimeout) {
            clearTimeout(agendaEventQuickviewHideTimeout);
            agendaEventQuickviewHideTimeout = null;
        }
        var qv = $id('agendaEventQuickview');
        if (qv) {
            qv.classList.remove('is-open');
            qv.innerHTML = '';
        }
        agendaEventQuickviewHoverId = null;
    }

    /**
     * Mostra o quickview do evento ao lado do elemento do evento (posição automática: direita, esquerda, baixo, cima).
     * @param {Object} info - info do FullCalendar (info.event, info.el)
     */
    function agendaQuickviewFees(ext) {
        ext = ext || {};
        if (ext.apply_catalog_fees === true) {
            if (Array.isArray(ext.catalog_fees) && ext.catalog_fees.length) {
                return eventDetailApplicableFeesDedupe(ext.catalog_fees);
            }
            var merged = [];
            (ext.event_services || []).forEach(function(s) {
                (s.fees || []).forEach(function(f) { merged.push(f); });
            });
            return eventDetailApplicableFeesDedupe(merged);
        }
        if (Array.isArray(ext.charged_fees) && ext.charged_fees.length) {
            return eventDetailApplicableFeesDedupe(ext.charged_fees);
        }
        return [];
    }

    function agendaQuickviewFeesSubtotal(fees) {
        return (fees || []).reduce(function(sum, f) {
            return sum + (parseFloat(f.price) || 0);
        }, 0);
    }

    function showEventQuickview(info) {
        var event = info.event;
        var el = info.el;
        var eventBlock = el.querySelector && el.querySelector('.fc-event-main');
        var rectEl = eventBlock || el;
        var ext = event.extendedProps || {};
        var statusLabels = STATUS_LABELS;
        var isTempoPessoal = (ext.event_type || '') === 'tempo_pessoal';
        var hideQuickviewPaymentDetails = isPrestadorStaff && !isTempoPessoal;
        var personalTimeType = ext.personal_time_type || {};
        var status = ext.status || 'agendado';
        var statusLabel = isTempoPessoal ? 'Tempo pessoal' : (statusLabels[status] || status);
        var statusIcon = isTempoPessoal ? null : agendaResolveEventStatusIcon(ext);
        var invoiceSettled = !!ext.invoice_settled;
        var start = event.start;
        var end = event.end;
        var fmt = function(d) { return d ? (String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0')) : ''; };
        var startStr = fmt(start);
        var endStr = fmt(end);
        var timeStr = startStr && endStr ? (startStr + ' - ' + endStr) : (startStr || '…');
        var dayDateStr = start
            ? (DAYS_LONG[start.getDay()] + ', ' + start.getDate() + ' ' + MONTHS_LONG[start.getMonth()])
            : '…';
        var clientName = (ext.client_name || event.title || '…').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        var clientPhoneRaw = ext.client_formatted_phone || ext.client_phone || '';
        var clientPhone = String(clientPhoneRaw || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        var clientAvatarUrl = ext.client_avatar_url || '';
        var userName = (ext.user_name || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        var eventServices = ext.event_services || [];
        var totalPrice = 0;
        eventServices.forEach(function(s) {
            var basePrice = parseFloat(s.price) || 0;
            var extras = Array.isArray(s.extras) ? s.extras : [];
            var extrasTotal = 0;
            extras.forEach(function(ex) {
                var exPrice = parseFloat(ex.price) || 0;
                extrasTotal += exPrice;
            });
            totalPrice += basePrice + extrasTotal;
        });
        var quickviewFees = agendaQuickviewFees(ext);
        var quickviewFeesSubtotal = agendaQuickviewFeesSubtotal(quickviewFees);
        var totalPriceStr = totalPrice > 0 ? (totalPrice.toFixed(2).replace('.', ',') + ' €') : '';
        var totalAmount = parseFloat(ext.total_amount);
        if (isNaN(totalAmount)) totalAmount = totalPrice;
        if (quickviewFees.length && ext.apply_catalog_fees !== true) {
            totalAmount = Math.round((totalPrice + quickviewFeesSubtotal) * 100) / 100;
        } else if (ext.apply_catalog_fees === true && !isNaN(parseFloat(ext.total_amount))) {
            totalAmount = parseFloat(ext.total_amount);
        }
        var totalAmountStr = (totalAmount || 0).toFixed(2).replace('.', ',') + ' €';
        var bookingPaidAmount = parseFloat(ext.booking_paid_amount || 0) || 0;
        var finalPaidAmount = Math.max(0, (totalAmount || 0) - bookingPaidAmount);
        var amountDue = parseFloat(ext.amount_due);
        if (isNaN(amountDue)) amountDue = Math.max(0, totalAmount - bookingPaidAmount);
        var formatMinutes = function(minutesRaw) {
            var minutes = parseInt(minutesRaw || 0, 10) || 0;
            var h = Math.floor(minutes / 60);
            var m = minutes % 60;
            if (h > 0 && m > 0) return h + 'h' + m + 'min';
            if (h > 0) return h + 'h';
            return m + 'min';
        };

        var qv = $id('agendaEventQuickview');
        if (!qv) return;
        qv.innerHTML = '';

        var header = document.createElement('div');
        header.className = 'agenda-quickview-header';
        var timeSpan = document.createElement('span');
        timeSpan.className = 'agenda-quickview-time';
        timeSpan.innerHTML = '<span class="agenda-quickview-date-line">' + dayDateStr + '</span><span class="agenda-quickview-time-line">' + timeStr + '</span>';
        header.appendChild(timeSpan);
        var statusSpan = document.createElement('span');
        statusSpan.className = 'agenda-quickview-status';
        statusSpan.innerHTML = statusIcon ? ('<i class="' + statusIcon + '"></i><span>' + statusLabel + '</span>') : ('<span>' + statusLabel + '</span>');
        header.appendChild(statusSpan);
        qv.appendChild(header);

        var body = document.createElement('div');
        body.className = 'agenda-quickview-body';
        if (isTempoPessoal && (personalTimeType.name || event.title)) {
            var typeRow = document.createElement('div');
            typeRow.className = 'agenda-quickview-service-row';
            var typeLeft = document.createElement('div');
            typeLeft.className = 'agenda-quickview-service-left';
            var typeIcon = personalTimeType.icon ? ('ph ' + personalTimeType.icon) : 'ph ph-clock';
            typeLeft.innerHTML = (typeIcon ? ('<i class="' + typeIcon + ' me-2"></i>') : '') + '<span class="agenda-quickview-service-name">' + (personalTimeType.name || event.title || '…').replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</span>';
            typeRow.appendChild(typeLeft);
            body.appendChild(typeRow);
        }
        if (!isTempoPessoal) {
        var clientRow = document.createElement('div');
        clientRow.className = 'agenda-quickview-client';
        if (clientAvatarUrl) {
            var img = document.createElement('img');
            img.className = 'agenda-quickview-avatar';
            img.src = clientAvatarUrl;
            img.alt = '';
            clientRow.appendChild(img);
        } else {
            var initials = (clientName || '?').split(' ').map(function(w) { return w[0] || ''; }).slice(0, 2).join('').toUpperCase() || '?';
            var fallback = document.createElement('div');
            fallback.className = 'agenda-quickview-avatar-fallback';
            fallback.textContent = initials;
            clientRow.appendChild(fallback);
        }
        var clientTextWrap = document.createElement('div');
        clientTextWrap.className = 'agenda-quickview-client-text';
        var nameSpan = document.createElement('span');
        nameSpan.className = 'agenda-quickview-client-name';
        nameSpan.textContent = clientName;
        clientTextWrap.appendChild(nameSpan);
        if (clientPhone && showClientProfileFields) {
            var phoneSpan = document.createElement('span');
            phoneSpan.className = 'agenda-quickview-client-phone';
            phoneSpan.textContent = clientPhone;
            clientTextWrap.appendChild(phoneSpan);
        }
        var clientTags = Array.isArray(ext.client_tags) ? ext.client_tags : [];
        if (clientTags.length > 0) {
            var tagsWrap = document.createElement('div');
            tagsWrap.className = 'agenda-quickview-client-tags';
            clientTags.forEach(function(tag) {
                if (!tag || !tag.name) return;
                var chip = document.createElement('span');
                chip.className = 'client-tag-chip agenda-quickview-tag-chip';
                chip.title = String(tag.name);
                var label = document.createElement('span');
                label.className = 'client-tag-chip__label';
                label.textContent = String(tag.name);
                chip.appendChild(label);
                tagsWrap.appendChild(chip);
            });
            if (tagsWrap.childNodes.length > 0) {
                clientTextWrap.appendChild(tagsWrap);
            }
        }
        clientRow.appendChild(clientTextWrap);
        body.appendChild(clientRow);
        }

        if (eventServices.length > 0) {
            eventServices.forEach(function(s) {
                // Linha principal do serviço
                var row = document.createElement('div');
                row.className = 'agenda-quickview-service-row';
                var left = document.createElement('div');
                left.className = 'agenda-quickview-service-left';
                var nameEl = document.createElement('div');
                nameEl.className = 'agenda-quickview-service-name';
                nameEl.textContent = (s.name || '…').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                left.appendChild(nameEl);
                // Duração deste serviço (como nos extras, apenas duração)
                var meta = document.createElement('div');
                meta.className = 'agenda-quickview-service-meta';
                var metaParts = [];
                if (s.duration) {
                    metaParts.push(formatMinutes(s.duration));
                } else if (s.formatted_duration) {
                    metaParts.push(s.formatted_duration);
                }
                meta.textContent = metaParts.join(' · ');
                if (meta.textContent) {
                    left.appendChild(meta);
                }
                row.appendChild(left);
                var priceEl = document.createElement('div');
                priceEl.className = 'agenda-quickview-service-price';
                priceEl.textContent = s.formatted_price || (parseFloat(s.price) || 0).toFixed(2).replace('.', ',') + ' €';
                row.appendChild(priceEl);
                body.appendChild(row);

                // Extras associados ao serviço, cada um como uma linha própria
                var extras = Array.isArray(s.extras) ? s.extras : [];
                extras.forEach(function(ex) {
                    var extraRow = document.createElement('div');
                    extraRow.className = 'agenda-quickview-service-row';

                    var extraLeft = document.createElement('div');
                    extraLeft.className = 'agenda-quickview-service-left';
                    var extraNameEl = document.createElement('div');
                    extraNameEl.className = 'agenda-quickview-service-name';
                    var extraName = (ex.name || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                    extraNameEl.textContent = '+ ' + (extraName || 'Extra');
                    extraLeft.appendChild(extraNameEl);

                    var extraMeta = document.createElement('div');
                    extraMeta.className = 'agenda-quickview-service-meta';
                    var extraMetaParts = [];
                    if (ex.duration) {
                        extraMetaParts.push(formatMinutes(ex.duration));
                    } else if (ex.formatted_duration) {
                        extraMetaParts.push(ex.formatted_duration);
                    }
                    extraMeta.textContent = extraMetaParts.join(' · ');
                    if (extraMeta.textContent) {
                        extraLeft.appendChild(extraMeta);
                    }

                    extraRow.appendChild(extraLeft);

                    var extraPriceEl = document.createElement('div');
                    extraPriceEl.className = 'agenda-quickview-service-price';
                    if (typeof ex.formatted_price === 'string' && ex.formatted_price.trim() !== '') {
                        extraPriceEl.textContent = ex.formatted_price;
                    } else if (ex.price != null) {
                        extraPriceEl.textContent = (parseFloat(ex.price) || 0).toFixed(2).replace('.', ',') + ' €';
                    } else {
                        extraPriceEl.textContent = '';
                    }
                    extraRow.appendChild(extraPriceEl);

                    body.appendChild(extraRow);
                });
            });

            quickviewFees.forEach(function(f) {
                var feeRow = document.createElement('div');
                feeRow.className = 'agenda-quickview-service-row agenda-quickview-fee-row';
                var feeLeft = document.createElement('div');
                feeLeft.className = 'agenda-quickview-service-left';
                var feeNameEl = document.createElement('div');
                feeNameEl.className = 'agenda-quickview-service-name text-muted';
                feeNameEl.textContent = String(f.name || 'Taxa').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                feeLeft.appendChild(feeNameEl);
                feeRow.appendChild(feeLeft);
                var feePriceEl = document.createElement('div');
                feePriceEl.className = 'agenda-quickview-service-price';
                var feePrice = parseFloat(f.price) || 0;
                feePriceEl.textContent = f.formatted_price || (feePrice.toFixed(2).replace('.', ',') + ' €');
                feeRow.appendChild(feePriceEl);
                body.appendChild(feeRow);
            });
        } else {
            var serviceName = (ext.service_name || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            if (serviceName || userName) {
                var row = document.createElement('div');
                row.className = 'agenda-quickview-service-row';
                var left = document.createElement('div');
                left.className = 'agenda-quickview-service-left';
                if (serviceName) {
                    var nameEl = document.createElement('div');
                    nameEl.className = 'agenda-quickview-service-name';
                    nameEl.textContent = serviceName;
                    left.appendChild(nameEl);
                }
                if (userName) {
                    var meta = document.createElement('div');
                    meta.className = 'agenda-quickview-service-meta';
                    var metaText = userName;
                    if (isTempoPessoal && personalTimeType.formatted_duration) metaText += ' · ' + personalTimeType.formatted_duration;
                    meta.textContent = metaText;
                    left.appendChild(meta);
                }
                row.appendChild(left);
                if (totalPriceStr) {
                    var priceEl = document.createElement('div');
                    priceEl.className = 'agenda-quickview-service-price';
                    priceEl.textContent = totalPriceStr;
                    row.appendChild(priceEl);
                }
                body.appendChild(row);
            }
        }

        if (!isTempoPessoal) {
            var totalRow = document.createElement('div');
            totalRow.className = 'agenda-quickview-service-row';
            totalRow.style.marginTop = '0.5rem';
            totalRow.style.paddingTop = '0.5rem';
            totalRow.style.borderTop = '1px solid var(--border-color, rgba(0,0,0,0.1))';
            var totalLeft = document.createElement('div');
            totalLeft.className = 'agenda-quickview-service-left';
            totalLeft.textContent = 'Total';
            totalRow.appendChild(totalLeft);
            var totalVal = document.createElement('div');
            totalVal.className = 'agenda-quickview-service-price';
            totalVal.textContent = totalAmountStr;
            totalRow.appendChild(totalVal);
            body.appendChild(totalRow);

            if (!hideQuickviewPaymentDetails && bookingPaidAmount > 0.00001) {
                var reservaRow = document.createElement('div');
                reservaRow.className = 'agenda-quickview-service-row';
                var reservaLeft = document.createElement('div');
                reservaLeft.className = 'agenda-quickview-service-left';
                reservaLeft.innerHTML = '<span class="agenda-quickview-inline-badge agenda-quickview-inline-badge-reserva">Pré-pagamento</span>';
                reservaRow.appendChild(reservaLeft);
                var reservaVal = document.createElement('div');
                reservaVal.className = 'agenda-quickview-service-price';
                reservaVal.textContent = bookingPaidAmount.toFixed(2).replace('.', ',') + ' €';
                reservaRow.appendChild(reservaVal);
                body.appendChild(reservaRow);
            }

            if (!hideQuickviewPaymentDetails && invoiceSettled) {
                var paidRow = document.createElement('div');
                paidRow.className = 'agenda-quickview-service-row';
                var paidLeft = document.createElement('div');
                paidLeft.className = 'agenda-quickview-service-left';
                paidLeft.innerHTML = '<span class="agenda-quickview-inline-badge agenda-quickview-inline-badge-paid">Pagamento final</span>';
                paidRow.appendChild(paidLeft);
                var paidVal = document.createElement('div');
                paidVal.className = 'agenda-quickview-service-price';
                paidVal.textContent = finalPaidAmount.toFixed(2).replace('.', ',') + ' €';
                paidRow.appendChild(paidVal);
                body.appendChild(paidRow);
            } else if (!hideQuickviewPaymentDetails) {
                if (bookingPaidAmount > 0.00001) {
                    var dueRow = document.createElement('div');
                    dueRow.className = 'agenda-quickview-service-row';
                    var dueLeft = document.createElement('div');
                    dueLeft.className = 'agenda-quickview-service-left';
                    dueLeft.textContent = 'Falta pagar';
                    dueRow.appendChild(dueLeft);
                    var dueVal = document.createElement('div');
                    dueVal.className = 'agenda-quickview-service-price';
                    dueVal.textContent = amountDue.toFixed(2).replace('.', ',') + ' €';
                    dueRow.appendChild(dueVal);
                    body.appendChild(dueRow);
                }
            }

            if (!hideQuickviewPaymentDetails && ext.pending_final_invoice) {
                var pendingNotice = document.createElement('div');
                pendingNotice.className = 'agenda-quickview-pending-invoice-notice';
                var pendingIcon = document.createElement('i');
                pendingIcon.className = 'ri-error-warning-fill agenda-quickview-pending-invoice-icon';
                pendingIcon.setAttribute('aria-hidden', 'true');
                var pendingText = document.createElement('span');
                pendingText.className = 'agenda-quickview-pending-invoice-text';
                pendingText.textContent = 'Fatura em falta';
                pendingNotice.appendChild(pendingIcon);
                pendingNotice.appendChild(pendingText);
                body.appendChild(pendingNotice);
            }
        }
        qv.appendChild(body);

        qv.classList.add('is-open');
        // Distância do quickview ao evento (horizontal um pouco mais próxima)
        var gapX = 3;
        var gapY = 8;
        var rect = rectEl.getBoundingClientRect();
        var vw = window.innerWidth;
        var vh = window.innerHeight;
        var qvRect = qv.getBoundingClientRect();
        var qvW = qvRect.width;
        var qvH = qvRect.height;
        var left = 0;
        var top = 0;
        var spaceRight = vw - rect.right;
        var spaceLeft = rect.left;
        var spaceBottom = vh - rect.bottom;
        var spaceTop = rect.top;
        if (spaceLeft >= qvW + gapX) {
            left = rect.left - qvW - gapX;
            top = rect.top + (rect.height / 2) - (qvH / 2);
        } else if (spaceRight >= qvW + gapX) {
            left = rect.right + gapX;
            top = rect.top + (rect.height / 2) - (qvH / 2);
        } else if (spaceBottom >= qvH + gapY) {
            left = rect.left + (rect.width / 2) - (qvW / 2);
            top = rect.bottom + gapY;
        } else if (spaceTop >= qvH + gapY) {
            left = rect.left + (rect.width / 2) - (qvW / 2);
            top = rect.top - qvH - gapY;
        } else {
            left = rect.right + gapX;
            top = rect.top;
        }
        if (left + qvW > vw - 8) left = vw - qvW - 8;
        if (left < 8) left = 8;
        if (top + qvH > vh - 8) top = vh - qvH - 8;
        if (top < 8) top = 8;
        qv.style.left = left + 'px';
        qv.style.top = top + 'px';
        agendaEventQuickviewHoverId = event.id;
    }

    const TempoPessoal = {
        isCustomTypeSelected: function() {
            var selectedTypeId = ($id('tempoPessoalTipo')?.value || '').trim();
            return selectedTypeId === '';
        },
        syncCustomTitleField: function(prefillTitle) {
            var wrap = $id('tempoPessoalTituloWrap');
            var input = $id('tempoPessoalTitulo');
            if (!wrap || !input) return;
            var isCustom = TempoPessoal.isCustomTypeSelected();
            wrap.classList.toggle('d-none', !isCustom);
            input.disabled = !isCustom;
            if (isCustom) {
                if (typeof prefillTitle === 'string') input.value = prefillTitle;
                input.focus();
            } else {
                input.value = '';
            }
        },
        populateTimeOptions: function(containerSelector, selectedTime, onSelect, isEndTime) {
            var container = $(containerSelector);
            if (!container) return;
            container.innerHTML = '';
            var bounds = tempoPessoalStoreHoursOptionBounds(!!isEndTime);
            if (bounds && bounds.closed) {
                var closedMsg = document.createElement('div');
                closedMsg.className = 'dropdown-item-text small text-muted px-3 py-2';
                closedMsg.textContent = 'Loja fechada neste dia.';
                container.appendChild(closedMsg);
                return;
            }
            var minM = 0;
            var maxM = (24 * 60) - 15;
            if (bounds && bounds.minMinutes != null && bounds.maxMinutes != null) {
                minM = bounds.minMinutes;
                maxM = bounds.maxMinutes;
            }
            if (minM > maxM) {
                var noSlot = document.createElement('div');
                noSlot.className = 'dropdown-item-text small text-muted px-3 py-2';
                noSlot.textContent = 'Sem horários disponíveis.';
                container.appendChild(noSlot);
                return;
            }
            for (var m = minM; m <= maxM; m += 15) {
                var ts = minutesToTimeStr(m);
                var a = document.createElement('a');
                a.href = '#';
                a.className = 'dropdown-item tempo-pessoal-time-opt' + (ts === selectedTime ? ' active' : '');
                a.dataset.time = ts;
                a.textContent = ts;
                a.addEventListener('click', function(e) { e.preventDefault(); onSelect(this.dataset.time); });
                container.appendChild(a);
            }
        },
        refreshTimeOptionLists: function() {
            var st = ($id('tempoPessoalStartTimeToggle')?.textContent || '').trim();
            var et = ($id('tempoPessoalEndTimeToggle')?.textContent || '').trim();
            if (st === '…') st = '';
            if (et === '…') et = '';
            TempoPessoal.populateTimeOptions('.tempo-pessoal-time-options', st, TempoPessoal.applyNewStartTime, false);
            TempoPessoal.populateTimeOptions('.tempo-pessoal-end-time-options', et, TempoPessoal.applyNewEndTime, true);
        },
        applyNewStartTime: function(timeStr) {
            var startStr = $id('tempoPessoalStart').value;
            var endStr = $id('tempoPessoalEnd').value;
            if (!startStr) return;
            var start = new Date(startStr);
            var parts = (timeStr || '').match(/^(\d{1,2}):(\d{2})/);
            if (!parts) return;
            start.setHours(parseInt(parts[1], 10), parseInt(parts[2], 10), 0, 0);
            var end = endStr ? new Date(endStr) : new Date(start.getTime() + 60 * 60 * 1000);
            var durMs = end.getTime() - (new Date(startStr)).getTime();
            if (durMs < 15 * 60 * 1000) durMs = 60 * 60 * 1000;
            end = new Date(start.getTime() + durMs);
            var pad = function(n) { return String(n).padStart(2, '0'); };
            $id('tempoPessoalStart').value = start.getFullYear() + '-' + pad(start.getMonth() + 1) + '-' + pad(start.getDate()) + 'T' + pad(start.getHours()) + ':' + pad(start.getMinutes());
            $id('tempoPessoalEnd').value = end.getFullYear() + '-' + pad(end.getMonth() + 1) + '-' + pad(end.getDate()) + 'T' + pad(end.getHours()) + ':' + pad(end.getMinutes());
            $id('tempoPessoalStartTimeToggle').textContent = timeStr;
            $id('tempoPessoalEndTimeToggle').textContent = pad(end.getHours()) + ':' + pad(Math.floor(end.getMinutes() / 15) * 15);
            TempoPessoal.refreshTimeOptionLists();
            updateTempoPessoalOutOfHoursWarning();
            updateTempoPessoalPastStartGuard();
            var toggle = $id('tempoPessoalStartTimeToggle');
            if (toggle && bootstrap.Dropdown) bootstrap.Dropdown.getInstance(toggle)?.hide();
        },
        applyTypeDuration: function() {
            var startStr = $id('tempoPessoalStart')?.value;
            if (!startStr) return;
            var activeCard = $('.tempo-pessoal-type-card.active');
            var dur = activeCard ? (parseInt(activeCard.dataset.duration, 10) || 60) : 60;
            var startD = new Date(startStr);
            var endD = new Date(startD.getTime() + dur * 60 * 1000);
            var pad = function(n) { return String(n).padStart(2, '0'); };
            var et = pad(endD.getHours()) + ':' + pad(Math.floor(endD.getMinutes() / 15) * 15);
            $id('tempoPessoalEnd').value = endD.getFullYear() + '-' + pad(endD.getMonth() + 1) + '-' + pad(endD.getDate()) + 'T' + pad(endD.getHours()) + ':' + pad(endD.getMinutes());
            $id('tempoPessoalEndTimeToggle').textContent = et;
            tempoPessoalClampTimesToStoreHours();
            TempoPessoal.populateTimeOptions('.tempo-pessoal-end-time-options', et, TempoPessoal.applyNewEndTime, true);
            updateTempoPessoalOutOfHoursWarning();
            updateTempoPessoalPastStartGuard();
        },
        applyNewEndTime: function(timeStr) {
            var startStr = $id('tempoPessoalStart').value;
            if (!startStr) return;
            var start = new Date(startStr);
            var end = new Date(startStr);
            var parts = (timeStr || '').match(/^(\d{1,2}):(\d{2})/);
            if (!parts) return;
            end.setHours(parseInt(parts[1], 10), parseInt(parts[2], 10), 0, 0);
            if (end.getTime() <= start.getTime()) end = new Date(start.getTime() + 60 * 60 * 1000);
            var pad = function(n) { return String(n).padStart(2, '0'); };
            $id('tempoPessoalEnd').value = end.getFullYear() + '-' + pad(end.getMonth() + 1) + '-' + pad(end.getDate()) + 'T' + pad(end.getHours()) + ':' + pad(end.getMinutes());
            $id('tempoPessoalEndTimeToggle').textContent = timeStr;
            TempoPessoal.populateTimeOptions('.tempo-pessoal-end-time-options', timeStr, TempoPessoal.applyNewEndTime, true);
            updateTempoPessoalOutOfHoursWarning();
            updateTempoPessoalPastStartGuard();
            var toggle = $id('tempoPessoalEndTimeToggle');
            if (toggle && bootstrap.Dropdown) bootstrap.Dropdown.getInstance(toggle)?.hide();
        },
        syncHiddenFromInputs: function() {
            var dateStr = $id('tempoPessoalDateInput')?.value || '';
            var startTimeStr = ($id('tempoPessoalStartTimeToggle')?.textContent || '').trim();
            var endTimeStr = ($id('tempoPessoalEndTimeToggle')?.textContent || '').trim();
            if (!dateStr || !startTimeStr || startTimeStr === '…') return;
            if (!endTimeStr || endTimeStr === '…') endTimeStr = startTimeStr;
            var datePart = dateStr.match(/^(\d{4})-(\d{2})-(\d{2})/);
            var startPart = startTimeStr.match(/^(\d{1,2}):(\d{2})/);
            var endPart = endTimeStr.match(/^(\d{1,2}):(\d{2})/);
            if (!datePart || !startPart || !endPart) return;
            var startIso = datePart[1] + '-' + datePart[2] + '-' + datePart[3] + 'T' + startPart[1].padStart(2, '0') + ':' + startPart[2];
            var endIso = datePart[1] + '-' + datePart[2] + '-' + datePart[3] + 'T' + endPart[1].padStart(2, '0') + ':' + endPart[2];
            var startD = new Date(startIso);
            var endD = new Date(endIso);
            if (endD.getTime() <= startD.getTime()) {
                endD = new Date(startD.getTime() + 60 * 60 * 1000);
                $id('tempoPessoalEndTimeToggle').textContent = String(endD.getHours()).padStart(2, '0') + ':' + String(endD.getMinutes()).padStart(2, '0');
                TempoPessoal.populateTimeOptions('.tempo-pessoal-end-time-options', $id('tempoPessoalEndTimeToggle').textContent, TempoPessoal.applyNewEndTime, true);
            }
            $id('tempoPessoalStart').value = startIso;
            $id('tempoPessoalEnd').value = endD.getFullYear() + '-' + String(endD.getMonth() + 1).padStart(2, '0') + '-' + String(endD.getDate()).padStart(2, '0') + 'T' + String(endD.getHours()).padStart(2, '0') + ':' + String(endD.getMinutes()).padStart(2, '0');
            updateTempoPessoalOutOfHoursWarning();
        }
    };

    function openTempoPessoalModal(startStr, endStr, resourceId) {
        $id('tempoPessoalEventId').value = '';
        $id('tempoPessoalStart').value = startStr || '';
        $id('tempoPessoalEnd').value = endStr || '';
        $id('tempoPessoalMembro').value = resourceId ? String(resourceId) : (currentUserIsAdmin ? '' : String(C.authId || ''));
        $id('tempoPessoalTitulo').value = '';
        var firstCard = $('.tempo-pessoal-type-card');
        if (firstCard) {
            $$('.tempo-pessoal-type-card').forEach(function(c) { c.classList.remove('active'); });
            firstCard.classList.add('active');
            $id('tempoPessoalTipo').value = firstCard.dataset.id || '';
            TempoPessoal.applyTypeDuration();
        } else {
            $id('tempoPessoalTipo').value = '';
        }
        $id('tempoPessoalDescricao').value = '';
        $id('tempoPessoalDeleteBtn').style.display = 'none';
        setTempoPessoalModalReadOnly(false);
        var startD = startStr ? new Date(startStr) : new Date();
        var endD = endStr ? new Date(endStr) : new Date(startD.getTime() + 60 * 60 * 1000);
        var pad = function(n) { return String(n).padStart(2, '0'); };
        var daysPt = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
        var monthsPtLong = ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
        var ymd = startD.getFullYear() + '-' + pad(startD.getMonth() + 1) + '-' + pad(startD.getDate());
        var dateLabel = daysPt[startD.getDay()] + ', ' + startD.getDate() + ' ' + monthsPtLong[startD.getMonth()];
        var st = pad(startD.getHours()) + ':' + pad(Math.floor(startD.getMinutes() / 15) * 15);
        var et = firstCard ? ($id('tempoPessoalEndTimeToggle').textContent || pad(endD.getHours()) + ':' + pad(Math.floor(endD.getMinutes() / 15) * 15)) : (pad(endD.getHours()) + ':' + pad(Math.floor(endD.getMinutes() / 15) * 15));
        $id('tempoPessoalDateInput').value = ymd;
        $id('tempoPessoalDateToggle').textContent = dateLabel;
        if (window.tempoPessoalDateFlatpickr) window.tempoPessoalDateFlatpickr.setDate(ymd, false);
        $id('tempoPessoalStartTimeToggle').textContent = st;
        if (!firstCard) $id('tempoPessoalEndTimeToggle').textContent = et;
        TempoPessoal.syncHiddenFromInputs();
        tempoPessoalClampTimesToStoreHours();
        TempoPessoal.refreshTimeOptionLists();
        TempoPessoal.syncCustomTitleField();
        updateTempoPessoalOutOfHoursWarning();
        updateTempoPessoalPastStartGuard();
        bootstrap.Modal.getOrCreateInstance($id('tempoPessoalModal')).show();
    }

    function populateTempoPessoalModal(data) {
        $id('tempoPessoalEventId').value = data.id || '';
        $id('tempoPessoalStart').value = data.start_at || '';
        $id('tempoPessoalEnd').value = data.end_at || '';
        $id('tempoPessoalMembro').value = data.user_id ? String(data.user_id) : '';
        var typeId = data.personal_time_type_id ? String(data.personal_time_type_id) : null;
        var cards = $$('.tempo-pessoal-type-card');
        var selectedCard = typeId ? $('.tempo-pessoal-type-card[data-id="' + typeId + '"]') : null;
        if (!selectedCard && data.title) {
            selectedCard = Array.prototype.find.call(cards, function(c) { return (c.dataset.name || '').trim() === (data.title || '').trim(); });
        }
        if (!selectedCard && !typeId) {
            selectedCard = Array.prototype.find.call(cards, function(c) { return c.dataset.isCustom === '1'; }) || null;
        }
        if (!selectedCard) selectedCard = cards[0];
        cards.forEach(function(c) { c.classList.remove('active'); });
        if (selectedCard) {
            selectedCard.classList.add('active');
            $id('tempoPessoalTipo').value = selectedCard.dataset.id || '';
        } else {
            $id('tempoPessoalTipo').value = typeId || (cards[0] ? cards[0].dataset.id : '') || '';
        }
        $id('tempoPessoalDescricao').value = data.description || '';
        var pastReadonly = !!(data.start_at && agendaInstantIsPastInStore(data.start_at));
        setTempoPessoalModalReadOnly(pastReadonly);
        $id('tempoPessoalDeleteBtn').style.display = (data.id && !pastReadonly) ? 'inline-block' : 'none';
        TempoPessoal.syncCustomTitleField(data.title || '');
        if (pastReadonly) {
            var titulo = $id('tempoPessoalTitulo');
            if (titulo) titulo.readOnly = true;
        }
        toggleOutOfHoursWarning('tempoPessoalHorarioAviso', false);
        var startDate = data.start_at ? new Date(data.start_at) : null;
        var endDate = data.end_at ? new Date(data.end_at) : null;
        if (startDate) {
            var pad = function(n) { return String(n).padStart(2, '0'); };
            var ymd = startDate.getFullYear() + '-' + pad(startDate.getMonth() + 1) + '-' + pad(startDate.getDate());
            var dateLabel = DAYS_LONG[startDate.getDay()] + ', ' + startDate.getDate() + ' ' + MONTHS_LONG[startDate.getMonth()];
            var st = pad(startDate.getHours()) + ':' + pad(Math.floor(startDate.getMinutes() / 15) * 15);
            var et = endDate ? (pad(endDate.getHours()) + ':' + pad(Math.floor(endDate.getMinutes() / 15) * 15)) : st;
            $id('tempoPessoalDateInput').value = ymd;
            $id('tempoPessoalDateToggle').textContent = dateLabel;
            if (window.tempoPessoalDateFlatpickr) window.tempoPessoalDateFlatpickr.setDate(ymd, false);
            $id('tempoPessoalStartTimeToggle').textContent = st;
            $id('tempoPessoalEndTimeToggle').textContent = et;
            TempoPessoal.syncHiddenFromInputs();
            tempoPessoalClampTimesToStoreHours();
            TempoPessoal.refreshTimeOptionLists();
            updateTempoPessoalOutOfHoursWarning();
        }
        updateTempoPessoalPastStartGuard();
    }

    var agendaMembersServicesUrl = (C.agendaMembersServicesUrl || '');
    var agendaClientsUrl = (C.agendaClientsUrl || '');

    function agendaClientTagsSyncUrl(clientId) {
        var base = String(agendaClientsUrl || '').replace(/\/$/, '');
        if (!base || !clientId) return '';
        return base + '/' + encodeURIComponent(clientId) + '/tags';
    }

    function agendaRenderClientTags(mountId, client) {
        var mount = $id(mountId);
        if (!mount || typeof window.ClientTags === 'undefined') return;
        window.ClientTags.mount(mount, client, {
            readonly: !canEditClientContacts,
            syncUrl: client && client.id ? agendaClientTagsSyncUrl(client.id) : '',
            variant: 'profile'
        });
    }

    function agendaEscAttr(s) {
        return String(s || '').replace(/&/g, '&amp;').replace(/"/g, '&quot;');
    }
    /** Telefone legível (servidor: formatted_phone); fallback para E.164 guardado. */
    function agendaClientPhoneLabel(c) {
        if (!c) return '…';
        if (c.formatted_phone) return c.formatted_phone;
        return c.phone || '…';
    }
    /**
     * Atualiza nome / telemóvel / avatar do cliente no calendário (fc-events),
     * no detalhe aberto e no quickview — sem refetch.
     */
    function agendaSyncClientDisplayOnCalendar(client) {
        if (!client || client.id == null || client.id === '') return;
        var clientId = String(client.id);
        var name = String(client.name || '');
        var phone = String(client.phone || '');
        var formattedPhone = String(client.formatted_phone || '');
        var avatarUrl = String(client.avatar_url || '');
        var avatarProp = avatarUrl !== '' ? avatarUrl : null;

        if (typeof eventDetailCurrentData !== 'undefined' && eventDetailCurrentData
            && String(eventDetailCurrentData.client_id || '') === clientId) {
            eventDetailCurrentData.client_name = name;
            eventDetailCurrentData.client_phone = phone;
            eventDetailCurrentData.client_formatted_phone = formattedPhone;
            eventDetailCurrentData.client_avatar_url = avatarProp;
        }

        if (calendar && typeof calendar.getEvents === 'function') {
            calendar.getEvents().forEach(function(ev) {
                var ext = ev.extendedProps || {};
                if (String(ext.client_id || '') !== clientId) return;
                if (String(ext.client_name || '') !== name) {
                    ev.setExtendedProp('client_name', name);
                }
                if (String(ext.client_phone || '') !== phone) {
                    ev.setExtendedProp('client_phone', phone);
                }
                if (String(ext.client_formatted_phone || '') !== formattedPhone) {
                    ev.setExtendedProp('client_formatted_phone', formattedPhone);
                }
                if ((ext.client_avatar_url || null) !== avatarProp) {
                    ev.setExtendedProp('client_avatar_url', avatarProp);
                }
            });
        }

        agendaRefreshOpenQuickviewClientDisplay(clientId, {
            name: name,
            phone: formattedPhone || phone,
            avatar_url: avatarUrl
        });
    }
    function agendaClientInitials(name) {
        var initials = String(name || '?').split(/\s+/).map(function(w) { return w.charAt(0) || ''; }).slice(0, 2).join('').toUpperCase();
        return initials || '?';
    }
    function agendaRefreshOpenQuickviewClientDisplay(clientId, snap) {
        var qv = $id('agendaEventQuickview');
        if (!qv || !qv.classList.contains('is-open')) return;
        if (!calendar || !agendaEventQuickviewHoverId) return;
        var ev = typeof calendar.getEventById === 'function'
            ? calendar.getEventById(String(agendaEventQuickviewHoverId))
            : null;
        if (!ev || String((ev.extendedProps || {}).client_id || '') !== String(clientId)) return;

        var nameEl = qv.querySelector('.agenda-quickview-client-name');
        if (nameEl) nameEl.textContent = (snap && snap.name) || '…';

        var phoneText = String((snap && snap.phone) || '').trim();
        var phoneEl = qv.querySelector('.agenda-quickview-client-phone');
        var textWrap = qv.querySelector('.agenda-quickview-client-text');
        if (phoneText && showClientProfileFields) {
            if (!phoneEl && textWrap) {
                phoneEl = document.createElement('span');
                phoneEl.className = 'agenda-quickview-client-phone';
                var nameNode = textWrap.querySelector('.agenda-quickview-client-name');
                if (nameNode && nameNode.nextSibling) {
                    textWrap.insertBefore(phoneEl, nameNode.nextSibling);
                } else {
                    textWrap.appendChild(phoneEl);
                }
            }
            if (phoneEl) phoneEl.textContent = phoneText;
        } else if (phoneEl) {
            phoneEl.remove();
        }

        var clientRow = qv.querySelector('.agenda-quickview-client');
        if (!clientRow) return;
        var avatarUrl = String((snap && snap.avatar_url) || '').trim();
        var img = clientRow.querySelector('.agenda-quickview-avatar');
        var fallback = clientRow.querySelector('.agenda-quickview-avatar-fallback');
        if (avatarUrl) {
            if (fallback) fallback.remove();
            if (!img) {
                img = document.createElement('img');
                img.className = 'agenda-quickview-avatar';
                img.alt = '';
                clientRow.insertBefore(img, clientRow.firstChild);
            }
            img.src = avatarUrl;
        } else {
            if (img) img.remove();
            if (!fallback) {
                fallback = document.createElement('div');
                fallback.className = 'agenda-quickview-avatar-fallback';
                clientRow.insertBefore(fallback, clientRow.firstChild);
            }
            fallback.textContent = agendaClientInitials(snap && snap.name);
        }
    }
    /** Telemóvel sem indicativo (+351 …) para labels da pesquisa de cliente. */
    function agendaPhoneNationalForSearch(phone) {
        var s = String(phone || '').trim();
        if (!s) return '';
        var withSpace = s.match(/^\+\d{1,4}\s+(.+)$/);
        if (withSpace) return withSpace[1].trim();
        var pt = s.match(/^\+351(\d+)$/);
        if (pt) return pt[1];
        var e164 = s.match(/^\+(\d{1,3})(\d{7,})$/);
        if (e164) return e164[2];
        return s;
    }
    function agendaOcClientSearchChoiceLabel(c) {
        if (!c) return '';
        var phone = agendaPhoneNationalForSearch(c.formatted_phone || c.phone || '');
        return (c.name || '') + (phone ? ' · ' + phone : '');
    }
    function agendaClientNifLabel(c) {
        if (!c) return 'Sem NIF';
        var nif = String(c.nif || '').trim();
        return nif !== '' ? ('NIF ' + nif) : 'Sem NIF';
    }
    function agendaClientInitials(name) {
        var nm = String(name || '').trim();
        if (!nm) return '?';
        return nm.split(/\s+/).map(function(w) { return w[0] || ''; }).slice(0, 2).join('').toUpperCase() || '?';
    }
    function agendaOcSetAvatarFallback(prefix, name) {
        var fb = $id(prefix + 'ClientAvatarFallback');
        var initialsEl = $id(prefix + 'ClientAvatarInitials');
        var initials = agendaClientInitials(name);
        if (initialsEl) {
            initialsEl.textContent = initials;
        } else if (fb) {
            fb.textContent = initials;
        }
    }
    function agendaOcSetProfileValueDisplay(textEl, addBtn, value) {
        var v = String(value == null ? '' : value).trim();
        if (textEl) {
            if (v !== '') {
                textEl.textContent = v;
                textEl.setAttribute('title', v);
                textEl.classList.remove('d-none');
            } else {
                textEl.textContent = '';
                textEl.removeAttribute('title');
                textEl.classList.add('d-none');
            }
        }
        if (addBtn) addBtn.classList.toggle('d-none', v !== '');
    }
    var AGENDA_OC_PROFILE_FIELD_KEYS = ['name', 'phone', 'email', 'birth_date', 'nif', 'origem', 'profissao', 'nationality', 'preferred_schedule', 'allergies'];
    function agendaOcProfileFieldSuffix(fieldKey) {
        return ({
            name: 'Name',
            phone: 'Phone',
            email: 'Email',
            birth_date: 'BirthDate',
            nif: 'Nif',
            origem: 'Origem',
            profissao: 'Profissao',
            nationality: 'Nationality',
            preferred_schedule: 'PreferredSchedule',
            allergies: 'Allergies'
        })[fieldKey] || '';
    }
    function agendaOcPreferredScheduleLabel(prefix, value) {
        var v = String(value || '').trim();
        if (!v) return '';
        var select = $id(prefix + 'ClientPreferredScheduleInput');
        if (select) {
            for (var i = 0; i < select.options.length; i++) {
                if (select.options[i].value === v) return select.options[i].textContent || v;
            }
        }
        return v;
    }
    function agendaOcSetClientSinceDisplay(prefix, c) {
        var sinceEl = $id(prefix + 'ClientSelectedSince');
        if (!sinceEl) return;
        var sinceVal = String((c && c.client_since) || '').trim();
        var sinceDate = String((c && c.client_since_date) || '').trim();
        sinceEl.textContent = sinceVal || '—';
        sinceEl.removeAttribute('title');
        if (sinceDate) sinceEl.setAttribute('title', sinceDate);
        else if (sinceVal) sinceEl.setAttribute('title', sinceVal);
    }
    function agendaOcProfileFieldRow(prefix, fieldKey) {
        var card = $id(prefix + 'ClientSelectedCard');
        if (card) {
            var inCard = card.querySelector('[data-profile-field="' + fieldKey + '"]');
            if (inCard) return inCard;
        }
        var view = $id(prefix + 'ClientProfileView');
        if (!view) return null;
        return view.querySelector('[data-profile-field="' + fieldKey + '"]');
    }
    /** Foco no input com cursor no fim (sem selecionar o texto). */
    function agendaFocusInputCaretEnd(input) {
        if (!input) return;
        try {
            input.focus();
            if (input.tagName === 'SELECT') return;
            var len = String(input.value || '').length;
            if (typeof input.setSelectionRange === 'function') {
                input.setSelectionRange(len, len);
            }
        } catch (e) { /* ignore */ }
    }
    function agendaOcEnsureOrigemOption(select, value) {
        if (!select) return;
        var v = String(value || '');
        var extra = select.querySelector('option[data-legacy="1"]');
        if (extra) extra.remove();
        if (v === '') {
            select.value = '';
            return;
        }
        var found = false;
        Array.prototype.forEach.call(select.options, function(opt) {
            if (opt.value === v) found = true;
        });
        if (!found) {
            var o = document.createElement('option');
            o.value = v;
            o.textContent = v;
            o.setAttribute('data-legacy', '1');
            if (select.options.length > 1) {
                select.insertBefore(o, select.options[1]);
            } else {
                select.appendChild(o);
            }
        }
        select.value = v;
    }
    function agendaOcExitAllProfileInlineEdits(prefix) {
        AGENDA_OC_PROFILE_FIELD_KEYS.forEach(function(key) {
            var row = agendaOcProfileFieldRow(prefix, key);
            if (row) row.classList.remove('is-editing');
            var input = $id(prefix + 'Client' + agendaOcProfileFieldSuffix(key) + 'Input');
            if (input) input.classList.add('d-none');
        });
    }
    function agendaOcSetClientDetailsOpen(prefix, open) {
        var panel = document.querySelector('#' + prefix + 'ClientSelectedCard .agenda-oc-client-panel');
        var toggle = $id(prefix + 'ClientDetailsToggle');
        var isOpen = !!open;
        if (panel) panel.classList.toggle('is-details-open', isOpen);
        if (toggle) {
            toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            var labelText = isOpen ? 'Ver menos' : 'Ver dados';
            var label = toggle.querySelector('.agenda-oc-client-panel__more-toggle-label');
            if (label) label.textContent = labelText;
            toggle.setAttribute('title', labelText);
            toggle.setAttribute('aria-label', labelText);
        }
    }
    function agendaOcBindClientDetailsToggle(prefix) {
        var toggle = $id(prefix + 'ClientDetailsToggle');
        if (!toggle || toggle.dataset.bound === '1') return;
        toggle.dataset.bound = '1';
        toggle.addEventListener('click', function() {
            var panel = document.querySelector('#' + prefix + 'ClientSelectedCard .agenda-oc-client-panel');
            var nextOpen = !(panel && panel.classList.contains('is-details-open'));
            agendaOcSetClientDetailsOpen(prefix, nextOpen);
        });
    }
    function agendaOcBindClientAllergiesIcon(prefix) {
        var btn = $id(prefix + 'ClientAllergiesIconBtn');
        if (!btn || btn.dataset.bound === '1') return;
        btn.dataset.bound = '1';
        btn.addEventListener('click', function() {
            if (prefix === 'eventDetailOc' && typeof eventDetailOcStartProfileInlineEdit === 'function') {
                eventDetailOcStartProfileInlineEdit('allergies');
                return;
            }
            if (prefix === 'agendaOc' && typeof agendaOcStartProfileInlineEdit === 'function') {
                agendaOcStartProfileInlineEdit('allergies');
                return;
            }
            var addBtn = $id(prefix + 'ClientAllergiesAddBtn');
            if (addBtn && typeof addBtn.click === 'function') addBtn.click();
        });
    }
    function agendaOcSaveProfileInlineEditOnOutsideClick(ev) {
        var target = ev && ev.target;
        if (!target || !target.closest) return;
        if (target.closest('.flatpickr-calendar') || target.closest('.flatpickr-crm-panel')) return;
        /* Select nativo de mês/ano: o clique nas <option> muitas vezes não está dentro de .flatpickr-calendar */
        var openCal = document.querySelector('.flatpickr-calendar.open');
        if (openCal) {
            var tag = String(target.tagName || '').toUpperCase();
            if (tag === 'OPTION' || tag === 'SELECT') return;
            var ae = document.activeElement;
            if (ae && ae.closest && ae.closest('.flatpickr-calendar')) return;
        }
        if (typeof eventDetailOcInlineField !== 'undefined' && eventDetailOcInlineField) {
            if (eventDetailOcClientProfileSaving) return;
            var edRow = agendaOcProfileFieldRow('eventDetailOc', eventDetailOcInlineField);
            if (edRow && edRow.contains(target)) return;
            eventDetailOcSaveProfileInlineField(eventDetailOcInlineField);
        }
        if (typeof agendaOcInlineField !== 'undefined' && agendaOcInlineField) {
            if (agendaOcClientProfileSaving) return;
            var ocRow = agendaOcProfileFieldRow('agendaOc', agendaOcInlineField);
            if (ocRow && ocRow.contains(target)) return;
            agendaOcSaveProfileInlineField(agendaOcInlineField);
        }
    }
    if (!window.__agendaOcProfileInlineOutsideBound) {
        window.__agendaOcProfileInlineOutsideBound = true;
        document.addEventListener('mousedown', agendaOcSaveProfileInlineEditOnOutsideClick, true);
    }
    function agendaBirthdayBadgeHtml(title) {
        var t = agendaEscAttr(title || 'Aniversário do cliente');
        return '<span class="agenda-event-birthday-badge" title="' + t + '" aria-label="' + t + '"><i class="ph ph-cake" aria-hidden="true"></i></span>';
    }
    function agendaFirstVisitBadgeHtml() {
        var t = '1.ª visita';
        return '<span class="agenda-event-birthday-badge agenda-event-first-badge" title="' + t + '" aria-label="' + t + '"><i class="ph ph-calendar-star" aria-hidden="true"></i></span>';
    }
    function agendaClientAlertIconHtml() {
        var t = 'Alertas do cliente';
        return '<i class="ph ph-warning-circle fc-event-client-alert" title="' + t + '" aria-label="' + t + '"></i>';
    }
    function agendaClientHasAlertsFromPayload(client) {
        if (!client) return false;
        return String(client.allergies || '').trim() !== ''
            || String(client.contraindications || '').trim() !== '';
    }
    function agendaSyncClientAlertsOnCalendar(clientId, hasAlerts) {
        if (clientId == null || clientId === '') return;
        var id = String(clientId);
        var flag = !!hasAlerts;
        if (typeof eventDetailCurrentData !== 'undefined' && eventDetailCurrentData
            && String(eventDetailCurrentData.client_id || '') === id) {
            eventDetailCurrentData.client_has_alerts = flag;
        }
        if (!calendar || typeof calendar.getEvents !== 'function') return;
        calendar.getEvents().forEach(function(ev) {
            var ext = ev.extendedProps || {};
            if (String(ext.client_id || '') !== id) return;
            if (!!ext.client_has_alerts === flag) return;
            ev.setExtendedProp('client_has_alerts', flag);
        });
    }
    /** Aniversário só no próprio dia da marcação (29/02 conta a 28/02 nos anos não bissextos). */
    function agendaClientBirthdayScope(birthDateStr, appointmentDate) {
        if (!birthDateStr || !appointmentDate) return null;
        var parts = String(birthDateStr).trim().match(/^(\d{4})-(\d{2})-(\d{2})/);
        if (!parts) return null;
        var bMonth = parseInt(parts[2], 10);
        var bDay = parseInt(parts[3], 10);
        var a = appointmentDate instanceof Date ? appointmentDate : new Date(appointmentDate);
        if (isNaN(a.getTime())) return null;
        var y = a.getFullYear();
        var leap = (y % 4 === 0 && y % 100 !== 0) || y % 400 === 0;
        if (bMonth === 2 && bDay === 29 && !leap) bDay = 28;
        return ((a.getMonth() + 1) === bMonth && a.getDate() === bDay) ? 'day' : null;
    }
    function eventDetailOcResolveAppointmentDateForBirthday() {
        var dStr = agendaOcReadDateStr('eventDetailOcDate', eventDetailOcDateFlatpickr);
        if (dStr) return dStr;
        var startAt = eventDetailCurrentData && eventDetailCurrentData.start_at;
        if (!startAt) return null;
        var d = new Date(startAt);
        if (isNaN(d.getTime())) return null;
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    function agendaOcResolveAppointmentDateForBirthday() {
        return agendaOcReadDateStr('agendaOcDate', agendaOcDateFlatpickr) || null;
    }
    function agendaOcApplyClientTechnicalSheet(pfx, c) {
        var alerts = String((c && c.allergies) || '').trim();
        agendaOcSetProfileValueDisplay(
            $id(pfx + 'ClientSelectedAllergies'),
            $id(pfx + 'ClientAllergiesAddBtn'),
            alerts
        );
        var alertsEl = $id(pfx + 'ClientSelectedAllergies');
        if (alertsEl) {
            if (alerts) alertsEl.setAttribute('title', alerts);
            else alertsEl.setAttribute('title', 'Clique para editar');
        }
        var allergiesInput = $id(pfx + 'ClientAllergiesInput');
        if (allergiesInput && !allergiesInput.disabled) allergiesInput.value = alerts;
        var alertsWrap = $id(pfx + 'ClientAllergiesViewField');
        if (alertsWrap) alertsWrap.classList.toggle('has-allergies', !!alerts);
        var allergiesIcon = $id(pfx + 'ClientAllergiesIconBtn');
        if (allergiesIcon) {
            // Vazio: ícone no hero (mobile). Preenchido: painel de alergias.
            allergiesIcon.classList.toggle('d-none', !!alerts);
        }
    }

    var agendaClinicalSchemaUrl = C.agendaClinicalSchemaUrl || '';
    var agendaClinicalState = {
        agendaOc: { schema: null, sheet: null, prefs: null, values: {}, stashByCategory: {} },
        eventDetailOc: { schema: null, sheet: null, prefs: null, values: {}, stashByCategory: {} }
    };

    function agendaClinicalEscape(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function agendaClinicalEnsureState(prefix) {
        if (!agendaClinicalState[prefix]) {
            agendaClinicalState[prefix] = { schema: null, sheet: null, prefs: null, values: {}, stashByCategory: {} };
        }
        var st = agendaClinicalState[prefix];
        if (!st.values) st.values = {};
        if (!st.stashByCategory) st.stashByCategory = {};
        return st;
    }

    function agendaClinicalResetState(prefix) {
        agendaClinicalState[prefix] = { schema: null, sheet: null, prefs: null, values: {}, stashByCategory: {} };
        agendaClinicalRenderSummary(prefix);
    }

    /** Extrai valor cru de entry de sheet ({ value } | primitivo). */
    function agendaClinicalUnwrapSheetEntry(entry) {
        if (entry && typeof entry === 'object' && !Array.isArray(entry) && Object.prototype.hasOwnProperty.call(entry, 'value')) {
            return entry.value;
        }
        return entry;
    }

    /**
     * Merge mapa category_id → { field: value } para o stash.
     * Chaves com valor vazio são removidas do stash (ex.: campo limpo na layer).
     */
    function agendaClinicalMergeValuesIntoStash(st, byCategoryMap, opts) {
        opts = opts || {};
        var clearEmpty = opts.clearEmpty !== false;
        st.stashByCategory = st.stashByCategory || {};
        Object.keys(byCategoryMap || {}).forEach(function(cid) {
            var block = byCategoryMap[cid];
            if (!block || typeof block !== 'object') return;
            st.stashByCategory[cid] = st.stashByCategory[cid] || {};
            Object.keys(block).forEach(function(key) {
                var v = agendaClinicalUnwrapSheetEntry(block[key]);
                if (agendaClinicalIsEmpty(v)) {
                    if (clearEmpty) delete st.stashByCategory[cid][key];
                    return;
                }
                st.stashByCategory[cid][key] = v;
            });
            if (!Object.keys(st.stashByCategory[cid]).length) delete st.stashByCategory[cid];
        });
    }

    /** Seed do stash a partir do sheet BD — não sobrescreve valores já no stash. */
    function agendaClinicalSeedStashFromSheet(st, sheet) {
        var by = sheet && sheet.by_category;
        if (!by || typeof by !== 'object') return;
        st.stashByCategory = st.stashByCategory || {};
        Object.keys(by).forEach(function(cid) {
            var block = by[cid];
            if (!block || typeof block !== 'object') return;
            st.stashByCategory[cid] = st.stashByCategory[cid] || {};
            Object.keys(block).forEach(function(key) {
                if (!agendaClinicalIsEmpty(st.stashByCategory[cid][key])) return;
                var v = agendaClinicalUnwrapSheetEntry(block[key]);
                if (!agendaClinicalIsEmpty(v)) st.stashByCategory[cid][key] = v;
            });
            if (!Object.keys(st.stashByCategory[cid]).length) delete st.stashByCategory[cid];
        });
    }

    function agendaClinicalFieldValueFromSheet(sheet, categoryId, key) {
        var by = sheet && sheet.by_category ? sheet.by_category : null;
        if (!by) return null;
        var block = by[String(categoryId)] || by[categoryId];
        if (!block || !Object.prototype.hasOwnProperty.call(block, key)) return null;
        return agendaClinicalUnwrapSheetEntry(block[key]);
    }

    function agendaClinicalPrefValue(prefs, categoryId, key) {
        var by = prefs && prefs.by_category ? prefs.by_category : null;
        if (!by) return null;
        var block = by[String(categoryId)] || by[categoryId];
        if (!block) return null;
        return Object.prototype.hasOwnProperty.call(block, key) ? block[key] : null;
    }

    function agendaClinicalIsEmpty(v) {
        if (v == null || v === '') return true;
        if (Array.isArray(v) && !v.length) return true;
        if (v && typeof v === 'object' && !Array.isArray(v) && Object.prototype.hasOwnProperty.call(v, 'id')) {
            return !(v.id > 0 || String(v.id || '').trim() !== '');
        }
        return false;
    }

    function agendaClinicalMaterialId(v) {
        if (v == null || v === '') return '';
        if (typeof v === 'object' && !Array.isArray(v) && v.id != null) return String(v.id);
        return String(v);
    }

    function agendaClinicalDisplay(v) {
        if (v === true || v === 'true' || v === 1 || v === '1') return 'Sim';
        if (v === false || v === 'false' || v === 0 || v === '0') return 'Não';
        if (v && typeof v === 'object' && !Array.isArray(v) && (v.name || v.code || v.id)) {
            var name = String(v.name || '').trim();
            var code = String(v.code || '').trim();
            if (name && code) return name + ' (' + code + ')';
            if (name) return name;
            if (code) return code;
            return v.id != null ? '#' + v.id : '';
        }
        return Array.isArray(v) ? v.join(', ') : String(v);
    }

    function agendaClinicalSchemaFields(st) {
        var out = [];
        var cats = st && st.schema && Array.isArray(st.schema.categories) ? st.schema.categories : [];
        cats.forEach(function(cat) {
            (cat.fields || []).forEach(function(field) {
                out.push({ cat: cat, field: field });
            });
        });
        return out;
    }

    function agendaClinicalUsePills(field) {
        var opts = Array.isArray(field.options) ? field.options : [];
        if (!opts.length || opts.length > 8) return false;
        return opts.every(function(o) { return String(o).length <= 22; });
    }

    function agendaClinicalRenderFieldHtml(field, categoryId, value, fromPref) {
        var id = 'clinicalModal_' + categoryId + '_' + field.key;
        var label = agendaClinicalEscape(field.label || field.key);
        var req = field.is_required ? ' <span class="text-danger">*</span>' : '';
        var opts = Array.isArray(field.options) ? field.options : [];
        var type = field.input_type;
        var control = type;
        if ((type === 'select' || type === 'multiselect') && agendaClinicalUsePills(field)) control = type === 'select' ? 'pills' : 'pills-multi';
        if (type === 'material') control = 'material-pills';
        var wide = type === 'textarea' || control === 'pills' || control === 'pills-multi' || control === 'material-pills' || type === 'multiselect';
        var html = '<div class="csheet-field' + (wide ? ' csheet-field--wide' : '') + '" data-category-id="' + agendaClinicalEscape(categoryId) + '" data-field-key="' + agendaClinicalEscape(field.key) + '" data-input-type="' + agendaClinicalEscape(type) + '" data-control="' + control + '">';
        html += '<label class="csheet-field__label" for="' + id + '">' + label + req;
        if (fromPref) html += ' <span class="csheet-pref-badge" title="Pré-preenchido com a preferência do cliente"><i class="ph ph-heart"></i> Preferência</span>';
        html += '</label>';
        if (control === 'material-pills') {
            var materials = Array.isArray(field.material_choices) ? field.material_choices.slice() : [];
            var selectedId = agendaClinicalMaterialId(value);
            // Valor actual arquivado / fora do catálogo activo → manter visível na ficha
            if (selectedId && !materials.some(function(m) { return String(m.id) === selectedId; })) {
                var orphan = (value && typeof value === 'object' && !Array.isArray(value)) ? value : { id: selectedId };
                var orphanPhoto = orphan.photo_url || '';
                if (!orphanPhoto && orphan.photo_path) {
                    orphanPhoto = '/storage/' + String(orphan.photo_path).replace(/^\/+/, '');
                }
                materials.unshift({
                    id: orphan.id != null ? orphan.id : selectedId,
                    name: orphan.name || ('#' + selectedId),
                    code: orphan.code || null,
                    brand: orphan.brand || null,
                    finish: orphan.finish || null,
                    finish_label: orphan.finish_label || null,
                    hex: orphan.hex || null,
                    photo_url: orphanPhoto || null,
                    archived: true
                });
            }
            html += '<div class="csheet-material-picker" data-material-picker>';
            if (materials.length >= 6) {
                html += '<div class="csheet-material-search">';
                html += '<label class="visually-hidden" for="' + id + '_search">Pesquisar materiais</label>';
                html += '<input type="search" class="form-control form-control-sm" id="' + id + '_search" data-csheet-material-search placeholder="Pesquisar…" autocomplete="off">';
                html += '</div>';
            }
            html += '<div class="csheet-pills csheet-material-pills" id="' + id + '" role="radiogroup">';
            if (!materials.length) {
                html += '<span class="text-muted small">Sem materiais no catálogo.</span>';
            }
            materials.forEach(function(m) {
                var mid = String(m.id);
                var on = selectedId !== '' && selectedId === mid;
                var photoUrl = m.photo_url || '';
                if (!photoUrl && m.photo_path) {
                    photoUrl = '/storage/' + String(m.photo_path).replace(/^\/+/, '');
                }
                var swatchStyle = photoUrl
                    ? 'background-image:url(' + JSON.stringify(String(photoUrl)) + ');background-size:cover;background-position:center;'
                    : (m.hex
                        ? 'background:' + agendaClinicalEscape(m.hex) + ';'
                        : 'background:transparent;border-style:dashed;');
                var meta = agendaClinicalEscape(m.name || ('#' + mid));
                if (m.code) meta += ' <span class="csheet-material-pill__code">' + agendaClinicalEscape(m.code) + '</span>';
                if (m.brand) meta += ' <span class="csheet-material-pill__code">' + agendaClinicalEscape(m.brand) + '</span>';
                if (m.finish_label || m.finish) meta += ' <span class="csheet-material-pill__code">' + agendaClinicalEscape(m.finish_label || m.finish) + '</span>';
                if (m.archived) meta += ' <span class="csheet-material-pill__archived">Arquivado</span>';
                var searchBlob = [m.name, m.code, m.brand, m.finish_label || m.finish].filter(Boolean).join(' ').toLowerCase();
                html += '<button type="button" class="csheet-pill csheet-material-pill' + (on ? ' is-active' : '') + (m.archived ? ' is-archived' : '') + '" data-value="' + agendaClinicalEscape(mid) + '" data-material-search="' + agendaClinicalEscape(searchBlob) + '" aria-pressed="' + (on ? 'true' : 'false') + '">';
                html += '<span class="csheet-material-pill__swatch" style="' + swatchStyle + '" aria-hidden="true"></span>';
                html += '<span class="csheet-material-pill__label">' + meta + '</span>';
                html += '</button>';
            });
            html += '</div></div>';
        } else if (control === 'pills' || control === 'pills-multi') {
            var selected = Array.isArray(value) ? value.map(String) : (agendaClinicalIsEmpty(value) ? [] : [String(value)]);
            html += '<div class="csheet-pills" id="' + id + '" role="' + (control === 'pills' ? 'radiogroup' : 'group') + '">';
            opts.forEach(function(o) {
                var on = selected.indexOf(String(o)) !== -1;
                html += '<button type="button" class="csheet-pill' + (on ? ' is-active' : '') + '" data-value="' + agendaClinicalEscape(o) + '" aria-pressed="' + (on ? 'true' : 'false') + '">' + agendaClinicalEscape(o) + '</button>';
            });
            html += '</div>';
        } else if (type === 'textarea') {
            html += '<textarea class="form-control" id="' + id + '" rows="3">' + agendaClinicalEscape(value == null ? '' : value) + '</textarea>';
        } else if (type === 'select') {
            html += '<select class="form-select" id="' + id + '"><option value="">—</option>';
            opts.forEach(function(o) {
                var sel = String(value) === String(o) ? ' selected' : '';
                html += '<option value="' + agendaClinicalEscape(o) + '"' + sel + '>' + agendaClinicalEscape(o) + '</option>';
            });
            html += '</select>';
        } else if (type === 'multiselect') {
            var selectedM = Array.isArray(value) ? value.map(String) : [];
            html += '<div class="csheet-checks" id="' + id + '">';
            opts.forEach(function(o, i) {
                var cid = id + '_' + i;
                var on = selectedM.indexOf(String(o)) !== -1;
                html += '<div class="form-check"><input type="checkbox" class="form-check-input" id="' + cid + '" value="' + agendaClinicalEscape(o) + '"' + (on ? ' checked' : '') + '><label class="form-check-label" for="' + cid + '">' + agendaClinicalEscape(o) + '</label></div>';
            });
            html += '</div>';
        } else if (type === 'bool') {
            var checked = value === true || value === 1 || value === '1' || value === 'true';
            html += '<div class="form-check form-switch csheet-switch"><input type="checkbox" role="switch" class="form-check-input" id="' + id + '"' + (checked ? ' checked' : '') + '><label class="form-check-label" for="' + id + '">' + (checked ? 'Sim' : 'Não') + '</label></div>';
        } else if (type === 'number') {
            html += '<input type="number" class="form-control" id="' + id + '" value="' + agendaClinicalEscape(value == null ? '' : value) + '">';
        } else {
            html += '<input type="text" class="form-control" id="' + id + '" value="' + agendaClinicalEscape(value == null ? '' : value) + '" maxlength="500">';
        }
        html += '</div>';
        return html;
    }

    function agendaClinicalProgressStats(prefix) {
        var st = agendaClinicalState[prefix] || {};
        var entries = agendaClinicalSchemaFields(st);
        var filled = 0;
        entries.forEach(function(e) {
            var v = agendaClinicalFieldValueFromSheet({ by_category: st.values || {} }, e.cat.category_id, e.field.key);
            if (!agendaClinicalIsEmpty(v)) filled++;
        });
        return { total: entries.length, filled: filled };
    }

    function agendaClinicalSelectedServicesList(prefix) {
        return prefix === 'eventDetailOc' ? (eventDetailSelectedServices || []) : (agendaOcSelectedServices || []);
    }

    function agendaClinicalRenderSummary(prefix) {
        var wrap = $id(prefix + 'ClinicalSheetWrap');
        var stats = agendaClinicalProgressStats(prefix);
        var total = stats.total;
        var filled = stats.filled;
        var pctEl = $id(prefix + 'ClinicalProgressPct');
        var countEl = $id(prefix + 'ClinicalProgressCount');
        var subEl = $id(prefix + 'ClinicalProgressSub');
        var barEl = $id(prefix + 'ClinicalProgressBar');
        var btn = $id(prefix + 'ClinicalProgressBtn');
        // Card lado a lado com Observações — respeitar hide temporário (hidden / data-clinical-ui-disabled).
        if (wrap && !wrap.hasAttribute('hidden') && wrap.getAttribute('data-clinical-ui-disabled') !== '1') {
            wrap.classList.remove('d-none');
        }

        if (!total) {
            var hasServices = agendaClinicalSelectedServicesList(prefix).length > 0;
            var emptyMsg = hasServices
                ? 'Sem campos de ficha técnica para os serviços selecionados'
                : 'Por favor adicione pelo menos um serviço à marcação';
            if (pctEl) pctEl.textContent = '0%';
            if (countEl) countEl.textContent = emptyMsg;
            if (subEl) subEl.classList.add('d-none');
            if (barEl) {
                barEl.setAttribute('stroke-dasharray', '0 100');
                barEl.classList.remove('is-complete', 'is-partial');
                barEl.classList.add('is-empty');
            }
            if (btn) {
                btn.classList.remove('is-complete', 'is-partial', 'is-empty');
                btn.classList.add('is-awaiting-services');
                btn.disabled = true;
                btn.setAttribute('aria-disabled', 'true');
                btn.setAttribute('aria-label', 'Ficha técnica: ' + emptyMsg);
            }
            return;
        }

        var pct = Math.round((filled / total) * 100);
        if (pctEl) pctEl.textContent = pct + '%';
        if (countEl) {
            countEl.innerHTML = '<strong>' + filled + ' de ' + total + ' campos</strong>';
        }
        if (subEl) subEl.classList.remove('d-none');
        if (barEl) {
            barEl.setAttribute('stroke-dasharray', pct + ' 100');
            barEl.classList.toggle('is-complete', pct >= 100);
            barEl.classList.toggle('is-partial', pct > 0 && pct < 100);
            barEl.classList.toggle('is-empty', pct <= 0);
        }
        if (btn) {
            btn.classList.remove('is-awaiting-services');
            btn.disabled = false;
            btn.removeAttribute('aria-disabled');
            btn.classList.toggle('is-complete', pct >= 100);
            btn.classList.toggle('is-partial', pct > 0 && pct < 100);
            btn.classList.toggle('is-empty', pct <= 0);
            btn.setAttribute('aria-label', 'Ficha técnica: ' + filled + ' de ' + total + ' campos preenchidos. Abrir ficha.');
        }
    }

    function agendaClinicalPanelEl(prefix) {
        return $id(prefix + 'ClinicalPanel');
    }

    function agendaClinicalPanelIsOpen(prefix) {
        var panelEl = agendaClinicalPanelEl(prefix);
        return !!(panelEl && panelEl.classList.contains('is-open'));
    }

    function agendaClinicalClosePanel(prefix) {
        var panelEl = agendaClinicalPanelEl(prefix);
        if (!panelEl) return;
        panelEl.classList.remove('is-open');
        panelEl.setAttribute('aria-hidden', 'true');
        if (agendaClinicalModalPrefix === prefix) agendaClinicalModalPrefix = null;
        var shellRight = panelEl.closest('.agenda-oc-shell__right');
        if (shellRight) shellRight.classList.remove('has-clinical-layer');
    }

    function agendaClinicalRefreshOpenModalIfNeeded(prefix) {
        if (!agendaClinicalPanelIsOpen(prefix)) return;
        var st = agendaClinicalState[prefix];
        var entries = agendaClinicalSchemaFields(st);
        if (!entries.length) {
            agendaClinicalClosePanel(prefix);
            return;
        }
        agendaClinicalOpenModal(prefix);
    }

    function agendaClinicalApplySchema(prefix, schema, sheet, prefs) {
        var st = agendaClinicalEnsureState(prefix);
        var previousValues = {};
        Object.keys(st.values || {}).forEach(function(cid) {
            previousValues[cid] = Object.assign({}, st.values[cid]);
        });
        // Se a layer está aberta, o DOM manda (inclui campos limpos).
        var modalOpen = agendaClinicalPanelIsOpen(prefix);
        if (modalOpen) {
            var live = agendaClinicalCollectModalValues(prefix);
            agendaClinicalSchemaFields(st).forEach(function(e) {
                var cid = String(e.cat.category_id);
                previousValues[cid] = previousValues[cid] || {};
                if (live[cid] && !agendaClinicalIsEmpty(live[cid][e.field.key])) {
                    previousValues[cid][e.field.key] = live[cid][e.field.key];
                } else {
                    // Campo limpo na UI → reflectir no stash (clearEmpty).
                    previousValues[cid][e.field.key] = null;
                }
            });
        }
        // Stash por categoria: sobrevive a remover/re-adicionar serviços no mesmo offcanvas.
        // Não re-seedar a partir do sheet aqui — o sheet BD reporia campos limpos na sessão.
        agendaClinicalMergeValuesIntoStash(st, previousValues, { clearEmpty: true });

        st.schema = schema || null;
        st.sheet = sheet || null;
        st.prefs = prefs || null;
        st.values = {};
        // Ordem: prev (vivo) → stash → sheet (só se layer fechada).
        agendaClinicalSchemaFields(st).forEach(function(e) {
            var cid = String(e.cat.category_id);
            var fromPrev = previousValues[cid] ? previousValues[cid][e.field.key] : null;
            var fromStash = st.stashByCategory[cid] ? st.stashByCategory[cid][e.field.key] : null;
            var fromSheet = agendaClinicalFieldValueFromSheet(sheet, e.cat.category_id, e.field.key);
            var v = null;
            if (!agendaClinicalIsEmpty(fromPrev)) v = fromPrev;
            else if (!agendaClinicalIsEmpty(fromStash)) v = fromStash;
            else if (!modalOpen && !agendaClinicalIsEmpty(fromSheet)) v = fromSheet;
            if (agendaClinicalIsEmpty(v)) return;
            st.values[cid] = st.values[cid] || {};
            st.values[cid][e.field.key] = v;
        });
        agendaClinicalMergeValuesIntoStash(st, st.values, { clearEmpty: false });

        var fallback = $id(prefix + 'TechnicalFallback');
        if (fallback) fallback.classList.toggle('d-none', agendaClinicalSchemaFields(st).length > 0);
        agendaClinicalRenderSummary(prefix);
        agendaClinicalRefreshOpenModalIfNeeded(prefix);
    }

    function agendaClinicalCollectPayload(prefix) {
        var st = agendaClinicalState[prefix];
        var entries = agendaClinicalSchemaFields(st);
        if (!entries.length) return null;
        var byCategory = {};
        entries.forEach(function(e) {
            var cid = String(e.cat.category_id);
            var v = st.values && st.values[cid] ? st.values[cid][e.field.key] : null;
            byCategory[cid] = byCategory[cid] || {};
            byCategory[cid][e.field.key] = agendaClinicalIsEmpty(v) ? null : v;
        });
        return { by_category: byCategory };
    }

    function agendaClinicalPayloadHasValues(payload) {
        var byCat = payload && payload.by_category;
        if (!byCat || typeof byCat !== 'object') return false;
        return Object.keys(byCat).some(function(cid) {
            var block = byCat[cid];
            if (!block || typeof block !== 'object') return false;
            return Object.keys(block).some(function(key) {
                return !agendaClinicalIsEmpty(block[key]);
            });
        });
    }

    /** Campos obrigatórios em falta — só relevantes quando a categoria já tem algum valor preenchido. */
    function agendaClinicalMissingRequiredLabels(prefix) {
        var st = agendaClinicalState[prefix];
        var entries = agendaClinicalSchemaFields(st);
        var missing = [];
        var touchedCats = {};
        entries.forEach(function(e) {
            var cid = String(e.cat.category_id);
            var v = st.values && st.values[cid] ? st.values[cid][e.field.key] : null;
            if (!agendaClinicalIsEmpty(v)) touchedCats[cid] = true;
        });
        entries.forEach(function(e) {
            if (!e.field || !e.field.is_required) return;
            var cid = String(e.cat.category_id);
            if (!touchedCats[cid]) return;
            var v = st.values && st.values[cid] ? st.values[cid][e.field.key] : null;
            if (agendaClinicalIsEmpty(v)) {
                missing.push(e.field.label || e.field.key);
            }
        });
        return missing;
    }

    var agendaClinicalModalPrefix = null;

    function agendaClinicalServicesForCategory(prefix, categoryId, categoryName) {
        var services = prefix === 'eventDetailOc' ? eventDetailSelectedServices : agendaOcSelectedServices;
        var catId = categoryId != null ? String(categoryId) : '';
        var catName = String(categoryName || '').trim().toLowerCase();
        var names = [];
        var seen = {};
        (services || []).forEach(function(s) {
            var match = false;
            if (catId && s.category_id != null && String(s.category_id) === catId) match = true;
            else if (catName && String(s.category_name || '').trim().toLowerCase() === catName) match = true;
            if (!match) return;
            var label = String(s.name || '').trim();
            if (!label || seen[label]) return;
            seen[label] = true;
            names.push(label);
        });
        return names;
    }

    function agendaClinicalIsReadOnly(prefix) {
        if (prefix !== 'eventDetailOc') return false;
        var data = eventDetailCurrentData;
        if (!data) return false;
        var status = String(data.status || '');
        if (status === 'completo' || status === 'faltou' || status === 'cancelado' || status === 'anulado') {
            return true;
        }
        var isPartialSale = !!(eventDetailExistingSale && eventDetailExistingSale.is_partial);
        return !!(eventDetailExistingSale && !isPartialSale);
    }

    function agendaClinicalApplyReadOnlyState(prefix, readOnly) {
        var panelEl = agendaClinicalPanelEl(prefix);
        var body = $id(prefix + 'ClinicalPanelBody');
        var saveBtn = $id(prefix + 'ClinicalPanelSave');
        if (panelEl) panelEl.classList.toggle('is-readonly', !!readOnly);
        if (saveBtn) {
            saveBtn.classList.toggle('d-none', !!readOnly);
            saveBtn.disabled = !!readOnly;
        }
        if (!body || !readOnly) return;
        body.querySelectorAll('input, select, textarea').forEach(function(el) {
            el.disabled = true;
            if (el.tagName === 'TEXTAREA' || el.tagName === 'INPUT') {
                el.readOnly = true;
            }
        });
        body.querySelectorAll('.csheet-pill').forEach(function(btn) {
            btn.disabled = true;
            btn.setAttribute('aria-disabled', 'true');
        });
    }

    function agendaClinicalOpenModal(prefix) {
        var st = agendaClinicalState[prefix];
        var panelEl = agendaClinicalPanelEl(prefix);
        var body = $id(prefix + 'ClinicalPanelBody');
        if (!panelEl || !body || !st) return;
        var cats = st.schema && Array.isArray(st.schema.categories) ? st.schema.categories : [];
        if (!cats.some(function(cat) { return cat.fields && cat.fields.length; })) {
            agendaClinicalClosePanel(prefix);
            return;
        }
        var readOnly = agendaClinicalIsReadOnly(prefix);
        agendaClinicalModalPrefix = prefix;
        var html = '';
        var n = 0;
        cats.forEach(function(cat) {
            if (!cat.fields || !cat.fields.length) return;
            n++;
            var catLabel = cat.category_name || ('Categoria ' + cat.category_id);
            var serviceNames = agendaClinicalServicesForCategory(prefix, cat.category_id, cat.category_name);
            html += '<section class="csheet-card" data-category-id="' + agendaClinicalEscape(cat.category_id) + '">';
            html += '<h6 class="csheet-card__title">';
            html += '<span class="csheet-card__num">' + n + '</span>';
            html += '<span class="csheet-card__heading">';
            html += '<span class="csheet-card__category">' + agendaClinicalEscape(catLabel) + '</span>';
            if (serviceNames.length) {
                html += '<span class="csheet-card__services"> • ' + agendaClinicalEscape(serviceNames.join(' · ')) + '</span>';
            }
            html += '</span></h6>';
            html += '<div class="csheet-form-grid">';
            cat.fields.forEach(function(field) {
                var cid = String(cat.category_id);
                var val = st.values && st.values[cid] ? st.values[cid][field.key] : null;
                var fromPref = false;
                if (!readOnly && agendaClinicalIsEmpty(val)) {
                    var pref = agendaClinicalPrefValue(st.prefs, cat.category_id, field.key);
                    if (!agendaClinicalIsEmpty(pref)) { val = pref; fromPref = true; }
                }
                html += agendaClinicalRenderFieldHtml(field, cat.category_id, val, fromPref);
            });
            html += '</div></section>';
        });
        var titleHtml = '<h5 class="agenda-oc-clinical-layer__title" id="' + prefix + 'ClinicalPanelTitle">Ficha técnica da marcação</h5>';
        body.innerHTML = titleHtml + html;
        var saveBtn = $id(prefix + 'ClinicalPanelSave');
        if (saveBtn && !readOnly) {
            saveBtn.classList.remove('d-none');
            saveBtn.disabled = false;
            saveBtn.textContent = agendaClinicalCanPersist(prefix) ? 'Guardar ficha' : 'Aplicar à marcação';
        }
        agendaClinicalApplyReadOnlyState(prefix, readOnly);
        // Force reflow so the slide-in transition runs after content is ready.
        void panelEl.offsetWidth;
        panelEl.classList.add('is-open');
        panelEl.setAttribute('aria-hidden', 'false');
        var shellRight = panelEl.closest('.agenda-oc-shell__right');
        if (shellRight) shellRight.classList.add('has-clinical-layer');
    }

    function agendaClinicalCanPersist(prefix) {
        return prefix === 'eventDetailOc'
            && !!(eventDetailCurrentData && eventDetailCurrentData.id)
            && !agendaClinicalIsReadOnly(prefix);
    }

    function agendaClinicalCollectModalValues(prefix) {
        var pfx = prefix || agendaClinicalModalPrefix;
        var body = pfx ? $id(pfx + 'ClinicalPanelBody') : null;
        var values = {};
        if (!body) return values;
        body.querySelectorAll('.csheet-field').forEach(function(wrap) {
            var cid = wrap.getAttribute('data-category-id');
            var key = wrap.getAttribute('data-field-key');
            var type = wrap.getAttribute('data-input-type');
            var control = wrap.getAttribute('data-control');
            var value = null;
            if (control === 'pills' || control === 'pills-multi' || control === 'material-pills') {
                var on = Array.prototype.map.call(wrap.querySelectorAll('.csheet-pill.is-active'), function(b) { return b.getAttribute('data-value'); });
                value = (control === 'pills' || control === 'material-pills') ? (on[0] || null) : on;
                if (control === 'material-pills' && value != null) {
                    value = String(value);
                }
            } else if (type === 'multiselect') {
                value = Array.prototype.map.call(wrap.querySelectorAll('input[type=checkbox]:checked'), function(i) { return i.value; });
            } else if (type === 'bool') {
                var cb = wrap.querySelector('input[type=checkbox]');
                value = !!(cb && cb.checked);
            } else {
                var input = wrap.querySelector('input, select, textarea');
                value = input ? String(input.value || '').trim() : '';
                if (value === '') value = null;
            }
            if (agendaClinicalIsEmpty(value)) return;
            values[cid] = values[cid] || {};
            values[cid][key] = value;
        });
        return values;
    }

    function agendaClinicalSaveModal(prefix) {
        var pfx = prefix || agendaClinicalModalPrefix;
        var st = pfx ? agendaClinicalState[pfx] : null;
        var panelEl = pfx ? agendaClinicalPanelEl(pfx) : null;
        if (!st || !panelEl) return;
        if (agendaClinicalIsReadOnly(pfx)) {
            agendaClinicalClosePanel(pfx);
            return;
        }
        var previous = st.values;
        st.values = agendaClinicalCollectModalValues(pfx);
        var missingRequired = agendaClinicalMissingRequiredLabels(pfx);
        if (missingRequired.length) {
            st.values = previous;
            showToast('Preencha os campos obrigatórios: ' + missingRequired.join(', ') + '.', 'error');
            return;
        }
        var payload = agendaClinicalCollectPayload(pfx);
        agendaClinicalMergeValuesIntoStash(st, st.values || {}, { clearEmpty: true });
        if (!agendaClinicalCanPersist(pfx)) {
            agendaClinicalRenderSummary(pfx);
            agendaClinicalClosePanel(pfx);
            if (agendaClinicalPayloadHasValues(payload)) {
                showToast('Ficha aplicada — fica guardada ao criar a marcação.', 'success');
            } else {
                showToast('Ficha fechada sem alterações.', 'success');
            }
            return;
        }
        var saveBtn = $id(pfx + 'ClinicalPanelSave');
        if (saveBtn) saveBtn.disabled = true;
        fetch((C.urlEvents || '') + '/' + encodeURIComponent(eventDetailCurrentData.id), {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ clinical_sheet: payload })
        })
            .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res }; }); })
            .then(function(x) {
                if (!x.ok || (x.res && x.res.success === false)) {
                    var errs = x.res && x.res.errors ? Object.values(x.res.errors)[0] : null;
                    throw new Error((errs && errs[0]) || (x.res && x.res.message) || 'Não foi possível guardar a ficha.');
                }
                st.sheet = payload;
                if (eventDetailCurrentData) eventDetailCurrentData.clinical_sheet = payload;
                agendaClinicalMergeValuesIntoStash(st, st.values || {}, { clearEmpty: true });
                agendaClinicalSeedStashFromSheet(st, payload);
                agendaClinicalRenderSummary(pfx);
                agendaClinicalClosePanel(pfx);
                showToast('Ficha técnica guardada.', 'success');
            })
            .catch(function(err) {
                st.values = previous;
                showToast(err.message || 'Erro de ligação.', 'error');
            })
            .finally(function() {
                if (saveBtn) saveBtn.disabled = false;
            });
    }

    document.addEventListener('click', function(e) {
        var openBtn = e.target.closest('.agenda-oc-clinical-edit-btn');
        if (openBtn) {
            e.preventDefault();
            if (openBtn.disabled || openBtn.classList.contains('is-awaiting-services')) return;
            agendaClinicalOpenModal(openBtn.getAttribute('data-clinical-prefix'));
            return;
        }
        var closeBtn = e.target.closest('[data-clinical-close]');
        if (closeBtn) {
            e.preventDefault();
            agendaClinicalClosePanel(closeBtn.getAttribute('data-clinical-close'));
            return;
        }
        var saveBtn = e.target.closest('[data-clinical-save]');
        if (saveBtn) {
            e.preventDefault();
            agendaClinicalSaveModal(saveBtn.getAttribute('data-clinical-save'));
            return;
        }
        var pill = e.target.closest('.agenda-oc-clinical-layer .csheet-pill');
        if (pill) {
            var layer = pill.closest('.agenda-oc-clinical-layer');
            if (layer && layer.classList.contains('is-readonly')) return;
            var wrap = pill.closest('.csheet-field');
            var control = wrap ? wrap.getAttribute('data-control') : '';
            var single = control === 'pills' || control === 'material-pills';
            var willBeOn = !pill.classList.contains('is-active');
            if (single) {
                wrap.querySelectorAll('.csheet-pill').forEach(function(b) {
                    b.classList.remove('is-active');
                    b.setAttribute('aria-pressed', 'false');
                });
            }
            pill.classList.toggle('is-active', willBeOn);
            pill.setAttribute('aria-pressed', willBeOn ? 'true' : 'false');
        }
    });

    document.addEventListener('change', function(e) {
        var sw = e.target.closest('.agenda-oc-clinical-layer .csheet-switch input');
        if (!sw) return;
        if (sw.closest('.agenda-oc-clinical-layer.is-readonly')) return;
        var lbl = sw.parentElement.querySelector('.form-check-label');
        if (lbl) lbl.textContent = sw.checked ? 'Sim' : 'Não';
    });

    document.addEventListener('input', function(e) {
        var search = e.target.closest('[data-csheet-material-search]');
        if (!search) return;
        var picker = search.closest('[data-material-picker]');
        if (!picker) return;
        var q = String(search.value || '').trim().toLowerCase();
        picker.querySelectorAll('.csheet-material-pill').forEach(function(pill) {
            var blob = pill.getAttribute('data-material-search') || '';
            pill.classList.toggle('is-filtered-out', q !== '' && blob.indexOf(q) === -1);
        });
    });

    document.addEventListener('keydown', function(e) {
        if (e.key !== 'Escape') return;
        if (typeof paymentModalIsLayerHost === 'function' && paymentModalIsLayerHost()) {
            e.preventDefault();
            e.stopPropagation();
            paymentModalHideHost();
            return;
        }
        if (!agendaClinicalModalPrefix || !agendaClinicalPanelIsOpen(agendaClinicalModalPrefix)) return;
        e.preventDefault();
        e.stopPropagation();
        agendaClinicalClosePanel(agendaClinicalModalPrefix);
    }, true);

    function agendaClinicalServiceIdsFromList(list) {
        return (list || []).map(function(s) { return parseInt(s.service_id, 10); }).filter(function(id) { return id > 0; });
    }

    function agendaClinicalFetchAndApply(prefix, serviceIds, clientId, existingSheet) {
        if (!agendaClinicalSchemaUrl) {
            agendaClinicalApplySchema(prefix, { categories: [] }, existingSheet || null, null);
            return Promise.resolve();
        }
        var ids = (serviceIds || []).filter(Boolean);
        if (!ids.length) {
            agendaClinicalApplySchema(prefix, { categories: [] }, existingSheet || null, null);
            return Promise.resolve();
        }
        var qs = ids.map(function(id) { return 'service_ids[]=' + encodeURIComponent(id); }).join('&');
        if (clientId) qs += '&client_id=' + encodeURIComponent(clientId);
        return fetch(agendaClinicalSchemaUrl + '?' + qs, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                agendaClinicalApplySchema(
                    prefix,
                    data.clinical_field_schema || { categories: [] },
                    existingSheet || null,
                    data.client_clinical_preferences || null
                );
            })
            .catch(function() {
                agendaClinicalApplySchema(prefix, { categories: [] }, existingSheet || null, null);
            });
    }

    /** Badges do painel da cliente: "1.ª visita" e "Faz anos" (só no próprio dia da marcação). Devolve 'day' ou null. */
    function agendaOcRenderBirthdayBanner(prefix, birthDate, apptDate, clientName, fallback) {
        var wrap = $id(prefix + 'ClientBadges');
        var bday = $id(prefix + 'ClientBirthdayBadge');
        var first = $id(prefix + 'ClientFirstVisitBadge');
        if (!wrap) return null;
        var apptInstant = apptDate ? (apptDate + 'T12:00:00') : null;
        var scope = agendaClientBirthdayScope(birthDate, apptInstant);
        // Flag do servidor só quando ainda não há birth_date local (evita badge desatualizado após editar)
        if (!scope && !birthDate && fallback && fallback.onDay) scope = 'day';
        var isFirst = !!(fallback && fallback.firstVisit);
        if (bday) {
            // "Faz 37 anos": idade na data da marcação (ou a do servidor, se ainda não há data local).
            var age = null;
            if (birthDate && apptDate) {
                var by = parseInt(String(birthDate).slice(0, 4), 10);
                var ay = parseInt(String(apptDate).slice(0, 4), 10);
                if (!isNaN(by) && !isNaN(ay)) age = ay - by;
            } else if (fallback && fallback.age != null) {
                age = parseInt(fallback.age, 10);
            }
            var label = (age != null && !isNaN(age) && age > 0) ? ('Faz ' + age + ' anos') : 'Faz anos';
            bday.innerHTML = '<i class="ph ph-cake" aria-hidden="true"></i> ' + label;
            bday.classList.toggle('d-none', scope !== 'day');
        }
        if (first) first.classList.toggle('d-none', !isFirst);
        // Faltas: «Paga tudo · 2 faltas», «Pré-pagamento · 1 falta» ou só «1 falta» (detalhe no title).
        var standingEl = $id(prefix + 'ClientStandingBadge');
        var standing = fallback && fallback.standing && fallback.standing.level ? fallback.standing : null;
        if (standingEl) {
            standingEl.classList.remove('agenda-oc-client-badge--penalty-full', 'agenda-oc-client-badge--penalty-deposit', 'agenda-oc-client-badge--penalty-warning');
            if (standing) {
                standingEl.classList.add('agenda-oc-client-badge--penalty-' + standing.level);
                standingEl.innerHTML = '<i class="ph ph-warning-circle" aria-hidden="true"></i> ';
                standingEl.appendChild(document.createTextNode(standing.label || ''));
                standingEl.setAttribute('title', standing.detail || '');
            }
            standingEl.classList.toggle('d-none', !standing);
        }
        wrap.classList.toggle('d-none', scope !== 'day' && !isFirst && !standing);
        return scope;
    }
    function eventDetailOcSyncBirthdayFlags(scope) {
        if (!eventDetailCurrentData) return;
        eventDetailCurrentData.client_birthday_on_appointment_day = scope === 'day';
        if (!scope) {
            eventDetailCurrentData.client_birthday_age = null;
        }
    }
    function eventDetailOcUpdateBirthdayBanner() {
        var birthDate = (eventDetailSelectedClient && eventDetailSelectedClient.birth_date)
            || (eventDetailCurrentData && eventDetailCurrentData.client_birth_date)
            || null;
        if (eventDetailCurrentData && eventDetailSelectedClient) {
            eventDetailCurrentData.client_birth_date = eventDetailSelectedClient.birth_date || '';
            birthDate = eventDetailCurrentData.client_birth_date || null;
        }
        var apptDate = eventDetailOcResolveAppointmentDateForBirthday();
        var clientName = (eventDetailSelectedClient && eventDetailSelectedClient.name)
            || (eventDetailCurrentData && eventDetailCurrentData.client_name)
            || 'o cliente';
        // 1.ª visita vem do servidor para a cliente desta marcação; se mudarem a cliente, deixa de se saber.
        var sameClient = !eventDetailSelectedClient || !eventDetailCurrentData
            || String(eventDetailSelectedClient.id || '') === String(eventDetailCurrentData.client_id || '');
        var standing = (eventDetailSelectedClient && eventDetailSelectedClient.deposit_standing)
            || (sameClient && eventDetailCurrentData ? eventDetailCurrentData.client_deposit_standing : null)
            || null;
        var scope = agendaOcRenderBirthdayBanner('eventDetailOc', birthDate, apptDate, clientName, {
            onDay: !!(eventDetailCurrentData && eventDetailCurrentData.client_birthday_on_appointment_day),
            firstVisit: sameClient && !!(eventDetailCurrentData && eventDetailCurrentData.client_first_visit),
            age: eventDetailCurrentData && eventDetailCurrentData.client_birthday_age,
            standing: standing
        });
        eventDetailOcSyncBirthdayFlags(scope);
    }
    function agendaOcUpdateBirthdayBanner() {
        var birthDate = (agendaOcSelectedClient && agendaOcSelectedClient.birth_date) || null;
        var apptDate = agendaOcResolveAppointmentDateForBirthday();
        var clientName = (agendaOcSelectedClient && agendaOcSelectedClient.name) || 'o cliente';
        agendaOcRenderBirthdayBanner('agendaOc', birthDate, apptDate, clientName, {
            standing: (agendaOcSelectedClient && agendaOcSelectedClient.deposit_standing) || null
        });
    }
    /** Mensagem a partir da resposta 422 do POST de cliente rápido (agenda). */
    function agendaStoreClientCreateErrorMessage(data) {
        var msg = 'Erro ao criar cliente.';
        if (!data) return msg;
        if (data.errors) {
            var e = data.errors;
            if (e.name && e.name[0]) return e.name[0];
            if (e.phone && e.phone[0]) return e.phone[0];
            if (e.email && e.email[0]) return e.email[0];
        }
        if (data.message) return data.message;
        return msg;
    }
    /** Nome + apelido: ≥2 palavras, cada uma com ≥2 letras (rejeita «Maria», «Maria S.»). */
    function agendaClientFullNameIsValid(name) {
        var parts = String(name || '').trim().split(/\s+/).filter(Boolean);
        if (parts.length < 2) return false;
        for (var i = 0; i < parts.length; i++) {
            var letters = parts[i].match(/\p{L}/gu);
            if (!letters || letters.length < 2) return false;
        }
        return true;
    }
    function agendaAssertClientFullName(name) {
        if (!String(name || '').trim()) {
            showToast('Preencha o nome.', 'error');
            return false;
        }
        if (!agendaClientFullNameIsValid(name)) {
            showToast('Por favor preencha Nome e Apelido do cliente', 'error');
            return false;
        }
        return true;
    }
    var eventDetailSelectedServices = [];
    var eventDetailCurrentData = null;

    var eventDetailOriginalStartAt = null;
    var eventDetailOriginalEndAt = null;
    var eventDetailOriginalDescription = '';
    var eventDetailOriginalTechnicalFormula = '';
    var eventDetailOriginalTechnicalProducts = '';
    var eventDetailOriginalTechnicalNotes = '';
    var eventDetailOriginalUserId = '';
    var eventDetailOriginalClientId = null;
    var eventDetailOriginalStatus = 'agendado';
    var eventDetailWasSaved = false;
    var eventDetailAutoSaveClosing = false;
    var eventDetailAutoSaveInProgress = false;
    var eventDetailDiscardClosing = false;
    /** Se true, a duração do evento segue só a soma dos serviços+extras (heurística anti-duplicação desligada). */
    var eventDetailTrustServicesSumForDuration = false;
    /** Se true, serviços/extras foram alterados desde o carregamento e ainda não foram gravados. */
    var eventDetailServicesMutated = false;
    /** Callback após gravar automaticamente (ex.: abrir pagamento). */
    var eventDetailPendingActionAfterSave = null;
    /** Evita duplo clique em Pagamento / Pré-pagamento enquanto grava ou abre o modal. */
    var eventDetailPaymentFlowInProgress = false;
    function eventDetailMarkServiceListMutated() {
        if (eventDetailCurrentData) {
            delete eventDetailCurrentData.catalog_fees;
        }
        eventDetailTrustServicesSumForDuration = true;
        eventDetailServicesMutated = true;
    }

    function agendaIsoTimesEqual(a, b) {
        if (a == null && b == null) return true;
        if (a == null || b == null) return false;
        var ta = new Date(a).getTime();
        var tb = new Date(b).getTime();
        if (!isNaN(ta) && !isNaN(tb)) return ta === tb;
        return String(a) === String(b);
    }
    function eventDetailScheduleTimesChanged(payload) {
        if (!eventDetailOriginalStartAt && !eventDetailOriginalEndAt) return false;
        return !agendaIsoTimesEqual(payload.start_at, eventDetailOriginalStartAt) ||
            !agendaIsoTimesEqual(payload.end_at, eventDetailOriginalEndAt);
    }
    function getEventDetailNotifyExtendedProps() {
        var name = (eventDetailSelectedClient && eventDetailSelectedClient.name) || (eventDetailCurrentData && eventDetailCurrentData.client_name) || 'o cliente';
        var email = (eventDetailSelectedClient && eventDetailSelectedClient.email) || (eventDetailCurrentData && eventDetailCurrentData.client_email) || '';
        var hasEmail = !!(email && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(email).trim()));
        return { client_name: name, client_has_email: hasEmail };
    }

    /** Soma (min) de duração base + extras por linha — pode duplicar o tempo real se o pivot já incluir extras. */
    function eventDetailServicesPartsSumMinutes() {
        return eventDetailSelectedServices.reduce(function(sum, s) {
            var d = (parseInt(s.duration, 10) || 0) + (s.extras || []).reduce(function(s2, e) {
                return s2 + (parseInt(e.duration, 10) || 0);
            }, 0);
            return sum + d;
        }, 0);
    }

    /**
     * Duração efetiva para fim da marcação / guardar: alinha ao intervalo start–end quando a soma das partes
     * é o dobro do slot (bug comum: pivot na BD já com tempo total e extras a somar outra vez).
     */
    function eventDetailEffectiveDurationMinutes() {
        var sumDur = eventDetailServicesPartsSumMinutes();
        if (eventDetailTrustServicesSumForDuration) {
            return sumDur;
        }
        var startEl = $id('eventDetailEditStart');
        var endEl = $id('eventDetailEditEnd');
        if (!startEl || !endEl) return sumDur;
        var startStr = startEl.value;
        var endStr = endEl.value;
        if (!startStr || !endStr) return sumDur;
        var slotDur = Math.round((new Date(endStr).getTime() - new Date(startStr).getTime()) / 60000);
        if (slotDur < 1 || isNaN(slotDur)) return sumDur;
        var origSlot = 0;
        if (eventDetailOriginalStartAt && eventDetailOriginalEndAt) {
            origSlot = Math.round((new Date(eventDetailOriginalEndAt).getTime() - new Date(eventDetailOriginalStartAt).getTime()) / 60000);
        }
        if (origSlot > 0 && slotDur === origSlot && Math.abs(sumDur - 2 * origSlot) < 1) {
            return origSlot;
        }
        if (Math.abs(sumDur - 2 * slotDur) < 1) {
            return slotDur;
        }
        return sumDur;
    }

    var eventDetailExistingSale = null;
    var eventDetailBookingPaidAmount = 0;
    /** @type {'caixa'|'reserva'|'invoice-only'|'finalize-draft'} */
    var paymentModalMode = 'caixa';
    var paymentModalFinalizeSaleId = null;
    var paymentModalReservaPreview = null;
    var paymentModalReservaCustomAmount = null;
    var paymentModalSavedCards = [];
    var paymentModalSelectedSavedCardId = null;
    var paymentModalConsolidatedEventIds = [];
    var paymentModalCheckoutItems = null;
    var paymentModalConsolidatedAmountDue = null;
    var paymentModalFinalizeDraftAmount = null;
    var paymentModalInvoiceOnlyAmount = null;
    var eventDetailSameDayPayable = null;

    function paymentModalStripePaymentsEnabled() {
        return C.stripePaymentsEnabled === true;
    }

    function paymentModalMethodsForCurrentMode() {
        var list = paymentModalIsReserva()
            ? (C.posPaymentMethodsReserva || C.posPaymentMethods || [])
            : (C.posPaymentMethods || []);
        if (!Array.isArray(list)) return [];
        var stripeOn = paymentModalStripePaymentsEnabled();
        return list.filter(function(row) {
            if (!row || !row.code) return false;
            if (String(row.provider || '') === 'stripe' && !stripeOn) return false;
            return true;
        });
    }

    function paymentModalMethodConfig(code) {
        var want = String(code || '').trim();
        return paymentModalMethodsForCurrentMode().find(function(row) {
            return row && String(row.code || '') === want;
        }) || null;
    }

    function paymentModalIsMethodEnabled(code) {
        return !!paymentModalMethodConfig(code);
    }

    function paymentModalIsStripeMbway(method) {
        return String(method || '').trim() === 'mbway' && paymentModalStripePaymentsEnabled() && paymentModalIsMethodEnabled('mbway');
    }

    /**
     * MB Way Stripe só aceita móveis PT (+351 9XXXXXXXX).
     * Números sem indicativo com 9 dígitos a começar por 9 são tratados como portugueses.
     */
    function paymentModalPhoneToMbwayE164Candidate(raw) {
        var s = String(raw || '').trim();
        if (!s) return '';
        var compact = s.replace(/[\s\-().]/g, '');
        if (compact.charAt(0) === '+') {
            return compact.replace(/[^\d+]/g, '');
        }
        var digits = compact.replace(/\D/g, '');
        if (/^3519\d{8}$/.test(digits)) {
            return '+' + digits;
        }
        if (/^09\d{8}$/.test(digits)) {
            return '+351' + digits.slice(1);
        }
        if (/^9\d{8}$/.test(digits)) {
            return '+351' + digits;
        }
        if (digits.length > 0) {
            return '+' + digits;
        }
        return '';
    }

    function paymentModalIsPortugueseMbwayPhone(raw) {
        return /^\+3519\d{8}$/.test(paymentModalPhoneToMbwayE164Candidate(raw));
    }

    function paymentModalCurrentMbwayPhone() {
        var phoneInput = $id('paymentMbwayPhone');
        if (phoneInput && String(phoneInput.value || '').trim() !== '') {
            var typed = String(phoneInput.value || '').trim();
            if (typed.indexOf('*') === -1) {
                return typed;
            }
        }
        return paymentModalResolveClientPhoneForMbway();
    }

    /** Número real para MB Way (com CRM bloqueado o telefone de UI vem mascarado). */
    function paymentModalResolveClientPhoneForMbway() {
        var paymentPhone = '';
        if (eventDetailSelectedClient && eventDetailSelectedClient.phone_for_payment) {
            paymentPhone = String(eventDetailSelectedClient.phone_for_payment || '').trim();
        }
        if (!paymentPhone && eventDetailCurrentData && eventDetailCurrentData.client_phone_for_payment) {
            paymentPhone = String(eventDetailCurrentData.client_phone_for_payment || '').trim();
        }
        if (paymentPhone && paymentPhone.indexOf('*') === -1) {
            return paymentPhone;
        }
        var phone = '';
        if (eventDetailSelectedClient && eventDetailSelectedClient.phone) {
            phone = String(eventDetailSelectedClient.phone || '').trim();
        } else if (eventDetailCurrentData && eventDetailCurrentData.client_phone) {
            phone = String(eventDetailCurrentData.client_phone || '').trim();
        }
        if (phone && phone.indexOf('*') === -1) {
            return phone;
        }
        return '';
    }

    function paymentModalPrefillMbwayPhoneInput() {
        var phoneInput = $id('paymentMbwayPhone');
        if (!phoneInput) return;
        phoneInput.value = paymentModalResolveClientPhoneForMbway();
    }

    function paymentModalSyncMbwayPhoneValidityUi(method) {
        var hint = $id('paymentMbwayPhonePtHint');
        var phoneInput = $id('paymentMbwayPhone');
        var isMbway = paymentModalIsStripeMbway(method);
        var phone = paymentModalCurrentMbwayPhone();
        var ok = !isMbway || paymentModalIsPortugueseMbwayPhone(phone);
        if (hint) {
            hint.classList.toggle('d-none', !isMbway || ok);
        }
        if (phoneInput) {
            phoneInput.classList.toggle('is-invalid', isMbway && !ok);
        }
        return ok;
    }

    function paymentModalSyncMbwayPhoneVisibility(method) {
        var phoneWrap = $id('paymentMbwayPhoneWrap');
        if (!phoneWrap) return;
        var show = paymentModalIsStripeMbway(method);
        phoneWrap.classList.toggle('d-none', !show);
        paymentModalSyncMbwayPhoneValidityUi(method);
    }

    function paymentModalManualPaymentMethodValues() {
        return ['dinheiro', 'cartao_tpa', 'mbway_manual', 'transferencia'];
    }

    function paymentModalIsManualPaymentMethod(method) {
        var m = String(method || '').trim();
        if (m === 'mbway') {
            // MB Way Stripe não é “manual”, mas continua a ser um método POS seleccionável.
            return paymentModalIsMethodEnabled('mbway');
        }
        return paymentModalManualPaymentMethodValues().indexOf(m) >= 0;
    }

    function paymentModalSyncCatalogTilesVisibility() {
        var channelMethods = paymentModalMethodsForCurrentMode();
        var enabled = {};
        channelMethods.forEach(function(row) {
            if (row && row.code) enabled[String(row.code)] = row;
        });

        var map = {
            dinheiro: $id('paymentMethodDinheiroBtn'),
            cartao_tpa: $id('paymentMethodCartaoTpaBtn'),
            mbway: $id('paymentMethodMbwayBtn'),
            mbway_manual: $id('paymentMethodMbwayManualBtn'),
            transferencia: $id('paymentMethodTransferenciaBtn')
        };
        Object.keys(map).forEach(function(code) {
            var btn = map[code];
            if (!btn) return;
            var show = !!enabled[code];
            // Cartão guardado (Stripe) e créditos têm regras próprias (saved cards / saldo).
            // MB Way Stripe nunca aparece com a integração desligada.
            if (code === 'mbway' && !paymentModalStripePaymentsEnabled()) {
                show = false;
            }
            btn.classList.toggle('d-none', !show);
            if (!show) {
                btn.classList.remove('active');
                btn.setAttribute('aria-pressed', 'false');
                var pmv = $id('paymentMethodValue');
                if (pmv && String(pmv.value || '') === code) pmv.value = '';
            }
            var name = btn.querySelector('.tempo-pessoal-type-card-name');
            if (name && enabled[code] && enabled[code].label) {
                name.textContent = enabled[code].label;
            }
        });

        paymentModalSyncCartaoTileVisibility();
        paymentModalSyncCreditosTileVisibility();
        var pmv2 = $id('paymentMethodValue');
        paymentModalSyncMethodExtras(pmv2 ? String(pmv2.value || '').trim() : '');
    }

    function paymentModalFormatEur(amount) {
        var n = Number(amount);
        if (!Number.isFinite(n) || n < 0) n = 0;
        return n.toFixed(2).replace('.', ',') + ' €';
    }

    function paymentModalParseCashReceived() {
        var input = $id('paymentCashReceived');
        if (!input) return NaN;
        var raw = String(input.value || '').trim().replace(',', '.');
        if (raw === '') return NaN;
        return parseFloat(raw);
    }

    function paymentModalCashTenderIsOk() {
        var method = String(($id('paymentMethodValue') && $id('paymentMethodValue').value) || '').trim();
        if (method !== 'dinheiro') return true;
        if (paymentModalIsInvoiceOnly() || paymentModalIsFinalizeDraft()) return true;
        var received = paymentModalParseCashReceived();
        if (!Number.isFinite(received) || received < 0) return false;
        var due = paymentModalGetAmountDueCents() / 100;
        return received + 0.00001 >= due;
    }

    function paymentModalApplyCashReceived(amount) {
        var input = $id('paymentCashReceived');
        if (!input) return;
        var n = Number(amount);
        if (!Number.isFinite(n) || n < 0) n = 0;
        input.value = n.toFixed(2);
        paymentModalSyncCashChange();
        paymentModalSetPayButtonEnabled();
    }

    function paymentModalSyncCashChange() {
        var changeEl = $id('paymentCashChange');
        var hint = $id('paymentCashInsufficientHint');
        var wrap = $id('paymentCashTenderWrap');
        if (!changeEl) return;
        var due = paymentModalGetAmountDueCents() / 100;
        var received = paymentModalParseCashReceived();
        var visible = !!(wrap && !wrap.classList.contains('d-none'));
        if (!visible || !Number.isFinite(received)) {
            changeEl.textContent = paymentModalFormatEur(0);
            if (hint) hint.classList.add('d-none');
            paymentModalSyncCashShortcutStates();
            return;
        }
        if (received + 0.00001 < due) {
            changeEl.textContent = paymentModalFormatEur(0);
            if (hint) hint.classList.remove('d-none');
            paymentModalSyncCashShortcutStates();
            return;
        }
        if (hint) hint.classList.add('d-none');
        changeEl.textContent = paymentModalFormatEur(received - due);
        paymentModalSyncCashShortcutStates();
    }

    function paymentModalSyncCashShortcutStates() {
        var wrap = $id('paymentCashShortcuts');
        if (!wrap) return;
        var due = paymentModalGetAmountDueCents() / 100;
        var received = paymentModalParseCashReceived();
        $$('#paymentCashShortcuts .payment-pos-cash-shortcut').forEach(function(btn) {
            var raw = String(btn.getAttribute('data-cash-amount') || '');
            var amount = raw === 'exact' ? due : parseFloat(raw);
            if (!Number.isFinite(amount)) amount = 0;
            var insufficient = amount + 0.00001 < due;
            btn.classList.toggle('disabled', insufficient);
            btn.toggleAttribute('disabled', insufficient);
            var isActive = Number.isFinite(received) && Math.abs(received - amount) < 0.005;
            btn.classList.toggle('active', isActive && !insufficient);
        });
    }

    function paymentModalSyncCashTenderVisibility(method, opts) {
        opts = opts || {};
        var wrap = $id('paymentCashTenderWrap');
        if (!wrap) return;
        var show = String(method || '').trim() === 'dinheiro'
            && !paymentModalIsInvoiceOnly()
            && !paymentModalIsFinalizeDraft();
        var pm = $id('paymentModal');
        if (pm && pm.classList.contains('payment-pos-modal--wallet-covers')) {
            show = false;
        }
        var wasHidden = wrap.classList.contains('d-none');
        wrap.classList.toggle('d-none', !show);
        var input = $id('paymentCashReceived');
        if (show && input && (wasHidden || opts.reset)) {
            var due = paymentModalGetAmountDueCents() / 100;
            input.value = due > 0 ? due.toFixed(2) : '';
            if (opts.focus !== false) {
                setTimeout(function() {
                    if (!input || wrap.classList.contains('d-none')) return;
                    input.focus();
                    input.select();
                }, 30);
            }
        }
        if (!show && input && opts.clear) {
            input.value = '';
        }
        paymentModalSyncCashChange();
    }

    function paymentModalSyncMethodExtras(method, opts) {
        paymentModalSyncMbwayPhoneVisibility(method);
        paymentModalSyncCashTenderVisibility(method, opts);
    }

    function paymentModalSyncManualPaymentTilesVisibility() {
        paymentModalSyncCatalogTilesVisibility();
    }

    function paymentModalIsReserva() {
        return paymentModalMode === 'reserva';
    }

    function paymentModalIsInvoiceOnly() {
        return paymentModalMode === 'invoice-only';
    }

    function paymentModalIsFinalizeDraft() {
        return paymentModalMode === 'finalize-draft';
    }

    function paymentModalContentEl() {
        return document.querySelector('#eventDetailOcPaymentPanelHost .modal-content')
            || ($id('paymentModal') && $id('paymentModal').querySelector('.modal-content'))
            || null;
    }

    function paymentModalSyncModeClassTargets(className, on) {
        var pm = $id('paymentModal');
        if (pm) pm.classList.toggle(className, !!on);
        var content = paymentModalContentEl();
        if (content) content.classList.toggle(className, !!on);
    }

    function paymentModalApplyModeClasses() {
        var pm = $id('paymentModal');
        if (!pm) return;
        paymentModalSyncModeClassTargets('payment-pos-modal--invoice-only', paymentModalIsInvoiceOnly() || paymentModalIsFinalizeDraft());
        paymentModalSyncModeClassTargets('payment-pos-modal--reserva', paymentModalIsReserva());
        paymentModalSyncReservaWalletUi();
        paymentModalSyncFooterButtons();
    }

    function paymentModalSyncFooterButtons() {
        var draftBtn = $id('paymentDraftBtn');
        if (!draftBtn) return;
        var showDraft = canUsePaymentDraft && !paymentModalIsInvoiceOnly() && !paymentModalIsFinalizeDraft();
        draftBtn.classList.toggle('d-none', !showDraft);
        if (!showDraft) return;
        if (draftBtn.querySelector('.spinner-border')) return;
        draftBtn.disabled = !paymentModalValidateReadyToPay();
    }

    function paymentModalWantsWalletApplied() {
        if (!paymentModalIsReserva()) {
            var method = String(($id('paymentMethodValue') && $id('paymentMethodValue').value) || '').trim();
            return method === 'creditos_carteira';
        }
        var cb = $id('paymentWalletApply');
        return !!(cb && cb.checked);
    }

    function paymentModalGetWalletApplyCents() {
        if (!paymentModalWantsWalletApplied()) return 0;
        var dueCents = paymentModalGetAmountDueCents();
        if (dueCents <= 0) return 0;
        return Math.min(paymentModalWalletBalanceCents, dueCents);
    }

    function paymentModalWalletCoversDeposit() {
        if (!paymentModalWantsWalletApplied()) return false;
        var dueCents = paymentModalGetAmountDueCents();
        return dueCents > 0 && paymentModalGetWalletApplyCents() >= dueCents;
    }

    function paymentModalGetStripeDueCents() {
        return Math.max(0, paymentModalGetAmountDueCents() - paymentModalGetWalletApplyCents());
    }

    function paymentModalSyncReservaWalletUi() {
        var pm = $id('paymentModal');
        var wrap = $id('paymentWalletApplyWrap');
        var coversMsg = $id('paymentWalletCoversReservaMsg');
        var partialSummary = $id('paymentWalletPartialSummary');
        var applyLabel = $id('paymentWalletApplyLabel');
        var usedLine = $id('paymentWalletUsedLine');
        var usedAmt = $id('paymentWalletUsedAmount');
        var stripeLine = $id('paymentWalletStripeDueLine');
        var stripeAmt = $id('paymentWalletStripeDueAmount');
        var isReserva = paymentModalIsReserva();
        var hasBalance = paymentModalWalletBalanceCents > 0;
        var covers = isReserva && paymentModalWalletCoversDeposit();
        var walletCents = paymentModalGetWalletApplyCents();
        var stripeCents = paymentModalGetStripeDueCents();

        paymentModalSyncModeClassTargets('payment-pos-modal--wallet-covers', covers);
        if (wrap) {
            wrap.classList.toggle('d-none', !isReserva || !hasBalance);
            wrap.classList.toggle('payment-pos-wallet-apply-wrap--active', isReserva && paymentModalWantsWalletApplied() && walletCents > 0);
        }
        if (applyLabel) {
            applyLabel.textContent = hasBalance
                ? ('Usar créditos (' + paymentModalWalletBalanceFormatted() + ')')
                : 'Usar créditos da carteira';
        }
        if (coversMsg) {
            coversMsg.classList.toggle('d-none', !covers);
        }
        if (partialSummary) {
            var showPartial = isReserva && walletCents > 0 && stripeCents > 0;
            partialSummary.classList.toggle('d-none', !showPartial);
        }
        if (usedLine) {
            usedLine.classList.toggle('d-none', !(isReserva && walletCents > 0 && stripeCents > 0));
        }
        if (usedAmt && walletCents > 0) {
            usedAmt.textContent = (walletCents / 100).toFixed(2).replace('.', ',') + ' €';
        }
        if (stripeLine) {
            stripeLine.classList.toggle('d-none', !(isReserva && walletCents > 0 && stripeCents > 0));
        }
        if (stripeAmt && stripeCents > 0) {
            stripeAmt.textContent = (stripeCents / 100).toFixed(2).replace('.', ',') + ' €';
        }
        if (covers) {
            $$('#paymentMethodToggleGroup .payment-method-card').forEach(function(card) {
                card.classList.remove('active');
                card.setAttribute('aria-pressed', 'false');
            });
            var pmv = $id('paymentMethodValue');
            if (pmv) pmv.value = '';
            var phoneWrap = $id('paymentMbwayPhoneWrap');
            if (phoneWrap) phoneWrap.classList.add('d-none');
            var cashWrap = $id('paymentCashTenderWrap');
            if (cashWrap) cashWrap.classList.add('d-none');
        }
    }

    function paymentModalSyncWalletCheckboxDefault() {
        var cb = $id('paymentWalletApply');
        if (!cb || cb.dataset.userTouched === '1') return;
        cb.checked = paymentModalWalletBalanceCents > 0;
    }

    function paymentModalResetToCaixa() {
        paymentModalMode = 'caixa';
        paymentModalFinalizeSaleId = null;
        paymentModalFinalizeDraftAmount = null;
        paymentModalInvoiceOnlyAmount = null;
        paymentModalReservaPreview = null;
        paymentModalReservaCustomAmount = null;
        paymentModalSavedCards = [];
        paymentModalSelectedSavedCardId = null;
        paymentModalCheckoutItems = null;
        paymentModalConsolidatedEventIds = [];
        paymentModalConsolidatedAmountDue = null;
        paymentModalApplyModeClasses();
        var pl = $id('paymentModalLabel');
        if (pl) pl.textContent = 'Pagamento';
        var customWrap = $id('paymentReservaCustomWrap');
        var customIn = $id('paymentReservaCustomAmount');
        if (customWrap) customWrap.classList.add('d-none');
        if (customIn) customIn.value = '';
        var walletCb = $id('paymentWalletApply');
        if (walletCb) {
            walletCb.checked = false;
            delete walletCb.dataset.userTouched;
        }
        paymentModalSyncReservaWalletUi();
        paymentModalSyncCartaoTileVisibility();
        paymentModalSyncCreditosTileVisibility();
        paymentModalSyncManualPaymentTilesVisibility();
    }

    function paymentModalCreditosButtonLabel() {
        return 'Créditos (' + paymentModalWalletBalanceFormatted() + ')';
    }

    function paymentModalSyncCreditosTileVisibility() {
        var creditBtn = $id('paymentMethodCreditosCarteiraBtn');
        if (!creditBtn) return;
        var nameSpan = creditBtn.querySelector('.tempo-pessoal-type-card-name');
        if (!paymentModalIsMethodEnabled('creditos_carteira') || paymentModalIsInvoiceOnly() || paymentModalIsFinalizeDraft() || paymentModalIsReserva()) {
            creditBtn.classList.add('d-none');
            if (nameSpan) nameSpan.textContent = 'Créditos';
            var pmvHide = $id('paymentMethodValue');
            if (pmvHide && pmvHide.value === 'creditos_carteira') {
                pmvHide.value = '';
                creditBtn.classList.remove('active');
                creditBtn.setAttribute('aria-pressed', 'false');
            }
            return;
        }
        var clientId = paymentModalResolveClientId();
        var hasBalance = paymentModalWalletBalanceCents > 0;
        var show = !!clientId && hasBalance;
        creditBtn.classList.toggle('d-none', !show);
        if (nameSpan) {
            nameSpan.textContent = show ? paymentModalCreditosButtonLabel() : 'Créditos';
        }
        var dueCents = paymentModalGetAmountDueCents();
        var canPayFull = show && dueCents > 0 && paymentModalWalletBalanceCents >= dueCents;
        creditBtn.disabled = !canPayFull;
        creditBtn.classList.toggle('payment-method-card--disabled', !canPayFull);
        creditBtn.removeAttribute('title');
        var pmv = $id('paymentMethodValue');
        if (pmv && pmv.value === 'creditos_carteira' && !show) {
            pmv.value = '';
            creditBtn.classList.remove('active');
            creditBtn.setAttribute('aria-pressed', 'false');
        }
    }

    function paymentModalDepositUrl(templateKey, eventId) {
        var tpl = String((C[templateKey] || '')).trim();
        return tpl.replace('__EVENT_ID__', encodeURIComponent(String(eventId)));
    }

    function paymentModalClientSavedCardsUrl(clientId) {
        var tpl = String((C.agendaClientSavedCardsUrl || '')).trim();
        return tpl.replace('__CLIENT_ID__', encodeURIComponent(String(clientId)));
    }

    function sameDayPayableUrl(eventId) {
        var tpl = String((C.agendaSameDayPayableUrl || '')).trim();
        return tpl.replace('__EVENT_ID__', encodeURIComponent(String(eventId)));
    }

    function paymentModalSelectedEventIds(eventId) {
        if (paymentModalConsolidatedEventIds && paymentModalConsolidatedEventIds.length > 0) {
            return paymentModalConsolidatedEventIds.slice();
        }
        return [parseInt(eventId, 10)];
    }

    function paymentModalIsConsolidated() {
        return Array.isArray(paymentModalConsolidatedEventIds) && paymentModalConsolidatedEventIds.length > 1;
    }

    function paymentModalConsolidatedDueFromSummary() {
        var rows = (eventDetailSameDayPayable && Array.isArray(eventDetailSameDayPayable.rows)) ? eventDetailSameDayPayable.rows : [];
        if (!rows.length || !paymentModalIsConsolidated()) return null;
        var selected = new Set((paymentModalConsolidatedEventIds || []).map(function(id) { return String(id); }));
        var sum = rows.reduce(function(acc, row) {
            if (!selected.has(String(row.id))) return acc;
            return acc + Math.max(0, parseFloat(row.amount_due) || 0);
        }, 0);
        return sum > 0 ? sum : null;
    }

    function paymentModalConsolidatedSelectedRows() {
        var rows = (eventDetailSameDayPayable && Array.isArray(eventDetailSameDayPayable.rows)) ? eventDetailSameDayPayable.rows : [];
        if (!rows.length || !paymentModalIsConsolidated()) return [];
        var selected = new Set((paymentModalConsolidatedEventIds || []).map(function(id) { return String(id); }));
        return rows.filter(function(row) { return selected.has(String(row.id)); });
    }

    function sameDayRowTimeLabel(row) {
        var unix = parseInt(row && row.start_at_unix, 10);
        if (Number.isFinite(unix) && unix > 0) {
            var d = new Date(unix * 1000);
            if (!isNaN(d.getTime())) {
                return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
            }
        }
        return (row && row.start_time) ? String(row.start_time) : '--:--';
    }

    function paymentModalConsolidatedBookingPaidFromSummary() {
        var rows = paymentModalConsolidatedSelectedRows();
        if (!rows.length) return 0;
        return rows.reduce(function(acc, row) {
            return acc + Math.max(0, parseFloat(row.booking_paid_amount) || 0);
        }, 0);
    }

    function paymentModalServicesSubtotal() {
        if (Array.isArray(paymentModalCheckoutItems) && paymentModalCheckoutItems.length > 0) {
            return paymentModalCheckoutItems.reduce(function(sum, row) {
                var tipo = String(row.tipo || '').toLowerCase();
                if (tipo === 'taxa') return sum;
                var qty = parseInt(row.quantidade, 10) || 0;
                var unit = parseFloat(row.preco_unitario) || 0;
                var gross = qty * unit;
                var discount = Math.max(0, Math.min(parseFloat(row.desconto) || 0, gross));
                return sum + (gross - discount);
            }, 0);
        }
        return eventDetailServicesSubtotal();
    }

    function paymentModalConsolidatedFeesTotal() {
        if (!Array.isArray(paymentModalCheckoutItems)) return 0;
        return paymentModalCheckoutItems.reduce(function(sum, row) {
            var tipo = String(row.tipo || '').toLowerCase();
            if (tipo !== 'taxa') return sum;
            var qty = parseInt(row.quantidade, 10) || 0;
            var unit = parseFloat(row.preco_unitario) || 0;
            return sum + (qty * unit);
        }, 0);
    }

    function paymentModalConsolidatedRowServicesTotal(eventId) {
        if (!Array.isArray(paymentModalCheckoutItems)) return 0;
        var eid = String(eventId);
        return paymentModalCheckoutItems.reduce(function(sum, row) {
            if (String(row.calendar_event_id) !== eid) return sum;
            var tipo = String(row.tipo || '').toLowerCase();
            if (tipo === 'taxa') return sum;
            var qty = parseInt(row.quantidade, 10) || 0;
            var unit = parseFloat(row.preco_unitario) || 0;
            var gross = qty * unit;
            var discount = Math.max(0, Math.min(parseFloat(row.desconto) || 0, gross));
            return sum + (gross - discount);
        }, 0);
    }

    function paymentModalGetReservaCustomAmountEur() {
        if (paymentModalReservaCustomAmount !== null && Number.isFinite(paymentModalReservaCustomAmount)) {
            return Math.max(0, paymentModalReservaCustomAmount);
        }
        var el = $id('paymentReservaCustomAmount');
        if (!el) return null;
        var n = parseFloat(el.value);
        if (!Number.isFinite(n) || n < 0.01) return null;
        return n;
    }

    function paymentModalDepositPolicy() {
        if (paymentModalReservaPreview && paymentModalReservaPreview.deposit_policy) {
            return paymentModalReservaPreview.deposit_policy;
        }
        return C.bookingDepositPolicy || null;
    }

    function paymentModalAmountFromDepositPolicy(subtotal) {
        var policy = paymentModalDepositPolicy();
        var sub = Math.max(0, parseFloat(subtotal) || 0);
        var channelOn = policy && (policy.agenda_enabled === true
            || (policy.agenda_enabled == null && policy.enabled));
        if (!channelOn || sub <= 0) return 0;
        var tiers = Array.isArray(policy.tiers) ? policy.tiers.slice() : [];
        tiers.sort(function (a, b) {
            var au = a && a.up_to != null && a.up_to !== '' ? parseFloat(a.up_to) : Infinity;
            var bu = b && b.up_to != null && b.up_to !== '' ? parseFloat(b.up_to) : Infinity;
            return au - bu;
        });
        var tier = null;
        for (var i = 0; i < tiers.length; i++) {
            var up = tiers[i] && tiers[i].up_to != null && tiers[i].up_to !== '' ? parseFloat(tiers[i].up_to) : null;
            if (up === null || !Number.isFinite(up) || sub <= up + 0.00001) {
                tier = tiers[i];
                break;
            }
        }
        if (!tier) return 0;
        var value = parseFloat(tier.value) || 0;
        if (String(tier.mode || '') === 'fixed') {
            return Math.round(Math.min(Math.max(0, value), sub) * 100) / 100;
        }
        var pct = Math.max(0, Math.min(100, value));
            return Math.round(sub * (pct / 100) * 100) / 100;
        }

    function paymentModalGetDepositAmountEur() {
        var sub = eventDetailCheckoutSubtotal();
        var fromPolicy = paymentModalAmountFromDepositPolicy(sub);
        if (fromPolicy > 0) return fromPolicy;
        if (paymentModalReservaPreview && Number.isFinite(paymentModalReservaPreview.deposit_amount)) {
            return Math.max(0, parseFloat(paymentModalReservaPreview.deposit_amount) || 0);
        }
        return paymentModalGetReservaCustomAmountEur() || 0;
    }

    function paymentModalGetAmountDueCents() {
        if (paymentModalIsFinalizeDraft()) {
            var finalizeAmount = Number.isFinite(paymentModalFinalizeDraftAmount)
                ? Math.max(0, parseFloat(paymentModalFinalizeDraftAmount) || 0)
                : 0;
            return Math.round(finalizeAmount * 100);
        }
        if (paymentModalIsInvoiceOnly()) {
            var reissueAmount = Number.isFinite(paymentModalInvoiceOnlyAmount)
                ? Math.max(0, parseFloat(paymentModalInvoiceOnlyAmount) || 0)
                : Math.max(0, eventDetailCheckoutSubtotal() - Math.max(0, parseFloat(eventDetailBookingPaidAmount) || 0));
            return Math.round(reissueAmount * 100);
        }
        if (paymentModalIsReserva()) {
            return Math.round(paymentModalGetDepositAmountEur() * 100);
        }
        if (paymentModalIsConsolidated()) {
            var consolidatedBase = Number.isFinite(paymentModalConsolidatedAmountDue)
                ? Math.max(0, parseFloat(paymentModalConsolidatedAmountDue) || 0)
                : (paymentModalConsolidatedDueFromSummary() || 0);
            var consolidatedTotal = Math.max(0, consolidatedBase + paymentModalGetGorjetaAmount());
            return Math.round(consolidatedTotal * 100);
        }
        var gorjeta = paymentModalGetGorjetaAmount();
        return Math.round((eventDetailEffectiveAmountDueEur() + gorjeta) * 100);
    }

    function paymentModalGetReservaPayloadExtras() {
        var fromPolicy = paymentModalAmountFromDepositPolicy(eventDetailCheckoutSubtotal());
        if (fromPolicy > 0) return {};
        var custom = paymentModalGetReservaCustomAmountEur();
        return custom !== null && custom >= 0.01 ? { custom_amount: custom } : {};
    }

    function paymentModalGetWalletApplyPayload() {
        var applyCents = paymentModalGetWalletApplyCents();
        return { wallet_apply: applyCents > 0, wallet_apply_cents: applyCents };
    }

    function paymentModalSyncCartaoTileVisibility() {
        var cartaoBtn = $id('paymentMethodCartaoBtn');
        var subtitle = $id('paymentMethodCartaoSubtitle');
        if (!cartaoBtn) return;
        var cards = paymentModalSavedCards || [];
        var catalogAllows = paymentModalIsMethodEnabled('cartao');
        var catalogRow = paymentModalMethodConfig('cartao');
        var nameEl = cartaoBtn.querySelector('.tempo-pessoal-type-card-name');
        if (nameEl && catalogRow && catalogRow.label) {
            nameEl.textContent = catalogRow.label;
        }
        var showCard = catalogAllows
            && paymentModalStripePaymentsEnabled()
            && !paymentModalIsInvoiceOnly()
            && !paymentModalIsFinalizeDraft()
            && cards.length > 0;
        cartaoBtn.classList.toggle('d-none', !showCard);
        if (subtitle) {
            if (showCard) {
                var pick = cards.find(function(c) { return paymentModalSelectedSavedCardId && c.id === paymentModalSelectedSavedCardId; })
                    || cards.find(function(c) { return c.is_default; })
                    || cards[0];
                // Só os últimos 4 dígitos (sem a marca): «**** 8855».
                var last4 = String((pick && pick.last4) || '').trim();
                subtitle.textContent = last4 ? ('**** ' + last4) : '';
                subtitle.classList.toggle('d-none', !last4);
            } else {
                subtitle.textContent = '';
                subtitle.classList.add('d-none');
            }
        }
        var pmv = $id('paymentMethodValue');
        if (pmv && pmv.value === 'cartao' && !showCard) {
            pmv.value = '';
            cartaoBtn.classList.remove('active');
            cartaoBtn.setAttribute('aria-pressed', 'false');
        }
    }

    function paymentModalUpdateReservaHero() {
        paymentModalRefreshHeroTotals();
    }

    function paymentModalFetchDepositPreview(callback) {
        var eventId = $id('eventDetailEditId') && $id('eventDetailEditId').value;
        if (!eventId) {
            paymentModalReservaPreview = null;
            if (typeof callback === 'function') callback();
            return;
        }
        var url = paymentModalDepositUrl('agendaDepositShowUrl', eventId);
        var custom = paymentModalGetReservaCustomAmountEur();
        if (custom !== null && custom >= 0.01) {
            url += (url.indexOf('?') >= 0 ? '&' : '?') + 'custom_amount=' + encodeURIComponent(String(custom));
        }
        fetch(url, {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res }; }); })
            .then(function(pack) {
                if (pack.ok && pack.res) {
                    paymentModalReservaPreview = pack.res;
                    if (Number.isFinite(pack.res.wallet_balance_cents)) {
                        paymentModalWalletBalanceCents = parseInt(pack.res.wallet_balance_cents, 10) || 0;
                    }
                } else {
                    paymentModalReservaPreview = null;
                }
            })
            .catch(function() { paymentModalReservaPreview = null; })
            .finally(function() {
                paymentModalUpdateReservaHero();
                paymentModalUpdateTotals();
                if (typeof callback === 'function') callback();
            });
    }

    function paymentModalFetchSavedCards(callback) {
        paymentModalSavedCards = [];
        paymentModalSelectedSavedCardId = null;
        paymentModalSyncCartaoTileVisibility();
        var clientId = paymentModalResolveClientId();
        if (!clientId) {
            if (typeof callback === 'function') callback();
            return;
        }
        fetch(paymentModalClientSavedCardsUrl(clientId), {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                if (res && res.success && Array.isArray(res.cards)) {
                    paymentModalSavedCards = res.cards;
                    var def = res.cards.find(function(c) { return c.is_default; }) || res.cards[0];
                    paymentModalSelectedSavedCardId = def ? def.id : null;
                }
            })
            .catch(function() { paymentModalSavedCards = []; })
            .finally(function() {
                paymentModalSyncCartaoTileVisibility();
                if (typeof callback === 'function') callback();
            });
    }

    var paymentModalHostMode = 'modal'; // 'modal' | 'layer'
    var paymentModalContentHome = null;

    function paymentModalPreferLayerHost() {
        var detailOc = $id('eventDetailEditModal');
        return !!(detailOc && detailOc.classList.contains('show') && $id('eventDetailOcPaymentPanel'));
    }

    function paymentModalIsLayerHost() {
        return paymentModalHostMode === 'layer';
    }

    function paymentModalMountInLayer() {
        var layer = $id('eventDetailOcPaymentPanel');
        var host = $id('eventDetailOcPaymentPanelHost');
        var modal = $id('paymentModal');
        var content = modal ? modal.querySelector('.modal-content') : null;
        var dialog = modal ? modal.querySelector('.modal-dialog') : null;
        if (!layer || !host || !content || !dialog) return false;
        if (!paymentModalContentHome) paymentModalContentHome = dialog;
        if (content.parentNode !== host) host.appendChild(content);
        content.classList.add('payment-pos-in-layer');
        var cancelBtn = $id('paymentCancelBtn');
        if (cancelBtn) {
            cancelBtn.innerHTML = '<i class="ph ph-arrow-left" aria-hidden="true"></i><span>Voltar</span>';
            cancelBtn.classList.add('d-inline-flex', 'align-items-center', 'gap-2');
        }
        var draftBtn = $id('paymentDraftBtn');
        if (draftBtn) {
            draftBtn.classList.remove('btn-outline-secondary', 'fw-semibold');
            draftBtn.classList.add('btn-light');
        }
        // Close clinical layer if open so payment takes the column.
        if (typeof agendaClinicalClosePanel === 'function') agendaClinicalClosePanel('eventDetailOc');
        paymentModalApplyModeClasses();
        void layer.offsetWidth;
        layer.classList.add('is-open');
        layer.setAttribute('aria-hidden', 'false');
        var shellRight = layer.closest('.agenda-oc-shell__right');
        if (shellRight) shellRight.classList.add('has-payment-layer');
        return true;
    }

    function paymentModalUnmountFromLayer() {
        var layer = $id('eventDetailOcPaymentPanel');
        var content = document.querySelector('#eventDetailOcPaymentPanelHost .modal-content.payment-pos-in-layer')
            || document.querySelector('.modal-content.payment-pos-in-layer');
        var home = paymentModalContentHome || ($id('paymentModal') && $id('paymentModal').querySelector('.modal-dialog'));
        if (content && home) {
            content.classList.remove('payment-pos-in-layer');
            home.appendChild(content);
        }
        var cancelBtn = $id('paymentCancelBtn');
        if (cancelBtn) {
            cancelBtn.textContent = 'Cancelar';
            cancelBtn.classList.remove('d-inline-flex', 'align-items-center', 'gap-2');
        }
        var draftBtn = $id('paymentDraftBtn');
        if (draftBtn) {
            draftBtn.classList.add('btn-outline-secondary', 'fw-semibold');
            draftBtn.classList.remove('btn-light');
        }
        if (content) {
            content.classList.remove('payment-pos-modal--invoice-only', 'payment-pos-modal--reserva', 'payment-pos-modal--wallet-covers');
        }
        if (layer) {
            layer.classList.remove('is-open');
            layer.setAttribute('aria-hidden', 'true');
            var shellRight = layer.closest('.agenda-oc-shell__right');
            if (shellRight) shellRight.classList.remove('has-payment-layer');
        }
        paymentModalHostMode = 'modal';
    }

    function paymentModalShowHost() {
        if (paymentModalPreferLayerHost()) {
            paymentModalHostMode = 'layer';
            if (paymentModalMountInLayer()) return;
            paymentModalHostMode = 'modal';
        } else {
            paymentModalHostMode = 'modal';
        }
        bootstrap.Modal.getOrCreateInstance($id('paymentModal')).show();
    }

    function paymentModalHideHost() {
        if (paymentModalIsLayerHost()) {
            if (paymentMbwayAwaiting) {
                showToast('Aguarde o MB Way ou cancele no modal de espera.', 'warning');
                return;
            }
            paymentModalUnmountFromLayer();
            return;
        }
        bootstrap.Modal.getInstance($id('paymentModal'))?.hide();
    }

    function openAgendaPaymentModalCaixa() {
        paymentModalResetToCaixa();
        paymentMbwayFinalizeSucceeded = false;
        paymentModalStopMbwayFinalizePoll();
        agendaResetPaymentRemarcacaoSwitch();
        var sub = paymentModalSubtotal();
        $id('paymentSubtotalDisplay').textContent = sub.toFixed(2).replace('.', ',') + ' €';
        var gEl = $id('paymentGorjeta');
        if (gEl && String(gEl.getAttribute('type') || '').toLowerCase() === 'number') gEl.value = '0';
        paymentModalSyncFiscalFromClient();
        paymentModalPopulateClientHero();
        paymentModalInitInvoiceDelivery();
        $$('#paymentMethodToggleGroup .payment-method-card').forEach(function(card) {
            card.classList.remove('active');
            card.setAttribute('aria-pressed', 'false');
        });
        var pmv = $id('paymentMethodValue');
        if (pmv) pmv.value = '';
        paymentModalUpdateTotals();
        var phoneWrap = $id('paymentMbwayPhoneWrap');
        var phoneInput = $id('paymentMbwayPhone');
        if (phoneWrap && phoneInput) {
            phoneWrap.classList.add('d-none');
            paymentModalPrefillMbwayPhoneInput();
        }
        paymentModalSyncCashTenderVisibility('', { clear: true });
        paymentModalFetchWalletBalance(function() {
            paymentModalFetchSavedCards(function() {
                paymentModalSyncManualPaymentTilesVisibility();
                paymentModalShowHost();
                paymentModalSetPayButtonEnabled();
                eventDetailCompletePaymentFlow();
            });
        });
    }

    function openAgendaPaymentModalReserva() {
        paymentModalMode = 'reserva';
        paymentModalReservaPreview = null;
        paymentModalReservaCustomAmount = null;
        paymentMbwayFinalizeSucceeded = false;
        paymentModalStopMbwayFinalizePoll();
        agendaResetPaymentRemarcacaoSwitch();
        paymentModalApplyModeClasses();
        var pl = $id('paymentModalLabel');
        if (pl) pl.textContent = 'Pré-pagamento';
        var gEl = $id('paymentGorjeta');
        if (gEl && String(gEl.getAttribute('type') || '').toLowerCase() === 'number') gEl.value = '0';
        paymentModalSyncFiscalFromClient();
        paymentModalPopulateClientHero();
        paymentModalInitInvoiceDelivery();
        $$('#paymentMethodToggleGroup .payment-method-card').forEach(function(card) {
            card.classList.remove('active');
            card.setAttribute('aria-pressed', 'false');
        });
        var pmv = $id('paymentMethodValue');
        if (pmv) pmv.value = '';
        var phoneWrap = $id('paymentMbwayPhoneWrap');
        var phoneInput = $id('paymentMbwayPhone');
        if (phoneWrap && phoneInput) {
            phoneWrap.classList.add('d-none');
            if (paymentModalStripePaymentsEnabled()) {
                paymentModalPrefillMbwayPhoneInput();
            }
        }
        paymentModalSyncCashTenderVisibility('', { clear: true });
        var customIn = $id('paymentReservaCustomAmount');
        if (customIn) customIn.value = '';
        var walletCb = $id('paymentWalletApply');
        if (walletCb) {
            walletCb.checked = true;
            delete walletCb.dataset.userTouched;
        }
        paymentModalUpdateReservaHero();
        paymentModalFetchWalletBalance(function() {
            var afterCards = function() {
                paymentModalFetchDepositPreview(function() {
                    if (paymentModalReservaPreview && paymentModalReservaPreview.can_collect === false) {
                        showToast('Não é possível cobrar o pré-pagamento nesta marcação.', 'warning');
                    }
                    paymentModalSyncManualPaymentTilesVisibility();
                    paymentModalShowHost();
                    paymentModalSetPayButtonEnabled();
                    eventDetailCompletePaymentFlow();
                });
            };
            if (paymentModalStripePaymentsEnabled()) {
                paymentModalFetchSavedCards(afterCards);
            } else {
                paymentModalSavedCards = [];
                paymentModalSelectedSavedCardId = null;
                paymentModalSyncCartaoTileVisibility();
                afterCards();
            }
        });
    }

    function openAgendaPaymentModalConsolidated() {
        var eventId = $id('eventDetailEditId') && $id('eventDetailEditId').value;
        var rows = (eventDetailSameDayPayable && Array.isArray(eventDetailSameDayPayable.rows)) ? eventDetailSameDayPayable.rows : [];
        if (!eventId || rows.length <= 1) {
            showToast('Não existem outras marcações por pagar neste dia.', 'info');
            eventDetailCompletePaymentFlow();
            return;
        }
        var selectedIds = rows.map(function(row) { return parseInt(row.id, 10); })
            .filter(function(id) { return !isNaN(id) && id > 0; });
        paymentModalConsolidatedEventIds = Array.from(new Set(selectedIds));
        if (paymentModalConsolidatedEventIds.length <= 1) {
            showToast('Não existem outras marcações por pagar neste dia.', 'warning');
            eventDetailCompletePaymentFlow();
            return;
        }
        var idsQuery = paymentModalConsolidatedEventIds.join(',');
        fetch((C.urlEvents || '') + '/' + encodeURIComponent(String(eventId)) + '/checkout?event_ids=' + encodeURIComponent(idsQuery), {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res || {} }; }); })
            .then(function(pack) {
                if (!pack.ok) {
                    showToast(pack.res.error || pack.res.message || 'Erro ao preparar pagamento consolidado.', 'error');
                    eventDetailCompletePaymentFlow();
                    return;
                }
                var consolidatedItems = Array.isArray(pack.res.items) ? pack.res.items : [];
                var consolidatedIds = Array.isArray(pack.res.selected_event_ids) && pack.res.selected_event_ids.length
                    ? pack.res.selected_event_ids
                    : paymentModalConsolidatedEventIds;
                var consolidatedAmountDue = parseFloat(pack.res.amount_due);
                paymentModalResetToCaixa();
                paymentModalCheckoutItems = consolidatedItems;
                paymentModalConsolidatedEventIds = consolidatedIds;
                paymentModalConsolidatedAmountDue = Number.isFinite(consolidatedAmountDue) ? Math.max(0, consolidatedAmountDue) : null;
                agendaResetPaymentRemarcacaoSwitch();
                var pl = $id('paymentModalLabel');
                if (pl) pl.textContent = 'Pagamento do dia';
                var gEl = $id('paymentGorjeta');
                if (gEl && String(gEl.getAttribute('type') || '').toLowerCase() === 'number') gEl.value = '0';
                paymentModalSyncFiscalFromClient();
                paymentModalPopulateClientHero();
                paymentModalInitInvoiceDelivery();
                paymentModalUpdateTotals();
                paymentModalSyncManualPaymentTilesVisibility();
                paymentModalShowHost();
                paymentModalSetPayButtonEnabled();
                eventDetailCompletePaymentFlow();
            })
            .catch(function() {
                showToast('Erro de ligação ao preparar pagamento consolidado.', 'error');
                eventDetailCompletePaymentFlow();
            });
    }

    function openAgendaPaymentModalInvoiceOnly() {
        paymentModalMode = 'invoice-only';
        paymentMbwayFinalizeSucceeded = false;
        paymentModalStopMbwayFinalizePoll();
        // Valor a re-emitir = valor da fatura final anulada (inclui taxas). Fallback: serviços+taxas menos pré-pagamento.
        var cancelled = (eventDetailCurrentData && eventDetailCurrentData.cancelled_final_invoice) || null;
        var reissueAmount = (cancelled && cancelled.amount != null && !isNaN(parseFloat(cancelled.amount)))
            ? Math.max(0, parseFloat(cancelled.amount))
            : Math.max(0, eventDetailCheckoutSubtotal() - Math.max(0, parseFloat(eventDetailBookingPaidAmount) || 0));
        paymentModalInvoiceOnlyAmount = reissueAmount;
        var sub = paymentModalSubtotal();
        var psd = $id('paymentSubtotalDisplay');
        if (psd) psd.textContent = sub.toFixed(2).replace('.', ',') + ' €';
        var gEl = $id('paymentGorjeta');
        if (gEl && String(gEl.getAttribute('type') || '').toLowerCase() === 'number') gEl.value = '0';
        paymentModalSyncFiscalFromClient();
        paymentModalPopulateClientHero();
        paymentModalInitInvoiceDelivery();
        $$('#paymentMethodToggleGroup .payment-method-card').forEach(function(card) {
            card.classList.remove('active');
            card.setAttribute('aria-pressed', 'false');
        });
        var pmv = $id('paymentMethodValue');
        if (pmv) pmv.value = 'dinheiro';
        var phoneWrap = $id('paymentMbwayPhoneWrap');
        var phoneInput = $id('paymentMbwayPhone');
        if (phoneWrap && phoneInput) {
            phoneWrap.classList.add('d-none');
            paymentModalPrefillMbwayPhoneInput();
        }
        paymentModalApplyModeClasses();
        paymentModalUpdateTotals();
        var pl = $id('paymentModalLabel');
        if (pl) pl.textContent = 'Emitir fatura final';
        paymentModalShowHost();
        paymentModalSetPayButtonEnabled();
    }

    function openAgendaPaymentModalFinalizeDraft(inv) {
        if (!inv || !inv.id) {
            return;
        }
        paymentModalMode = 'finalize-draft';
        paymentModalFinalizeSaleId = inv.id;
        paymentMbwayFinalizeSucceeded = false;
        paymentModalStopMbwayFinalizePoll();
        var amount = inv.amount != null && !isNaN(parseFloat(inv.amount)) ? parseFloat(inv.amount) : 0;
        paymentModalFinalizeDraftAmount = Math.max(0, amount);
        var psd = $id('paymentSubtotalDisplay');
        if (psd) psd.textContent = amount.toFixed(2).replace('.', ',') + ' €';
        var gEl = $id('paymentGorjeta');
        if (gEl && String(gEl.getAttribute('type') || '').toLowerCase() === 'number') gEl.value = '0';
        paymentModalSyncFiscalFromClient();
        paymentModalPopulateClientHero();
        paymentModalInitInvoiceDelivery();
        paymentModalApplyModeClasses();
        paymentModalUpdateTotals();
        var pl = $id('paymentModalLabel');
        if (pl) pl.textContent = eventDetailInvoiceFaturarLabel(inv);
        paymentModalShowHost();
        paymentModalSetPayButtonEnabled();
    }

        function openEventDetailRevertFinalModal(saleId) {
            if (!saleId) return;
            $id('revertSaleId').value = String(saleId);
            $id('revertSaleReason').value = '';
            var impactEl = $id('revertSaleImpactText');
            if (impactEl) {
                var count = parseInt((eventDetailCurrentData && eventDetailCurrentData.same_day_payable && eventDetailCurrentData.same_day_payable.count) || 0, 10) || 0;
                var base = 'Será gerada uma nota de crédito. A fatura de pré-pagamento mantém-se. A marcação continua paga; depois pode emitir uma nova fatura final (ex.: corrigir NIF).';
                if (count > 1) {
                    base = 'Será gerada uma nota de crédito. Esta fatura pode impactar ' + count + ' marcações liquidadas no mesmo dia. A fatura de pré-pagamento mantém-se.';
                }
                impactEl.textContent = base;
            }
            bootstrap.Modal.getOrCreateInstance($id('revertSaleModal')).show();
        }

        function eventDetailInvoicePdfLinkVisible(inv) {
            return !!(inv && inv.invoice_status !== 'rascunho');
        }

        function eventDetailInvoiceOpenUrl(inv) {
            if (!inv) return '#';
            return inv.vendus_url || inv.pdf_url || '#';
        }

        function eventDetailInvoiceViewLabel(inv) {
            if (!inv) return 'Fatura';
            if (inv.scope === 'booking_reserva') {
                return 'Ver PDF de fatura de pré-pagamento';
            }
            if (inv.scope === 'caixa_liquidacao') {
                return 'Ver PDF de fatura final';
            }
            return inv.label || 'Fatura';
        }

        function eventDetailInvoiceFaturarLabel(inv) {
            if (!inv) return 'Faturar';
            if (inv.scope === 'booking_reserva') {
                return 'Faturar pré-pagamento';
            }
            if (inv.scope === 'caixa_liquidacao') {
                return 'Faturar';
            }
            return 'Faturar';
        }

        function eventDetailInvoiceIsDraft(inv) {
            return !!(inv && inv.invoice_status === 'rascunho' && inv.id);
        }

        function eventDetailUpsertSaleInvoice(entry) {
            if (!entry || !entry.id || !eventDetailCurrentData) {
                return;
            }
            if (!Array.isArray(eventDetailCurrentData.sales_invoices)) {
                eventDetailCurrentData.sales_invoices = [];
            }
            var list = eventDetailCurrentData.sales_invoices;
            for (var i = 0; i < list.length; i++) {
                if (list[i] && list[i].id === entry.id) {
                    list[i] = Object.assign({}, list[i], entry);
                    return;
                }
            }
            list.push(entry);
        }

        /** Lista de faturas para o menu — inclui active_caixa_sale e normaliza scope legado (regular). */
        function eventDetailBuildFaturaMenuList() {
            var raw = (eventDetailCurrentData && Array.isArray(eventDetailCurrentData.sales_invoices))
                ? eventDetailCurrentData.sales_invoices
                : [];
            var list = raw.map(function(inv) {
                return inv ? Object.assign({}, inv) : null;
            }).filter(Boolean);
            var activeCaixa = eventDetailCurrentData && eventDetailCurrentData.active_caixa_sale;

            function upsertFromActive(meta, scope) {
                if (!meta || !meta.id) {
                    return;
                }
                var idx = -1;
                for (var i = 0; i < list.length; i++) {
                    if (list[i].id === meta.id) {
                        idx = i;
                        break;
                    }
                }
                var entry = {
                    id: meta.id,
                    label: meta.label || '',
                    numero_fatura: meta.numero_fatura || '',
                    pdf_url: meta.pdf_url || null,
                    vendus_url: meta.vendus_url || null,
                    scope: scope,
                    amount: meta.amount != null ? meta.amount : null,
                    invoice_status: meta.invoice_status || 'faturado',
                };
                if (idx >= 0) {
                    list[idx] = Object.assign({}, list[idx], entry);
                } else {
                    list.push(entry);
                }
            }

            if (activeCaixa && activeCaixa.id) {
                upsertFromActive({
                    id: activeCaixa.id,
                    label: activeCaixa.numero_fatura
                        ? ('Pagamento em loja · ' + activeCaixa.numero_fatura)
                        : 'Pagamento final',
                    numero_fatura: activeCaixa.numero_fatura,
                    pdf_url: activeCaixa.pdf_url,
                    vendus_url: activeCaixa.vendus_url,
                    amount: activeCaixa.amount,
                    invoice_status: activeCaixa.invoice_status,
                }, 'caixa_liquidacao');
            }

            list.forEach(function(inv) {
                if (!inv) {
                    return;
                }
                if (activeCaixa && activeCaixa.id && inv.id === activeCaixa.id) {
                    inv.scope = 'caixa_liquidacao';
                } else if ((!inv.scope || inv.scope === 'regular') && activeCaixa && inv.id === activeCaixa.id) {
                    inv.scope = 'caixa_liquidacao';
                }
            });

            return list;
        }

        function syncEventDetailFaturaButtons() {
        var wrap = $id('eventDetailFaturasWrap');
        if (!wrap) return;
        if (!canViewInvoices) {
            wrap.innerHTML = '';
            wrap.classList.add('d-none');
            return;
        }
        wrap.innerHTML = '';
        var activeCaixa = eventDetailCurrentData && eventDetailCurrentData.active_caixa_sale;
        var list = eventDetailBuildFaturaMenuList();
        var pendingFinal = !!(eventDetailCurrentData && eventDetailCurrentData.pending_final_invoice);
        var cancelledFinal = (eventDetailCurrentData && eventDetailCurrentData.cancelled_final_invoice) || null;
        var walletOnlyPrepayment = eventDetailPrepaymentWalletOnly();
        if (!list.length && !pendingFinal && !walletOnlyPrepayment && !activeCaixa && !cancelledFinal) {
            wrap.classList.add('d-none');
            return;
        }
        wrap.classList.remove('d-none');
        wrap.className = 'd-flex flex-wrap gap-1 align-items-center event-detail-faturas-wrap';

        var status = eventDetailCurrentData ? String(eventDetailCurrentData.status || '') : '';
        var amountDueForPay = parseFloat(eventDetailCurrentData && eventDetailCurrentData.amount_due) || 0;
        var isPartialSale = !!(eventDetailExistingSale && eventDetailExistingSale.is_partial);
        var marcacaoFinalizada = (status === 'completo' && amountDueForPay <= 0.00001);
        var showEmail = marcacaoFinalizada && list.length > 0;
        // Rascunhos não têm fatura emitida (sem documento Vendus) — não há nada para anular, só "Faturar".
        var showAnular = !!(activeCaixa && !isPartialSale && !eventDetailInvoiceIsDraft(activeCaixa));

        var dropup = document.createElement('div');
        dropup.className = 'dropup event-detail-faturas-dropup';
        var toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'btn btn-outline-secondary dropdown-toggle event-detail-invoice-btn d-inline-flex align-items-center justify-content-center gap-1';
        toggle.setAttribute('data-bs-toggle', 'dropdown');
        toggle.setAttribute('data-bs-display', 'static');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('title', 'Faturas');
        var faturaLabel = '<span class="event-detail-fatura-btn-label">Fatura</span>';
        if (pendingFinal) {
            toggle.innerHTML = '<span class="position-relative d-inline-flex align-items-center gap-1"><i class="ph ph-receipt" aria-hidden="true"></i>' + faturaLabel + '<i class="ri-error-warning-fill text-warning agenda-fatura-pending-badge" title="Falta emitir fatura final" aria-hidden="true"></i></span>';
        } else {
            toggle.innerHTML = '<span class="d-inline-flex align-items-center gap-1"><i class="ph ph-receipt" aria-hidden="true"></i>' + faturaLabel + '</span>';
        }
        var menu = document.createElement('ul');
        menu.className = 'dropdown-menu dropdown-menu-end';

        function appendViewLink(inv) {
            if (!eventDetailInvoicePdfLinkVisible(inv)) {
                return;
            }
            var label = eventDetailInvoiceViewLabel(inv);
            var title = label;
            if (inv.amount != null && !isNaN(parseFloat(inv.amount))) {
                title += ' · ' + parseFloat(inv.amount).toFixed(2).replace('.', ',') + ' €';
            }
            var li = document.createElement('li');
            var a = document.createElement('a');
            a.className = 'dropdown-item d-flex align-items-start gap-2';
            a.href = eventDetailInvoiceOpenUrl(inv);
            a.target = '_blank';
            a.rel = 'noopener';
            a.title = title;
            var viewIcon = document.createElement('i');
            viewIcon.className = 'ph ph-file-pdf flex-shrink-0 event-detail-fatura-menu-icon';
            viewIcon.setAttribute('aria-hidden', 'true');
            var viewSpan = document.createElement('span');
            viewSpan.textContent = label;
            a.appendChild(viewIcon);
            a.appendChild(viewSpan);
            li.appendChild(a);
            menu.appendChild(li);
        }

        function findInv(scope) {
            for (var i = 0; i < list.length; i++) {
                if (list[i].scope === scope) return list[i];
            }
            return null;
        }
        var invReserva = findInv('booking_reserva');
        var invFinal = findInv('caixa_liquidacao');
        if (invReserva) appendViewLink(invReserva);
        if (invFinal) appendViewLink(invFinal);
        list.forEach(function(inv) {
            if (!inv || inv.scope === 'booking_reserva' || inv.scope === 'caixa_liquidacao') {
                return;
            }
            appendViewLink(inv);
        });

        var draftFaturarSeen = {};
        function appendFaturarDraftItem(inv) {
            if (!eventDetailInvoiceIsDraft(inv) || draftFaturarSeen[inv.id]) {
                return;
            }
            draftFaturarSeen[inv.id] = true;
            var liF = document.createElement('li');
            var fatBtn = document.createElement('button');
            fatBtn.type = 'button';
            fatBtn.className = 'dropdown-item d-flex align-items-center gap-2 fw-semibold text-success';
            var fatIcon = document.createElement('i');
            fatIcon.className = 'ph ph-receipt flex-shrink-0 event-detail-fatura-menu-icon';
            fatIcon.setAttribute('aria-hidden', 'true');
            var fatSpan = document.createElement('span');
            fatSpan.textContent = eventDetailInvoiceFaturarLabel(inv);
            fatBtn.appendChild(fatIcon);
            fatBtn.appendChild(fatSpan);
            var titleF = eventDetailInvoiceFaturarLabel(inv);
            if (inv.amount != null && !isNaN(parseFloat(inv.amount))) {
                titleF += ' · ' + parseFloat(inv.amount).toFixed(2).replace('.', ',') + ' €';
            }
            fatBtn.setAttribute('title', titleF);
            fatBtn.addEventListener('click', function(ev) {
                ev.preventDefault();
                var dd = bootstrap.Dropdown.getInstance(toggle);
                if (dd) dd.hide();
                openAgendaPaymentModalFinalizeDraft(inv);
            });
            liF.appendChild(fatBtn);
            menu.appendChild(liF);
        }
        if (invReserva) appendFaturarDraftItem(invReserva);
        if (invFinal) appendFaturarDraftItem(invFinal);
        list.forEach(function(inv) {
            appendFaturarDraftItem(inv);
        });
        if (activeCaixa && eventDetailInvoiceIsDraft(activeCaixa)) {
            appendFaturarDraftItem({
                id: activeCaixa.id,
                scope: 'caixa_liquidacao',
                invoice_status: activeCaixa.invoice_status || 'rascunho',
                amount: activeCaixa.amount,
            });
        }

        if (!menu.children.length && activeCaixa && activeCaixa.pdf_url
            && eventDetailInvoicePdfLinkVisible(activeCaixa)) {
            appendViewLink({
                id: activeCaixa.id,
                scope: 'caixa_liquidacao',
                pdf_url: activeCaixa.pdf_url,
                vendus_url: activeCaixa.vendus_url || null,
                invoice_status: activeCaixa.invoice_status || 'faturado',
                amount: activeCaixa.amount,
            });
        }

        if (walletOnlyPrepayment && !invReserva) {
            eventDetailAppendFaturaWalletOnlyNotice(menu);
        }

        if (cancelledFinal && cancelledFinal.credit_note_pdf_url) {
            var liNc = document.createElement('li');
            var ncLink = document.createElement('a');
            ncLink.className = 'dropdown-item d-flex align-items-start gap-2';
            ncLink.href = cancelledFinal.credit_note_pdf_url;
            ncLink.target = '_blank';
            ncLink.rel = 'noopener';
            var ncTitle = 'Ver nota de crédito';
            if (cancelledFinal.numero_fatura) {
                ncTitle += ' · fatura anulada ' + cancelledFinal.numero_fatura;
            }
            ncLink.title = ncTitle;
            var ncIcon = document.createElement('i');
            ncIcon.className = 'ph ph-file-x flex-shrink-0 event-detail-fatura-menu-icon';
            ncIcon.setAttribute('aria-hidden', 'true');
            var ncSpan = document.createElement('span');
            ncSpan.textContent = 'Ver nota de crédito';
            ncLink.appendChild(ncIcon);
            ncLink.appendChild(ncSpan);
            liNc.appendChild(ncLink);
            menu.appendChild(liNc);
        }

        if (pendingFinal) {
            var liG = document.createElement('li');
            liG.className = 'px-2 pt-1 pb-1';
            var genBtn = document.createElement('button');
            genBtn.type = 'button';
            genBtn.className = 'dropdown-item agenda-fatura-final-item d-flex align-items-center gap-2 w-100 fw-semibold';
            genBtn.setAttribute('title', 'Emitir documento de caixa sem novo pagamento');
            var warnIcon = document.createElement('i');
            warnIcon.className = 'ph ph-warning flex-shrink-0 event-detail-fatura-menu-icon text-warning';
            warnIcon.setAttribute('aria-hidden', 'true');
            var genSpan = document.createElement('span');
            genSpan.textContent = 'Emitir fatura final';
            genBtn.appendChild(warnIcon);
            genBtn.appendChild(genSpan);
            genBtn.addEventListener('click', function(ev) {
                ev.preventDefault();
                var dd = bootstrap.Dropdown.getInstance(toggle);
                if (dd) dd.hide();
                openAgendaPaymentModalInvoiceOnly();
            });
            liG.appendChild(genBtn);
            menu.appendChild(liG);
        }

        if (showEmail) {
            var liSepBeforeEmail = document.createElement('li');
            liSepBeforeEmail.innerHTML = '<hr class="dropdown-divider">';
            menu.appendChild(liSepBeforeEmail);
            var liE = document.createElement('li');
            var emailBtn = document.createElement('button');
            emailBtn.type = 'button';
            emailBtn.className = 'dropdown-item d-flex align-items-center gap-2';
            var emailIcon = document.createElement('i');
            emailIcon.className = 'ph ph-envelope-simple flex-shrink-0 event-detail-fatura-menu-icon';
            emailIcon.setAttribute('aria-hidden', 'true');
            var emailSpan = document.createElement('span');
            emailSpan.textContent = 'Enviar por email';
            emailBtn.appendChild(emailIcon);
            emailBtn.appendChild(emailSpan);
            emailBtn.addEventListener('click', function(ev) {
                ev.preventDefault();
                var dd = bootstrap.Dropdown.getInstance(toggle);
                if (dd) dd.hide();
                var eventId = String($id('eventDetailEditId').value || '').trim();
                if (!eventId) return;
                var base = (C.urlEvents || '').replace(/\/$/, '');
                if (!base) return;
                emailBtn.disabled = true;
                fetch(base + '/' + eventId + '/invoices/email', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                    body: '{}'
                })
                .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res }; }); })
                .then(function(pack) {
                    emailBtn.disabled = false;
                    if (!pack.ok) {
                        showToast((pack.res && (pack.res.error || pack.res.message)) || 'Erro ao enviar faturas por email.', 'error');
                        return;
                    }
                    showToast((pack.res && pack.res.message) || 'Faturas enviadas por email.', 'success');
                })
                .catch(function() {
                    emailBtn.disabled = false;
                    showToast('Erro de ligação ao enviar email.', 'error');
                });
            });
            liE.appendChild(emailBtn);
            menu.appendChild(liE);
        }

        if (showEmail && showAnular) {
            var divMid = document.createElement('li');
            divMid.innerHTML = '<hr class="dropdown-divider">';
            menu.appendChild(divMid);
        }

        if (showAnular) {
            var liA = document.createElement('li');
            var anularBtn = document.createElement('button');
            anularBtn.type = 'button';
            anularBtn.className = 'dropdown-item text-danger d-flex align-items-center gap-2';
            anularBtn.setAttribute('title', 'Anular fatura final de caixa');
            var anularIcon = document.createElement('i');
            anularIcon.className = 'ph ph-prohibit flex-shrink-0 event-detail-fatura-menu-icon text-danger';
            anularIcon.setAttribute('aria-hidden', 'true');
            var anularSpan = document.createElement('span');
            anularSpan.textContent = 'Anular fatura';
            anularBtn.appendChild(anularIcon);
            anularBtn.appendChild(anularSpan);
            anularBtn.addEventListener('click', function(ev) {
                ev.preventDefault();
                var dd = bootstrap.Dropdown.getInstance(toggle);
                if (dd) dd.hide();
                openEventDetailRevertFinalModal(activeCaixa.id);
            });
            liA.appendChild(anularBtn);
            menu.appendChild(liA);
        }

        dropup.appendChild(toggle);
        dropup.appendChild(menu);
        wrap.appendChild(dropup);
    }

        function eventDetailDepositPercent() {
            var d = eventDetailCurrentData || {};
            if (d.deposit_percent != null && d.deposit_percent !== '') {
                return parseInt(d.deposit_percent, 10) || 0;
            }
            return parseInt(C.bookingDepositPercent, 10) || 0;
        }

        function eventDetailExpectedDepositEur(total) {
            var sub = Math.max(0, parseFloat(total) || 0);
            var policy = (eventDetailCurrentData && eventDetailCurrentData.deposit_policy)
                ? eventDetailCurrentData.deposit_policy
                : (C.bookingDepositPolicy || null);
            var agendaOn = policy && (policy.agenda_enabled === true
                || (policy.agenda_enabled == null && policy.enabled));
            if (agendaOn) {
                var prev = paymentModalReservaPreview;
                paymentModalReservaPreview = Object.assign({}, paymentModalReservaPreview || {}, { deposit_policy: policy });
                var amt = paymentModalAmountFromDepositPolicy(sub);
                paymentModalReservaPreview = prev;
                if (amt > 0) return amt;
            }
            var pct = eventDetailDepositPercent();
            if (pct > 0) {
                return Math.round(sub * (pct / 100) * 100) / 100;
            }
            return 0;
        }

        function eventDetailHasReservaSale() {
            var d = eventDetailCurrentData || {};
            if (d.has_booking_reserva_sale === true) {
                return true;
            }
            var inv = d.sales_invoices || [];
            for (var i = 0; i < inv.length; i++) {
                if (inv[i] && inv[i].scope === 'booking_reserva') {
                    return true;
                }
            }
            return false;
        }

        function eventDetailPrepaymentWalletOnly() {
            var d = eventDetailCurrentData || {};
            if (d.prepayment_wallet_only === true) {
                return true;
            }
            return eventDetailPrepagamentoPaidAmount() > 0.00001 && !eventDetailHasReservaSale();
        }

        function eventDetailAppendFaturaWalletOnlyNotice(menu) {
            var li = document.createElement('li');
            li.className = 'px-3 py-2';
            var msg = document.createElement('p');
            msg.className = 'small text-muted mb-0 event-detail-fatura-wallet-only-msg';
            msg.textContent = 'Sem fatura nesta marcação — o pré-pagamento foi feito com créditos da carteira.';
            li.appendChild(msg);
            menu.appendChild(li);
        }

        function eventDetailSaveBtnDefaultHtml() {
            return '<span class="event-detail-header-save-label event-detail-header-save-label--long">Guardar alterações</span><span class="event-detail-header-save-label event-detail-header-save-label--short">Guardar</span>';
        }

        function setEventDetailPaymentAndReadOnly(existingSale, eventType, servicesCount) {
        var offcanvasFooter = $id('eventDetailOffcanvasFooter');
        if (offcanvasFooter) {
            offcanvasFooter.classList.remove('d-none');
        }
        var footerActions = $id('eventDetailFooterActionsRow');
        if (footerActions) {
            footerActions.classList.remove('d-none');
        }
        var paymentsUiEnabled = canProcessPayments;
        var paymentWrap = $id('eventDetailPaymentWrap');
        if (paymentWrap) {
            paymentWrap.classList.toggle('d-none', !paymentsUiEnabled);
        }
        if (!paymentsUiEnabled) {
            ['eventDetailPaymentDropup', 'eventDetailOpenCashRegisterBtn', 'eventDetailPagoBadge', 'eventDetailConcluirBtn'].forEach(function(btnId) {
                var el = $id(btnId);
                if (el) el.classList.add('d-none');
            });
            var faturasWrapEarly = $id('eventDetailFaturasWrap');
            if (faturasWrapEarly) {
                faturasWrapEarly.innerHTML = '';
                faturasWrapEarly.classList.add('d-none');
            }
        }
        var payBtn = $id('eventDetailPaymentBtn');
        var payDropup = $id('eventDetailPaymentDropup');
        var payMenuReservaLi = $id('eventDetailPayMenuReservaLi');
        var payMenuDividerLi = $id('eventDetailPayMenuDividerLi');
        var payMenuSimpleLi = $id('eventDetailPayMenuSimpleLi');
        var payMenuCurrentLi = $id('eventDetailPayMenuCurrentLi');
        var payMenuAllLi = $id('eventDetailPayMenuAllLi');
        var payBtnLabel = $id('eventDetailPaymentBtnLabel');
        var payBtnAmount = $id('eventDetailPaymentBtnAmount');
        var reservaMenuAmount = $id('eventDetailReservaMenuAmount');
        var payCurrentAmount = $id('eventDetailPayCurrentAmount');
        var payAllAmount = $id('eventDetailPayAllAmount');
        var reservaBtn = $id('eventDetailReservaBtn');
        var saveBtn = $id('eventDetailSaveBtn');
        var closeWithoutSaveBtn = $id('eventDetailCloseWithoutSaveBtn');
        var status = eventDetailCurrentData ? String(eventDetailCurrentData.status || '') : '';
        var stLocked = status === 'completo' || status === 'faltou' || status === 'cancelado' || status === 'anulado';
        var isPartialSale = !!(existingSale && existingSale.is_partial);
        var nifOnlyEditable = !!(eventDetailCurrentData && eventDetailCurrentData.event_detail_nif_only_editable);
        var strictLock = (!!existingSale && !isPartialSale) || !!stLocked;
        var hideSaveClose = (strictLock && !nifOnlyEditable) || (status === 'completo');
        var lockServicesExceptNif = (!!existingSale && !isPartialSale) || !!stLocked || nifOnlyEditable;
        var lockNifRow = ((!!existingSale && !isPartialSale) || !!stLocked) && !nifOnlyEditable;
        var amountDueForPay = eventDetailEffectiveAmountDueEur();
        var pendingFinalOnly = !!(eventDetailCurrentData && eventDetailCurrentData.pending_final_invoice);
        var paymentBlockedStatus = status === 'faltou' || status === 'cancelado' || status === 'anulado';
        var canMarkPaid = !(eventDetailCurrentData && eventDetailCurrentData.can_mark_paid === false);
        var payDayBlockedMsg = 'Só disponível no dia da marcação';
        var isFaturar = (status === 'completo' && amountDueForPay > 0.00001);
        var showPagoBadge = eventType === 'marcacao'
            && servicesCount > 0
            && amountDueForPay <= 0.00001
            && !paymentBlockedStatus;
        var showPayBtn = eventType === 'marcacao'
            && servicesCount > 0
            && amountDueForPay > 0.00001
            && !paymentBlockedStatus;
        var finalPayEnabled = showPayBtn && (canMarkPaid || isFaturar);
        var sameDayRows = (eventDetailSameDayPayable && Array.isArray(eventDetailSameDayPayable.rows)) ? eventDetailSameDayPayable.rows : [];
        var sameDayOthers = sameDayRows.filter(function(r) { return String(r.id) !== String($id('eventDetailEditId').value || ''); });
        var cashRegisterOpen = agendaCashRegisterOpenFromData(eventDetailCurrentData);
        var hasSameDayOptions = showPayBtn && sameDayOthers.length > 0 && !isFaturar;
        var pagoBadge = $id('eventDetailPagoBadge');
        var canShowReserva = false;
            var eventId = ($id('eventDetailEditId') && $id('eventDetailEditId').value) || '';
            var hasClient = !!(eventDetailSelectedClient && eventDetailSelectedClient.id)
                || !!(eventDetailCurrentData && eventDetailCurrentData.client_id);
            var reservaBlockedStatus = status === 'faltou' || status === 'cancelado' || status === 'anulado';
            var subtotal = eventDetailCheckoutSubtotal();
            var depositPct = eventDetailDepositPercent();
            var depositExpected = eventDetailExpectedDepositEur(subtotal);
            var bookingPaid = Math.max(0, parseFloat(eventDetailBookingPaidAmount) || 0);
            var hasReservaSale = eventDetailHasReservaSale();
        var depositPolicy = (eventDetailCurrentData && eventDetailCurrentData.deposit_policy)
            ? eventDetailCurrentData.deposit_policy
            : (C.bookingDepositPolicy || null);
        var agendaDepositOn = !!(eventDetailCurrentData && eventDetailCurrentData.deposit_enabled === true)
            || !!(depositPolicy && (depositPolicy.agenda_enabled === true
                || (depositPolicy.agenda_enabled == null && depositPolicy.enabled)));
            canShowReserva = eventType === 'marcacao'
                && servicesCount > 0
                && hasClient
                && !reservaBlockedStatus
            && !strictLock
            && agendaDepositOn;
            if (canShowReserva) {
                if (depositPct > 0) {
                    canShowReserva = !hasReservaSale && bookingPaid + 0.00001 < depositExpected;
                } else {
                    canShowReserva = !hasReservaSale && bookingPaid + 0.00001 < subtotal;
                }
            }
            var unsaved = !eventId;
        var payActionsLocked = (finalPayEnabled || canShowReserva) && !cashRegisterOpen && !isFaturar;
        var showPayMenu = paymentsUiEnabled && (canShowReserva || showPayBtn);
        if (payDropup) {
            payDropup.classList.toggle('d-none', !showPayMenu);
        }
        var payDropupToggle = $id('eventDetailPaymentDropupToggle');
        if (payDropupToggle) {
            payDropupToggle.disabled = !!payActionsLocked && !!showPayMenu;
            if (payActionsLocked && showPayMenu) {
                payDropupToggle.setAttribute('title', agendaCashRegisterClosedMessage());
            } else {
                payDropupToggle.removeAttribute('title');
            }
        }
        if (payMenuReservaLi) {
            payMenuReservaLi.classList.toggle('d-none', !paymentsUiEnabled || !canShowReserva);
        }
        if (reservaBtn) {
            reservaBtn.disabled = unsaved || hideSaveClose || (canShowReserva && !cashRegisterOpen);
            if (unsaved) {
                reservaBtn.setAttribute('title', 'Guarde a marcação antes do pré-pagamento');
            } else if (canShowReserva && !cashRegisterOpen) {
                reservaBtn.setAttribute('title', agendaCashRegisterClosedMessage());
            } else {
                reservaBtn.removeAttribute('title');
            }
        }
        var reservaDueAmount = depositPct > 0
            ? Math.max(0, depositExpected - bookingPaid)
            : Math.max(0, subtotal - bookingPaid);
        if (reservaMenuAmount) {
            reservaMenuAmount.textContent = eventDetailMoney(reservaDueAmount);
        }
        if (payMenuSimpleLi) {
            payMenuSimpleLi.classList.toggle('d-none', !paymentsUiEnabled || !showPayBtn || hasSameDayOptions);
        }
        if (payMenuCurrentLi) {
            payMenuCurrentLi.classList.toggle('d-none', !paymentsUiEnabled || !hasSameDayOptions);
        }
        if (payMenuAllLi) {
            payMenuAllLi.classList.toggle('d-none', !paymentsUiEnabled || !hasSameDayOptions);
        }
        if (payMenuDividerLi) {
            payMenuDividerLi.classList.toggle('d-none', !(canShowReserva && showPayBtn));
        }
        var payDayBlocked = showPayBtn && !canMarkPaid && !isFaturar;
        var payBtnDayHint = $id('eventDetailPaymentBtnDayHint');
        if (payBtn) {
            if (payBtnLabel) {
                payBtnLabel.textContent = isFaturar ? 'Faturar' : 'Pagamento final';
            }
            payBtn.dataset.paymentFlowLabel = isFaturar ? 'Faturar' : 'Pagamento final';
            payBtn.disabled = payDayBlocked || (finalPayEnabled && !cashRegisterOpen && !isFaturar);
            if (payDayBlocked) {
                payBtn.setAttribute('title', payDayBlockedMsg);
            } else if (finalPayEnabled && !cashRegisterOpen && !isFaturar) {
                payBtn.setAttribute('title', agendaCashRegisterClosedMessage());
            } else {
                payBtn.removeAttribute('title');
            }
        }
        if (payBtnDayHint) {
            payBtnDayHint.classList.toggle('d-none', !payDayBlocked);
        }
        if (payBtnAmount) {
            payBtnAmount.textContent = eventDetailMoney(amountDueForPay);
        }
        var payCurrentBtn = $id('eventDetailPayCurrentBtn');
        var payAllBtn = $id('eventDetailPayAllBtn');
        var payCurrentDayHint = $id('eventDetailPayCurrentDayHint');
        var payAllDayHint = $id('eventDetailPayAllDayHint');
        if (payCurrentBtn) {
            payCurrentBtn.disabled = payDayBlocked || (hasSameDayOptions && finalPayEnabled && !cashRegisterOpen && !isFaturar);
            if (payDayBlocked) {
                payCurrentBtn.setAttribute('title', payDayBlockedMsg);
            } else {
                payCurrentBtn.removeAttribute('title');
            }
        }
        if (payAllBtn) {
            payAllBtn.disabled = payDayBlocked || (hasSameDayOptions && finalPayEnabled && !cashRegisterOpen && !isFaturar);
            if (payDayBlocked) {
                payAllBtn.setAttribute('title', payDayBlockedMsg);
            } else {
                payAllBtn.removeAttribute('title');
            }
        }
        if (payCurrentDayHint) {
            payCurrentDayHint.classList.toggle('d-none', !payDayBlocked || !hasSameDayOptions);
        }
        if (payAllDayHint) {
            payAllDayHint.classList.toggle('d-none', !payDayBlocked || !hasSameDayOptions);
        }
        if (payCurrentAmount) {
            payCurrentAmount.textContent = eventDetailMoney(amountDueForPay);
        }
        if (payAllAmount) {
            payAllAmount.textContent = '...';
        }
        // Paga a 100% só com pré-pagamento (ex.: booking) e ainda não fechada: o botão continua «Pagamento»,
        // com a opção «Concluir» (passa a «Pago» sem nova fatura). O selo «Pago» só depois de concluída.
        var showConcluir = paymentsUiEnabled && showPagoBadge && status !== 'completo'
            && !!eventDetailCurrentData && !!eventDetailCurrentData.id;
        if (pagoBadge) {
            pagoBadge.classList.toggle('d-none', !paymentsUiEnabled || !showPagoBadge || showConcluir);
        }
        var concluirLi = $id('eventDetailPayMenuConcluirLi');
        var concluirBtn = $id('eventDetailConcluirBtn');
        if (concluirLi) {
            concluirLi.classList.toggle('d-none', !showConcluir);
        }
        if (showConcluir && payDropup) {
            payDropup.classList.remove('d-none');
        }
        if (concluirBtn) {
            concluirBtn.disabled = showConcluir && !canMarkPaid;
            var concluirHint = $id('eventDetailConcluirHint');
            if (concluirHint) {
                concluirHint.textContent = (eventDetailCurrentData && eventDetailCurrentData.marcacao_source === 'online')
                    ? 'Pré-pagamento feito a 100% no Booking'
                    : 'Pré-pagamento feito a 100%';
            }
            var concluirDayHint = $id('eventDetailConcluirDayHint');
            if (concluirDayHint) {
                concluirDayHint.classList.toggle('d-none', !(showConcluir && !canMarkPaid));
            }
        }
        var openCashBtn = $id('eventDetailOpenCashRegisterBtn');
        if (openCashBtn) {
            var showOpenCashShortcut = eventType === 'marcacao'
                && servicesCount > 0
                && !cashRegisterOpen
                && !hideSaveClose
                && !paymentBlockedStatus
                && (finalPayEnabled || canShowReserva);
            openCashBtn.classList.toggle('d-none', !paymentsUiEnabled || !showOpenCashShortcut);
        }
        if (hasSameDayOptions && paymentsUiEnabled) {
            refreshPayAllAmountFromCheckoutPreview();
        }
        syncEventDetailFaturaButtons();
        if (saveBtn) {
            saveBtn.disabled = hideSaveClose;
            saveBtn.classList.toggle('d-none', hideSaveClose);
        }
        if (closeWithoutSaveBtn) closeWithoutSaveBtn.classList.toggle('d-none', hideSaveClose);
        var statusWrap = $id('eventDetailStatusDropdownBtn');
        var observacoes = $id('eventDetailOcObs');
        var addMoreBtn = $id('eventDetailOcAddMoreServicesBtn');
        var addMoreWrap = $id('eventDetailOcAddMoreServicesWrap');
        var ocMember = $id('eventDetailOcMember');
        var ocDate = $id('eventDetailOcDate');
        var ocTime = $id('eventDetailOcTime');
        var ocServiceWrap = $id('eventDetailOcServiceSelectWrap');
        var ocClientEdit = $id('eventDetailOcClientEditBtn');
        var ocClientCancelEdit = $id('eventDetailOcClientCancelEditBtn');
        var ocClientNifEdit = $id('eventDetailOcClientNifEditBtn');
        var ocClientNifInput = $id('eventDetailOcClientNifInput');
        var ocClientNifSave = $id('eventDetailOcClientNifSaveBtn');
        var ocClientNifCancel = $id('eventDetailOcClientNifCancelBtn');
        var ocClientEmailInput = $id('eventDetailOcClientEmailInput');
        var ocClientEmailSave = $id('eventDetailOcClientEmailSaveBtn');
        var ocClientPhoneInput = $id('eventDetailOcClientPhoneInput');
        var ocClientBirthInput = $id('eventDetailOcClientBirthDateInput');
        var ocClientBirthSave = $id('eventDetailOcClientBirthDateSaveBtn');
        var ocClientProfile = $id('eventDetailOcClientProfileLink');
        var ocNotSel = $id('eventDetailOcClientNotSelectedWrap');
        var lockMarcacaoClient = eventDetailMarcacaoClientLocked();
        // Mesmo quando a marcação está “read-only” (paga / não editável),
        // permitir editar os dados do cliente (contatos) — só bloqueia por privacidade/permissions.
        var lockClientFields = !canEditClientContacts;
        if (statusWrap && !statusWrap.dataset.statusLocked) {
            statusWrap.disabled = !!lockServicesExceptNif;
        }
        if (observacoes) observacoes.disabled = lockServicesExceptNif;
        if (addMoreBtn) { addMoreBtn.disabled = lockServicesExceptNif; addMoreBtn.style.display = lockServicesExceptNif ? 'none' : ''; }
        if (addMoreWrap) addMoreWrap.style.display = lockServicesExceptNif ? 'none' : '';
        if (ocMember) ocMember.disabled = lockServicesExceptNif || !canReassignMarcacao;
        if (ocDate) ocDate.disabled = lockServicesExceptNif;
        if (ocTime) ocTime.disabled = lockServicesExceptNif;
        if (eventDetailOcChoicesInstances.member && typeof eventDetailOcChoicesInstances.member.disable === 'function') {
            if (lockServicesExceptNif || !canReassignMarcacao) {
                eventDetailOcChoicesInstances.member.disable();
            } else if (typeof eventDetailOcChoicesInstances.member.enable === 'function') {
                eventDetailOcChoicesInstances.member.enable();
            }
        }
        if (eventDetailOcChoicesInstances.time && typeof eventDetailOcChoicesInstances.time.disable === 'function') {
            if (lockServicesExceptNif) {
                eventDetailOcChoicesInstances.time.disable();
            } else if (typeof eventDetailOcChoicesInstances.time.enable === 'function') {
                eventDetailOcChoicesInstances.time.enable();
            }
        }
        if (eventDetailOcChoicesInstances.service && typeof eventDetailOcChoicesInstances.service.disable === 'function') {
            if (lockServicesExceptNif) {
                eventDetailOcChoicesInstances.service.disable();
            } else if (typeof eventDetailOcChoicesInstances.service.enable === 'function') {
                eventDetailOcChoicesInstances.service.enable();
            }
        }
        if (ocMember && ocMember.nextElementSibling && ocMember.nextElementSibling.classList && ocMember.nextElementSibling.classList.contains('choices')) {
            ocMember.nextElementSibling.style.pointerEvents = (lockServicesExceptNif || !canReassignMarcacao) ? 'none' : '';
            ocMember.nextElementSibling.style.opacity = (lockServicesExceptNif || !canReassignMarcacao) ? '0.7' : '';
        }
        if (ocTime && ocTime.nextElementSibling && ocTime.nextElementSibling.classList && ocTime.nextElementSibling.classList.contains('choices')) {
            ocTime.nextElementSibling.style.pointerEvents = lockServicesExceptNif ? 'none' : '';
            ocTime.nextElementSibling.style.opacity = lockServicesExceptNif ? '0.7' : '';
        }
        if (eventDetailOcDateFlatpickr) {
            try {
                eventDetailOcDateFlatpickr.set('clickOpens', !lockServicesExceptNif);
            } catch (e) { /* ignore */ }
            if (eventDetailOcDateFlatpickr.altInput) {
                eventDetailOcDateFlatpickr.altInput.readOnly = !!lockServicesExceptNif;
                eventDetailOcDateFlatpickr.altInput.style.pointerEvents = lockServicesExceptNif ? 'none' : '';
                eventDetailOcDateFlatpickr.altInput.style.opacity = lockServicesExceptNif ? '0.7' : '';
                if (!lockServicesExceptNif) {
                    eventDetailOcDateFlatpickr.altInput.removeAttribute('readonly');
                }
            }
        }
        if (ocServiceWrap) ocServiceWrap.style.pointerEvents = lockServicesExceptNif ? 'none' : '';
        if (ocClientEdit) {
            ocClientEdit.classList.toggle('d-none', lockMarcacaoClient);
            ocClientEdit.style.pointerEvents = (lockServicesExceptNif || lockMarcacaoClient) ? 'none' : '';
        }
        if (ocClientCancelEdit) {
            // O X só aparece em modo «alterar cliente»; aqui apenas esconde se a marcação bloquear troca.
            if (lockMarcacaoClient) {
                ocClientCancelEdit.classList.add('d-none');
            }
            ocClientCancelEdit.style.pointerEvents = (lockServicesExceptNif || lockMarcacaoClient) ? 'none' : '';
        }
        if (ocClientNifEdit) ocClientNifEdit.style.pointerEvents = lockClientFields ? 'none' : '';
        if (ocClientNifInput) ocClientNifInput.disabled = lockClientFields;
        if (ocClientNifSave) ocClientNifSave.disabled = lockClientFields;
        if (ocClientNifCancel) ocClientNifCancel.disabled = lockClientFields;
        if (ocClientPhoneInput) ocClientPhoneInput.disabled = lockClientFields;
        if (ocClientEmailInput) ocClientEmailInput.disabled = lockClientFields;
        var ocClientNameInput = $id('eventDetailOcClientNameInput');
        if (ocClientNameInput) ocClientNameInput.disabled = lockClientFields || !agendaOcProfileFieldEditable('name');
        if (ocClientEmailSave) ocClientEmailSave.disabled = lockClientFields;
        if (ocClientBirthInput) ocClientBirthInput.disabled = lockClientFields;
        if (ocClientBirthSave) ocClientBirthSave.disabled = lockClientFields;
        var ocClientOrigemInput = $id('eventDetailOcClientOrigemInput');
        var ocClientProfissaoInput = $id('eventDetailOcClientProfissaoInput');
        if (ocClientOrigemInput) ocClientOrigemInput.disabled = lockClientFields;
        if (ocClientProfissaoInput) ocClientProfissaoInput.disabled = lockClientFields;
        var eventDetailAllergiesInput = $id('eventDetailOcClientAllergiesInput');
        if (eventDetailAllergiesInput) eventDetailAllergiesInput.disabled = lockClientFields;
        [
            'eventDetailOcClientPhoneAddBtn',
            'eventDetailOcClientEmailAddBtn',
            'eventDetailOcClientBirthDateAddBtn',
            'eventDetailOcClientNifAddBtn',
            'eventDetailOcClientOrigemAddBtn',
            'eventDetailOcClientProfissaoAddBtn',
            'eventDetailOcClientAllergiesAddBtn'
        ].forEach(function(id) {
            var btn = $id(id);
            if (!btn) return;
            btn.disabled = lockClientFields;
            btn.style.pointerEvents = lockClientFields ? 'none' : '';
        });
        AGENDA_OC_PROFILE_FIELD_KEYS.forEach(function(fieldKey) {
            var textEl = $id('eventDetailOcClientSelected' + agendaOcProfileFieldSuffix(fieldKey));
            if (!textEl) return;
            var fieldLocked = lockClientFields || !agendaOcProfileFieldEditable(fieldKey);
            textEl.style.pointerEvents = fieldLocked ? 'none' : '';
            textEl.classList.toggle('agenda-oc-client-panel__value-text--readonly', fieldLocked);
        });
        if (lockClientFields && eventDetailOcClientProfileEditing) {
            eventDetailOcSetClientProfileEditMode(false);
        }
        if (ocClientProfile) ocClientProfile.style.pointerEvents = '';
        if (ocNotSel) ocNotSel.style.pointerEvents = (lockServicesExceptNif || lockMarcacaoClient) ? 'none' : '';
        if (ocNotSel) ocNotSel.style.pointerEvents = (lockServicesExceptNif || lockMarcacaoClient) ? 'none' : '';
        var selectedList = $id('eventDetailOcSelectedServicesList');
        if (selectedList) selectedList.style.pointerEvents = lockServicesExceptNif ? 'none' : '';
        var editModal = $id('eventDetailEditModal');
        if (editModal) editModal.classList.toggle('event-detail-readonly', lockServicesExceptNif);
    }

    function renderSameDayPayableBanner(summary) {
        eventDetailSameDayPayable = summary || null;
        setEventDetailPaymentAndReadOnly(
            eventDetailExistingSale,
            (eventDetailCurrentData && eventDetailCurrentData.event_type) || 'marcacao',
            (eventDetailSelectedServices && eventDetailSelectedServices.length) || 0
        );
    }

    function fetchSameDayPayableSummary(eventId) {
        if (!eventId || !C.agendaSameDayPayableUrl) {
            renderSameDayPayableBanner(null);
            return;
        }
        fetch(sameDayPayableUrl(eventId), { headers: { 'Accept': 'application/json' } })
            .then(function(r) { return r.json(); })
            .then(function(res) { renderSameDayPayableBanner(res); })
            .catch(function() { renderSameDayPayableBanner(null); });
    }

    function refreshPayAllAmountFromCheckoutPreview() {
        var payAllAmount = $id('eventDetailPayAllAmount');
        var eventId = $id('eventDetailEditId') && $id('eventDetailEditId').value;
        var rows = (eventDetailSameDayPayable && Array.isArray(eventDetailSameDayPayable.rows)) ? eventDetailSameDayPayable.rows : [];
        if (!payAllAmount || !eventId || rows.length <= 1) return;
        var ids = rows.map(function(row) { return parseInt(row.id, 10); }).filter(function(id) { return !isNaN(id) && id > 0; });
        if (ids.length <= 1) return;
        var idsQuery = ids.join(',');
        fetch((C.urlEvents || '') + '/' + encodeURIComponent(String(eventId)) + '/checkout?event_ids=' + encodeURIComponent(idsQuery), {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res || {} }; }); })
            .then(function(pack) {
                if (!pack.ok) return;
                var due = parseFloat(pack.res.amount_due);
                if (Number.isFinite(due)) {
                    payAllAmount.textContent = eventDetailMoney(Math.max(0, due));
                    return;
                }
                var rows = (eventDetailSameDayPayable && Array.isArray(eventDetailSameDayPayable.rows)) ? eventDetailSameDayPayable.rows : [];
                var totalAllDue = rows.reduce(function(acc, row) {
                    return acc + Math.max(0, parseFloat(row.amount_due) || 0);
                }, 0);
                payAllAmount.textContent = eventDetailMoney(totalAllDue);
            })
            .catch(function() {
                var rows = (eventDetailSameDayPayable && Array.isArray(eventDetailSameDayPayable.rows)) ? eventDetailSameDayPayable.rows : [];
                var totalAllDue = rows.reduce(function(acc, row) {
                    return acc + Math.max(0, parseFloat(row.amount_due) || 0);
                }, 0);
                payAllAmount.textContent = eventDetailMoney(totalAllDue);
            });
    }

    function agendaOcCaptureSubmitDefaultHtml() {
        var btn = $id('agendaOcSubmit');
        if (btn && !agendaOcSubmitDefaultHtml) {
            agendaOcSubmitDefaultHtml = btn.innerHTML;
        }
    }

    function agendaOcReleaseSubmitButton() {
        var btn = $id('agendaOcSubmit');
        if (!btn) return;
        agendaOcCaptureSubmitDefaultHtml();
        btn.innerHTML = agendaOcSubmitDefaultHtml || 'Criar marcação';
        updateAgendaOcPastStartGuard();
    }

    function openMarcacaoDetailOffcanvas(eventId, options) {
        options = options || {};
        if (!eventId) {
            if (typeof options.onDetailOffcanvasFailed === 'function') {
                options.onDetailOffcanvasFailed();
            }
            return;
        }
        if (eventDetailIsStillHydrating()) {
            eventDetailCancelPendingEventLoads();
        }
        eventDetailModalLoading = true;
        fetch((C.urlEvents || '') + '/' + encodeURIComponent(String(eventId)), {
            headers: { 'Accept': 'application/json' }
        })
            .then(function(r) {
                if (!r.ok) throw new Error('Evento não encontrado');
                return r.json();
            })
            .then(function(data) {
                if (options.hideCreateOffcanvas) {
                    bootstrap.Offcanvas.getInstance($id('agendaMarcacaoTestOffcanvas'))?.hide();
                }
                if (data.event_type === 'tempo_pessoal') {
                    populateTempoPessoalModal(data);
                    bootstrap.Modal.getOrCreateInstance($id('tempoPessoalModal')).show();
                    if (typeof options.onDetailOffcanvasShown === 'function') {
                        options.onDetailOffcanvasShown();
                    }
                } else {
                    populateEventDetailEditModal(data);
                    var detailEl = $id('eventDetailEditModal');
                    var detailOc = bootstrap.Offcanvas.getOrCreateInstance(detailEl);
                    if (typeof options.onDetailOffcanvasShown === 'function' && detailEl) {
                        detailEl.addEventListener('shown.bs.offcanvas', function onDetailShown() {
                            detailEl.removeEventListener('shown.bs.offcanvas', onDetailShown);
                            options.onDetailOffcanvasShown();
                        });
                    }
                    detailOc.show();
                }
                if (data.event_type === 'tempo_pessoal') {
                    eventDetailModalLoading = false;
                }
            })
            .catch(function() {
                eventDetailModalLoading = false;
                eventDetailOcHydrating = false;
                if (typeof options.onDetailOffcanvasFailed === 'function') {
                    options.onDetailOffcanvasFailed();
                }
                showToast('Erro ao carregar a marcação.', 'error');
            });
    }

    function populateEventDetailEditModal(data) {
        eventDetailOcTeardownUi();
        toggleOutOfHoursWarning('eventDetailHorarioAviso', false, 'eventDetailHorarioAvisoWrap');
        var hydrateGen = eventDetailBeginOcHydrate();
        eventDetailCurrentData = data;
        if (data && typeof data.cash_register_open === 'boolean') {
            cashRegisterOpenGlobal = data.cash_register_open;
        }
        eventDetailSameDayPayable = data.same_day_payable || null;
        eventDetailExistingSale = data.existing_sale || null;
        eventDetailBookingPaidAmount = Math.max(0, parseFloat(data.booking_paid_amount) || 0);
        eventDetailOriginalStartAt = data.start_at || null;
        eventDetailOriginalEndAt = data.end_at || null;
        eventDetailOriginalDescription = data.description || '';
        eventDetailOriginalTechnicalFormula = data.technical_formula || '';
        eventDetailOriginalTechnicalProducts = data.technical_products || '';
        eventDetailOriginalTechnicalNotes = data.technical_notes || '';
        eventDetailOriginalUserId = String(data.user_id || '');
        eventDetailOriginalClientId = data.client_id || null;
        eventDetailOriginalStatus = data.status || 'agendado';
        eventDetailAutoSaveClosing = false;
        eventDetailAutoSaveInProgress = false;
        eventDetailDiscardClosing = false;
        eventDetailTrustServicesSumForDuration = false;
        eventDetailServicesMutated = false;
        eventDetailSelectedServices = [];
        var id = data.id;
        $id('eventDetailEditId').value = id;
        eventDetailSyncActivityLogLinkVisibility(data);
        renderSameDayPayableBanner(eventDetailSameDayPayable);
        fetchSameDayPayableSummary(id);
        $id('eventDetailEditUserId').value = data.user_id || '';
        $id('eventDetailEditStart').value = data.start_at || '';
        $id('eventDetailEditEnd').value = data.end_at || '';
        if (data.start_at && data.end_at) {
            var dsNorm = new Date(data.start_at);
            var deNorm = new Date(data.end_at);
            if (!isNaN(dsNorm.getTime()) && !isNaN(deNorm.getTime())) {
                $id('eventDetailEditStart').value = agendaFormatLocalDateTimeForInput(dsNorm);
                $id('eventDetailEditEnd').value = agendaFormatLocalDateTimeForInput(deNorm);
            }
        }
        if (id) {
            agendaSetEventDeepLink(id);
            eventDetailOcPersistDraftSnapshot();
        }
        var statusVal = data.status || 'agendado';
        eventDetailSyncStatusSelect(statusVal);
        eventDetailSyncArrivedAt((data.event_type || '') === 'marcacao' ? data.arrived_at : null);
        eventDetailSyncTerminalInfo(data.terminal_info || null);

        var sourceBadge = $id('eventDetailMarcacaoSourceBadge');
        if (sourceBadge) {
            if ((data.event_type || '') === 'marcacao' && data.marcacao_source === 'online') {
                sourceBadge.innerHTML = '<span class="agenda-online-at-mark" aria-hidden="true">@</span> Booking';
                sourceBadge.classList.remove('d-none');
            } else {
                sourceBadge.textContent = '';
                sourceBadge.classList.add('d-none');
            }
        }

        var obsEl = $id('eventDetailOcObs');
        if (obsEl) obsEl.value = data.description || '';
        var techFormulaEl = $id('eventDetailOcTechnicalFormula');
        if (techFormulaEl) techFormulaEl.value = data.technical_formula || '';
        var techProductsEl = $id('eventDetailOcTechnicalProducts');
        if (techProductsEl) techProductsEl.value = data.technical_products || '';
        var techNotesEl = $id('eventDetailOcTechnicalNotes');
        if (techNotesEl) techNotesEl.value = data.technical_notes || '';
        agendaClinicalResetState('eventDetailOc');
        if (data.clinical_field_schema) {
            agendaClinicalApplySchema(
                'eventDetailOc',
                data.clinical_field_schema,
                data.clinical_sheet || null,
                data.client_clinical_preferences || null
            );
        } else {
            agendaClinicalFetchAndApply(
                'eventDetailOc',
                (data.event_services || []).map(function(s) { return s.id || s.service_id; }),
                data.client_id,
                data.clinical_sheet || null
            );
        }

        var hasVisitLead = !!(data.visit || data.lead);
        var isVisitMode = hasVisitLead || data.event_type !== 'marcacao';
        var marcacaoSection = $id('eventDetailOcMarcacaoSection');
        var visitBlock = $id('eventDetailVisitLeadBlock');
        var bookingFields = $id('eventDetailOcBookingFields');
        if (visitBlock) {
            visitBlock.classList.add('d-none');
            visitBlock.innerHTML = '';
        }
        if (marcacaoSection) {
            marcacaoSection.classList.remove('d-none');
            marcacaoSection.classList.toggle('agenda-oc-shell__grid--visit', isVisitMode);
        }
        if (bookingFields) {
            bookingFields.classList.toggle('d-none', isVisitMode);
        }
        if (hasVisitLead && visitBlock) {
            visitBlock.classList.remove('d-none');
            if (data.visit) {
                visitBlock.innerHTML = '<h6 class="nova-marcacao-section-title">Cliente (Visita)</h6><div class="nova-marcacao-person"><div><strong>' + (data.visit.client_name || '…') + '</strong></div></div>' +
                    '<div class="mt-2"><a href="' + (data.visit.opportunity_id ? (C.urlOpportunities || '') + '/' + data.visit.opportunity_id : '#') + '" class="btn btn-sm btn-outline-primary"><i class="ph ph-briefcase me-1"></i>Ficha da Oportunidade</a></div>';
            } else if (data.lead) {
                visitBlock.innerHTML = '<h6 class="nova-marcacao-section-title">Lead</h6><div class="nova-marcacao-person"><div><strong>' + (data.lead.name || '…') + '</strong><span class="d-block small text-muted">' + [data.lead.email, data.lead.formatted_phone || data.lead.phone].filter(Boolean).join(' · ') + '</span></div></div>' +
                    '<div class="mt-2"><a href="' + (C.urlLeads || '') + '/' + data.lead.id + '" class="btn btn-sm btn-outline-primary"><i class="ph ph-file-text me-1"></i>Ficha da Lead</a></div>';
            }
        }

        if (isVisitMode) {
            var svcCountEarly = (data.event_services && data.event_services.length) || 0;
            setEventDetailPaymentAndReadOnly(eventDetailExistingSale, data.event_type || 'marcacao', svcCountEarly);
            updateEventDetailOutOfHoursWarning();
            eventDetailSyncActivityLogLinkVisibility(data);
            eventDetailFinishOcHydrate(hydrateGen);
            return;
        }

        eventDetailOcBindFormOnce();
        eventDetailOcPopulateMemberSelect(data.user_id || '');
        eventDetailOcSyncPickersFromHidden();

        if (data.client_id && data.client_name) {
            var cObj = {
                id: data.client_id,
                name: data.client_name,
                email: data.client_email || '',
                email_for_edit: data.client_email_for_edit || '',
                phone: data.client_phone || '',
                phone_for_payment: data.client_phone_for_payment || '',
                nif: data.client_nif || '',
                nif_for_payment: data.client_nif_for_payment || '',
                formatted_phone: data.client_formatted_phone || '',
                avatar_url: data.client_avatar_url || '',
                birth_date: data.client_birth_date || '',
                origem: data.client_origem || '',
                profissao: data.client_profissao || '',
                nationality: data.client_nationality || '',
                preferred_schedule: data.client_preferred_schedule || '',
                allergies: data.client_allergies || '',
                contraindications: data.client_contraindications || '',
                service_preferences: data.client_service_preferences || '',
                client_since: data.client_since || '',
                client_since_date: data.client_since_date || '',
                client_last_update: data.client_last_update || '',
                tags: data.client_tags || []
            };
            eventDetailOcInitClientChoicesSelect();
            eventDetailOcApplyClientFromApi(cObj);
            var cLabel = agendaOcClientSearchChoiceLabel(cObj);
            if (eventDetailOcChoicesInstances.client) {
                eventDetailOcChoicesInstances.client.setChoices([{ value: String(cObj.id), label: cLabel }], 'value', 'label', true);
                try { eventDetailOcChoicesInstances.client.setChoiceByValue(String(cObj.id)); } catch (e) { /* ignore */ }
            }
            eventDetailOcUpdateBirthdayBanner();
        } else {
            eventDetailOcEnterClientSearchMode();
        }

        (data.event_services || []).forEach(function(s) {
            var dur = s.duration || 60;
            var pr = parseFloat(s.price) || 0;
            var origPr = s.original_price != null ? parseFloat(s.original_price) : pr;
            var extras = (s.extras || []).map(function(e) {
                var exPrice = parseFloat(e.price) || 0;
                return {
                    id: e.extra_id,
                    name: e.name,
                    duration: e.duration || 0,
                    price: exPrice,
                    original_price: exPrice,
                    formatted_duration: e.formatted_duration || (e.duration || 0) + ' min',
                    formatted_price: e.formatted_price || (exPrice.toFixed(2).replace('.', ',') + ' €')
                };
            });
            eventDetailSelectedServices.push({
                service_id: s.id,
                service_option_id: s.service_option_id != null && s.service_option_id !== '' ? String(s.service_option_id) : '',
                name: s.name,
                duration: dur,
                price: pr,
                original_price: origPr,
                formatted_duration: (s.formatted_duration || dur + ' min'),
                formatted_price: s.formatted_price || (pr.toFixed(2).replace('.', ',') + ' €'),
                color: s.color || '#6c757d',
                category_id: s.category_id != null ? s.category_id : null,
                category_name: s.category_name || '',
                fees: (s.fees || []).map(function(f) {
                    return {
                        fee_id: f.fee_id != null ? f.fee_id : f.id,
                        name: f.name,
                        price: parseFloat(f.price) || 0,
                        formatted_price: f.formatted_price || ''
                    };
                }),
                available_extras: [],
                extras: extras
            });
        });
        eventDetailOcShowServicePicker = eventDetailSelectedServices.length === 0;
        eventDetailOcRenderSelectedServices();
        EventDetail.updateTotal();

        var mid = String(data.user_id || '');
        eventDetailOcReloadServicesForMember(mid, function() {
            if (!eventDetailFinishOcHydrate(hydrateGen)) {
                return;
            }
            eventDetailOcRenderSelectedServices();
            EventDetail.updateTotal();
            EventDetail.updateEndTime();
            eventDetailOcSyncPickersFromHidden();
            setEventDetailPaymentAndReadOnly(eventDetailExistingSale, 'marcacao', eventDetailSelectedServices.length);
            updateEventDetailOutOfHoursWarning();
            eventDetailOcUpdateBirthdayBanner();
        }, { hydrateGen: hydrateGen, eventId: String(id) });
    }

    var eventDetailSelectedClient = null;
    var eventDetailServicesData = null;

    /* ——— Offcanvas editar: mesmo fluxo que nova marcação (Choices cliente/serviço, cartão com lápis) ——— */
    var eventDetailOcChoicesInstances = { client: null, service: null, member: null };
    var eventDetailOcServicesFlat = [];
    var eventDetailOcShowServicePicker = true;
    var eventDetailOcDateFlatpickr = null;
    var eventDetailOcClientSearchTimer = null;
    var eventDetailOcClientRemoteSearchBound = false;
    var eventDetailOcClientChangeBound = false;
    var eventDetailOcClientBeforeEdit = null;
    var eventDetailOcClientNifEditing = false;
    var eventDetailOcClientNifSaving = false;
    var eventDetailOcFormBound = false;

    function eventDetailOcDestroyChoices() {
        ['client', 'service', 'member'].forEach(function(key) {
            var inst = eventDetailOcChoicesInstances[key];
            if (inst) {
                try { inst.destroy(); } catch (e) { /* ignore */ }
                eventDetailOcChoicesInstances[key] = null;
            }
        });
    }
    function eventDetailOcTeardownUi() {
        eventDetailOcDestroyChoices();
        if (eventDetailOcDateFlatpickr) {
            try { eventDetailOcDateFlatpickr.destroy(); } catch (e) { /* ignore */ }
            eventDetailOcDateFlatpickr = null;
        }
    }
    /** Preenche select de técnicos com optgroups por loja (fallback: lista flat da loja atual). */
    function agendaFillMemberSelectOptions(selectEl, selectedId) {
        if (!selectEl) return;
        selectEl.innerHTML = '<option value="">Selecionar</option>';
        var groups = C.usersForConsultantByStore;
        if (Array.isArray(groups) && groups.length) {
            groups.forEach(function(g) {
                var users = g && g.users ? g.users : [];
                if (!users.length) return;
                var og = document.createElement('optgroup');
                og.label = (g.store_name && String(g.store_name).trim()) || ('Loja #' + (g.store_id || ''));
                users.forEach(function(u) {
                    var opt = document.createElement('option');
                    opt.value = String(u.id);
                    opt.textContent = u.name || ('#' + u.id);
                    og.appendChild(opt);
                });
                selectEl.appendChild(og);
            });
        } else {
        (C.usersForConsultant || []).forEach(function(u) {
            var opt = document.createElement('option');
            opt.value = String(u.id);
            opt.textContent = u.name || ('#' + u.id);
                selectEl.appendChild(opt);
        });
        }
        if (selectedId) {
            selectEl.value = String(selectedId);
        }
    }

    function agendaEventMovedToOtherStore(res) {
        if (!res) return false;
        if (res.store_transferred) return true;
        var sid = res.store_id != null ? String(res.store_id) : '';
        if (!sid && res.event && res.event.extendedProps && res.event.extendedProps.store_id != null) {
            sid = String(res.event.extendedProps.store_id);
        }
        var current = C.currentStoreId != null ? String(C.currentStoreId) : '';
        return !!sid && !!current && sid !== current;
    }

    function eventDetailOcPopulateMemberSelect(selectedId) {
        var memSel = $id('eventDetailOcMember');
        if (!memSel) return;
        if (eventDetailOcChoicesInstances.member) {
            try { eventDetailOcChoicesInstances.member.destroy(); } catch (e) { /* ignore */ }
            eventDetailOcChoicesInstances.member = null;
        }
        agendaFillMemberSelectOptions(memSel, selectedId);
        eventDetailOcChoicesInstances.member = new Choices(memSel, agendaOcCommonChoicesOpts());
        if (selectedId) {
            try { eventDetailOcChoicesInstances.member.setChoiceByValue(String(selectedId)); } catch (e) { /* ignore */ }
        }
    }
    function eventDetailOcClientChoicesOpts() {
        var o = agendaOcCommonChoicesOpts();
        o.searchChoices = false;
        o.searchFloor = 1;
        o.searchResultLimit = 50;
        o.placeholder = true;
        o.placeholderValue = 'Pesquisar cliente';
        o.searchPlaceholderValue = 'Pesquisar Nome, Telemóvel, Email...';
        o.noResultsText = 'Nenhum cliente encontrado.';
        return o;
    }
    function eventDetailOcOnClientSearchEvent(ev) {
        var inst = eventDetailOcChoicesInstances.client;
        if (!inst) return;
        var q = (ev.detail && ev.detail.value != null) ? String(ev.detail.value).trim() : '';
        clearTimeout(eventDetailOcClientSearchTimer);
        if (!q.length) return;
        eventDetailOcClientSearchTimer = setTimeout(function() {
            fetch(agendaClientsUrl + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                .then(function(r) { return r.json(); })
                .then(function(clients) {
                    if (!eventDetailOcChoicesInstances.client) return;
                    var items = (clients || []).map(function(c) {
                        return { value: String(c.id), label: agendaOcClientSearchChoiceLabel(c) };
                    });
                    eventDetailOcChoicesInstances.client.setChoices(items, 'value', 'label', true);
                })
                .catch(function() { /* ignore */ });
        }, 300);
    }
    function eventDetailOcClearNewClientForm() {
        var n = $id('eventDetailOcNewClientName');
        var e = $id('eventDetailOcNewClientEmail');
        var p = $id('eventDetailOcNewClientPhone');
        var nif = $id('eventDetailOcNewClientNif');
        var birth = $id('eventDetailOcNewClientBirthDate');
        var newMode = $id('eventDetailOcClientNewMode');
        if (n) n.value = '';
        if (e) e.value = '';
        if (p) p.value = '';
        if (nif) nif.value = '';
        if (birth) {
            if (typeof window.crmFlatpickrSetValue === 'function') {
                window.crmFlatpickrSetValue(birth, '');
            } else {
                birth.value = '';
            }
        }
        if (newMode) destroyAgendaCreateClientIntl(newMode);
    }
    function eventDetailOcInitNewClientPhoneIntl() {
        var phoneEl = $id('eventDetailOcNewClientPhone');
        var newMode = $id('eventDetailOcClientNewMode');
        if (!phoneEl || !newMode) return;
        initAgendaCreateClientIntl(phoneEl, newMode);
    }
    function eventDetailOcSetClientChoiceActive(which) {
        var existing = $id('eventDetailOcClientSearchMode');
        var neuCard = $id('eventDetailOcClientNewCard');
        if (existing) existing.classList.toggle('is-active', which === 'existing');
        if (neuCard) neuCard.classList.toggle('is-active', which === 'new');
    }
    function eventDetailOcShowClientSearchMode() {
        var neu = $id('eventDetailOcClientNewMode');
        var btn = $id('eventDetailOcShowNewClientBtn');
        var card = $id('eventDetailOcClientNewCard');
        var existing = $id('eventDetailOcClientSearchMode');
        var orSep = $id('eventDetailOcClientPickerOr');
        if (neu) neu.classList.add('d-none');
        if (card) card.classList.remove('is-expanded');
        if (btn) btn.setAttribute('aria-expanded', 'false');
        if (existing) existing.classList.remove('d-none');
        if (orSep) orSep.classList.remove('d-none');
        eventDetailOcSetClientChoiceActive('existing');
        eventDetailOcClearNewClientForm();
    }
    function eventDetailOcShowNewClientMode() {
        var neu = $id('eventDetailOcClientNewMode');
        var btn = $id('eventDetailOcShowNewClientBtn');
        var card = $id('eventDetailOcClientNewCard');
        var existing = $id('eventDetailOcClientSearchMode');
        var orSep = $id('eventDetailOcClientPickerOr');
        if (existing) existing.classList.add('d-none');
        if (orSep) orSep.classList.add('d-none');
        if (card) card.classList.add('is-expanded');
        if (btn) btn.setAttribute('aria-expanded', 'true');
        eventDetailOcSetClientChoiceActive('new');
        if (neu) {
            neu.classList.remove('d-none');
            if (typeof window.initCrmFlatpickr === 'function') {
                window.initCrmFlatpickr(neu);
            }
        }
        eventDetailOcInitNewClientPhoneIntl();
        setTimeout(function() {
            var n = $id('eventDetailOcNewClientName');
            try { if (n) n.focus(); } catch (e) { /* ignore */ }
        }, 0);
    }
    function eventDetailOcResetClientUi() {
        var notSel = $id('eventDetailOcClientNotSelectedWrap');
        var card = $id('eventDetailOcClientSelectedCard');
        if (notSel) notSel.classList.remove('d-none');
        if (card) card.classList.add('d-none');
        eventDetailOcSetNifInlineMode(false);
        eventDetailSelectedClient = null;
        agendaSetClientProfileLinks('eventDetailOc', '');
        eventDetailOcFillClientProfileFields(null);
        eventDetailOcSetClientProfileEditMode(false);
        eventDetailOcShowClientSearchMode();
        var clientBadges = $id('eventDetailOcClientBadges');
        if (clientBadges) clientBadges.classList.add('d-none');
        agendaOcApplyClientTechnicalSheet('eventDetailOc', null);
    }
    function eventDetailOcApplyClientFromApi(c, opts) {
        if (!c) return;
        opts = opts || {};
        /* Se o utilizador já abriu outro campo (ex.: clicou noutro Adicionar), reabrir depois do fill. */
        var resumeField = null;
        if (opts.preserveNewerInlineEdit && opts.savedField
            && eventDetailOcInlineField && eventDetailOcInlineField !== opts.savedField) {
            resumeField = eventDetailOcInlineField;
        }
        eventDetailSelectedClient = {
            id: String(c.id),
            name: c.name || '',
            phone: c.phone || '',
            phone_for_payment: (c.phone_for_payment != null && String(c.phone_for_payment).trim() !== '')
                ? String(c.phone_for_payment)
                : (String(c.phone || '').indexOf('*') === -1 ? String(c.phone || '') : ''),
            nif: c.nif || '',
            nif_for_payment: (c.nif_for_payment != null && String(c.nif_for_payment).trim() !== '')
                ? String(c.nif_for_payment)
                : (String(c.nif || '').indexOf('*') === -1 ? String(c.nif || '') : ''),
            formatted_phone: c.formatted_phone || '',
            email: c.email || '',
            email_for_edit: (c.email_for_edit != null && String(c.email_for_edit).trim() !== '')
                ? String(c.email_for_edit)
                : (String(c.email || '').indexOf('*') === -1 ? String(c.email || '') : ''),
            avatar_url: c.avatar_url || '',
            birth_date: c.birth_date || '',
            origem: c.origem || '',
            profissao: c.profissao || '',
            nationality: c.nationality || '',
            preferred_schedule: c.preferred_schedule || '',
            allergies: c.allergies || '',
            contraindications: c.contraindications || '',
            service_preferences: c.service_preferences || c.preferences_notes || '',
            deposit_standing: c.deposit_standing || null,
            client_since: c.client_since || '',
            client_since_date: c.client_since_date || '',
            client_last_update: c.client_last_update || '',
            tags: c.tags || []
        };
        var av = $id('eventDetailOcClientAvatar');
        var fb = $id('eventDetailOcClientAvatarFallback');
        $id('eventDetailOcClientSelectedName').textContent = c.name || '';
        eventDetailOcFillClientProfileFields(eventDetailSelectedClient);
        agendaOcSetAvatarFallback('eventDetailOc', c.name || '');
        if (resumeField) {
            eventDetailOcStartProfileInlineEdit(resumeField);
        } else {
            eventDetailOcSetClientProfileEditMode(false);
        }
        var pl = $id('eventDetailOcClientProfileLink');
        if (pl) {
            if (crmPrivacyLockedUi || !canViewClientProfile) {
                pl.removeAttribute('href');
            } else {
                pl.href = clientesBaseUrl + '/' + c.id;
            }
            var hideProfile = crmPrivacyLockedUi || !canViewClientProfile;
            pl.classList.toggle('d-none', hideProfile);
            var profileFooter = pl.closest('.agenda-oc-client-panel__profile-footer');
            if (profileFooter) profileFooter.classList.toggle('d-none', hideProfile);
        }
        agendaSetClientProfileLinks('eventDetailOc', c.id);
        applyAgendaClientPrivacyUi('eventDetailOc');
        if (c.avatar_url && av) {
            av.src = c.avatar_url;
            av.classList.remove('d-none');
            if (fb) fb.classList.add('d-none');
        } else if (av && fb) {
            av.classList.add('d-none');
            fb.classList.remove('d-none');
        }
        var notSel = $id('eventDetailOcClientNotSelectedWrap');
        var sc = $id('eventDetailOcClientSelectedCard');
        if (notSel) notSel.classList.add('d-none');
        if (sc) sc.classList.remove('d-none');
        var cedit = $id('eventDetailOcClientEditBtn');
        var ceditCancel = $id('eventDetailOcClientCancelEditBtn');
        if (cedit) cedit.classList.toggle('d-none', isPrestadorStaff || eventDetailMarcacaoClientLocked());
        if (ceditCancel) ceditCancel.classList.add('d-none');
        agendaOcSyncPrestadorClientActionButtons('eventDetailOc');
        eventDetailOcSetNifInlineMode(false);
        agendaRenderClientTags('eventDetailOcClientTagsMount', eventDetailSelectedClient);
        eventDetailOcClientBeforeEdit = null;
        // Não fechar «ver mais dados» ao guardar um campo (ApplyClientFromApi corre após cada save).
        eventDetailOcUpdateBirthdayBanner();
        if (eventDetailCurrentData) {
            setEventDetailPaymentAndReadOnly(
                eventDetailExistingSale,
                eventDetailCurrentData.event_type || 'marcacao',
                eventDetailSelectedServices.length
            );
        }
        agendaSyncClientDisplayOnCalendar(eventDetailSelectedClient);
    }
    function eventDetailOcInitClientChoicesSelect() {
        var clientSel = $id('eventDetailOcClient');
        if (!clientSel) return;
        if (eventDetailOcChoicesInstances.client) {
            try { eventDetailOcChoicesInstances.client.destroy(); } catch (e) { /* ignore */ }
            eventDetailOcChoicesInstances.client = null;
        }
        clientSel.innerHTML = '<option value="">Pesquisar cliente</option>';
        eventDetailOcChoicesInstances.client = new Choices(clientSel, eventDetailOcClientChoicesOpts());
    }
    function eventDetailOcEnterClientSearchMode() {
        if (isPrestadorStaff || eventDetailMarcacaoClientLocked()) {
            return;
        }
        eventDetailOcSetClientProfileEditMode(false);
        eventDetailOcClientBeforeEdit = eventDetailSelectedClient ? Object.assign({}, eventDetailSelectedClient) : null;
        eventDetailSelectedClient = null;
        agendaRenderClientTags('eventDetailOcClientTagsMount', null);
        var notSel = $id('eventDetailOcClientNotSelectedWrap');
        var card = $id('eventDetailOcClientSelectedCard');
        var cedit = $id('eventDetailOcClientEditBtn');
        var ceditCancel = $id('eventDetailOcClientCancelEditBtn');
        if (card) card.classList.add('d-none');
        if (notSel) notSel.classList.remove('d-none');
        if (cedit) cedit.classList.add('d-none');
        if (ceditCancel) ceditCancel.classList.remove('d-none');
        eventDetailOcShowClientSearchMode();
        eventDetailOcInitClientChoicesSelect();
        if (!eventDetailOcClientRemoteSearchBound) {
            eventDetailOcClientRemoteSearchBound = true;
            $id('eventDetailOcClient').addEventListener('search', eventDetailOcOnClientSearchEvent);
        }
        if (eventDetailCurrentData) {
            setEventDetailPaymentAndReadOnly(
                eventDetailExistingSale,
                eventDetailCurrentData.event_type || 'marcacao',
                eventDetailSelectedServices.length
            );
        }
    }
    function eventDetailOcCancelClientEdit() {
        var cedit = $id('eventDetailOcClientEditBtn');
        var ceditCancel = $id('eventDetailOcClientCancelEditBtn');
        if (cedit) cedit.classList.toggle('d-none', isPrestadorStaff);
        if (ceditCancel) ceditCancel.classList.add('d-none');
        if (eventDetailOcClientBeforeEdit) {
            eventDetailOcApplyClientFromApi(eventDetailOcClientBeforeEdit);
            return;
        }
        eventDetailOcResetClientUi();
    }
    function eventDetailOcSetNifInlineMode(enabled) {
        var card = $id('eventDetailOcClientSelectedCard');
        var isPanel = !!(card && card.classList.contains('agenda-oc-client-selected-card--panel'));
        if (isPanel) {
            eventDetailOcClientNifEditing = false;
            return;
        }
        var disp = $id('eventDetailOcClientNifDisplayWrap');
        var inputWrap = $id('eventDetailOcClientNifInputWrap');
        if (disp) disp.classList.toggle('d-none', !!enabled);
        if (inputWrap) inputWrap.classList.toggle('d-none', !enabled);
        eventDetailOcClientNifEditing = !!enabled;
    }
    function agendaFormatBirthDateWithAge(raw) {
        var bd = String(raw || '').trim();
        var m = bd.match(/^(\d{4})-(\d{2})-(\d{2})/);
        if (!m) return '—';
        var y = parseInt(m[1], 10);
        var mo = parseInt(m[2], 10);
        var d = parseInt(m[3], 10);
        var label = m[3] + '/' + m[2] + '/' + m[1];
        if (isNaN(y) || isNaN(mo) || isNaN(d)) return label;
        var today = new Date();
        var age = today.getFullYear() - y;
        var hadBirthday =
            today.getMonth() + 1 > mo
            || (today.getMonth() + 1 === mo && today.getDate() >= d);
        if (!hadBirthday) age -= 1;
        if (age < 0 || age > 130) return label;
        return label + ' (' + age + ' anos)';
    }
    function eventDetailOcFormatBirthDateDisplay(raw) {
        return agendaFormatBirthDateWithAge(raw);
    }
    function eventDetailOcFillClientProfileFields(c) {
        agendaOcExitAllProfileInlineEdits('eventDetailOc');
        var nameEl = $id('eventDetailOcClientSelectedName');
        if (nameEl) {
            var nameVal = String((c && c.name) || '').trim();
            nameEl.textContent = nameVal || '…';
            if (nameVal) nameEl.setAttribute('title', 'Clique para editar');
            else nameEl.setAttribute('title', 'Clique para editar');
        }
        var nameInput = $id('eventDetailOcClientNameInput');
        if (nameInput && !nameInput.disabled) {
            nameInput.value = String((c && c.name) || '');
        }
        var phoneLabel = String((c && (c.formatted_phone || c.phone)) || '').trim();
        agendaOcSetProfileValueDisplay(
            $id('eventDetailOcClientSelectedPhone'),
            $id('eventDetailOcClientPhoneAddBtn'),
            phoneLabel
        );
        var heroPhone = $id('eventDetailOcClientHeroPhone');
        if (heroPhone) {
            heroPhone.textContent = phoneLabel || '—';
        }
        var email = String((c && c.email) || '').trim();
        agendaOcSetProfileValueDisplay(
            $id('eventDetailOcClientSelectedEmail'),
            $id('eventDetailOcClientEmailAddBtn'),
            email
        );
        var birthDisplay = '';
        if (c && c.birth_date) {
            var formatted = eventDetailOcFormatBirthDateDisplay(c.birth_date);
            birthDisplay = formatted === '—' ? '' : formatted;
        }
        agendaOcSetProfileValueDisplay(
            $id('eventDetailOcClientSelectedBirthDate'),
            $id('eventDetailOcClientBirthDateAddBtn'),
            birthDisplay
        );
        var nif = String((c && c.nif) || '').trim();
        agendaOcSetProfileValueDisplay(
            $id('eventDetailOcClientSelectedNif'),
            $id('eventDetailOcClientNifAddBtn'),
            nif
        );
        agendaOcSetProfileValueDisplay(
            $id('eventDetailOcClientSelectedOrigem'),
            $id('eventDetailOcClientOrigemAddBtn'),
            (c && c.origem) || ''
        );
        agendaOcSetProfileValueDisplay(
            $id('eventDetailOcClientSelectedProfissao'),
            $id('eventDetailOcClientProfissaoAddBtn'),
            (c && c.profissao) || ''
        );
        agendaOcSetProfileValueDisplay(
            $id('eventDetailOcClientSelectedNationality'),
            $id('eventDetailOcClientNationalityAddBtn'),
            (c && c.nationality) || ''
        );
        agendaOcSetProfileValueDisplay(
            $id('eventDetailOcClientSelectedPreferredSchedule'),
            $id('eventDetailOcClientPreferredScheduleAddBtn'),
            agendaOcPreferredScheduleLabel('eventDetailOc', c && c.preferred_schedule)
        );
        agendaOcSetClientSinceDisplay('eventDetailOc', c);
        var lastUpdateEl = $id('eventDetailOcClientSelectedLastUpdate');
        if (lastUpdateEl) {
            var lastUpdateVal = String((c && c.client_last_update) || '').trim();
            lastUpdateEl.textContent = lastUpdateVal || '—';
            lastUpdateEl.removeAttribute('title');
            if (lastUpdateVal) lastUpdateEl.setAttribute('title', lastUpdateVal);
        }
        var nifInput = $id('eventDetailOcClientNifInput');
        if (nifInput && !nifInput.disabled) {
            nifInput.value = agendaNifEditValue(c);
        }
        var phoneInput = $id('eventDetailOcClientPhoneInput');
        if (phoneInput && !phoneInput.disabled) {
            phoneInput.value = String((c && c.phone) || '');
        }
        var emailInput = $id('eventDetailOcClientEmailInput');
        if (emailInput && !emailInput.disabled) {
            emailInput.value = email;
        }
        var birthInput = $id('eventDetailOcClientBirthDateInput');
        if (birthInput && !birthInput.disabled) {
            var bd = String((c && c.birth_date) || '').trim();
            var birthVal = /^\d{4}-\d{2}-\d{2}/.test(bd) ? bd.slice(0, 10) : '';
            if (typeof window.crmFlatpickrSetValue === 'function') {
                window.crmFlatpickrSetValue(birthInput, birthVal || '');
            } else {
                birthInput.value = birthVal;
            }
        }
        var origemInput = $id('eventDetailOcClientOrigemInput');
        if (origemInput && !origemInput.disabled) {
            origemInput.value = String((c && c.origem) || '');
        }
        var profissaoInput = $id('eventDetailOcClientProfissaoInput');
        if (profissaoInput && !profissaoInput.disabled) {
            profissaoInput.value = String((c && c.profissao) || '');
        }
        var nationalityInput = $id('eventDetailOcClientNationalityInput');
        if (nationalityInput && !nationalityInput.disabled) {
            nationalityInput.value = String((c && c.nationality) || '');
        }
        var preferredScheduleInput = $id('eventDetailOcClientPreferredScheduleInput');
        if (preferredScheduleInput && !preferredScheduleInput.disabled) {
            preferredScheduleInput.value = String((c && c.preferred_schedule) || '');
        }
        agendaOcApplyClientTechnicalSheet('eventDetailOc', c);
        applyAgendaClientPrivacyUi('eventDetailOc');
    }
    var eventDetailOcClientProfileEditing = false;
    var eventDetailOcClientProfileSaving = false;
    var eventDetailOcInlineField = null;
    function eventDetailOcSetClientProfileEditMode(enabled) {
        // Compat: sair de qualquer edição inline
        if (!enabled) {
            eventDetailOcClientProfileEditing = false;
            eventDetailOcInlineField = null;
            agendaOcExitAllProfileInlineEdits('eventDetailOc');
            eventDetailOcFillClientProfileFields(eventDetailSelectedClient);
        }
    }
    function eventDetailOcStartProfileInlineEdit(fieldKey) {
        if (!eventDetailSelectedClient || !eventDetailSelectedClient.id) {
            showToast('Selecione um cliente primeiro.', 'error');
            return;
        }
        if (!agendaOcProfileFieldEditable(fieldKey)) return;
        var suffix = agendaOcProfileFieldSuffix(fieldKey);
        if (!suffix) return;
        agendaOcExitAllProfileInlineEdits('eventDetailOc');
        eventDetailOcFillClientProfileFields(eventDetailSelectedClient);
        var row = agendaOcProfileFieldRow('eventDetailOc', fieldKey);
        var input = $id('eventDetailOcClient' + suffix + 'Input');
        if (!row || !input) return;
        row.classList.add('is-editing');
        input.classList.remove('d-none');
        eventDetailOcClientProfileEditing = true;
        eventDetailOcInlineField = fieldKey;
        if (fieldKey === 'birth_date' && typeof window.initCrmFlatpickr === 'function') {
            window.initCrmFlatpickr(row);
        }
        var c = eventDetailSelectedClient || {};
        if (fieldKey === 'name') {
            input.value = String(c.name || '');
        } else if (fieldKey === 'nif') {
            input.value = agendaNifEditValue(c);
        } else if (fieldKey === 'phone') {
            input.value = agendaPhoneEditValue(c);
        } else if (fieldKey === 'email') {
            input.value = agendaEmailEditValue(c);
        } else if (fieldKey === 'birth_date') {
            var bd = String(c.birth_date || '').trim();
            var birthVal = /^\d{4}-\d{2}-\d{2}/.test(bd) ? bd.slice(0, 10) : '';
            if (typeof window.crmFlatpickrSetValue === 'function') {
                window.crmFlatpickrSetValue(input, birthVal || '');
            } else {
                input.value = birthVal;
            }
        } else if (fieldKey === 'origem') {
            agendaOcEnsureOrigemOption(input, c.origem);
        } else if (fieldKey === 'profissao') {
            input.value = String(c.profissao || '');
        } else if (fieldKey === 'nationality') {
            input.value = String(c.nationality || '');
        } else if (fieldKey === 'preferred_schedule') {
            input.value = String(c.preferred_schedule || '');
        } else if (fieldKey === 'allergies') {
            input.value = String(c.allergies || '');
        }
        setTimeout(function() {
            agendaFocusInputCaretEnd(input);
        }, 0);
    }
    function eventDetailOcSaveClientProfileField(payload, successMsg, opts) {
        if (!eventDetailSelectedClient || !eventDetailSelectedClient.id) {
            return Promise.reject(new Error('Selecione um cliente primeiro.'));
        }
        opts = opts || {};
        return fetch(agendaClientsUrl + '/' + encodeURIComponent(eventDetailSelectedClient.id) + '/profile', {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(payload)
        })
            .then(function(r) {
                return r.json().then(function(data) {
                    if (!r.ok) {
                        var msg = (data && data.message) ? data.message : '';
                        if (!msg && data && data.errors) {
                            var first = Object.keys(data.errors).length ? data.errors[Object.keys(data.errors)[0]] : null;
                            msg = Array.isArray(first) ? first[0] : first;
                        }
                        throw new Error(msg || 'Não foi possível atualizar o cliente.');
                    }
                    return data;
                });
            })
            .then(function(client) {
                eventDetailOcApplyClientFromApi(client, opts);
                if (successMsg) showToast(successMsg, 'success');
                return client;
            });
    }
        function eventDetailOcSaveProfileInlineField(fieldKey) {
        if (eventDetailOcClientProfileSaving) return;
        if (!eventDetailSelectedClient || !eventDetailSelectedClient.id) return;
        var suffix = agendaOcProfileFieldSuffix(fieldKey);
        var input = $id('eventDetailOcClient' + suffix + 'Input');
        if (!input) return;
        var raw = String(input.value || '').trim();
        var payload = {};
        if (fieldKey === 'name') {
            if (!agendaAssertClientFullName(raw)) {
                try { input.focus(); input.select(); } catch (e) { /* ignore */ }
                return;
            }
            payload.name = raw;
        } else if (fieldKey === 'nif') {
            if (raw !== '' && !/^\d{9}$/.test(raw)) {
                showToast('O NIF deve ter 9 dígitos.', 'error');
                try { input.focus(); input.select(); } catch (e) { /* ignore */ }
                return;
            }
            var existingNif = agendaNifEditValue(eventDetailSelectedClient);
            if (raw === '' && existingNif !== '') {
                /* Evitar gravar vazio por clique acidental + fora */
                eventDetailOcSetClientProfileEditMode(false);
                return;
            }
            payload.nif = raw !== '' ? raw : null;
        } else if (fieldKey === 'phone') {
            if (raw === '') {
                showToast('Indique o telemóvel.', 'error');
                try { input.focus(); } catch (e) { /* ignore */ }
                return;
            }
            payload.phone = raw;
        } else if (fieldKey === 'email') {
            payload.email = raw !== '' ? raw : null;
        } else if (fieldKey === 'birth_date') {
            if (raw !== '' && !/^\d{4}-\d{2}-\d{2}$/.test(raw)) {
                showToast('Indique uma data de nascimento válida.', 'error');
                try { input.focus(); } catch (e) { /* ignore */ }
                return;
            }
            payload.birth_date = raw || null;
        } else if (fieldKey === 'origem') {
            payload.origem = raw;
        } else if (fieldKey === 'profissao') {
            payload.profissao = raw;
        } else if (fieldKey === 'nationality') {
            payload.nationality = raw;
        } else if (fieldKey === 'preferred_schedule') {
            payload.preferred_schedule = raw !== '' ? raw : null;
        } else if (fieldKey === 'allergies') {
            payload.allergies = raw;
        } else {
            return;
        }
        var savedField = fieldKey;
        eventDetailOcClientProfileSaving = true;
        input.disabled = true;
        eventDetailOcSaveClientProfileField(payload, null, {
            preserveNewerInlineEdit: true,
            savedField: savedField
        })
            .then(function(client) {
                if (!eventDetailOcInlineField || eventDetailOcInlineField === savedField) {
                    eventDetailOcInlineField = null;
                    eventDetailOcClientProfileEditing = false;
                }
                if (eventDetailCurrentData && client) {
                    eventDetailCurrentData.client_allergies = client.allergies || '';
                    eventDetailCurrentData.client_contraindications = client.contraindications || '';
                }
                if (client && (fieldKey === 'allergies' || Object.prototype.hasOwnProperty.call(payload, 'allergies'))) {
                    agendaSyncClientAlertsOnCalendar(client.id, agendaClientHasAlertsFromPayload(client));
                }
            })
            .catch(function(err) {
                showToast(agendaFriendlyNetworkErrorMessage(err, 'Não foi possível atualizar o cliente.'), 'error');
            })
            .finally(function() {
                eventDetailOcClientProfileSaving = false;
                input.disabled = false;
                applyAgendaClientPrivacyUi('eventDetailOc');
            });
    }
    function eventDetailOcSaveClientProfileAll() {
        if (eventDetailOcInlineField) {
            eventDetailOcSaveProfileInlineField(eventDetailOcInlineField);
        }
    }
    function eventDetailOcStartClientNifEdit() {
        if (!eventDetailSelectedClient || !eventDetailSelectedClient.id) {
            showToast('Selecione um cliente primeiro.', 'error');
            return;
        }
        var card = $id('eventDetailOcClientSelectedCard');
        if (card && card.classList.contains('agenda-oc-client-selected-card--panel')) {
            eventDetailOcStartProfileInlineEdit('nif');
            return;
        }
        var input = $id('eventDetailOcClientNifInput');
        if (!input) return;
        input.value = agendaNifEditValue(eventDetailSelectedClient);
        eventDetailOcSetNifInlineMode(true);
        setTimeout(function() {
            agendaFocusInputCaretEnd(input);
        }, 0);
    }
    function eventDetailOcCancelClientNifEdit() {
        if (eventDetailOcClientNifSaving) return;
        eventDetailOcSetNifInlineMode(false);
        eventDetailOcFillClientProfileFields(eventDetailSelectedClient);
        var nifInput = $id('eventDetailOcClientNifInput');
        if (nifInput) nifInput.value = agendaNifEditValue(eventDetailSelectedClient);
    }
    function eventDetailOcSaveClientNifInline() {
        var card = $id('eventDetailOcClientSelectedCard');
        if (card && card.classList.contains('agenda-oc-client-selected-card--panel')) {
            eventDetailOcSaveClientProfileAll();
            return;
        }
        if (eventDetailOcClientNifSaving) return;
        if (!eventDetailSelectedClient || !eventDetailSelectedClient.id) return;
        var input = $id('eventDetailOcClientNifInput');
        if (!input) return;
        var nif = String(input.value || '').trim();
        if (!/^\d{9}$/.test(nif)) {
            showToast('O NIF deve ter 9 dígitos.', 'error');
            try { input.focus(); input.select(); } catch (e) { /* ignore */ }
            return;
        }
        var saveBtn = $id('eventDetailOcClientNifSaveBtn');
        var cancelBtn = $id('eventDetailOcClientNifCancelBtn');
        eventDetailOcClientNifSaving = true;
        input.disabled = true;
        if (saveBtn) saveBtn.disabled = true;
        if (cancelBtn) cancelBtn.disabled = true;
        eventDetailOcSaveClientProfileField({ nif: nif }, 'NIF atualizado com sucesso.')
            .then(function() {
                eventDetailOcSetNifInlineMode(false);
            })
            .catch(function(err) {
                showToast((err && err.message) ? err.message : 'Não foi possível atualizar o NIF.', 'error');
            })
            .finally(function() {
                eventDetailOcClientNifSaving = false;
                input.disabled = false;
                if (saveBtn) saveBtn.disabled = false;
                if (cancelBtn) cancelBtn.disabled = false;
                applyAgendaClientPrivacyUi('eventDetailOc');
            });
    }
    function eventDetailOcSaveClientEmail() {
        eventDetailOcSaveClientProfileAll();
    }
    function eventDetailOcSaveClientBirthDate() {
        eventDetailOcSaveClientProfileAll();
    }
    function eventDetailOcApplyServiceFieldVisibility() {
        var selWrap = $id('eventDetailOcServiceSelectWrap');
        var addWrap = $id('eventDetailOcAddMoreServicesWrap');
        if (!selWrap || !addWrap) return;
        var status = eventDetailCurrentData ? String(eventDetailCurrentData.status || '') : '';
        var isPartialSale = !!(eventDetailExistingSale && eventDetailExistingSale.is_partial);
        var readonly = (!!eventDetailExistingSale && !isPartialSale) || status === 'completo' || status === 'faltou' || status === 'cancelado' || status === 'anulado';
        if (readonly) {
            selWrap.classList.add('d-none');
            addWrap.classList.add('d-none');
            return;
        }
        var n = eventDetailSelectedServices.length;
        if (n === 0) {
            eventDetailOcShowServicePicker = true;
        }
        if (eventDetailOcShowServicePicker) {
            selWrap.classList.remove('d-none');
            addWrap.classList.add('d-none');
        } else {
            selWrap.classList.add('d-none');
            addWrap.classList.remove('d-none');
        }
    }
    function eventDetailOcReloadServicesForMember(memberId, done, options) {
        options = options || {};
        var requestId = ++eventDetailOcServicesRequestSeq;
        var hydrateGen = options.hydrateGen;
        var expectedEventId = options.eventId != null ? String(options.eventId) : null;

        function isStale() {
            if (requestId !== eventDetailOcServicesRequestSeq) {
                return true;
            }
            if (hydrateGen != null && hydrateGen !== eventDetailOcHydrateGeneration) {
                return true;
            }
            if (expectedEventId != null && String($id('eventDetailEditId').value || '') !== expectedEventId) {
                return true;
            }
            return false;
        }

        var svcSel = $id('eventDetailOcService');
        if (!svcSel) {
            if (done && !isStale()) {
                done(null);
            }
            return;
        }
        if (eventDetailOcChoicesInstances.service) {
            try { eventDetailOcChoicesInstances.service.destroy(); } catch (e) { /* ignore */ }
            eventDetailOcChoicesInstances.service = null;
        }
        if (!memberId) {
            eventDetailOcServicesFlat = [];
            svcSel.innerHTML = '<option value="">Escolha primeiro o prestador(a)</option>';
            svcSel.disabled = true;
            eventDetailOcChoicesInstances.service = agendaOcInitServiceChoices(svcSel);
            if (done && !isStale()) {
                done(null);
            }
            return;
        }
        svcSel.innerHTML = '<option value="">A carregar…</option>';
        svcSel.disabled = true;
        var includeIds = eventDetailSelectedServices
            .map(function(s) { return parseInt(s.service_id, 10); })
            .filter(function(id) { return Number.isFinite(id) && id > 0; });
        includeIds = Array.from(new Set(includeIds));
        var servicesUrl = agendaMembersServicesUrl + '/' + memberId + '/services';
        if (includeIds.length) {
            servicesUrl += '?include_service_ids=' + encodeURIComponent(includeIds.join(','));
        }
        fetch(servicesUrl, { headers: { 'Accept': 'application/json' } })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (isStale()) {
                    return;
                }
                eventDetailServicesData = data;
                eventDetailOcServicesFlat = agendaOcFlattenServicesFromCategories(data.categories);
                agendaOcRebuildServiceSelect(svcSel, data.categories || []);
                eventDetailOcChoicesInstances.service = agendaOcInitServiceChoices(svcSel);
                eventDetailSelectedServices.forEach(function(item) {
                    var availableExtras = [];
                    (data.categories || []).forEach(function(cat) {
                        (cat.services || []).forEach(function(svc) {
                            if (String(svc.id) === String(item.service_id)) {
                                availableExtras = svc.extras || [];
                                if (!item.category_name && cat.name) item.category_name = cat.name;
                                if (item.category_id == null && cat.id != null) item.category_id = cat.id;
                            }
                        });
                    });
                    item.available_extras = availableExtras;
                    var flatMatch = eventDetailOcServicesFlat.find(function(fs) {
                        return String(fs.service_id) === String(item.service_id) && String(fs.service_option_id || '') === String(item.service_option_id || '');
                    });
                    if (flatMatch && flatMatch.category_name) item.category_name = flatMatch.category_name;
                    if (flatMatch && flatMatch.category_id != null) item.category_id = flatMatch.category_id;
                    if (flatMatch && flatMatch.fees) item.fees = flatMatch.fees;
                });
                if (done && !isStale()) {
                    done(data);
                }
            })
            .catch(function() {
                if (isStale()) {
                    return;
                }
                eventDetailOcServicesFlat = [];
                svcSel.innerHTML = '<option value="">Erro ao carregar</option>';
                svcSel.disabled = true;
                eventDetailOcChoicesInstances.service = agendaOcInitServiceChoices(svcSel);
                if (done && !isStale()) {
                    done(null);
                }
            });
    }
    function eventDetailOcParseStartEndSource(raw) {
        if (!raw) return null;
        var d = new Date(raw);
        if (!isNaN(d.getTime())) return d;
        d = parseAgendaLocalDateTime(String(raw));
        if (d && !isNaN(d.getTime())) return d;
        return null;
    }

    var AGENDA_EVENT_DETAIL_DRAFT_KEY = 'agenda.eventDetail.draft';

    function agendaSetEventDeepLink(eventId) {
        if (!history.replaceState) return;
        var id = String(eventId || '').trim();
        if (!id) return;
        try {
            var url = new URL(window.location.href);
            url.searchParams.set('event', id);
            history.replaceState({}, document.title, url.pathname + url.search + url.hash);
        } catch (e) { /* ignore */ }
    }

    function agendaClearEventDeepLink() {
        if (!history.replaceState) return;
        try {
            var url = new URL(window.location.href);
            if (!url.searchParams.has('event')) return;
            url.searchParams.delete('event');
            var search = url.searchParams.toString();
            history.replaceState({}, document.title, url.pathname + (search ? '?' + search : '') + url.hash);
        } catch (e) { /* ignore */ }
    }

    function eventDetailOcPersistDraftSnapshot() {
        try {
            var id = ($id('eventDetailEditId') && $id('eventDetailEditId').value)
                || (eventDetailCurrentData && eventDetailCurrentData.id);
            if (!id) return;
            var start = ($id('eventDetailEditStart') && $id('eventDetailEditStart').value)
                || (eventDetailCurrentData && eventDetailCurrentData.start_at)
                || eventDetailOriginalStartAt;
            var end = ($id('eventDetailEditEnd') && $id('eventDetailEditEnd').value)
                || (eventDetailCurrentData && eventDetailCurrentData.end_at)
                || eventDetailOriginalEndAt;
            if (!start) return;
            var client = null;
            if (eventDetailSelectedClient && eventDetailSelectedClient.id) {
                client = {
                    id: String(eventDetailSelectedClient.id),
                    name: eventDetailSelectedClient.name || '',
                    phone: eventDetailSelectedClient.phone || '',
                    phone_for_payment: eventDetailSelectedClient.phone_for_payment || '',
                    nif: eventDetailSelectedClient.nif || '',
                    nif_for_payment: eventDetailSelectedClient.nif_for_payment || '',
                    formatted_phone: eventDetailSelectedClient.formatted_phone || '',
                    email: eventDetailSelectedClient.email || '',
                    avatar_url: eventDetailSelectedClient.avatar_url || '',
                    birth_date: eventDetailSelectedClient.birth_date || '',
                    origem: eventDetailSelectedClient.origem || '',
                    profissao: eventDetailSelectedClient.profissao || '',
                    nationality: eventDetailSelectedClient.nationality || '',
                    preferred_schedule: eventDetailSelectedClient.preferred_schedule || '',
                    allergies: eventDetailSelectedClient.allergies || '',
                    contraindications: eventDetailSelectedClient.contraindications || '',
                    service_preferences: eventDetailSelectedClient.service_preferences || '',
                    client_since: eventDetailSelectedClient.client_since || '',
                    client_since_date: eventDetailSelectedClient.client_since_date || '',
                    client_last_update: eventDetailSelectedClient.client_last_update || '',
                    tags: eventDetailSelectedClient.tags || []
                };
            } else if (eventDetailCurrentData && eventDetailCurrentData.client_id) {
                client = {
                    id: String(eventDetailCurrentData.client_id),
                    name: eventDetailCurrentData.client_name || '',
                    phone: eventDetailCurrentData.client_phone || '',
                    phone_for_payment: eventDetailCurrentData.client_phone_for_payment || '',
                    nif: eventDetailCurrentData.client_nif || '',
                    nif_for_payment: eventDetailCurrentData.client_nif_for_payment || '',
                    formatted_phone: eventDetailCurrentData.client_formatted_phone || '',
                    email: eventDetailCurrentData.client_email || '',
                    avatar_url: eventDetailCurrentData.client_avatar_url || '',
                    birth_date: eventDetailCurrentData.client_birth_date || '',
                    origem: eventDetailCurrentData.client_origem || '',
                    profissao: eventDetailCurrentData.client_profissao || '',
                    nationality: eventDetailCurrentData.client_nationality || '',
                    preferred_schedule: eventDetailCurrentData.client_preferred_schedule || '',
                    allergies: eventDetailCurrentData.client_allergies || '',
                    contraindications: eventDetailCurrentData.client_contraindications || '',
                    service_preferences: eventDetailCurrentData.client_service_preferences || '',
                    client_since: eventDetailCurrentData.client_since || '',
                    client_since_date: eventDetailCurrentData.client_since_date || '',
                    client_last_update: eventDetailCurrentData.client_last_update || '',
                    tags: eventDetailCurrentData.client_tags || []
                };
            }
            sessionStorage.setItem(AGENDA_EVENT_DETAIL_DRAFT_KEY, JSON.stringify({
                id: String(id),
                start_at: String(start),
                end_at: end ? String(end) : '',
                client: client,
                saved_at: Date.now()
            }));
        } catch (e) { /* ignore */ }
    }

    function eventDetailOcReadDraftSnapshot() {
        try {
            var raw = sessionStorage.getItem(AGENDA_EVENT_DETAIL_DRAFT_KEY);
            if (!raw) return null;
            var data = JSON.parse(raw);
            if (!data || !data.id || !data.start_at) return null;
            return data;
        } catch (e) {
            return null;
        }
    }

    function eventDetailOcClearDraftSnapshot() {
        try { sessionStorage.removeItem(AGENDA_EVENT_DETAIL_DRAFT_KEY); } catch (e) { /* ignore */ }
    }

    /** Safari/iOS: TypeError "Load failed" / "Failed to fetch" quando o pedido é cancelado ao navegar. */
    function agendaFriendlyNetworkErrorMessage(err, fallback) {
        var msg = err && err.message ? String(err.message) : '';
        var lower = msg.toLowerCase();
        if (
            !msg
            || lower === 'load failed'
            || lower.indexOf('failed to fetch') !== -1
            || lower.indexOf('networkerror') !== -1
            || lower.indexOf('network request failed') !== -1
            || lower.indexOf('the internet connection appears to be offline') !== -1
            || lower.indexOf('cancelled') !== -1
            || lower.indexOf('canceled') !== -1
            || lower.indexOf('abort') !== -1
        ) {
            return fallback || 'Erro de ligação. Tente novamente.';
        }
        if (msg.indexOf('Unexpected') !== -1) {
            return fallback || 'Erro de ligação. Tente novamente.';
        }
        return msg;
    }

    function eventDetailOcClientSnapshotFromSources() {
        if (eventDetailSelectedClient && eventDetailSelectedClient.id) {
            return eventDetailSelectedClient;
        }
        var draft = eventDetailOcReadDraftSnapshot();
        var currentId = ($id('eventDetailEditId') && $id('eventDetailEditId').value)
            || (eventDetailCurrentData && eventDetailCurrentData.id);
        if (draft && draft.client && draft.client.id && currentId && String(draft.id) === String(currentId)) {
            return draft.client;
        }
        if (eventDetailCurrentData && eventDetailCurrentData.client_id) {
            return {
                id: eventDetailCurrentData.client_id,
                name: eventDetailCurrentData.client_name || '',
                phone: eventDetailCurrentData.client_phone || '',
                nif: eventDetailCurrentData.client_nif || '',
                formatted_phone: eventDetailCurrentData.client_formatted_phone || '',
                email: eventDetailCurrentData.client_email || '',
                avatar_url: eventDetailCurrentData.client_avatar_url || '',
                birth_date: eventDetailCurrentData.client_birth_date || '',
                origem: eventDetailCurrentData.client_origem || '',
                profissao: eventDetailCurrentData.client_profissao || '',
                nationality: eventDetailCurrentData.client_nationality || '',
                preferred_schedule: eventDetailCurrentData.client_preferred_schedule || '',
                allergies: eventDetailCurrentData.client_allergies || '',
                contraindications: eventDetailCurrentData.client_contraindications || '',
                service_preferences: eventDetailCurrentData.client_service_preferences || '',
                client_since: eventDetailCurrentData.client_since || '',
                client_since_date: eventDetailCurrentData.client_since_date || '',
                client_last_update: eventDetailCurrentData.client_last_update || '',
                tags: eventDetailCurrentData.client_tags || []
            };
        }
        return null;
    }

    function eventDetailOcClientLooksEmpty() {
        var snap = eventDetailOcClientSnapshotFromSources();
        if (!snap || !snap.id) return false;
        var card = $id('eventDetailOcClientSelectedCard');
        var notSel = $id('eventDetailOcClientNotSelectedWrap');
        var nameEl = $id('eventDetailOcClientSelectedName');
        var cardHidden = !!(card && card.classList.contains('d-none'));
        var searchVisible = !!(notSel && !notSel.classList.contains('d-none'));
        var nameText = nameEl ? String(nameEl.textContent || '').trim() : '';
        var nameEmpty = !nameText || nameText === '…';
        return cardHidden || searchVisible || nameEmpty;
    }

    function eventDetailOcRestoreClientFromMemory() {
        var snap = eventDetailOcClientSnapshotFromSources();
        if (!snap || !snap.id) return false;
        eventDetailOcApplyClientFromApi(snap);
        return true;
    }

    function eventDetailOcCancelInlineEditsWithoutSave() {
        eventDetailOcInlineField = null;
        eventDetailOcClientProfileEditing = false;
        eventDetailOcClientProfileSaving = false;
        agendaOcExitAllProfileInlineEdits('eventDetailOc');
        if (eventDetailSelectedClient) {
            eventDetailOcFillClientProfileFields(eventDetailSelectedClient);
        }
    }

    /** Recupera start/end ocultos (memória JS + sessionStorage — iOS/Safari ao voltar atrás). */
    function eventDetailOcRestoreHiddenStartEndFromMemory() {
        var startEl = $id('eventDetailEditStart');
        var endEl = $id('eventDetailEditEnd');
        var currentId = ($id('eventDetailEditId') && $id('eventDetailEditId').value)
            || (eventDetailCurrentData && eventDetailCurrentData.id);
        var draft = eventDetailOcReadDraftSnapshot();
        var draftMatches = !!(draft && currentId && String(draft.id) === String(currentId));
        var startSrc = (startEl && startEl.value)
            || (eventDetailCurrentData && eventDetailCurrentData.start_at)
            || eventDetailOriginalStartAt
            || (draftMatches ? draft.start_at : null);
        var endSrc = (endEl && endEl.value)
            || (eventDetailCurrentData && eventDetailCurrentData.end_at)
            || eventDetailOriginalEndAt
            || (draftMatches ? draft.end_at : null);
        var ds = eventDetailOcParseStartEndSource(startSrc);
        var de = eventDetailOcParseStartEndSource(endSrc);
        if (!ds) return false;
        if (!de) {
            var dur = eventDetailEffectiveDurationMinutes();
            if (dur < 1) dur = 60;
            de = new Date(ds.getTime() + dur * 60000);
        }
        if (startEl) startEl.value = agendaFormatLocalDateTimeForInput(ds);
        if (endEl) endEl.value = agendaFormatLocalDateTimeForInput(de);
        if (eventDetailCurrentData) {
            eventDetailCurrentData.start_at = startEl ? startEl.value : eventDetailCurrentData.start_at;
            eventDetailCurrentData.end_at = endEl ? endEl.value : eventDetailCurrentData.end_at;
        }
        return true;
    }

    function eventDetailOcVisibleDateTimeLooksEmpty() {
        var timeSel = $id('eventDetailOcTime');
        var timeEmpty = !timeSel || !String(timeSel.value || '').trim() || timeSel.options.length < 2;
        var dateStr = agendaOcReadDateStr('eventDetailOcDate', eventDetailOcDateFlatpickr);
        var dateEmpty = !dateStr;
        if (eventDetailOcDateFlatpickr && eventDetailOcDateFlatpickr.altInput) {
            if (!String(eventDetailOcDateFlatpickr.altInput.value || '').trim()) {
                dateEmpty = true;
            }
        }
        return dateEmpty || timeEmpty;
    }

    /**
     * Mobile/Safari: ao ir à ficha do cliente e voltar atrás, a página pode restaurar via bfcache
     * com o offcanvas ainda aberto mas Flatpickr (altInput) e o select de hora vazios.
     */
    function eventDetailOcRehydrateVisibleDateTime() {
        var modal = $id('eventDetailEditModal');
        if (!modal || !modal.classList.contains('show')) return;
        if (!eventDetailOcRestoreHiddenStartEndFromMemory()) return;
        if (eventDetailOcDateFlatpickr) {
            try { eventDetailOcDateFlatpickr.destroy(); } catch (e) { /* ignore */ }
            eventDetailOcDateFlatpickr = null;
        }
        var dateIn = $id('eventDetailOcDate');
        if (dateIn) dateIn.value = '';
        eventDetailOcSyncPickersFromHidden();
        eventDetailOcPersistDraftSnapshot();
    }

    function eventDetailOcMaybeRehydrateAfterReturn() {
        var modal = $id('eventDetailEditModal');
        if (!modal || !modal.classList.contains('show')) return;
        if (eventDetailOcVisibleDateTimeLooksEmpty()) {
            eventDetailOcRehydrateVisibleDateTime();
        }
        if (eventDetailOcClientLooksEmpty()) {
            eventDetailOcRestoreClientFromMemory();
        }
    }

    function eventDetailOcScheduleRehydrateAfterReturn() {
        eventDetailOcMaybeRehydrateAfterReturn();
        setTimeout(eventDetailOcMaybeRehydrateAfterReturn, 0);
        setTimeout(eventDetailOcMaybeRehydrateAfterReturn, 120);
        setTimeout(eventDetailOcMaybeRehydrateAfterReturn, 400);
    }

    function eventDetailOcSyncPickersFromHidden() {
        var startStr = $id('eventDetailEditStart') && $id('eventDetailEditStart').value;
        if (!startStr) {
            eventDetailOcRestoreHiddenStartEndFromMemory();
            startStr = $id('eventDetailEditStart') && $id('eventDetailEditStart').value;
        }
        if (!startStr) return;
        var d = parseAgendaLocalDateTime(startStr);
        if (!d || isNaN(d.getTime())) return;
        var ymd = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        var timeSel = $id('eventDetailOcTime');
        if (timeSel) {
            timeSel.innerHTML = '';
            timeSel.appendChild(agendaOcBuildTimeOptionElements());
            timeSel.value = agendaOcSnapTime15(new Date(d.getTime()));
            if (!timeSel.value) timeSel.value = '09:00';
        }
        var dateIn = $id('eventDetailOcDate');
        if (dateIn && typeof flatpickr !== 'undefined') {
            if (!eventDetailOcDateFlatpickr) {
                var eventDetailFpOpts = {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'l, j F',
                    locale: (flatpickr && flatpickr.l10ns && flatpickr.l10ns.pt) ? flatpickr.l10ns.pt : undefined,
                    allowInput: true,
                    disableMobile: true,
                    onChange: function() {
                        eventDetailOcSyncHiddenFromPickers();
                        updateEventDetailOutOfHoursWarning();
                        eventDetailOcUpdateBirthdayBanner();
                    }
                };
                if (typeof window.withCrmFlatpickrEnhancements === 'function') {
                    eventDetailFpOpts = window.withCrmFlatpickrEnhancements(eventDetailFpOpts);
                }
                eventDetailOcDateFlatpickr = flatpickr(dateIn, eventDetailFpOpts);
                if (eventDetailOcDateFlatpickr && eventDetailOcDateFlatpickr.altInput) {
                    eventDetailOcDateFlatpickr.altInput.removeAttribute('readonly');
                    eventDetailOcDateFlatpickr.altInput.style.cursor = 'pointer';
                }
            }
            if (eventDetailOcDateFlatpickr) eventDetailOcDateFlatpickr.setDate(ymd, false);
            else dateIn.value = ymd;
        }
    }
    function eventDetailOcSyncHiddenFromPickers() {
        var dStr = agendaOcReadDateStr('eventDetailOcDate', eventDetailOcDateFlatpickr);
        var tStr = $id('eventDetailOcTime') && $id('eventDetailOcTime').value;
        if (!dStr || !tStr) return;
        var startLocal = dStr + 'T' + tStr;
        var startDate = parseAgendaLocalDateTime(startLocal);
        if (!startDate || isNaN(startDate.getTime())) return;
        var totalDur = eventDetailEffectiveDurationMinutes();
        if (totalDur < 1) totalDur = 60;
        var end = new Date(startDate.getTime() + totalDur * 60000);
        $id('eventDetailEditStart').value = agendaFormatLocalDateTimeForInput(startDate);
        $id('eventDetailEditEnd').value = agendaFormatLocalDateTimeForInput(end);
        var uid = ($id('eventDetailOcMember') && $id('eventDetailOcMember').value) || '';
        if (uid) $id('eventDetailEditUserId').value = uid;
        if (eventDetailCurrentData) {
            eventDetailCurrentData.start_at = $id('eventDetailEditStart').value;
            eventDetailCurrentData.end_at = $id('eventDetailEditEnd').value;
        }
        eventDetailOcPersistDraftSnapshot();
        var evId = $id('eventDetailEditId') && $id('eventDetailEditId').value;
        if (evId && typeof calendar !== 'undefined') {
            var ev = calendar.getEventById(evId);
            if (ev) {
                ev.setStart(startDate);
                ev.setEnd(end);
            }
        }
    }
    /** Duração e categoria (texto muted) na lista de serviços dos offcanvas. */
    function agendaOcServiceDurationCategoryMeta(item) {
        var durNum = parseInt(item.duration, 10) || 0;
        var durText = item.formatted_duration || (durNum + ' min');
        var cat = String(item.category_name || '').trim();
        var catEsc = cat.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        return '<div class="small text-muted mt-2">' + durText + (catEsc ? ' · ' + catEsc : '') + '</div>';
    }
    function agendaOcFormatMoneyEur(amount) {
        return (parseFloat(amount) || 0).toFixed(2).replace('.', ',') + ' €';
    }

    function agendaOcExtraPriceBlockHtml(extra) {
        var price = parseFloat(extra.price) || 0;
        var original = extra.original_price != null ? parseFloat(extra.original_price) : price;
        if (!Number.isFinite(original)) {
            original = price;
        }
        if (Math.abs(price - original) > 0.0001) {
            return '<span class="text-danger text-decoration-line-through small me-1">' + agendaOcFormatMoneyEur(original) + '</span>' +
                '<span class="fw-semibold text-nowrap small">' + agendaOcFormatMoneyEur(price) + '</span>';
        }
        return '<span class="small text-nowrap">' + (extra.formatted_price || agendaOcFormatMoneyEur(price)) + '</span>';
    }

    function agendaOcBuildExtraRowsHtml(item, svcIdx, canEdit) {
        if (!item.extras || !item.extras.length) {
            return '';
        }
        return item.extras.map(function(e, eIdx) {
            var durText = e.formatted_duration || ((e.duration || 0) + ' min');
            var dur = parseInt(e.duration, 10);
            if (isNaN(dur) || dur < 0) {
                dur = 0;
            }
            var price = parseFloat(e.price) || 0;
            var icons = '';
            var editPanel = '';
            if (canEdit) {
                icons =
                    '<div class="d-flex gap-1 justify-content-end flex-shrink-0">' +
                        '<button type="button" class="btn btn-outline-secondary btn-icon btn-sm agenda-oc-edit-extra-btn" data-idx="' + svcIdx + '" data-extra-index="' + eIdx + '" title="Alterar opções" aria-label="Alterar opções do extra"><i class="ph ph-pencil-simple"></i></button>' +
                        '<button type="button" class="btn btn-outline-danger btn-icon btn-sm agenda-oc-remove-extra-btn" data-idx="' + svcIdx + '" data-extra-index="' + eIdx + '" title="Eliminar" aria-label="Eliminar extra"><i class="ph ph-trash"></i></button>' +
                    '</div>';
                editPanel =
                    '<div class="agenda-oc-edit-extra-panel d-none mt-2 pt-2" data-edit-svc-idx="' + svcIdx + '" data-edit-extra-idx="' + eIdx + '">' +
                        '<div class="row g-2">' +
                            '<div class="col-6"><label class="form-label form-label-sm small mb-1">Duração (min)</label><input type="number" min="0" step="1" class="form-control form-control-sm agenda-oc-edit-extra-duration" value="' + dur + '"></div>' +
                            '<div class="col-6"><label class="form-label form-label-sm small mb-1">Preço (€)</label><input type="number" min="0" step="0.01" class="form-control form-control-sm agenda-oc-edit-extra-price" value="' + price.toFixed(2) + '"></div>' +
                        '</div>' +
                        '<div class="d-flex justify-content-end gap-1 mt-2">' +
                            '<button type="button" class="btn btn-light btn-sm agenda-oc-edit-extra-cancel-btn" data-idx="' + svcIdx + '" data-extra-index="' + eIdx + '">Cancelar</button>' +
                            '<button type="button" class="btn btn-primary btn-sm agenda-oc-edit-extra-save-btn" data-idx="' + svcIdx + '" data-extra-index="' + eIdx + '">Guardar</button>' +
                        '</div>' +
                    '</div>';
            }
            return '' +
                '<div class="agenda-oc-extra-row d-flex justify-content-between align-items-start w-100" data-oc-idx="' + svcIdx + '" data-extra-index="' + eIdx + '">' +
                    '<div class="nova-marcacao-service-item-left d-flex flex-column min-w-0">' +
                        '<div class="small fw-medium">+ ' + (e.name || '').replace(/</g, '&lt;') + '</div>' +
                        '<div class="small text-muted">' + durText + '</div>' +
                    '</div>' +
                    '<div class="d-flex flex-column align-items-end gap-1 flex-shrink-0 text-end">' +
                        '<div class="nova-marcacao-service-item-price-row text-nowrap">' + agendaOcExtraPriceBlockHtml(e) + '</div>' +
                        icons +
                    '</div>' +
                '</div>' +
                editPanel;
        }).join('');
    }

    function agendaOcHideServiceCardPanels(wrap, opts) {
        opts = opts || {};
        if (opts.addExtras !== false) {
            wrap.querySelectorAll('.agenda-oc-add-extras-panel').forEach(function(p) { p.classList.add('d-none'); });
        }
        if (opts.editService !== false) {
            wrap.querySelectorAll('.agenda-oc-edit-service-panel').forEach(function(p) { p.classList.add('d-none'); });
        }
        if (opts.editExtra !== false) {
            wrap.querySelectorAll('.agenda-oc-edit-extra-panel').forEach(function(p) { p.classList.add('d-none'); });
        }
    }

    function agendaOcBindExtraRowActions(wrap, options) {
        var getList = options.getList;
        var afterChange = options.afterChange;
        var markMutated = options.markMutated;

        wrap.querySelectorAll('.agenda-oc-remove-extra-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var sIdx = parseInt(this.dataset.idx, 10);
                var exIdx = parseInt(this.dataset.extraIndex, 10);
                var list = getList();
                if (!isNaN(sIdx) && !isNaN(exIdx) && list[sIdx] && Array.isArray(list[sIdx].extras)) {
                    if (typeof markMutated === 'function') {
                        markMutated();
                    }
                    list[sIdx].extras.splice(exIdx, 1);
                    afterChange();
                }
            });
        });
        wrap.querySelectorAll('.agenda-oc-edit-extra-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var sIdx = parseInt(this.dataset.idx, 10);
                var eIdx = parseInt(this.dataset.extraIndex, 10);
                if (isNaN(sIdx) || isNaN(eIdx)) {
                    return;
                }
                agendaOcHideServiceCardPanels(wrap);
                var panel = wrap.querySelector(
                    '.agenda-oc-edit-extra-panel[data-edit-svc-idx="' + sIdx + '"][data-edit-extra-idx="' + eIdx + '"]'
                );
                if (panel) {
                    panel.classList.remove('d-none');
                }
            });
        });
        wrap.querySelectorAll('.agenda-oc-edit-extra-cancel-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var sIdx = parseInt(this.dataset.idx, 10);
                var eIdx = parseInt(this.dataset.extraIndex, 10);
                var panel = wrap.querySelector(
                    '.agenda-oc-edit-extra-panel[data-edit-svc-idx="' + sIdx + '"][data-edit-extra-idx="' + eIdx + '"]'
                );
                if (panel) {
                    panel.classList.add('d-none');
                }
            });
        });
        wrap.querySelectorAll('.agenda-oc-edit-extra-save-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var sIdx = parseInt(this.dataset.idx, 10);
                var eIdx = parseInt(this.dataset.extraIndex, 10);
                var list = getList();
                if (isNaN(sIdx) || isNaN(eIdx) || !list[sIdx] || !Array.isArray(list[sIdx].extras) || !list[sIdx].extras[eIdx]) {
                    return;
                }
                var panel = wrap.querySelector(
                    '.agenda-oc-edit-extra-panel[data-edit-svc-idx="' + sIdx + '"][data-edit-extra-idx="' + eIdx + '"]'
                );
                if (!panel) {
                    return;
                }
                var dur = parseInt(panel.querySelector('.agenda-oc-edit-extra-duration').value, 10);
                var price = parseFloat(panel.querySelector('.agenda-oc-edit-extra-price').value);
                if (isNaN(dur) || dur < 0) {
                    showToast('Duração inválida.', 'error');
                    return;
                }
                if (isNaN(price) || price < 0) {
                    showToast('Preço inválido.', 'error');
                    return;
                }
                if (typeof markMutated === 'function') {
                    markMutated();
                }
                var extra = list[sIdx].extras[eIdx];
                if (extra.original_price == null) {
                    extra.original_price = parseFloat(extra.price) || 0;
                }
                extra.duration = dur;
                extra.price = price;
                extra.formatted_duration = dur + ' min';
                extra.formatted_price = agendaOcFormatMoneyEur(price);
                afterChange();
            });
        });
    }

    function eventDetailOcRenderSelectedServices() {
        var wrap = $id('eventDetailOcSelectedServicesList');
        if (!wrap) return;
        var totalStrip = agendaMarcacaoTotalStrip('eventDetailTotalPrice');
        var isCompleted = (eventDetailCurrentData && eventDetailCurrentData.status === 'completo');
        if (!eventDetailSelectedServices.length) {
            wrap.classList.add('d-none');
            wrap.innerHTML = '';
            eventDetailOcRenderFeesList();
            eventDetailOcApplyServiceFieldVisibility();
            if (totalStrip) totalStrip.classList.remove('d-none');
            // Sem serviços → limpar schema e mostrar card acinzentado.
            agendaClinicalFetchAndApply(
                'eventDetailOc',
                [],
                eventDetailSelectedClient && eventDetailSelectedClient.id,
                (eventDetailCurrentData && eventDetailCurrentData.clinical_sheet) || null
            );
            return;
        }
        wrap.classList.remove('d-none');
        if (totalStrip) totalStrip.classList.remove('d-none');
        var html = eventDetailSelectedServices.map(function(item, idx) {
            var dur = parseInt(item.duration, 10) || 0;
            var price = parseFloat(item.price) || 0;
            var originalPrice = item.original_price != null ? parseFloat(item.original_price) : price;
            var hasPriceChange = Math.abs(price - originalPrice) > 0.0001;
            var priceBlock = hasPriceChange
                ? '<span class="text-danger text-decoration-line-through small me-1">' + (originalPrice.toFixed(2).replace('.', ',') + ' €') + '</span><span class="fw-semibold text-nowrap">' + price.toFixed(2).replace('.', ',') + ' €</span>'
                : '<span class="fw-semibold text-nowrap">' + price.toFixed(2).replace('.', ',') + ' €</span>';
            var addedExtraIds = (item.extras || []).map(function(e) { return e.id; });
            var extrasToAdd = (!isCompleted && (item.available_extras || []).filter(function(e) { return addedExtraIds.indexOf(e.id) === -1; })) || [];
            var iconsRow = isCompleted ? ''
                : '<div class="d-flex gap-1 justify-content-end flex-shrink-0">' +
                    (extrasToAdd.length > 0
                        ? '<button type="button" class="btn btn-outline-secondary btn-icon btn-sm agenda-oc-add-extras-btn" data-idx="' + idx + '" title="Adicionar extras" aria-label="Adicionar extras"><i class="ph ph-plus-circle"></i></button>'
                        : ''
                    ) +
                    '<button type="button" class="btn btn-outline-secondary btn-icon btn-sm agenda-oc-edit-service-btn" data-idx="' + idx + '" title="Alterar opções" aria-label="Alterar opções"><i class="ph ph-pencil-simple"></i></button>' +
                    '<button type="button" class="btn btn-outline-danger btn-icon btn-sm agenda-oc-remove-service-btn" data-idx="' + idx + '" title="Eliminar" aria-label="Eliminar"><i class="ph ph-trash"></i></button>' +
                '</div>';
            var extrasLine = agendaOcBuildExtraRowsHtml(item, idx, !isCompleted);
            var addExtrasPanelHtml = '';
            if (!isCompleted && extrasToAdd.length > 0) {
                addExtrasPanelHtml =
                    '<div class="agenda-oc-add-extras-panel d-none mt-2" data-add-extras-idx="' + idx + '">' +
                        '<div class="small fw-semibold text-body mb-2">Adicionar extra</div>' +
                        '<div class="d-flex flex-column gap-1 agenda-oc-add-extras-list">' +
                        extrasToAdd.map(function(ex) {
                            return '<button type="button" class="btn btn-light btn-sm w-100 text-start d-flex justify-content-between align-items-center agenda-oc-pick-extra-btn" data-idx="' + idx + '" data-extra-id="' + String(ex.id).replace(/"/g, '') + '">' +
                                '<span class="text-truncate me-2">' + (ex.name || '').replace(/</g, '&lt;') + '</span>' +
                                '<span class="small text-muted text-nowrap flex-shrink-0">' + (ex.formatted_price || ex.price + ' €') + ' · ' + (ex.formatted_duration || ex.duration + ' min') + '</span>' +
                            '</button>';
                        }).join('') +
                        '</div><div class="d-flex justify-content-end mt-2">' +
                        '<button type="button" class="btn btn-link btn-sm p-0 agenda-oc-add-extras-close-btn" data-idx="' + idx + '">Fechar</button></div></div>';
            }
            return '<div class="border rounded p-2 mb-2 agenda-oc-service-card" data-oc-idx="' + idx + '">' +
                '<div class="d-flex justify-content-between align-items-start gap-2">' +
                    '<div class="min-w-0"><div class="fw-semibold text-truncate">' + (item.name || 'Serviço') + '</div>' + agendaOcServiceDurationCategoryMeta(item) + '</div>' +
                    '<div class="d-flex flex-column align-items-end gap-1 flex-shrink-0 text-end">' +
                        '<div class="nova-marcacao-service-item-price-row text-nowrap">' + priceBlock + '</div>' + iconsRow + '</div></div>' +
                extrasLine + addExtrasPanelHtml +
                '<div class="agenda-oc-edit-service-panel d-none mt-2 pt-2 border-top" data-edit-idx="' + idx + '">' +
                    '<div class="row g-2">' +
                        '<div class="col-6"><label class="form-label form-label-sm small mb-1">Duração (min)</label><input type="number" min="1" step="1" class="form-control form-control-sm agenda-oc-edit-duration" value="' + dur + '"></div>' +
                        '<div class="col-6"><label class="form-label form-label-sm small mb-1">Preço (€)</label><input type="number" min="0" step="0.01" class="form-control form-control-sm agenda-oc-edit-price" value="' + price.toFixed(2) + '"></div>' +
                    '</div>' +
                    '<div class="d-flex justify-content-end gap-1 mt-2">' +
                        '<button type="button" class="btn btn-light btn-sm agenda-oc-edit-cancel-btn" data-idx="' + idx + '">Cancelar</button>' +
                        '<button type="button" class="btn btn-primary btn-sm agenda-oc-edit-save-btn" data-idx="' + idx + '">Guardar</button>' +
                    '</div></div></div>';
        }).join('');
        wrap.innerHTML = html;
        eventDetailOcRenderFeesList();
        wrap.querySelectorAll('.agenda-oc-remove-service-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var idx = parseInt(this.dataset.idx, 10);
                if (isNaN(idx) || !eventDetailSelectedServices[idx]) return;
                eventDetailMarkServiceListMutated();
                eventDetailSelectedServices.splice(idx, 1);
                if (!eventDetailSelectedServices.length) eventDetailOcShowServicePicker = true;
                eventDetailOcRenderSelectedServices();
                EventDetail.updateTotal();
                EventDetail.updateEndTime();
            });
        });
        wrap.querySelectorAll('.agenda-oc-add-extras-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var idx = parseInt(this.dataset.idx, 10);
                if (isNaN(idx)) return;
                var panel = wrap.querySelector('.agenda-oc-add-extras-panel[data-add-extras-idx="' + idx + '"]');
                if (!panel) return;
                var wasHidden = panel.classList.contains('d-none');
                agendaOcHideServiceCardPanels(wrap);
                if (wasHidden) panel.classList.remove('d-none');
            });
        });
        wrap.querySelectorAll('.agenda-oc-add-extras-close-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var idx = parseInt(this.dataset.idx, 10);
                var panel = wrap.querySelector('.agenda-oc-add-extras-panel[data-add-extras-idx="' + idx + '"]');
                if (panel) panel.classList.add('d-none');
            });
        });
        wrap.querySelectorAll('.agenda-oc-pick-extra-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var idx = parseInt(this.dataset.idx, 10);
                var exIdRaw = this.getAttribute('data-extra-id');
                if (isNaN(idx) || exIdRaw == null || exIdRaw === '') return;
                var svc = eventDetailSelectedServices[idx];
                if (!svc || !svc.available_extras) return;
                var ex = svc.available_extras.find(function(x) { return String(x.id) === String(exIdRaw); });
                if (!ex) return;
                if (!svc.extras) svc.extras = [];
                eventDetailMarkServiceListMutated();
                var exPrice = parseFloat(ex.price) || 0;
                svc.extras.push({
                    id: ex.id, name: ex.name, duration: ex.duration || 0, price: exPrice,
                    original_price: exPrice,
                    formatted_duration: ex.formatted_duration || (ex.duration || 0) + ' min',
                    formatted_price: ex.formatted_price || agendaOcFormatMoneyEur(exPrice)
                });
                eventDetailOcRenderSelectedServices();
                EventDetail.updateTotal();
                EventDetail.updateEndTime();
            });
        });
        agendaOcBindExtraRowActions(wrap, {
            getList: function() { return eventDetailSelectedServices; },
            markMutated: eventDetailMarkServiceListMutated,
            afterChange: function() {
                eventDetailOcRenderSelectedServices();
                EventDetail.updateTotal();
                EventDetail.updateEndTime();
            }
        });
        wrap.querySelectorAll('.agenda-oc-edit-service-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var idx = parseInt(this.dataset.idx, 10);
                if (isNaN(idx)) return;
                agendaOcHideServiceCardPanels(wrap);
                var panel = wrap.querySelector('.agenda-oc-edit-service-panel[data-edit-idx="' + idx + '"]');
                if (panel) panel.classList.remove('d-none');
            });
        });
        wrap.querySelectorAll('.agenda-oc-edit-cancel-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var idx = parseInt(this.dataset.idx, 10);
                var panel = wrap.querySelector('.agenda-oc-edit-service-panel[data-edit-idx="' + idx + '"]');
                if (panel) panel.classList.add('d-none');
            });
        });
        wrap.querySelectorAll('.agenda-oc-edit-save-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var idx = parseInt(this.dataset.idx, 10);
                if (isNaN(idx) || !eventDetailSelectedServices[idx]) return;
                var panel = wrap.querySelector('.agenda-oc-edit-service-panel[data-edit-idx="' + idx + '"]');
                if (!panel) return;
                var dur = parseInt(panel.querySelector('.agenda-oc-edit-duration').value, 10);
                var price = parseFloat(panel.querySelector('.agenda-oc-edit-price').value);
                if (isNaN(dur) || dur < 1) {
                    showToast('Duração inválida.', 'error');
                    return;
                }
                if (isNaN(price) || price < 0) {
                    showToast('Preço inválido.', 'error');
                    return;
                }
                eventDetailMarkServiceListMutated();
                eventDetailSelectedServices[idx].duration = dur;
                eventDetailSelectedServices[idx].price = price;
                eventDetailSelectedServices[idx].formatted_duration = dur + ' min';
                eventDetailSelectedServices[idx].formatted_price = price.toFixed(2).replace('.', ',') + ' €';
                eventDetailOcRenderSelectedServices();
                EventDetail.updateTotal();
                EventDetail.updateEndTime();
            });
        });
        eventDetailOcApplyServiceFieldVisibility();
        // Sheet = snapshot BD (não collectPayload): o stash guarda edições em memória no offcanvas.
        agendaClinicalFetchAndApply(
            'eventDetailOc',
            agendaClinicalServiceIdsFromList(eventDetailSelectedServices),
            eventDetailSelectedClient && eventDetailSelectedClient.id,
            (eventDetailCurrentData && eventDetailCurrentData.clinical_sheet) || null
        );
    }
    function eventDetailActivityLogUrl(eventId) {
        var tpl = C.agendaEventActivityLogUrl || '';
        return tpl.replace('__EVENT_ID__', encodeURIComponent(String(eventId)));
    }

    function eventDetailSyncActivityLogLinkVisibility(data) {
        var wrap = $id('eventDetailActivityLogWrap');
        if (!wrap) return;
        var show = !!(C.currentUserIsAdmin && data && data.id && data.event_type === 'marcacao' && !(data.visit || data.lead) && !crmPrivacyLockedUi);
        wrap.classList.toggle('d-none', !show);
    }

    function openEventDetailActivityLogModal() {
        var eventId = ($id('eventDetailEditId') && $id('eventDetailEditId').value) || '';
        eventId = String(eventId || '').trim();
        if (!eventId) return;

        var modalEl = $id('eventDetailActivityLogModal');
        var bodyEl = $id('eventDetailActivityLogBody');
        if (!modalEl || !bodyEl || typeof bootstrap === 'undefined') return;

        bodyEl.innerHTML = '<p class="text-muted text-center py-3 mb-0"><span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>A carregar…</p>';
        bootstrap.Modal.getOrCreateInstance(modalEl).show();

        fetch(eventDetailActivityLogUrl(eventId), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then(function(r) {
                return r.json().then(function(res) {
                    if (!r.ok) {
                        throw new Error(res.message || res.error || 'Erro ao carregar logs.');
                    }
                    return res;
                });
            })
            .then(function(res) {
                bodyEl.innerHTML = (res && res.html) ? res.html : '<p class="text-muted text-center py-3 mb-0">Nenhuma atividade registada.</p>';
            })
            .catch(function(err) {
                var msg = (err && err.message) ? String(err.message).replace(/</g, '&lt;') : 'Erro ao carregar logs.';
                bodyEl.innerHTML = '<p class="text-danger text-center py-3 mb-0">' + msg + '</p>';
            });
    }

    function eventDetailOcBindFormOnce() {
        if (eventDetailOcFormBound) return;
        eventDetailOcFormBound = true;
        var mem = $id('eventDetailOcMember');
        if (mem) {
            mem.addEventListener('change', function() {
                if (eventDetailOcHydrating) return;
                $id('eventDetailEditUserId').value = this.value || '';
                syncEventDetailCalendarEventToSelectedMember();
                eventDetailTrustServicesSumForDuration = false;
                eventDetailOcReloadServicesForMember(this.value || '', function() {
                    var beforeCount = eventDetailSelectedServices.length;
                    var retained = agendaRetainSelectedServicesOfferedByFlat(
                        eventDetailSelectedServices,
                        eventDetailOcServicesFlat
                    );
                    eventDetailSelectedServices = retained.kept;
                    if (retained.dropped > 0 || eventDetailSelectedServices.length !== beforeCount) {
                        eventDetailMarkServiceListMutated();
                    }
                    agendaToastDroppedServicesOnMemberChange(retained.dropped);
                    eventDetailOcShowServicePicker = eventDetailSelectedServices.length === 0;
                    eventDetailOcRenderSelectedServices();
                    EventDetail.updateTotal();
                    EventDetail.updateEndTime();
                    updateEventDetailOutOfHoursWarning();
                }, { eventId: String($id('eventDetailEditId').value || '') });
            });
        }
        var timeSel = $id('eventDetailOcTime');
        if (timeSel) {
            timeSel.addEventListener('change', function() {
                eventDetailOcSyncHiddenFromPickers();
                updateEventDetailOutOfHoursWarning();
            });
            timeSel.addEventListener('input', function() {
                eventDetailOcSyncHiddenFromPickers();
                updateEventDetailOutOfHoursWarning();
            });
        }
        var svcEl = $id('eventDetailOcService');
        if (svcEl) {
            svcEl.addEventListener('change', function() {
                var raw = (this.value || '').trim();
                if (!raw) return;
                var svc = agendaOcFindFlatServiceEntry(eventDetailOcServicesFlat, raw);
                if (!svc) return;
                if (eventDetailSelectedServices.some(function(s) {
                    return String(s.service_id) === String(svc.service_id) && String(s.service_option_id || '') === String(svc.service_option_id || '');
                })) {
                    showToast('Serviço já adicionado.', 'warning');
                } else {
                    eventDetailMarkServiceListMutated();
                    eventDetailSelectedServices.push({
                        service_id: svc.service_id,
                        service_option_id: svc.service_option_id || '',
                        name: svc.name || '',
                        duration: parseInt(svc.duration, 10) || 60,
                        price: parseFloat(svc.price) || 0,
                        original_price: svc.original_price != null ? svc.original_price : (parseFloat(svc.price) || 0),
                        formatted_duration: svc.formatted_duration || ((parseInt(svc.duration, 10) || 60) + ' min'),
                        formatted_price: svc.formatted_price || ((parseFloat(svc.price) || 0).toFixed(2).replace('.', ',') + ' €'),
                        category_id: svc.category_id != null ? svc.category_id : null,
                        category_name: svc.category_name || '',
                        available_extras: svc.available_extras || [],
                        fees: Array.isArray(svc.fees) ? svc.fees.map(function(f) {
                            return {
                                fee_id: f.fee_id != null ? f.fee_id : f.id,
                                name: f.name,
                                price: parseFloat(f.price) || 0,
                                formatted_price: f.formatted_price || ''
                            };
                        }) : [],
                        extras: []
                    });
                    eventDetailOcShowServicePicker = false;
                    eventDetailOcRenderSelectedServices();
                    EventDetail.updateTotal();
                    EventDetail.updateEndTime();
                }
                this.value = '';
                if (eventDetailOcChoicesInstances.service && typeof eventDetailOcChoicesInstances.service.setChoiceByValue === 'function') {
                    try { eventDetailOcChoicesInstances.service.setChoiceByValue(''); } catch (e) { /* ignore */ }
                }
            });
        }
        var addMore = $id('eventDetailOcAddMoreServicesBtn');
        if (addMore) {
            addMore.addEventListener('click', function() {
                eventDetailOcShowServicePicker = true;
                eventDetailOcApplyServiceFieldVisibility();
                var ch = eventDetailOcChoicesInstances.service;
                var selWrap = $id('eventDetailOcServiceSelectWrap');
                setTimeout(function() {
                    if (ch && typeof ch.showDropdown === 'function') {
                        try { ch.showDropdown(true); return; } catch (e) { /* ignore */ }
                    }
                    var inner = selWrap && selWrap.querySelector('.choices__inner');
                    if (inner) inner.click();
                }, 0);
            });
        }
        var showNewBtn = $id('eventDetailOcShowNewClientBtn');
        if (showNewBtn) showNewBtn.addEventListener('click', function() { eventDetailOcShowNewClientMode(); });
        var cancelNewBtn = $id('eventDetailOcCancelNewClientBtn');
        if (cancelNewBtn) cancelNewBtn.addEventListener('click', function() { eventDetailOcShowClientSearchMode(); });
        var eventDetailExistingCard = $id('eventDetailOcClientSearchMode');
        if (eventDetailExistingCard) {
            eventDetailExistingCard.addEventListener('focusin', function() { eventDetailOcSetClientChoiceActive('existing'); });
            eventDetailExistingCard.addEventListener('click', function() { eventDetailOcSetClientChoiceActive('existing'); });
        }
        var eventDetailNewForm = $id('eventDetailOcClientNewMode');
        if (eventDetailNewForm) {
            eventDetailNewForm.addEventListener('focusin', function() { eventDetailOcSetClientChoiceActive('new'); });
        }
        var cedit = $id('eventDetailOcClientEditBtn');
        if (cedit) cedit.addEventListener('click', function() { eventDetailOcEnterClientSearchMode(); });
        var ceditCancel = $id('eventDetailOcClientCancelEditBtn');
        if (ceditCancel) ceditCancel.addEventListener('click', function() { eventDetailOcCancelClientEdit(); });
        agendaOcBindClientDetailsToggle('eventDetailOc');
        agendaOcBindClientAllergiesIcon('eventDetailOc');
        var eventDetailOcProfileFieldBind = [
            { field: 'name', text: 'eventDetailOcClientSelectedName', input: 'eventDetailOcClientNameInput' },
            { field: 'phone', add: 'eventDetailOcClientPhoneAddBtn', text: 'eventDetailOcClientSelectedPhone', input: 'eventDetailOcClientPhoneInput' },
            { field: 'email', add: 'eventDetailOcClientEmailAddBtn', text: 'eventDetailOcClientSelectedEmail', input: 'eventDetailOcClientEmailInput' },
            { field: 'birth_date', add: 'eventDetailOcClientBirthDateAddBtn', text: 'eventDetailOcClientSelectedBirthDate', input: 'eventDetailOcClientBirthDateInput' },
            { field: 'nif', add: 'eventDetailOcClientNifAddBtn', text: 'eventDetailOcClientSelectedNif', input: 'eventDetailOcClientNifInput' },
            { field: 'origem', add: 'eventDetailOcClientOrigemAddBtn', text: 'eventDetailOcClientSelectedOrigem', input: 'eventDetailOcClientOrigemInput' },
            { field: 'profissao', add: 'eventDetailOcClientProfissaoAddBtn', text: 'eventDetailOcClientSelectedProfissao', input: 'eventDetailOcClientProfissaoInput' },
            { field: 'nationality', add: 'eventDetailOcClientNationalityAddBtn', text: 'eventDetailOcClientSelectedNationality', input: 'eventDetailOcClientNationalityInput' },
            { field: 'preferred_schedule', add: 'eventDetailOcClientPreferredScheduleAddBtn', text: 'eventDetailOcClientSelectedPreferredSchedule', input: 'eventDetailOcClientPreferredScheduleInput' },
            { field: 'allergies', add: 'eventDetailOcClientAllergiesAddBtn', text: 'eventDetailOcClientSelectedAllergies', input: 'eventDetailOcClientAllergiesInput' }
        ];
        eventDetailOcProfileFieldBind.forEach(function(cfg) {
            var start = function() { eventDetailOcStartProfileInlineEdit(cfg.field); };
            var addBtn = cfg.add ? $id(cfg.add) : null;
            var textEl = $id(cfg.text);
            var input = $id(cfg.input);
            if (addBtn) addBtn.addEventListener('click', start);
            if (textEl) {
                textEl.addEventListener('click', function() {
                    if (textEl.classList.contains('d-none') || textEl.classList.contains('agenda-oc-client-panel__value-text--readonly')) return;
                    start();
                });
                textEl.addEventListener('keydown', function(ev) {
                    if (ev.key !== 'Enter' && ev.key !== ' ') return;
                    if (textEl.classList.contains('d-none') || textEl.classList.contains('agenda-oc-client-panel__value-text--readonly')) return;
                    ev.preventDefault();
                    start();
                });
            }
            if (input) {
                input.addEventListener('keydown', function(ev) {
                    if (ev.key === 'Enter') {
                        ev.preventDefault();
                        eventDetailOcSaveProfileInlineField(cfg.field);
                    } else if (ev.key === 'Escape') {
                        ev.preventDefault();
                        ev.stopPropagation();
                        if (eventDetailOcClientProfileSaving) return;
                        eventDetailOcSetClientProfileEditMode(false);
                    }
                });
                if (cfg.field === 'origem' || cfg.field === 'preferred_schedule') {
                    input.addEventListener('change', function() {
                        eventDetailOcSaveProfileInlineField(cfg.field);
                    });
                }
            }
        });
        var ceditNif = $id('eventDetailOcClientNifEditBtn');
        if (ceditNif) ceditNif.addEventListener('click', function() { eventDetailOcStartClientNifEdit(); });
        var nifSaveBtn = $id('eventDetailOcClientNifSaveBtn');
        if (nifSaveBtn) nifSaveBtn.addEventListener('click', function() { eventDetailOcSaveClientNifInline(); });
        var nifCancelBtn = $id('eventDetailOcClientNifCancelBtn');
        if (nifCancelBtn) nifCancelBtn.addEventListener('click', function() { eventDetailOcCancelClientNifEdit(); });
        var nifInput = $id('eventDetailOcClientNifInput');
        if (nifInput) {
            nifInput.addEventListener('blur', function() {
                if (!eventDetailOcClientNifEditing || eventDetailOcClientNifSaving) return;
                var card = $id('eventDetailOcClientSelectedCard');
                if (card && card.classList.contains('agenda-oc-client-selected-card--panel')) return;
                var value = String(nifInput.value || '').trim();
                var current = String((eventDetailSelectedClient && eventDetailSelectedClient.nif) || '').trim();
                if (value === current) {
                    eventDetailOcCancelClientNifEdit();
                }
            });
        }
        if (!eventDetailOcClientChangeBound) {
            eventDetailOcClientChangeBound = true;
            $id('eventDetailOcClient').addEventListener('change', function() {
                var id = (this.value || '').trim();
                if (!id) {
                    eventDetailSelectedClient = null;
                    return;
                }
                fetch(agendaClientsUrl + '?client_id=' + encodeURIComponent(id), { headers: { 'Accept': 'application/json' } })
                    .then(function(r) { return r.json(); })
                    .then(function(clients) {
                        if (clients && clients[0]) eventDetailOcApplyClientFromApi(clients[0]);
                    })
                    .catch(function() { /* ignore */ });
            });
        }
        var ncBtn = $id('eventDetailOcNewClientSubmit');
        if (ncBtn) {
            ncBtn.addEventListener('click', function() {
                var name = ($id('eventDetailOcNewClientName') && $id('eventDetailOcNewClientName').value || '').trim();
                var email = ($id('eventDetailOcNewClientEmail') && $id('eventDetailOcNewClientEmail').value || '').trim();
                var nif = ($id('eventDetailOcNewClientNif') && $id('eventDetailOcNewClientNif').value || '').trim();
                var birthDate = ($id('eventDetailOcNewClientBirthDate') && $id('eventDetailOcNewClientBirthDate').value || '').trim();
                var newMode = $id('eventDetailOcClientNewMode');
                var iti = newMode && newMode._agendaPhoneIti;
                if (!agendaAssertClientFullName(name)) {
                    return;
                }
                if (nif !== '' && !/^\d{9}$/.test(nif)) {
                    showToast('O NIF deve ter 9 dígitos.', 'error');
                    return;
                }
                if (birthDate !== '' && !/^\d{4}-\d{2}-\d{2}$/.test(birthDate)) {
                    showToast('Indique uma data de nascimento válida.', 'error');
                    return;
                }
                if (!iti) {
                    eventDetailOcInitNewClientPhoneIntl();
                    iti = newMode && newMode._agendaPhoneIti;
                }
                if (!iti) {
                    showToast('Campo de telemóvel indisponível. Recarregue a página.', 'error');
                    return;
                }
                iti.promise.then(function() {
                    if (!iti.isValidNumber()) {
                        showToast('Indique um número de telemóvel válido para o país selecionado (ex.: 9 dígitos em Portugal).', 'error');
                        return;
                    }
                    var phone = iti.getNumber();
                    var btn = $id('eventDetailOcNewClientSubmit');
                    btn.disabled = true;
                    var origTxt = btn.textContent;
                    btn.textContent = 'A criar…';
                    fetch(agendaClientsUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                        body: JSON.stringify({
                            name: name,
                            email: email || null,
                            phone: phone,
                            nif: nif || null,
                            birth_date: birthDate || null
                        })
                    })
                        .then(function(r) {
                            return r.json().then(function(data) {
                                if (!r.ok) {
                                    throw new Error(agendaStoreClientCreateErrorMessage(data));
                                }
                                return data;
                            });
                        })
                        .then(function(client) {
                            btn.disabled = false;
                            btn.textContent = origTxt;
                            eventDetailOcShowClientSearchMode();
                            eventDetailOcApplyClientFromApi(client);
                            if (eventDetailOcChoicesInstances.client) {
                                var label = agendaOcClientSearchChoiceLabel(client);
                                eventDetailOcChoicesInstances.client.setChoices([{ value: String(client.id), label: label }], 'value', 'label', true);
                                try { eventDetailOcChoicesInstances.client.setChoiceByValue(String(client.id)); } catch (e) { /* ignore */ }
                            }
                            showToast('Cliente criado com sucesso.', 'success');
                        })
                        .catch(function(err) {
                            btn.disabled = false;
                            btn.textContent = origTxt;
                            showToast(err.message || 'Erro ao criar cliente.', 'error');
                        });
                }).catch(function() {
                    showToast('Não foi possível validar o número. Verifique a ligação e tente de novo.', 'error');
                });
            });
        }
        var viewLogsBtn = $id('eventDetailViewLogsBtn');
        if (viewLogsBtn && !viewLogsBtn.dataset.bound) {
            viewLogsBtn.dataset.bound = '1';
            viewLogsBtn.addEventListener('click', function() {
                openEventDetailActivityLogModal();
            });
        }
    }

    const EventDetail = {};

    EventDetail.renderSelectedServices = function() {
        eventDetailOcRenderSelectedServices();
    };

    EventDetail.openAddExtrasQuickMenu = function(evt, idx) {
        var item = eventDetailSelectedServices[idx];
        if (!item || !item.available_extras || !item.available_extras.length) return;
        var addedIds = (item.extras || []).map(function(e) { return e.id; });
        var toShow = item.available_extras.filter(function(e) { return addedIds.indexOf(e.id) === -1; });
        if (!toShow.length) {
            showToast('Não há mais extras disponíveis para este serviço.', 'info');
            return;
        }
        var popup = $id('eventDetailAddExtrasQuickMenu');
        if (!popup) return;
        var host = agendaEventDetailEditHostEl();
        if (host) host.appendChild(popup);
        function hide() {
            popup.classList.remove('is-open');
            popup.innerHTML = '';
            document.removeEventListener('click', ch);
            document.removeEventListener('keydown', eh);
        }
        function ch(e) { if (popup.contains(e.target)) return; hide(); }
        function eh(e) { if (e.key === 'Escape') { e.stopPropagation(); hide(); } }
        popup.innerHTML = '<div class="edit-service-header"><h6>Adicionar extra</h6><button type="button" class="edit-service-close" aria-label="Fechar"><i class="bi bi-x-lg"></i></button></div><div class="edit-service-body"><div class="list-group list-group-flush" id="eventDetailAddExtrasList"></div></div>';
        popup.querySelector('.edit-service-close').addEventListener('click', hide);
        var list = $id('eventDetailAddExtrasList');
        toShow.forEach(function(ex) {
            var a = document.createElement('a');
            a.href = '#';
            a.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center';
            a.innerHTML = '<span>' + (ex.name || '').replace(/</g, '&lt;') + '</span><span class="small text-muted">' + (ex.formatted_price || ex.price + ' €') + ' · ' + (ex.formatted_duration || ex.duration + ' min') + '</span>';
            a.addEventListener('click', function(e) {
                e.preventDefault();
                if (!eventDetailSelectedServices[idx].extras) eventDetailSelectedServices[idx].extras = [];
                eventDetailMarkServiceListMutated();
                var qPrice = parseFloat(ex.price) || 0;
                eventDetailSelectedServices[idx].extras.push({
                    id: ex.id,
                    name: ex.name,
                    duration: ex.duration || 0,
                    price: qPrice,
                    original_price: qPrice,
                    formatted_duration: ex.formatted_duration || (ex.duration || 0) + ' min',
                    formatted_price: ex.formatted_price || (qPrice.toFixed(2).replace('.', ',') + ' €')
                });
                hide();
                EventDetail.renderSelectedServices();
                EventDetail.updateTotal();
                EventDetail.updateEndTime();
            });
            list.appendChild(a);
        });
        popup.classList.add('is-open');
        var rect = evt.target.closest('button')?.getBoundingClientRect() || { left: evt.clientX, bottom: evt.clientY };
        var offset = 8;
        var left;
        var top;
        if (host) {
            var hr = host.getBoundingClientRect();
            left = rect.left - hr.left + host.scrollLeft;
            top = (rect.bottom !== undefined ? rect.bottom : evt.clientY) + offset - hr.top + host.scrollTop;
        } else {
            left = rect.left || 0;
            top = (rect.bottom !== undefined ? rect.bottom : evt.clientY) + offset;
        }
        popup.style.left = (left || 0) + 'px';
        popup.style.top = (top || 0) + 'px';
        setTimeout(function() { document.addEventListener('click', ch); document.addEventListener('keydown', eh); }, 0);
    }

    EventDetail.updateTotal = function() {
        var total = eventDetailCheckoutSubtotal();
        var totalText = total.toFixed(2).replace('.', ',') + ' €';
        var totalPriceEl = $id('eventDetailTotalPrice');
        if (totalPriceEl) {
            totalPriceEl.textContent = totalText;
        }
        eventDetailOcRenderFeesList();
        eventDetailSyncOffcanvasPaymentSummary(total);
        if (eventDetailCurrentData) {
            setEventDetailPaymentAndReadOnly(
                eventDetailExistingSale,
                eventDetailCurrentData.event_type || 'marcacao',
                eventDetailSelectedServices.length
            );
        }
    }

    function eventDetailMoney(amount) {
        return (Math.max(0, parseFloat(amount) || 0)).toFixed(2).replace('.', ',') + ' €';
    }

    function eventDetailSumSalesByScope(scope) {
        var inv = (eventDetailCurrentData && eventDetailCurrentData.sales_invoices) || [];
        var sum = 0;
        for (var i = 0; i < inv.length; i++) {
            if (inv[i] && inv[i].scope === scope) {
                sum += Math.max(0, parseFloat(inv[i].amount) || 0);
            }
        }
        return Math.round(sum * 100) / 100;
    }

    function eventDetailPrepagamentoPaidAmount() {
        var booking = Math.max(0, parseFloat(eventDetailBookingPaidAmount) || 0);
        var sales = eventDetailSumSalesByScope('booking_reserva');
        return Math.max(booking, sales);
    }

    function eventDetailCaixaPaidAmount() {
        return eventDetailSumSalesByScope('caixa_liquidacao');
    }

    // Valor em dívida da marcação. Enquanto não há edições por gravar usa-se o amount_due do
    // servidor (respeita descontos e estados de fatura anulada/liquidada); assim que serviços/extras
    // são alterados no offcanvas, recalcula-se em tempo real a partir da seleção atual.
    function eventDetailEffectiveAmountDueEur() {
        var serverDue = parseFloat(eventDetailCurrentData && eventDetailCurrentData.amount_due);
        if (!eventDetailServicesMutated && Number.isFinite(serverDue) && serverDue >= 0) {
            return Math.max(0, serverDue);
        }
        var subtotal = eventDetailCheckoutSubtotal();
        var prepaid = eventDetailPrepagamentoPaidAmount();
        var caixaPaid = eventDetailCaixaPaidAmount();
        return Math.max(0, subtotal - prepaid - caixaPaid);
    }

    function eventDetailSyncOffcanvasPaymentSummary(total) {
        var totalMain = $id('eventDetailTotalMain');
        var reservaSummary = $id('eventDetailReservaSummary');
        var pagoSummary = $id('eventDetailPagoSummary');
        var reservaSummaryText = $id('eventDetailReservaSummaryText');
        var pagoSummaryText = $id('eventDetailPagoSummaryText');
        if (!totalMain || !reservaSummary || !pagoSummary) {
            return;
        }

        if (!canProcessPayments) {
            reservaSummary.classList.add('d-none');
            pagoSummary.classList.add('d-none');
            totalMain.classList.remove('d-none');
            totalMain.classList.remove('has-prefix-sep');
            var totalPriceEl = $id('eventDetailTotalPrice');
            if (totalPriceEl) {
                totalPriceEl.textContent = eventDetailMoney(total);
            }
            return;
        }

        var prepagamentoPaid = eventDetailPrepagamentoPaidAmount();
        var caixaPaid = eventDetailCaixaPaidAmount();
        var invoiceSettled = !!(eventDetailCurrentData && eventDetailCurrentData.invoice_settled);
        // «Falta pagar» usa a mesma fonte que o botão de pagamento e o modal, para nunca divergirem.
        var remainingDue = eventDetailEffectiveAmountDueEur();

        totalMain.classList.remove('d-none');
        reservaSummary.classList.add('d-none');
        pagoSummary.classList.add('d-none');

        if (invoiceSettled) {
            if (prepagamentoPaid > 0.00001 && caixaPaid > 0.00001) {
                pagoSummary.classList.remove('d-none');
                if (pagoSummaryText) {
                    pagoSummaryText.innerHTML = 'Pré-pagamento <span class="fw-semibold text-body" id="eventDetailReservaAmountPaid">'
                        + eventDetailMoney(prepagamentoPaid) + '</span> &bull; Pagamento final <span class="fw-semibold text-body" id="eventDetailPagoAmount">'
                        + eventDetailMoney(caixaPaid) + '</span>';
                }
            } else if (prepagamentoPaid > 0.00001) {
                pagoSummary.classList.remove('d-none');
                if (pagoSummaryText) {
                    pagoSummaryText.innerHTML = 'Pré-pagamento <span class="fw-semibold text-body" id="eventDetailReservaAmountPaid">'
                        + eventDetailMoney(prepagamentoPaid) + '</span>';
                }
            }
            totalMain.classList.toggle('has-prefix-sep', !pagoSummary.classList.contains('d-none'));
            return;
        }

        if (prepagamentoPaid > 0.00001) {
            reservaSummary.classList.remove('d-none');
            if (reservaSummaryText) {
                reservaSummaryText.innerHTML = 'Pré-pagamento <span class="fw-semibold text-body" id="eventDetailReservaAmount">'
                    + eventDetailMoney(prepagamentoPaid) + '</span> &bull; Falta pagar <span class="fw-semibold text-body" id="eventDetailFaltaPagarAmount">'
                    + eventDetailMoney(remainingDue) + '</span>';
            }
        }
        totalMain.classList.toggle('has-prefix-sep', !reservaSummary.classList.contains('d-none') || !pagoSummary.classList.contains('d-none'));
    }

    EventDetail.updateEndTime = function() {
        var startStr = $id('eventDetailEditStart').value;
        if (!startStr) return;
        var totalDur = eventDetailEffectiveDurationMinutes();
        var start = parseAgendaLocalDateTime(startStr);
        if (!start || isNaN(start.getTime())) return;
        var end = new Date(start.getTime() + totalDur * 60 * 1000);
        $id('eventDetailEditStart').value = agendaFormatLocalDateTimeForInput(start);
        $id('eventDetailEditEnd').value = agendaFormatLocalDateTimeForInput(end);
        updateEventDetailOutOfHoursWarning();
    }

    var eventDetailEditServiceIndex = -1;
    EventDetail.openEditQuickMenu = function(evt, idx) {
        eventDetailEditServiceIndex = idx;
        var item = eventDetailSelectedServices[idx];
        if (!item) return;
        var popup = $id('novaMarcacaoEditServiceQuickMenu');
        if (!popup) return;
        function hide() { popup.classList.remove('is-open'); popup.innerHTML = ''; document.removeEventListener('click', ch); document.removeEventListener('keydown', eh); window._hideEditServiceQuickMenu = null; }
        window._hideEditServiceQuickMenu = hide;
        function ch(e) { if (popup.contains(e.target)) return; hide(); }
        function eh(e) { if (e.key === 'Escape') { e.stopPropagation(); hide(); } }
        var host = agendaEventDetailEditHostEl();
        if (host) host.appendChild(popup);
        popup.innerHTML = '<div class="edit-service-header"><h6>Alterar opções do serviço</h6><button type="button" class="edit-service-close" aria-label="Fechar"><i class="bi bi-x-lg"></i></button></div>' +
            '<div class="edit-service-body"><div class="mb-2"><label class="form-label small">Duração (minutos)</label><input type="number" class="form-control form-control-sm edDur" min="1" value="' + (item.duration || '') + '"></div>' +
            '<div class="mb-0"><label class="form-label small">Preço (€)</label><input type="number" class="form-control form-control-sm edPrice" min="0" step="0.01" value="' + (item.price != null ? item.price : '') + '"></div></div>' +
            '<div class="edit-service-footer"><button type="button" class="btn btn-light btn-sm edCancel">Cancelar</button><button type="button" class="btn btn-primary btn-sm edSave">Guardar</button></div>';
        popup.querySelector('.edit-service-close').addEventListener('click', hide);
        popup.querySelector('.edCancel').addEventListener('click', hide);
        popup.querySelector('.edSave').addEventListener('click', function() {
            var d = parseInt(popup.querySelector('.edDur').value, 10);
            var p = parseFloat(popup.querySelector('.edPrice').value);
            if (eventDetailSelectedServices[idx]) {
                eventDetailMarkServiceListMutated();
                if (!isNaN(d) && d > 0) eventDetailSelectedServices[idx].duration = d;
                if (!isNaN(p) && p >= 0) { eventDetailSelectedServices[idx].price = p; eventDetailSelectedServices[idx].formatted_price = p.toFixed(2).replace('.', ',') + ' €'; }
                eventDetailSelectedServices[idx].formatted_duration = (eventDetailSelectedServices[idx].duration || 0) + ' min';
                EventDetail.renderSelectedServices();
                EventDetail.updateTotal();
                EventDetail.updateEndTime();
            }
            hide();
        });
        var rect = evt.target.closest('button')?.getBoundingClientRect() || { left: evt.clientX, bottom: evt.clientY };
        var offset = 8;
        requestAnimationFrame(function() {
            popup.classList.add('is-open');
            var popupRect = popup.getBoundingClientRect();
            var panel = agendaEventDetailEditHostEl();
            var left;
            var top;
            var vw;
            var vh;
            if (panel) {
                var pr = panel.getBoundingClientRect();
                left = (rect.left || evt.clientX) - pr.left + panel.scrollLeft;
                top = (rect.bottom !== undefined ? rect.bottom : evt.clientY) + offset - pr.top + panel.scrollTop;
                vw = panel.clientWidth;
                vh = panel.clientHeight;
            } else {
                left = rect.left || evt.clientX;
                top = (rect.bottom !== undefined ? rect.bottom : evt.clientY) + offset;
                vw = window.innerWidth;
                vh = window.innerHeight;
            }
            var maxLeft = vw - popupRect.width - offset;
            var maxTop = vh - popupRect.height - offset;
            left = Math.max(offset, Math.min(left, maxLeft));
            top = Math.max(offset, Math.min(top, maxTop));
            popup.style.left = left + 'px';
            popup.style.top = top + 'px';
        });
        setTimeout(function() { document.addEventListener('click', ch); document.addEventListener('keydown', eh); }, 0);
    }

    EventDetail.deleteService = function(idx) {
        if (typeof window._hideEditServiceQuickMenu === 'function') { window._hideEditServiceQuickMenu(); window._hideEditServiceQuickMenu = null; }
        eventDetailMarkServiceListMutated();
        eventDetailSelectedServices.splice(idx, 1);
        if (!eventDetailSelectedServices.length) eventDetailOcShowServicePicker = true;
        EventDetail.renderSelectedServices();
        EventDetail.updateTotal();
        EventDetail.updateEndTime();
    }
    /** Nova marcação em offcanvas + Choices (ver #agendaMarcacaoTestOffcanvas). */
    var agendaOcChoicesInstances = { client: null, service: null, member: null };
    var agendaOcServicesFlat = [];
    var agendaOcSelectedServices = [];
    /** Com serviços já escolhidos: se false, o select fica oculto até clicar em «Adicionar serviços». */
    var agendaOcShowServicePicker = true;
    var agendaOcTestFormBound = false;
    var agendaOcSubmitDefaultHtml = '';
    var agendaOcDateFlatpickr = null;
    var agendaOcClientSearchTimer = null;
    var agendaOcClientRemoteSearchBound = false;
    var agendaOcClientChangeBound = false;
    /** Dados do cliente escolhido no offcanvas (avatar, nome, telefone no cartão). */
    var agendaOcSelectedClient = null;
    var agendaOcClientNifEditing = false;
    var agendaOcClientNifSaving = false;

    function agendaOcCommonChoicesOpts() {
        return {
            searchEnabled: true,
            itemSelectText: '',
            shouldSort: false,
            searchPlaceholderValue: 'Pesquisar…'
        };
    }

    function agendaOcEscapeHtml(text) {
        return String(text == null ? '' : text)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function agendaOcFormatServicePrice(priceNum, formattedFromApi) {
        var formatted = String(formattedFromApi == null ? '' : formattedFromApi).trim();
        if (formatted !== '') {
            return formatted;
        }
        var n = parseFloat(priceNum);
        if (!isFinite(n)) {
            n = 0;
        }
        return n.toFixed(2).replace('.', ',') + ' €';
    }

    function agendaOcServiceOptionCustomPropertiesAttr(name, durPart, priceNum, formattedFromApi, parentName, categoryName) {
        try {
            var payload = {
                name: String(name == null ? '' : name).trim(),
                duration: String(durPart == null ? '' : durPart).trim(),
                price: agendaOcFormatServicePrice(priceNum, formattedFromApi),
            };
            var parent = String(parentName == null ? '' : parentName).trim();
            var category = String(categoryName == null ? '' : categoryName).trim();
            if (parent !== '') {
                payload.parent = parent;
            }
            if (category !== '') {
                payload.category = category;
            }
            return JSON.stringify(payload);
        } catch (e) {
            return '{}';
        }
    }

    function agendaOcServiceContextFromGroupLabel(groupLabel) {
        var gl = String(groupLabel == null ? '' : groupLabel).trim();
        if (!gl) return { category: '', parent: '' };
        var sep = ' — ';
        var idx = gl.indexOf(sep);
        if (idx < 0) return { category: gl, parent: '' };
        return {
            category: gl.slice(0, idx).trim(),
            parent: gl.slice(idx + sep.length).trim(),
        };
    }

    function agendaOcServiceChoiceContextLine(category, parent) {
        var cat = String(category == null ? '' : category).trim();
        var par = String(parent == null ? '' : parent).trim();
        if (cat && par) return cat + ' — ' + par;
        return par || cat;
    }

    function agendaOcServiceChoiceMetaFromData(data) {
        var cp = (data && data.customProperties) ? data.customProperties : {};
        if (typeof cp === 'string') {
            try { cp = JSON.parse(cp) || {}; } catch (e) { cp = {}; }
        }
        var parent = String(cp.parent || '').trim();
        var category = String(cp.category || '').trim();
        if ((!parent || !category) && data && data.group) {
            var fromGroup = agendaOcServiceContextFromGroupLabel(data.group.label);
            if (!parent) parent = fromGroup.parent;
            if (!category) category = fromGroup.category;
        }
        return {
            name: String(cp.name || (data && data.label) || '').trim(),
            parent: parent,
            category: category,
            duration: String(cp.duration || '').trim(),
            price: String(cp.price || '').trim(),
        };
    }

    function agendaOcServiceChoiceRowHtml(meta, opts) {
        var name = String((meta && meta.name) || '').trim();
        var parent = String((meta && meta.parent) || '').trim();
        var category = String((meta && meta.category) || '').trim();
        var duration = String((meta && meta.duration) || '').trim();
        var price = String((meta && meta.price) || '').trim();
        var contextLine = agendaOcServiceChoiceContextLine(category, parent);
        // Sempre que há contexto (variantes): o Choices não reconstrói o template ao filtrar,
        // por isso categoria/pai têm de ir no HTML desde a criação da choice (CSS esconde no browse).
        var showContext = (!opts || opts.showParent !== false) && contextLine !== '';
        var metaHtml = '';
        if (duration || price) {
            metaHtml = '<span class="agenda-oc-service-choice__meta text-nowrap flex-shrink-0 ms-2 d-inline-flex align-items-baseline gap-2">' +
                (duration
                    ? '<span class="agenda-oc-service-choice__duration">' + agendaOcEscapeHtml(duration) + '</span>'
                    : ''
                ) +
                (price
                    ? '<span class="agenda-oc-service-choice__price">' + agendaOcEscapeHtml(price) + '</span>'
                    : ''
                ) +
            '</span>';
        }
        var labelHtml = '<span class="agenda-oc-service-choice__label min-w-0 text-truncate">' + agendaOcEscapeHtml(name) + '</span>';
        if (showContext) {
            labelHtml =
                '<span class="agenda-oc-service-choice__label-wrap min-w-0">' +
                    labelHtml +
                    '<span class="agenda-oc-service-choice__parent small text-muted text-truncate">' +
                        agendaOcEscapeHtml(contextLine) +
                    '</span>' +
                '</span>';
        }
        return '<span class="agenda-oc-service-choice d-flex justify-content-between align-items-baseline gap-2 w-100">' +
            labelHtml +
            metaHtml +
        '</span>';
    }

    function agendaOcAddChoicesClasses(el, classes) {
        var arr = Array.isArray(classes) ? classes : [classes];
        arr.forEach(function(c) {
            if (c) {
                el.classList.add(c);
            }
        });
    }

    function agendaOcServiceChoiceTemplate(templateOptions, data, itemSelectText) {
        var cn = templateOptions.classNames;
        var rawValue = typeof data.value === 'string' ? data.value : String(data.value || '');
        var div = document.createElement('div');
        div.id = data.elementId || '';
        agendaOcAddChoicesClasses(div, cn.item);
        agendaOcAddChoicesClasses(div, cn.itemChoice);
        div.innerHTML = agendaOcServiceChoiceRowHtml(agendaOcServiceChoiceMetaFromData(data));
        if (data.selected) {
            agendaOcAddChoicesClasses(div, cn.selectedState);
        }
        if (data.placeholder) {
            agendaOcAddChoicesClasses(div, cn.placeholder);
        }
        div.setAttribute('role', data.group ? 'treeitem' : 'option');
        div.dataset.choice = '';
        div.dataset.id = String(data.id != null ? data.id : '');
        div.dataset.value = rawValue;
        if (itemSelectText) {
            div.dataset.selectText = itemSelectText;
        }
        if (data.group) {
            div.dataset.groupId = String(data.group.id != null ? data.group.id : '');
        }
        if (data.disabled) {
            agendaOcAddChoicesClasses(div, cn.itemDisabled);
            div.dataset.choiceDisabled = '';
            div.setAttribute('aria-disabled', 'true');
        } else {
            agendaOcAddChoicesClasses(div, cn.itemSelectable);
            div.dataset.choiceSelectable = '';
            div.setAttribute('aria-selected', data.selected ? 'true' : 'false');
        }
        return div;
    }

    function agendaOcServiceItemTemplate(templateOptions, data) {
        var cn = templateOptions.classNames;
        var rawValue = typeof data.value === 'string' ? data.value : String(data.value || '');
        var div = document.createElement('div');
        agendaOcAddChoicesClasses(div, cn.item);
        div.innerHTML = data.placeholder
            ? agendaOcEscapeHtml(templateOptions.placeholderValue || 'Selecionar serviço')
            : agendaOcServiceChoiceRowHtml(agendaOcServiceChoiceMetaFromData(data), { showParent: false });
        div.dataset.item = '';
        div.dataset.id = String(data.id != null ? data.id : '');
        div.dataset.value = rawValue;
        if (this._isSelectElement) {
            div.setAttribute('aria-selected', 'true');
            div.setAttribute('role', 'option');
        }
        if (data.placeholder) {
            div.classList.add(cn.placeholder);
            div.dataset.placeholder = '';
        }
        agendaOcAddChoicesClasses(div, data.highlighted ? cn.highlightedState : cn.itemSelectable);
        return div;
    }

    function agendaOcServiceChoicesOpts() {
        var o = agendaOcCommonChoicesOpts();
        o.allowHTML = true;
        // Default do Choices (threshold 0.6) é demasiado “fuzzy” e devolve falsos positivos.
        o.fuseOptions = {
            includeScore: true,
            threshold: 0.28,
            ignoreLocation: true,
        };
        o.callbackOnCreateTemplates = function(templateOptions) {
            return {
                choice: agendaOcServiceChoiceTemplate,
                item: agendaOcServiceItemTemplate,
            };
        };
        return o;
    }

    /** Mostra o serviço pai nas variantes só enquanto há texto na pesquisa (CSS). */
    function agendaOcBindServiceChoicesFilterParent(selectEl) {
        if (!selectEl || selectEl.dataset.agendaOcParentFilterBound === '1') {
            return;
        }
        selectEl.dataset.agendaOcParentFilterBound = '1';
        var sync = function(ev) {
            var wrap = selectEl.closest('.choices');
            if (!wrap) return;
            var q = '';
            if (ev && ev.type === 'search' && ev.detail && ev.detail.value != null) {
                q = String(ev.detail.value).trim();
            } else {
                var input = wrap.querySelector('input.choices__input');
                q = input ? String(input.value || '').trim() : '';
            }
            wrap.classList.toggle('agenda-oc-service-choices--filtering', q.length > 0);
        };
        selectEl.addEventListener('search', sync);
        selectEl.addEventListener('showDropdown', sync);
        selectEl.addEventListener('hideDropdown', function() {
            var wrap = selectEl.closest('.choices');
            if (wrap) wrap.classList.remove('agenda-oc-service-choices--filtering');
        });
    }

    function agendaOcInitServiceChoices(selectEl) {
        var inst = new Choices(selectEl, agendaOcServiceChoicesOpts());
        agendaOcBindServiceChoicesFilterParent(selectEl);
        return inst;
    }

    /** Cliente no offcanvas: resultados via API (?q=), não lista completa no DOM. */
    function agendaOcClientChoicesOpts() {
        var o = agendaOcCommonChoicesOpts();
        o.searchChoices = false;
        o.searchFloor = 1;
        o.searchResultLimit = 50;
        o.placeholder = true;
        o.placeholderValue = 'Pesquisar cliente';
        o.searchPlaceholderValue = 'Pesquisar Nome, Telemóvel, Email...';
        o.noResultsText = 'Nenhum cliente encontrado.';
        return o;
    }

    function agendaOcOnClientSearchEvent(ev) {
        var inst = agendaOcChoicesInstances.client;
        if (!inst) return;
        var q = (ev.detail && ev.detail.value != null) ? String(ev.detail.value).trim() : '';
        clearTimeout(agendaOcClientSearchTimer);
        if (!q.length) {
            return;
        }
        agendaOcClientSearchTimer = setTimeout(function() {
            fetch(agendaClientsUrl + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                .then(function(r) { return r.json(); })
                .then(function(clients) {
                    if (!agendaOcChoicesInstances.client) return;
                    var items = (clients || []).map(function(c) {
                        return { value: String(c.id), label: agendaOcClientSearchChoiceLabel(c) };
                    });
                    agendaOcChoicesInstances.client.setChoices(items, 'value', 'label', true);
                })
                .catch(function() { /* ignore */ });
        }, 300);
    }

    function agendaOcClearNewClientForm() {
        var n = $id('agendaOcNewClientName');
        var e = $id('agendaOcNewClientEmail');
        var p = $id('agendaOcNewClientPhone');
        var nif = $id('agendaOcNewClientNif');
        var birth = $id('agendaOcNewClientBirthDate');
        var newMode = $id('agendaOcClientNewMode');
        if (n) n.value = '';
        if (e) e.value = '';
        if (p) p.value = '';
        if (nif) nif.value = '';
        if (birth) {
            if (typeof window.crmFlatpickrSetValue === 'function') {
                window.crmFlatpickrSetValue(birth, '');
            } else {
                birth.value = '';
            }
        }
        if (newMode) destroyAgendaCreateClientIntl(newMode);
    }

    function agendaOcInitNewClientPhoneIntl() {
        var phoneEl = $id('agendaOcNewClientPhone');
        var newMode = $id('agendaOcClientNewMode');
        if (!phoneEl || !newMode) return;
        initAgendaCreateClientIntl(phoneEl, newMode);
    }

    function agendaOcSetClientChoiceActive(which) {
        var existing = $id('agendaOcClientSearchMode');
        var neuCard = $id('agendaOcClientNewCard');
        if (existing) existing.classList.toggle('is-active', which === 'existing');
        if (neuCard) neuCard.classList.toggle('is-active', which === 'new');
    }

    function agendaOcShowClientSearchMode() {
        var neu = $id('agendaOcClientNewMode');
        var btn = $id('agendaOcShowNewClientBtn');
        var card = $id('agendaOcClientNewCard');
        var existing = $id('agendaOcClientSearchMode');
        var orSep = $id('agendaOcClientPickerOr');
        if (neu) neu.classList.add('d-none');
        if (card) card.classList.remove('is-expanded');
        if (btn) btn.setAttribute('aria-expanded', 'false');
        if (existing) existing.classList.remove('d-none');
        if (orSep) orSep.classList.remove('d-none');
        agendaOcSetClientChoiceActive('existing');
        agendaOcClearNewClientForm();
    }

    function agendaOcShowNewClientMode() {
        var neu = $id('agendaOcClientNewMode');
        var btn = $id('agendaOcShowNewClientBtn');
        var card = $id('agendaOcClientNewCard');
        var existing = $id('agendaOcClientSearchMode');
        var orSep = $id('agendaOcClientPickerOr');
        if (existing) existing.classList.add('d-none');
        if (orSep) orSep.classList.add('d-none');
        if (card) card.classList.add('is-expanded');
        if (btn) btn.setAttribute('aria-expanded', 'true');
        agendaOcSetClientChoiceActive('new');
        if (neu) {
            neu.classList.remove('d-none');
            if (typeof window.initCrmFlatpickr === 'function') {
                window.initCrmFlatpickr(neu);
            }
        }
        agendaOcInitNewClientPhoneIntl();
        setTimeout(function() {
            var n = $id('agendaOcNewClientName');
            try { if (n) n.focus(); } catch (e) { /* ignore */ }
        }, 0);
    }

    function agendaOcSetNifInlineMode(enabled) {
        var card = $id('agendaOcClientSelectedCard');
        var isPanel = !!(card && card.classList.contains('agenda-oc-client-selected-card--panel'));
        if (isPanel) {
            agendaOcClientNifEditing = false;
            return;
        }
        var disp = $id('agendaOcClientNifDisplayWrap');
        var inputWrap = $id('agendaOcClientNifInputWrap');
        if (disp) disp.classList.toggle('d-none', !!enabled);
        if (inputWrap) inputWrap.classList.toggle('d-none', !enabled);
        agendaOcClientNifEditing = !!enabled;
    }
    function agendaOcFormatBirthDateDisplay(raw) {
        return agendaFormatBirthDateWithAge(raw);
    }
    function agendaOcFillClientProfileFields(c) {
        agendaOcExitAllProfileInlineEdits('agendaOc');
        var nameEl = $id('agendaOcClientSelectedName');
        if (nameEl) {
            var nameVal = String((c && c.name) || '').trim();
            nameEl.textContent = nameVal || '…';
            nameEl.setAttribute('title', 'Clique para editar');
        }
        var nameInput = $id('agendaOcClientNameInput');
        if (nameInput && !nameInput.disabled) {
            nameInput.value = String((c && c.name) || '');
        }
        var phoneLabel = String((c && (c.formatted_phone || c.phone)) || '').trim();
        agendaOcSetProfileValueDisplay(
            $id('agendaOcClientSelectedPhone'),
            $id('agendaOcClientPhoneAddBtn'),
            phoneLabel
        );
        var heroPhone = $id('agendaOcClientHeroPhone');
        if (heroPhone) {
            heroPhone.textContent = phoneLabel || '—';
        }
        var email = String((c && c.email) || '').trim();
        agendaOcSetProfileValueDisplay(
            $id('agendaOcClientSelectedEmail'),
            $id('agendaOcClientEmailAddBtn'),
            email
        );
        var birthDisplay = '';
        if (c && c.birth_date) {
            var formatted = agendaOcFormatBirthDateDisplay(c.birth_date);
            birthDisplay = formatted === '—' ? '' : formatted;
        }
        agendaOcSetProfileValueDisplay(
            $id('agendaOcClientSelectedBirthDate'),
            $id('agendaOcClientBirthDateAddBtn'),
            birthDisplay
        );
        var nif = String((c && c.nif) || '').trim();
        agendaOcSetProfileValueDisplay(
            $id('agendaOcClientSelectedNif'),
            $id('agendaOcClientNifAddBtn'),
            nif
        );
        agendaOcSetProfileValueDisplay(
            $id('agendaOcClientSelectedOrigem'),
            $id('agendaOcClientOrigemAddBtn'),
            (c && c.origem) || ''
        );
        agendaOcSetProfileValueDisplay(
            $id('agendaOcClientSelectedProfissao'),
            $id('agendaOcClientProfissaoAddBtn'),
            (c && c.profissao) || ''
        );
        agendaOcSetProfileValueDisplay(
            $id('agendaOcClientSelectedNationality'),
            $id('agendaOcClientNationalityAddBtn'),
            (c && c.nationality) || ''
        );
        agendaOcSetProfileValueDisplay(
            $id('agendaOcClientSelectedPreferredSchedule'),
            $id('agendaOcClientPreferredScheduleAddBtn'),
            agendaOcPreferredScheduleLabel('agendaOc', c && c.preferred_schedule)
        );
        agendaOcSetClientSinceDisplay('agendaOc', c);
        var lastUpdateEl = $id('agendaOcClientSelectedLastUpdate');
        if (lastUpdateEl) {
            var lastUpdateVal = String((c && c.client_last_update) || '').trim();
            lastUpdateEl.textContent = lastUpdateVal || '—';
            lastUpdateEl.removeAttribute('title');
            if (lastUpdateVal) lastUpdateEl.setAttribute('title', lastUpdateVal);
        }
        var nifInput = $id('agendaOcClientNifInput');
        if (nifInput && !nifInput.disabled) {
            nifInput.value = agendaNifEditValue(c);
        }
        var phoneInput = $id('agendaOcClientPhoneInput');
        if (phoneInput && !phoneInput.disabled) {
            phoneInput.value = String((c && c.phone) || '');
        }
        var emailInput = $id('agendaOcClientEmailInput');
        if (emailInput && !emailInput.disabled) {
            emailInput.value = email;
        }
        var birthInput = $id('agendaOcClientBirthDateInput');
        if (birthInput && !birthInput.disabled) {
            var bd = String((c && c.birth_date) || '').trim();
            var birthVal = /^\d{4}-\d{2}-\d{2}/.test(bd) ? bd.slice(0, 10) : '';
            if (typeof window.crmFlatpickrSetValue === 'function') {
                window.crmFlatpickrSetValue(birthInput, birthVal || '');
            } else {
                birthInput.value = birthVal;
            }
        }
        var origemInput = $id('agendaOcClientOrigemInput');
        if (origemInput && !origemInput.disabled) {
            origemInput.value = String((c && c.origem) || '');
        }
        var profissaoInput = $id('agendaOcClientProfissaoInput');
        if (profissaoInput && !profissaoInput.disabled) {
            profissaoInput.value = String((c && c.profissao) || '');
        }
        var nationalityInput = $id('agendaOcClientNationalityInput');
        if (nationalityInput && !nationalityInput.disabled) {
            nationalityInput.value = String((c && c.nationality) || '');
        }
        var preferredScheduleInput = $id('agendaOcClientPreferredScheduleInput');
        if (preferredScheduleInput && !preferredScheduleInput.disabled) {
            preferredScheduleInput.value = String((c && c.preferred_schedule) || '');
        }
        agendaOcApplyClientTechnicalSheet('agendaOc', c);
        applyAgendaClientPrivacyUi('agendaOc');
    }
    var agendaOcClientProfileEditing = false;
    var agendaOcClientProfileSaving = false;
    var agendaOcInlineField = null;
    function agendaOcSetClientProfileEditMode(enabled) {
        if (!enabled) {
            agendaOcClientProfileEditing = false;
            agendaOcInlineField = null;
            agendaOcExitAllProfileInlineEdits('agendaOc');
            agendaOcFillClientProfileFields(agendaOcSelectedClient);
        }
    }
    function agendaOcStartProfileInlineEdit(fieldKey) {
        if (!agendaOcSelectedClient || !agendaOcSelectedClient.id) {
            showToast('Selecione um cliente primeiro.', 'error');
            return;
        }
        if (!agendaOcProfileFieldEditable(fieldKey)) return;
        var suffix = agendaOcProfileFieldSuffix(fieldKey);
        if (!suffix) return;
        agendaOcExitAllProfileInlineEdits('agendaOc');
        agendaOcFillClientProfileFields(agendaOcSelectedClient);
        var row = agendaOcProfileFieldRow('agendaOc', fieldKey);
        var input = $id('agendaOcClient' + suffix + 'Input');
        if (!row || !input) return;
        row.classList.add('is-editing');
        input.classList.remove('d-none');
        agendaOcClientProfileEditing = true;
        agendaOcInlineField = fieldKey;
        if (fieldKey === 'birth_date' && typeof window.initCrmFlatpickr === 'function') {
            window.initCrmFlatpickr(row);
        }
        var c = agendaOcSelectedClient || {};
        if (fieldKey === 'name') {
            input.value = String(c.name || '');
        } else if (fieldKey === 'nif') {
            input.value = agendaNifEditValue(c);
        } else if (fieldKey === 'phone') {
            input.value = agendaPhoneEditValue(c);
        } else if (fieldKey === 'email') {
            input.value = agendaEmailEditValue(c);
        } else if (fieldKey === 'birth_date') {
            var bd = String(c.birth_date || '').trim();
            var birthVal = /^\d{4}-\d{2}-\d{2}/.test(bd) ? bd.slice(0, 10) : '';
            if (typeof window.crmFlatpickrSetValue === 'function') {
                window.crmFlatpickrSetValue(input, birthVal || '');
            } else {
                input.value = birthVal;
            }
        } else if (fieldKey === 'origem') {
            agendaOcEnsureOrigemOption(input, c.origem);
        } else if (fieldKey === 'profissao') {
            input.value = String(c.profissao || '');
        } else if (fieldKey === 'nationality') {
            input.value = String(c.nationality || '');
        } else if (fieldKey === 'preferred_schedule') {
            input.value = String(c.preferred_schedule || '');
        } else if (fieldKey === 'allergies') {
            input.value = String(c.allergies || '');
        }
        setTimeout(function() {
            agendaFocusInputCaretEnd(input);
        }, 0);
    }
    function agendaOcSaveClientProfileField(payload, successMsg, opts) {
        if (!agendaOcSelectedClient || !agendaOcSelectedClient.id) {
            return Promise.reject(new Error('Selecione um cliente primeiro.'));
        }
        opts = opts || {};
        return fetch(agendaClientsUrl + '/' + encodeURIComponent(agendaOcSelectedClient.id) + '/profile', {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(payload)
        })
            .then(function(r) {
                return r.json().then(function(data) {
                    if (!r.ok) {
                        var msg = (data && data.message) ? data.message : '';
                        if (!msg && data && data.errors) {
                            var first = Object.keys(data.errors).length ? data.errors[Object.keys(data.errors)[0]] : null;
                            msg = Array.isArray(first) ? first[0] : first;
                        }
                        throw new Error(msg || 'Não foi possível atualizar o cliente.');
                    }
                    return data;
                });
            })
            .then(function(client) {
                agendaOcApplyClientFromApi(client, opts);
                if (successMsg) showToast(successMsg, 'success');
                return client;
            });
    }
        function agendaOcSaveProfileInlineField(fieldKey) {
        if (agendaOcClientProfileSaving) return;
        if (!agendaOcSelectedClient || !agendaOcSelectedClient.id) return;
        var suffix = agendaOcProfileFieldSuffix(fieldKey);
        var input = $id('agendaOcClient' + suffix + 'Input');
        if (!input) return;
        var raw = String(input.value || '').trim();
        var payload = {};
        if (fieldKey === 'name') {
            if (!agendaAssertClientFullName(raw)) {
                try { input.focus(); input.select(); } catch (e) { /* ignore */ }
                return;
            }
            payload.name = raw;
        } else if (fieldKey === 'nif') {
            if (raw !== '' && !/^\d{9}$/.test(raw)) {
                showToast('O NIF deve ter 9 dígitos.', 'error');
                try { input.focus(); input.select(); } catch (e) { /* ignore */ }
                return;
            }
            var existingNifOc = agendaNifEditValue(agendaOcSelectedClient);
            if (raw === '' && existingNifOc !== '') {
                agendaOcSetClientProfileEditMode(false);
                return;
            }
            payload.nif = raw !== '' ? raw : null;
        } else if (fieldKey === 'phone') {
            if (raw === '') {
                showToast('Indique o telemóvel.', 'error');
                try { input.focus(); } catch (e) { /* ignore */ }
                return;
            }
            payload.phone = raw;
        } else if (fieldKey === 'email') {
            payload.email = raw !== '' ? raw : null;
        } else if (fieldKey === 'birth_date') {
            if (raw !== '' && !/^\d{4}-\d{2}-\d{2}$/.test(raw)) {
                showToast('Indique uma data de nascimento válida.', 'error');
                try { input.focus(); } catch (e) { /* ignore */ }
                return;
            }
            payload.birth_date = raw || null;
        } else if (fieldKey === 'origem') {
            payload.origem = raw;
        } else if (fieldKey === 'profissao') {
            payload.profissao = raw;
        } else if (fieldKey === 'nationality') {
            payload.nationality = raw;
        } else if (fieldKey === 'preferred_schedule') {
            payload.preferred_schedule = raw !== '' ? raw : null;
        } else if (fieldKey === 'allergies') {
            payload.allergies = raw;
        } else {
            return;
        }
        var savedField = fieldKey;
        agendaOcClientProfileSaving = true;
        input.disabled = true;
        agendaOcSaveClientProfileField(payload, null, {
            preserveNewerInlineEdit: true,
            savedField: savedField
        })
            .then(function(client) {
                if (!agendaOcInlineField || agendaOcInlineField === savedField) {
                    agendaOcInlineField = null;
                    agendaOcClientProfileEditing = false;
                }
                if (client && (fieldKey === 'allergies' || Object.prototype.hasOwnProperty.call(payload, 'allergies'))) {
                    agendaSyncClientAlertsOnCalendar(client.id, agendaClientHasAlertsFromPayload(client));
                }
            })
            .catch(function(err) {
                showToast((err && err.message) ? err.message : 'Não foi possível atualizar o cliente.', 'error');
            })
            .finally(function() {
                agendaOcClientProfileSaving = false;
                input.disabled = false;
                applyAgendaClientPrivacyUi('agendaOc');
            });
    }
    function agendaOcSaveClientProfileAll() {
        if (agendaOcInlineField) {
            agendaOcSaveProfileInlineField(agendaOcInlineField);
        }
    }
    function agendaOcStartClientNifEdit() {
        if (!agendaOcSelectedClient || !agendaOcSelectedClient.id) {
            showToast('Selecione um cliente primeiro.', 'error');
            return;
        }
        var card = $id('agendaOcClientSelectedCard');
        if (card && card.classList.contains('agenda-oc-client-selected-card--panel')) {
            agendaOcStartProfileInlineEdit('nif');
            return;
        }
        var input = $id('agendaOcClientNifInput');
        if (!input) return;
        input.value = agendaNifEditValue(agendaOcSelectedClient);
        agendaOcSetNifInlineMode(true);
        setTimeout(function() {
            agendaFocusInputCaretEnd(input);
        }, 0);
    }
    function agendaOcCancelClientNifEdit() {
        if (agendaOcClientNifSaving) return;
        agendaOcSetNifInlineMode(false);
        agendaOcFillClientProfileFields(agendaOcSelectedClient);
        var nifInput = $id('agendaOcClientNifInput');
        if (nifInput) nifInput.value = agendaNifEditValue(agendaOcSelectedClient);
    }
    function agendaOcSaveClientNifInline() {
        var card = $id('agendaOcClientSelectedCard');
        if (card && card.classList.contains('agenda-oc-client-selected-card--panel')) {
            agendaOcSaveClientProfileAll();
            return;
        }
        if (agendaOcClientNifSaving) return;
        if (!agendaOcSelectedClient || !agendaOcSelectedClient.id) return;
        var input = $id('agendaOcClientNifInput');
        if (!input) return;
        var nif = String(input.value || '').trim();
        if (!/^\d{9}$/.test(nif)) {
            showToast('O NIF deve ter 9 dígitos.', 'error');
            try { input.focus(); input.select(); } catch (e) { /* ignore */ }
            return;
        }
        var saveBtn = $id('agendaOcClientNifSaveBtn');
        var cancelBtn = $id('agendaOcClientNifCancelBtn');
        agendaOcClientNifSaving = true;
        input.disabled = true;
        if (saveBtn) saveBtn.disabled = true;
        if (cancelBtn) cancelBtn.disabled = true;
        fetch(agendaClientsUrl + '/' + encodeURIComponent(agendaOcSelectedClient.id) + '/nif', {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ nif: nif })
        })
            .then(function(r) {
                return r.json().then(function(data) {
                    if (!r.ok) throw new Error((data && data.message) ? data.message : 'Não foi possível atualizar o NIF.');
                    return data;
                });
            })
            .then(function(client) {
                agendaOcApplyClientFromApi(client);
                agendaOcSetNifInlineMode(false);
                showToast('NIF atualizado com sucesso.', 'success');
            })
            .catch(function(err) {
                showToast((err && err.message) ? err.message : 'Não foi possível atualizar o NIF.', 'error');
            })
            .finally(function() {
                agendaOcClientNifSaving = false;
                input.disabled = false;
                if (saveBtn) saveBtn.disabled = false;
                if (cancelBtn) cancelBtn.disabled = false;
            });
    }
    function agendaOcResetClientUi() {
        var notSel = $id('agendaOcClientNotSelectedWrap');
        var card = $id('agendaOcClientSelectedCard');
        agendaOcSetNifInlineMode(false);
        if (notSel) notSel.classList.remove('d-none');
        if (card) card.classList.add('d-none');
        agendaOcSelectedClient = null;
        agendaSetClientProfileLinks('agendaOc', '');
        agendaOcFillClientProfileFields(null);
        agendaOcSetClientProfileEditMode(false);
        agendaRenderClientTags('agendaOcClientTagsMount', null);
        agendaOcShowClientSearchMode();
        agendaOcClientBeforeEdit = null;
        var ceditCancel = $id('agendaOcClientCancelEditBtn');
        if (ceditCancel) ceditCancel.classList.add('d-none');
        agendaOcSetClientDetailsOpen('agendaOc', false);
        var clientBadges = $id('agendaOcClientBadges');
        if (clientBadges) clientBadges.classList.add('d-none');
    }

    function agendaOcApplyClientFromApi(c, opts) {
        if (!c) return;
        opts = opts || {};
        var resumeField = null;
        if (opts.preserveNewerInlineEdit && opts.savedField
            && agendaOcInlineField && agendaOcInlineField !== opts.savedField) {
            resumeField = agendaOcInlineField;
        }
        agendaOcSelectedClient = {
            id: String(c.id),
            name: c.name || '',
            phone: c.phone || '',
            phone_for_payment: (c.phone_for_payment != null && String(c.phone_for_payment).trim() !== '')
                ? String(c.phone_for_payment)
                : (String(c.phone || '').indexOf('*') === -1 ? String(c.phone || '') : ''),
            nif: c.nif || '',
            nif_for_payment: (c.nif_for_payment != null && String(c.nif_for_payment).trim() !== '')
                ? String(c.nif_for_payment)
                : (String(c.nif || '').indexOf('*') === -1 ? String(c.nif || '') : ''),
            formatted_phone: c.formatted_phone || '',
            email: c.email || '',
            email_for_edit: (c.email_for_edit != null && String(c.email_for_edit).trim() !== '')
                ? String(c.email_for_edit)
                : (String(c.email || '').indexOf('*') === -1 ? String(c.email || '') : ''),
            avatar_url: c.avatar_url || '',
            birth_date: c.birth_date || '',
            origem: c.origem || '',
            profissao: c.profissao || '',
            nationality: c.nationality || '',
            preferred_schedule: c.preferred_schedule || '',
            allergies: c.allergies || '',
            contraindications: c.contraindications || '',
            service_preferences: c.service_preferences || c.preferences_notes || '',
            deposit_standing: c.deposit_standing || null,
            client_since: c.client_since || '',
            client_since_date: c.client_since_date || '',
            client_last_update: c.client_last_update || '',
            tags: c.tags || []
        };
        var av = $id('agendaOcClientAvatar');
        var fb = $id('agendaOcClientAvatarFallback');
        $id('agendaOcClientSelectedName').textContent = c.name || '';
        agendaOcFillClientProfileFields(agendaOcSelectedClient);
        agendaOcSetAvatarFallback('agendaOc', c.name || '');
        if (resumeField) {
            agendaOcStartProfileInlineEdit(resumeField);
        } else {
            agendaOcSetClientProfileEditMode(false);
        }
        var pl = $id('agendaOcClientProfileLink');
        if (pl) {
            if (crmPrivacyLockedUi || !canViewClientProfile) {
                pl.removeAttribute('href');
            } else {
                pl.href = clientesBaseUrl + '/' + c.id;
            }
            var hideProfile = crmPrivacyLockedUi || !canViewClientProfile;
            pl.classList.toggle('d-none', hideProfile);
            var profileFooter = pl.closest('.agenda-oc-client-panel__profile-footer');
            if (profileFooter) profileFooter.classList.toggle('d-none', hideProfile);
        }
        agendaSetClientProfileLinks('agendaOc', c.id);
        applyAgendaClientPrivacyUi('agendaOc');
        if (c.avatar_url && av) {
            av.src = c.avatar_url;
            av.classList.remove('d-none');
            if (fb) fb.classList.add('d-none');
        } else if (av && fb) {
            av.classList.add('d-none');
            fb.classList.remove('d-none');
        }
        var notSel = $id('agendaOcClientNotSelectedWrap');
        var sc = $id('agendaOcClientSelectedCard');
        if (notSel) notSel.classList.add('d-none');
        if (sc) sc.classList.remove('d-none');
        agendaOcSetNifInlineMode(false);
        agendaRenderClientTags('agendaOcClientTagsMount', agendaOcSelectedClient);
        var cedit = $id('agendaOcClientEditBtn');
        var ceditCancel = $id('agendaOcClientCancelEditBtn');
        if (cedit) cedit.classList.toggle('d-none', isPrestadorStaff);
        if (ceditCancel) ceditCancel.classList.add('d-none');
        agendaOcSyncPrestadorClientActionButtons('agendaOc');
        agendaOcClientBeforeEdit = null;
        // Não fechar «ver mais dados» ao guardar um campo do perfil.
        agendaOcUpdateBirthdayBanner();
        agendaSyncClientDisplayOnCalendar(agendaOcSelectedClient);
    }

    function agendaOcInitClientChoicesSelect() {
        var clientSel = $id('agendaOcClient');
        if (!clientSel) return;
        if (agendaOcChoicesInstances.client) {
            try {
                agendaOcChoicesInstances.client.destroy();
            } catch (e) { /* ignore */ }
            agendaOcChoicesInstances.client = null;
        }
        clientSel.innerHTML = '<option value="">Pesquisar cliente</option>';
        agendaOcChoicesInstances.client = new Choices(clientSel, agendaOcClientChoicesOpts());
    }

    var agendaOcClientBeforeEdit = null;

    function agendaOcEnterClientSearchMode() {
        if (isPrestadorStaff) {
            return;
        }
        agendaOcSetClientProfileEditMode(false);
        agendaOcSetNifInlineMode(false);
        agendaOcClientBeforeEdit = agendaOcSelectedClient ? Object.assign({}, agendaOcSelectedClient) : null;
        agendaOcSelectedClient = null;
        agendaRenderClientTags('agendaOcClientTagsMount', null);
        var notSel = $id('agendaOcClientNotSelectedWrap');
        var card = $id('agendaOcClientSelectedCard');
        var cedit = $id('agendaOcClientEditBtn');
        var ceditCancel = $id('agendaOcClientCancelEditBtn');
        if (card) card.classList.add('d-none');
        if (notSel) notSel.classList.remove('d-none');
        if (cedit) cedit.classList.add('d-none');
        if (ceditCancel) ceditCancel.classList.remove('d-none');
        agendaOcShowClientSearchMode();
        agendaOcInitClientChoicesSelect();
        if (!agendaOcClientRemoteSearchBound) {
            agendaOcClientRemoteSearchBound = true;
            $id('agendaOcClient').addEventListener('search', agendaOcOnClientSearchEvent);
        }
    }

    function agendaOcCancelClientEdit() {
        var cedit = $id('agendaOcClientEditBtn');
        var ceditCancel = $id('agendaOcClientCancelEditBtn');
        if (cedit) cedit.classList.toggle('d-none', isPrestadorStaff);
        if (ceditCancel) ceditCancel.classList.add('d-none');
        if (agendaOcClientBeforeEdit) {
            agendaOcApplyClientFromApi(agendaOcClientBeforeEdit);
            return;
        }
        agendaOcResetClientUi();
    }

    function agendaOcDestroyTestChoices() {
        ['client', 'service', 'member'].forEach(function(key) {
            var inst = agendaOcChoicesInstances[key];
            if (inst) {
                try {
                    inst.destroy();
                } catch (e) { /* ignore */ }
                agendaOcChoicesInstances[key] = null;
            }
        });
    }

    function agendaOcBuildDateOptions() {
        var opts = [];
        var base = new Date();
        base.setHours(12, 0, 0, 0);
        for (var i = -7; i <= 120; i++) {
            var d = new Date(base);
            d.setDate(d.getDate() + i);
            var ymd = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
            opts.push({ value: ymd, label: DAYS_LONG[d.getDay()] + ', ' + d.getDate() + ' ' + MONTHS_LONG[d.getMonth()] });
        }
        return opts;
    }

    /**
     * Seletor de hora com disponibilidade (offcanvas nova marcação / editar marcação).
     * O <select> nativo continua a ser a fonte do valor (o resto do código lê e escreve nele);
     * por cima fica uma camada que abre uma lista própria, igual em todos os browsers, com a cor de cada hora:
     * livre, parcial (não cabe a duração toda), ocupada ou fora do horário.
     */
    var agendaTimePickCache = {};
    var agendaTimePickOpen = null;

    function agendaTimePickFetch(dateStr, userId, ignoreId) {
        var key = dateStr + '|' + userId + '|' + (ignoreId || '');
        var hit = agendaTimePickCache[key];
        if (hit && (Date.now() - hit.at) < 30000) return hit.promise;
        var url = (C.agendaOccupancyUrl || '') + '?data=' + encodeURIComponent(dateStr) +
            '&user_id=' + encodeURIComponent(userId) + (ignoreId ? '&ignorar=' + encodeURIComponent(ignoreId) : '');
        var promise = fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r) { if (!r.ok) throw new Error('http'); return r.json(); })
            .then(function(d) {
                return {
                    intervals: Array.isArray(d && d.intervals) ? d.intervals : [],
                    window: d && d.window && d.window.start && d.window.end ? d.window : null,
                };
            })
            .catch(function(e) { delete agendaTimePickCache[key]; throw e; });
        agendaTimePickCache[key] = { at: Date.now(), promise: promise };
        return promise;
    }

    function agendaTimePickMinToStr(m) {
        m = Math.max(0, Math.min(1440, Math.round(m)));
        return String(Math.floor(m / 60) % 24).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
    }

    /** @return {{status:string,label:string}} */
    function agendaTimePickSlotStatus(t, dur, busy, win) {
        var end = t + dur;
        for (var i = 0; i < busy.length; i++) {
            if (busy[i].s <= t && busy[i].e > t) {
                return { status: 'busy', label: busy[i].kind === 'pausa' ? 'Pausa' : (busy[i].kind === 'reserva_online' ? 'Reserva online' : 'Ocupado') };
            }
        }
        if (!win || t < win.s || t >= win.e) return { status: 'off', label: 'Fora do horário' };
        var firstClash = null;
        for (var j = 0; j < busy.length; j++) {
            if (busy[j].s < end && busy[j].e > t && (firstClash === null || busy[j].s < firstClash)) firstClash = busy[j].s;
        }
        if (firstClash !== null) return { status: 'partial', label: 'Só até às ' + agendaTimePickMinToStr(firstClash) };
        if (end > win.e) return { status: 'partial', label: 'Perto da hora de fecho' };
        return { status: 'free', label: '' };
    }

    function agendaTimePickClose() {
        if (!agendaTimePickOpen) return;
        var st = agendaTimePickOpen;
        agendaTimePickOpen = null;
        if (st.panel && st.panel.parentNode) st.panel.parentNode.removeChild(st.panel);
        document.removeEventListener('mousedown', st.onDocDown, true);
        document.removeEventListener('keydown', st.onKey, true);
        window.removeEventListener('resize', st.onReflow);
        document.removeEventListener('scroll', st.onScroll, true);
        if (st.select) st.select.setAttribute('aria-expanded', 'false');
    }

    function agendaTimePickPosition(st) {
        var r = st.select.getBoundingClientRect();
        var p = st.panel;
        var below = window.innerHeight - r.bottom - 8;
        var above = r.top - 8;
        var maxH = Math.min(320, Math.max(below, above));
        // Alinhado à direita do campo (como um dropdown-menu-end), sempre com folga da margem do ecrã.
        var edge = 16;
        p.style.minWidth = Math.max(r.width, 220) + 'px';
        p.style.left = '0px';
        var w = p.offsetWidth;
        var right = Math.min(r.right, window.innerWidth - edge);
        p.style.left = Math.max(edge, right - w) + 'px';
        p.querySelector('.agenda-time-pick__list').style.maxHeight = Math.max(160, maxH - 40) + 'px';
        if (below >= 200 || below >= above) {
            p.style.top = (r.bottom + 4) + 'px';
            p.style.bottom = '';
        } else {
            p.style.top = '';
            p.style.bottom = (window.innerHeight - r.top + 4) + 'px';
        }
    }

    function agendaTimePickOpenFor(select, getCtx) {
        if (!select || select.disabled) return;
        if (agendaTimePickOpen && agendaTimePickOpen.select === select) { agendaTimePickClose(); return; }
        agendaTimePickClose();
        var ctx = getCtx() || {};
        var panel = document.createElement('div');
        panel.className = 'agenda-time-pick__panel';
        panel.setAttribute('role', 'listbox');
        panel.innerHTML = '<div class="agenda-time-pick__hint"></div><div class="agenda-time-pick__list"></div>' +
            '<div class="agenda-time-pick__legend">' +
                '<span><i class="agenda-time-pick__dot is-free"></i>Livre</span>' +
                '<span><i class="agenda-time-pick__dot is-partial"></i>Parcial</span>' +
                '<span><i class="agenda-time-pick__dot is-busy"></i>Ocupado</span>' +
                '<span><i class="agenda-time-pick__dot is-off"></i>Fora do horário</span>' +
            '</div>';
        var list = panel.querySelector('.agenda-time-pick__list');
        var hint = panel.querySelector('.agenda-time-pick__hint');
        var rows = [];
        Array.prototype.forEach.call(select.options, function(opt) {
            if (!opt.value) return;
            var row = document.createElement('div');
            row.className = 'agenda-time-pick__opt' + (opt.value === select.value ? ' is-selected' : '');
            row.setAttribute('role', 'option');
            row.dataset.value = opt.value;
            row.innerHTML = '<i class="agenda-time-pick__dot"></i><span class="agenda-time-pick__time"></span><small class="agenda-time-pick__label"></small>';
            row.querySelector('.agenda-time-pick__time').textContent = opt.textContent || opt.value;
            list.appendChild(row);
            rows.push(row);
        });
        list.addEventListener('click', function(e) {
            var row = e.target.closest('.agenda-time-pick__opt');
            if (!row) return;
            agendaTimePickChoose(select, row.dataset.value);
        });
        document.body.appendChild(panel);

        var st = {
            select: select,
            panel: panel,
            rows: rows,
            onDocDown: function(e) {
                if (panel.contains(e.target) || (st.hit && st.hit.contains(e.target))) return;
                agendaTimePickClose();
            },
            onKey: function(e) {
                if (e.key === 'Escape') { e.preventDefault(); agendaTimePickClose(); select.focus(); return; }
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    var cur = list.querySelector('.is-active') || list.querySelector('.is-selected');
                    var idx = rows.indexOf(cur);
                    idx = idx < 0 ? 0 : Math.max(0, Math.min(rows.length - 1, idx + (e.key === 'ArrowDown' ? 1 : -1)));
                    rows.forEach(function(r) { r.classList.remove('is-active'); });
                    rows[idx].classList.add('is-active');
                    rows[idx].scrollIntoView({ block: 'nearest' });
                    return;
                }
                if (e.key === 'Enter') {
                    var act = list.querySelector('.is-active');
                    if (act) { e.preventDefault(); agendaTimePickChoose(select, act.dataset.value); }
                }
            },
            onReflow: function() { agendaTimePickPosition(st); },
            onScroll: function(e) { if (!panel.contains(e.target)) agendaTimePickClose(); },
            hit: select.parentNode && select.parentNode.querySelector('.agenda-time-pick__hit'),
        };
        agendaTimePickOpen = st;
        select.setAttribute('aria-expanded', 'true');
        agendaTimePickPosition(st);
        var sel = list.querySelector('.is-selected');
        if (sel) list.scrollTop = Math.max(0, sel.offsetTop - list.clientHeight / 2 + sel.offsetHeight / 2);
        document.addEventListener('mousedown', st.onDocDown, true);
        document.addEventListener('keydown', st.onKey, true);
        window.addEventListener('resize', st.onReflow);
        document.addEventListener('scroll', st.onScroll, true);

        if (!ctx.date || !C.agendaOccupancyUrl) {
            hint.textContent = 'Escolha a data para ver a disponibilidade.';
            return;
        }
        // Horas que já passaram (hoje) ou dia anterior: cinzento, «Hora passada».
        var dayStart = parseAgendaLocalDateTime(ctx.date + 'T00:00');
        var nowMin = dayStart ? (Date.now() - dayStart.getTime()) / 60000 : -1;
        rows.forEach(function(row) {
            if (timeStrToMinutes(row.dataset.value) < nowMin) {
                row.classList.add('is-past');
                row.querySelector('.agenda-time-pick__label').textContent = 'Hora passada';
            }
        });
        if (!ctx.userId) {
            hint.textContent = 'Escolha o(a) prestador(a) para ver a disponibilidade.';
            return;
        }
        hint.textContent = 'A verificar disponibilidade…';
        var dur = Math.max(5, parseInt(ctx.duration, 10) || 60);
        agendaTimePickFetch(ctx.date, ctx.userId, ctx.ignoreId).then(function(data) {
            if (agendaTimePickOpen !== st) return;
            var intervals = data.intervals;
            // Horário vem do servidor (serve também para técnicas de outra loja).
            var winStr = data.window;
            var win = winStr ? { s: timeStrToMinutes(winStr.start), e: timeStrToMinutes(winStr.end) } : null;
            if (win && win.e <= win.s) win.e = 1440;
            var busy = intervals.map(function(iv) {
                var a = new Date(iv.start), b = new Date(iv.end);
                return {
                    s: Math.max(0, (a.getTime() - dayStart.getTime()) / 60000),
                    e: Math.min(1440, (b.getTime() - dayStart.getTime()) / 60000),
                    kind: iv.kind,
                };
            }).filter(function(iv) { return iv.e > iv.s; });
            rows.forEach(function(row) {
                if (row.classList.contains('is-past')) return;
                var t = timeStrToMinutes(row.dataset.value);
                var res = agendaTimePickSlotStatus(t, dur, busy, win);
                row.classList.add('is-' + res.status);
                row.querySelector('.agenda-time-pick__label').textContent = res.label;
            });
            hint.textContent = 'Duração considerada: ' + (dur >= 60 ? Math.floor(dur / 60) + 'h' + (dur % 60 ? String(dur % 60).padStart(2, '0') : '') : dur + 'min');
        }).catch(function() {
            if (agendaTimePickOpen !== st) return;
            hint.textContent = 'Não foi possível verificar a disponibilidade.';
        });
    }

    function agendaTimePickChoose(select, value) {
        agendaTimePickClose();
        if (select.value !== value) {
            select.value = value;
            select.dispatchEvent(new Event('input', { bubbles: true }));
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }
        select.focus();
    }

    function agendaTimePickAttach(selectId, getCtx) {
        var select = $id(selectId);
        if (!select || select.dataset.timePick === '1') return;
        select.dataset.timePick = '1';
        select.setAttribute('aria-haspopup', 'listbox');
        var wrap = document.createElement('div');
        wrap.className = 'agenda-time-pick';
        select.parentNode.insertBefore(wrap, select);
        wrap.appendChild(select);
        var hit = document.createElement('div');
        hit.className = 'agenda-time-pick__hit';
        hit.setAttribute('aria-hidden', 'true');
        wrap.appendChild(hit);
        hit.addEventListener('mousedown', function(e) { e.preventDefault(); });
        hit.addEventListener('click', function(e) {
            e.preventDefault();
            agendaTimePickOpenFor(select, getCtx);
        });
        select.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' || e.key === ' ' || (e.altKey && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) || e.key === 'F4') {
                e.preventDefault();
                agendaTimePickOpenFor(select, getCtx);
            }
        });
    }

    function agendaTimePickInit() {
        agendaTimePickAttach('eventDetailOcTime', function() {
            var memberSel = $id('eventDetailOcMember');
            return {
                date: agendaOcReadDateStr('eventDetailOcDate', eventDetailOcDateFlatpickr),
                userId: String((memberSel && memberSel.value) || $id('eventDetailEditUserId')?.value || '').trim(),
                duration: (typeof eventDetailEffectiveDurationMinutes === 'function' ? eventDetailEffectiveDurationMinutes() : 0) || 60,
                ignoreId: String($id('eventDetailEditId')?.value || '').trim(),
            };
        });
        agendaTimePickAttach('agendaOcTime', function() {
            return {
                date: agendaOcReadDateStr('agendaOcDate', agendaOcDateFlatpickr),
                userId: String($id('agendaOcMember')?.value || '').trim(),
                duration: agendaOcDurationMinutesFromServices(agendaOcSelectedServices),
                ignoreId: '',
            };
        });
        ['eventDetailEditModal', 'agendaMarcacaoTestOffcanvas'].forEach(function(id) {
            var el = $id(id);
            if (!el) return;
            el.addEventListener('hide.bs.offcanvas', agendaTimePickClose);
            // Ao abrir outra marcação, a ocupação pode ter mudado: não reaproveitar dados antigos.
            el.addEventListener('show.bs.offcanvas', function() { agendaTimePickCache = {}; });
        });
    }
    agendaTimePickInit();

    function agendaOcBuildTimeOptionElements() {
        var frag = document.createDocumentFragment();
        for (var h = 0; h < 24; h++) {
            for (var m = 0; m < 60; m += 15) {
                var v = String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0');
                var opt = document.createElement('option');
                opt.value = v;
                opt.textContent = v;
                frag.appendChild(opt);
            }
        }
        return frag;
    }

    function agendaOcSnapTime15(d) {
        var h = d.getHours();
        var min = d.getMinutes();
        var rounded = Math.round(min / 15) * 15;
        if (rounded >= 60) {
            d.setHours(h + 1, 0, 0, 0);
        } else {
            d.setMinutes(rounded, 0, 0);
        }
        return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    }

    function agendaOcCurrentRoundedTime() {
        return agendaOcSnapTime15(new Date());
    }

    /** Valor único no select: serviço simples = id; com variantes = "serviceId|optionId". */
    function agendaOcServicePicklistValue(entry) {
        if (!entry) return '';
        var sid = String(entry.service_id || '').trim();
        var oid = String(entry.service_option_id || '').trim();
        return oid ? (sid + '|' + oid) : sid;
    }

    function agendaOcFindFlatServiceEntry(flatList, rawValue) {
        var v = String(rawValue || '').trim();
        if (!v || !flatList || !flatList.length) return null;
        var pipe = v.indexOf('|');
        if (pipe !== -1) {
            var sid = v.slice(0, pipe);
            var oid = v.slice(pipe + 1);
            return flatList.find(function(s) {
                return String(s.service_id) === sid && String(s.service_option_id || '') === oid;
            }) || null;
        }
        return flatList.find(function(s) {
            return String(s.service_id) === v && !s.service_option_id;
        }) || null;
    }

    /**
     * Ao mudar de técnica: mantém serviços (e extras) que o novo catálogo também oferece.
     * @returns {{ kept: Array, dropped: number }}
     */
    function agendaRetainSelectedServicesOfferedByFlat(selectedList, flatList) {
        var kept = [];
        var dropped = 0;
        (selectedList || []).forEach(function(item) {
            var match = (flatList || []).find(function(fs) {
                return String(fs.service_id) === String(item.service_id)
                    && String(fs.service_option_id || '') === String(item.service_option_id || '');
            });
            if (!match) {
                dropped++;
                return;
            }
            item.available_extras = match.available_extras || [];
            if (match.fees) {
                item.fees = match.fees;
            }
            if (match.category_name) {
                item.category_name = match.category_name;
            }
            if (Array.isArray(item.extras) && item.extras.length) {
                var allowed = {};
                (item.available_extras || []).forEach(function(ex) {
                    allowed[String(ex.id)] = true;
                });
                item.extras = item.extras.filter(function(ex) {
                    var eid = ex.id != null ? ex.id : ex.extra_id;
                    return allowed[String(eid)];
                });
            }
            kept.push(item);
        });
        return { kept: kept, dropped: dropped };
    }

    function agendaToastDroppedServicesOnMemberChange(dropped) {
        if (!dropped) return;
        showToast(
            dropped === 1
                ? '1 serviço removido: a nova técnica não o oferece.'
                : dropped + ' serviços removidos: a nova técnica não os oferece.',
            'warning'
        );
    }

    /**
     * Alinhado com CalendarEventService::formatLineLabel:
     * variante ≠ pai → «pai - variante»; iguais → «categoria - nome».
     */
    function agendaOcFormatServiceLineLabel(serviceName, optionName, categoryName) {
        var parent = String(serviceName == null ? '' : serviceName).trim();
        var opt = String(optionName == null ? '' : optionName).trim();
        var cat = String(categoryName == null ? '' : categoryName).trim();
        if (opt !== '' && parent !== '' && parent.toLowerCase() !== opt.toLowerCase()) {
            return parent + ' - ' + opt;
        }
        var base = opt !== '' ? opt : parent;
        if (
            opt !== ''
            && parent !== ''
            && parent.toLowerCase() === opt.toLowerCase()
            && cat !== ''
            && cat.toLowerCase() !== base.toLowerCase()
        ) {
            return cat + ' - ' + base;
        }
        if (opt !== '') {
            return opt;
        }
        return parent;
    }

    function agendaOcFlattenServicesFromCategories(categories) {
        var out = [];
        (categories || []).forEach(function(cat) {
            (cat.services || []).forEach(function(s) {
                var extras = Array.isArray(s.extras) ? s.extras : [];
                if (s.options && s.options.length > 0) {
                    (s.options || []).forEach(function(opt) {
                        var dur = parseInt(opt.duration, 10) || 60;
                        var priceNum = opt.price != null && opt.price !== '' ? parseFloat(opt.price) : 0;
                        var optName = String(opt.name || '').trim() || ('Opção #' + opt.id);
                        var displayName = agendaOcFormatServiceLineLabel(s.name, optName, cat.name);
                        out.push({
                            service_id: String(s.id),
                            service_option_id: String(opt.id),
                            name: displayName,
                            option_name: optName,
                            is_addon: opt.type === 'addon',
                            duration: dur,
                            price: priceNum,
                            original_price: priceNum,
                            formatted_duration: opt.formatted_duration || (dur + ' min'),
                            formatted_price: opt.formatted_price || '',
                            category_id: cat.id != null ? cat.id : null,
                            category_name: cat.name || '',
                            available_extras: extras,
                            fees: Array.isArray(s.fees) ? s.fees : [],
                            extras: []
                        });
                    });
                } else {
                    var dur = parseInt(s.duration, 10) || 60;
                    var priceNum = s.price != null && s.price !== '' ? parseFloat(s.price) : 0;
                    out.push({
                        service_id: String(s.id),
                        service_option_id: '',
                        name: s.name || '',
                        duration: dur,
                        price: priceNum,
                        original_price: priceNum,
                        formatted_duration: s.formatted_duration || (dur + ' min'),
                        formatted_price: s.formatted_price || '',
                        category_id: cat.id != null ? cat.id : null,
                        category_name: cat.name || '',
                        available_extras: extras,
                        fees: Array.isArray(s.fees) ? s.fees : [],
                        extras: []
                    });
                }
            });
        });
        return out;
    }

    function agendaOcApplyServiceFieldVisibility() {
        var selWrap = $id('agendaOcServiceSelectWrap');
        var addWrap = $id('agendaOcAddMoreServicesWrap');
        if (!selWrap || !addWrap) return;
        var n = agendaOcSelectedServices.length;
        if (n === 0) {
            agendaOcShowServicePicker = true;
            selWrap.classList.remove('d-none');
            addWrap.classList.add('d-none');
            return;
        }
        if (agendaOcShowServicePicker) {
            selWrap.classList.remove('d-none');
            addWrap.classList.add('d-none');
        } else {
            selWrap.classList.add('d-none');
            addWrap.classList.remove('d-none');
        }
    }

    function agendaOcUpdateTotal() {
        var total = agendaOcSelectedServices.reduce(function(sum, s) {
            var p = parseFloat(s.price) || 0;
            var ex = (s.extras || []).reduce(function(s2, e) { return s2 + (parseFloat(e.price) || 0); }, 0);
            return sum + p + ex;
        }, 0);
        var el = $id('agendaOcTotalPrice');
        if (el) el.textContent = total.toFixed(2).replace('.', ',') + ' €';
        var row = $id('agendaOcTotalRow');
        if (row) row.classList.toggle('d-none', agendaOcSelectedServices.length === 0);
    }

    function agendaOcRenderSelectedServices() {
        var wrap = $id('agendaOcSelectedServicesList');
        if (!wrap) return;
        if (!agendaOcSelectedServices.length) {
            wrap.classList.add('d-none');
            wrap.innerHTML = '';
            agendaOcApplyServiceFieldVisibility();
            agendaOcUpdateTotal();
            // Sem serviços → limpar schema e mostrar card acinzentado.
            agendaClinicalFetchAndApply(
                'agendaOc',
                [],
                agendaOcSelectedClient && agendaOcSelectedClient.id,
                null
            );
            return;
        }
        wrap.classList.remove('d-none');
        agendaOcUpdateTotal();
        var html = agendaOcSelectedServices.map(function(item, idx) {
            var dur = parseInt(item.duration, 10) || 0;
            var price = parseFloat(item.price) || 0;
            var originalPrice = item.original_price != null ? parseFloat(item.original_price) : price;
            var hasPriceChange = Math.abs(price - originalPrice) > 0.0001;
            var priceBlock = hasPriceChange
                ? '<span class="text-danger text-decoration-line-through small me-1">' + (originalPrice.toFixed(2).replace('.', ',') + ' €') + '</span><span class="fw-semibold text-nowrap">' + price.toFixed(2).replace('.', ',') + ' €</span>'
                : '<span class="fw-semibold text-nowrap">' + price.toFixed(2).replace('.', ',') + ' €</span>';
            var addedExtraIds = (item.extras || []).map(function(e) { return e.id; });
            var extrasToAdd = (item.available_extras || []).filter(function(e) { return addedExtraIds.indexOf(e.id) === -1; });
            var iconsRow =
                '<div class="d-flex gap-1 justify-content-end flex-shrink-0">' +
                    (extrasToAdd.length > 0
                        ? '<button type="button" class="btn btn-outline-secondary btn-icon btn-sm agenda-oc-add-extras-btn" data-idx="' + idx + '" title="Adicionar extras" aria-label="Adicionar extras"><i class="ph ph-plus-circle"></i></button>'
                        : ''
                    ) +
                    '<button type="button" class="btn btn-outline-secondary btn-icon btn-sm agenda-oc-edit-service-btn" data-idx="' + idx + '" title="Alterar opções" aria-label="Alterar opções"><i class="ph ph-pencil-simple"></i></button>' +
                    '<button type="button" class="btn btn-outline-danger btn-icon btn-sm agenda-oc-remove-service-btn" data-idx="' + idx + '" title="Eliminar" aria-label="Eliminar"><i class="ph ph-trash"></i></button>' +
                '</div>';
            var extrasLine = agendaOcBuildExtraRowsHtml(item, idx, true);
            var addExtrasPanelHtml = '';
            if (extrasToAdd.length > 0) {
                addExtrasPanelHtml =
                    '<div class="agenda-oc-add-extras-panel d-none mt-2" data-add-extras-idx="' + idx + '">' +
                        '<div class="small fw-semibold text-body mb-2">Adicionar extra</div>' +
                        '<div class="d-flex flex-column gap-1 agenda-oc-add-extras-list">' +
                        extrasToAdd.map(function(ex) {
                            return '<button type="button" class="btn btn-light btn-sm w-100 text-start d-flex justify-content-between align-items-center agenda-oc-pick-extra-btn" data-idx="' + idx + '" data-extra-id="' + String(ex.id).replace(/"/g, '') + '">' +
                                '<span class="text-truncate me-2">' + (ex.name || '').replace(/</g, '&lt;') + '</span>' +
                                '<span class="small text-muted text-nowrap flex-shrink-0">' + (ex.formatted_price || ex.price + ' €') + ' · ' + (ex.formatted_duration || ex.duration + ' min') + '</span>' +
                            '</button>';
                        }).join('') +
                        '</div>' +
                        '<div class="d-flex justify-content-end mt-2">' +
                            '<button type="button" class="btn btn-link btn-sm p-0 agenda-oc-add-extras-close-btn" data-idx="' + idx + '">Fechar</button>' +
                        '</div>' +
                    '</div>';
            }
            return '<div class="border rounded p-2 mb-2 agenda-oc-service-card" data-oc-idx="' + idx + '">' +
                '<div class="d-flex justify-content-between align-items-start gap-2">' +
                    '<div class="min-w-0">' +
                        '<div class="fw-semibold text-truncate">' + (item.name || 'Serviço') + '</div>' +
                        agendaOcServiceDurationCategoryMeta(item) +
                    '</div>' +
                    '<div class="d-flex flex-column align-items-end gap-1 flex-shrink-0 text-end">' +
                        '<div class="nova-marcacao-service-item-price-row text-nowrap">' + priceBlock + '</div>' +
                        iconsRow +
                    '</div>' +
                '</div>' +
                extrasLine +
                addExtrasPanelHtml +
                '<div class="agenda-oc-edit-service-panel d-none mt-2 pt-2 border-top" data-edit-idx="' + idx + '">' +
                    '<div class="row g-2">' +
                        '<div class="col-6"><label class="form-label form-label-sm small mb-1">Duração (min)</label><input type="number" min="1" step="1" class="form-control form-control-sm agenda-oc-edit-duration" value="' + dur + '"></div>' +
                        '<div class="col-6"><label class="form-label form-label-sm small mb-1">Preço (€)</label><input type="number" min="0" step="0.01" class="form-control form-control-sm agenda-oc-edit-price" value="' + price.toFixed(2) + '"></div>' +
                    '</div>' +
                    '<div class="d-flex justify-content-end gap-1 mt-2">' +
                        '<button type="button" class="btn btn-light btn-sm agenda-oc-edit-cancel-btn" data-idx="' + idx + '">Cancelar</button>' +
                        '<button type="button" class="btn btn-primary btn-sm agenda-oc-edit-save-btn" data-idx="' + idx + '">Guardar</button>' +
                    '</div>' +
                '</div>' +
            '</div>';
        }).join('');
        wrap.innerHTML = html;

        wrap.querySelectorAll('.agenda-oc-remove-service-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var idx = parseInt(this.dataset.idx, 10);
                if (isNaN(idx) || !agendaOcSelectedServices[idx]) return;
                agendaOcSelectedServices.splice(idx, 1);
                agendaOcRenderSelectedServices();
            });
        });
        wrap.querySelectorAll('.agenda-oc-add-extras-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var idx = parseInt(this.dataset.idx, 10);
                if (isNaN(idx)) return;
                var panel = wrap.querySelector('.agenda-oc-add-extras-panel[data-add-extras-idx="' + idx + '"]');
                if (!panel) return;
                var wasHidden = panel.classList.contains('d-none');
                agendaOcHideServiceCardPanels(wrap);
                if (wasHidden) panel.classList.remove('d-none');
            });
        });
        wrap.querySelectorAll('.agenda-oc-add-extras-close-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var idx = parseInt(this.dataset.idx, 10);
                var panel = wrap.querySelector('.agenda-oc-add-extras-panel[data-add-extras-idx="' + idx + '"]');
                if (panel) panel.classList.add('d-none');
            });
        });
        wrap.querySelectorAll('.agenda-oc-pick-extra-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var idx = parseInt(this.dataset.idx, 10);
                var exIdRaw = this.getAttribute('data-extra-id');
                if (isNaN(idx) || exIdRaw == null || exIdRaw === '') return;
                var svc = agendaOcSelectedServices[idx];
                if (!svc || !svc.available_extras) return;
                var ex = svc.available_extras.find(function(x) { return String(x.id) === String(exIdRaw); });
                if (!ex) return;
                if (!svc.extras) svc.extras = [];
                var exPrice = parseFloat(ex.price) || 0;
                svc.extras.push({
                    id: ex.id,
                    name: ex.name,
                    duration: ex.duration || 0,
                    price: exPrice,
                    original_price: exPrice,
                    formatted_duration: ex.formatted_duration || (ex.duration || 0) + ' min',
                    formatted_price: ex.formatted_price || agendaOcFormatMoneyEur(exPrice)
                });
                agendaOcRenderSelectedServices();
            });
        });
        agendaOcBindExtraRowActions(wrap, {
            getList: function() { return agendaOcSelectedServices; },
            afterChange: function() {
                agendaOcRenderSelectedServices();
            }
        });
        wrap.querySelectorAll('.agenda-oc-edit-service-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var idx = parseInt(this.dataset.idx, 10);
                if (isNaN(idx)) return;
                agendaOcHideServiceCardPanels(wrap);
                var panel = wrap.querySelector('.agenda-oc-edit-service-panel[data-edit-idx="' + idx + '"]');
                if (panel) panel.classList.remove('d-none');
            });
        });
        wrap.querySelectorAll('.agenda-oc-edit-cancel-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var idx = parseInt(this.dataset.idx, 10);
                var panel = wrap.querySelector('.agenda-oc-edit-service-panel[data-edit-idx="' + idx + '"]');
                if (panel) panel.classList.add('d-none');
            });
        });
        wrap.querySelectorAll('.agenda-oc-edit-save-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var idx = parseInt(this.dataset.idx, 10);
                if (isNaN(idx) || !agendaOcSelectedServices[idx]) return;
                var panel = wrap.querySelector('.agenda-oc-edit-service-panel[data-edit-idx="' + idx + '"]');
                if (!panel) return;
                var durInput = panel.querySelector('.agenda-oc-edit-duration');
                var priceInput = panel.querySelector('.agenda-oc-edit-price');
                var dur = parseInt(durInput && durInput.value, 10);
                var price = parseFloat(priceInput && priceInput.value);
                if (isNaN(dur) || dur < 1) {
                    showToast('Duração inválida.', 'error');
                    return;
                }
                if (isNaN(price) || price < 0) {
                    showToast('Preço inválido.', 'error');
                    return;
                }
                agendaOcSelectedServices[idx].duration = dur;
                agendaOcSelectedServices[idx].price = price;
                agendaOcSelectedServices[idx].formatted_duration = dur + ' min';
                agendaOcSelectedServices[idx].formatted_price = price.toFixed(2).replace('.', ',') + ' €';
                agendaOcRenderSelectedServices();
            });
        });
        agendaOcApplyServiceFieldVisibility();
        updateAgendaOcOutOfHoursWarning();
        // Sem sheet BD na criação — valores vivem no stash até Criar marcação.
        agendaClinicalFetchAndApply(
            'agendaOc',
            agendaClinicalServiceIdsFromList(agendaOcSelectedServices),
            agendaOcSelectedClient && agendaOcSelectedClient.id,
            null
        );
    }

    /**
     * Select nativo com <optgroup>: categoria → serviços simples; categoria — serviço pai → só nomes das variantes.
     */
    function agendaOcRebuildServiceSelect(svcSel, categories) {
        svcSel.innerHTML = '<option value="">Selecionar serviço</option>';
        var hasAny = false;
        (categories || []).forEach(function(cat) {
            var catLabel = String(cat.name || '').trim() || 'Serviços';
            var services = cat.services || [];
            var simpleBatch = [];
            var multiList = [];
            services.forEach(function(s) {
                if (s.options && s.options.length > 0) {
                    multiList.push(s);
                } else {
                    simpleBatch.push(s);
                }
            });
            if (simpleBatch.length > 0) {
                hasAny = true;
                var ogSimple = document.createElement('optgroup');
                ogSimple.label = catLabel;
                simpleBatch.forEach(function(s) {
                    var opt = document.createElement('option');
                    opt.value = String(s.id);
                    var dur = parseInt(s.duration, 10) || 60;
                    var durPart = s.formatted_duration || (dur + ' min');
                    var priceNum = s.price != null && s.price !== '' ? parseFloat(s.price) : 0;
                    var serviceName = s.name || '';
                    var priceLabel = agendaOcFormatServicePrice(priceNum, s.formatted_price);
                    opt.textContent = [serviceName, durPart, priceLabel].filter(Boolean).join(' ');
                    opt.dataset.duration = String(dur);
                    opt.dataset.price = String(priceNum);
                    opt.dataset.name = serviceName;
                    opt.setAttribute('data-custom-properties', agendaOcServiceOptionCustomPropertiesAttr(serviceName, durPart, priceNum, s.formatted_price));
                    ogSimple.appendChild(opt);
                });
                svcSel.appendChild(ogSimple);
            }
            multiList.forEach(function(s) {
                hasAny = true;
                var parentName = String(s.name || '').trim() || ('Serviço #' + s.id);
                var og = document.createElement('optgroup');
                og.label = catLabel + ' — ' + parentName;
                (s.options || []).forEach(function(opt) {
                    var optEl = document.createElement('option');
                    optEl.value = String(s.id) + '|' + String(opt.id);
                    var dur = parseInt(opt.duration, 10) || 60;
                    var durPart = opt.formatted_duration || (dur + ' min');
                    var optName = String(opt.name || '').trim() || ('Opção #' + opt.id);
                    var priceNum = opt.price != null && opt.price !== '' ? parseFloat(opt.price) : 0;
                    var priceLabel = agendaOcFormatServicePrice(priceNum, opt.formatted_price);
                    // Pesquisa: nome da variante + serviço pai (não a categoria — senão
                    // "masculina" devolve todos os itens da categoria Estética Masculina, etc.).
                    // Categoria/pai continuam no customProperties só para o subtítulo na pesquisa.
                    optEl.textContent = [optName, parentName, durPart, priceLabel].filter(Boolean).join(' ');
                    optEl.dataset.duration = String(dur);
                    optEl.dataset.price = String(priceNum);
                    optEl.dataset.name = optName;
                    optEl.setAttribute(
                        'data-custom-properties',
                        agendaOcServiceOptionCustomPropertiesAttr(
                            optName,
                            durPart,
                            priceNum,
                            opt.formatted_price,
                            parentName,
                            catLabel
                        )
                    );
                    og.appendChild(optEl);
                });
                svcSel.appendChild(og);
            });
        });
        svcSel.disabled = !hasAny;
    }

    function agendaOcReloadServicesForMember(memberId, done) {
        var svcSel = $id('agendaOcService');
        if (!svcSel) {
            if (done) done();
            return;
        }
        if (agendaOcChoicesInstances.service) {
            try {
                agendaOcChoicesInstances.service.destroy();
            } catch (e) { /* ignore */ }
            agendaOcChoicesInstances.service = null;
        }
        if (!memberId) {
            agendaOcServicesFlat = [];
            svcSel.innerHTML = '<option value="">Escolha primeiro o prestador(a)</option>';
            svcSel.disabled = true;
            agendaOcChoicesInstances.service = agendaOcInitServiceChoices(svcSel);
            if (done) done();
            return;
        }
        svcSel.innerHTML = '<option value="">A carregar…</option>';
        svcSel.disabled = true;
        fetch(agendaMembersServicesUrl + '/' + memberId + '/services', { headers: { 'Accept': 'application/json' } })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                agendaOcServicesFlat = agendaOcFlattenServicesFromCategories(data.categories);
                agendaOcRebuildServiceSelect(svcSel, data.categories || []);
                agendaOcChoicesInstances.service = agendaOcInitServiceChoices(svcSel);
                if (done) done();
            })
            .catch(function() {
                agendaOcServicesFlat = [];
                svcSel.innerHTML = '<option value="">Erro ao carregar</option>';
                svcSel.disabled = true;
                agendaOcChoicesInstances.service = agendaOcInitServiceChoices(svcSel);
                if (done) done();
            });
    }

    function openAgendaMarcacaoTestOffcanvas(startStr, endStr, resourceId, preSelectedClientId) {
        if (typeof Choices === 'undefined') {
            showToast('Choices.js não está disponível.', 'error');
            return;
        }
        var ocEl = $id('agendaMarcacaoTestOffcanvas');
        if (!ocEl) {
            showToast('Offcanvas de teste não encontrado.', 'error');
            return;
        }

        toggleOutOfHoursWarning('agendaOcHorarioAviso', false, 'agendaOcHorarioAvisoWrap');
        agendaOcDestroyTestChoices();
        agendaOcResetClientUi();
        agendaOcReleaseSubmitButton();
        agendaOcSyncStatusSelect('agendado');

        var startD = new Date(startStr);
        if (isNaN(startD.getTime())) {
            startD = new Date();
        }

        var hasResource = resourceId != null && String(resourceId) !== '';
        var memberId = '';
        if (hasResource) {
            memberId = String(resourceId);
        } else if (currentUserIsAdmin) {
            memberId = '';
        } else {
            var uid = String(C.authId || '');
            var inList = (C.usersForConsultant || []).some(function(u) { return String(u.id) === uid; });
            memberId = inList ? uid : '';
        }

        var memSel = $id('agendaOcMember');
        agendaFillMemberSelectOptions(memSel, memberId || '');
        lockAgendaMemberSelectIfNeeded(memSel, null);

        var ymd = startD.getFullYear() + '-' + String(startD.getMonth() + 1).padStart(2, '0') + '-' + String(startD.getDate()).padStart(2, '0');
        /* Hora do intervalo passado (clique na grelha); toolbar/mobile «Adicionar» já envia getClosestSlotToNow() ≈ agora. */
        var timeRounded = agendaOcSnapTime15(new Date(startD.getTime()));

        var dateSel = $id('agendaOcDate');
        if (dateSel) {
            if (!agendaOcDateFlatpickr && typeof flatpickr !== 'undefined') {
                var agendaOcFpOpts = {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'l, j F',
                    locale: (flatpickr && flatpickr.l10ns && flatpickr.l10ns.pt) ? flatpickr.l10ns.pt : undefined,
                    allowInput: true,
                    disableMobile: true,
                    onChange: function() {
                        updateAgendaOcOutOfHoursWarning();
                        agendaOcUpdateBirthdayBanner();
                    }
                };
                if (typeof window.withCrmFlatpickrEnhancements === 'function') {
                    agendaOcFpOpts = window.withCrmFlatpickrEnhancements(agendaOcFpOpts);
                }
                agendaOcDateFlatpickr = flatpickr(dateSel, agendaOcFpOpts);
                if (agendaOcDateFlatpickr && agendaOcDateFlatpickr.altInput) {
                    agendaOcDateFlatpickr.altInput.removeAttribute('readonly');
                    agendaOcDateFlatpickr.altInput.style.cursor = 'pointer';
                }
            }
            if (agendaOcDateFlatpickr) {
                agendaOcDateFlatpickr.setDate(ymd, false);
            } else {
                dateSel.value = ymd;
            }
            dateSel.addEventListener('click', function() {
                if (agendaOcDateFlatpickr) agendaOcDateFlatpickr.open();
            }, { once: true });
        }

        var timeSel = $id('agendaOcTime');
        timeSel.innerHTML = '';
        timeSel.appendChild(agendaOcBuildTimeOptionElements());
        timeSel.value = timeRounded;
        if (!timeSel.value) {
            timeSel.value = '09:00';
        }
        updateAgendaOcOutOfHoursWarning();

        $id('agendaOcObs').value = '';
        var agendaTechFormula = $id('agendaOcTechnicalFormula');
        if (agendaTechFormula) agendaTechFormula.value = '';
        var agendaTechProducts = $id('agendaOcTechnicalProducts');
        if (agendaTechProducts) agendaTechProducts.value = '';
        var agendaTechNotes = $id('agendaOcTechnicalNotes');
        if (agendaTechNotes) agendaTechNotes.value = '';
        agendaOcSelectedServices = [];
        agendaOcShowServicePicker = true;
        agendaClinicalResetState('agendaOc');
        agendaOcRenderSelectedServices();
        agendaOcApplyClientTechnicalSheet('agendaOc', null);

        var clientSel = $id('agendaOcClient');
        clientSel.innerHTML = '<option value="">A carregar clientes…</option>';

        var svcSel = $id('agendaOcService');
        svcSel.innerHTML = '<option value="">A carregar…</option>';
        svcSel.disabled = true;

        agendaOcChoicesInstances.member = new Choices(memSel, agendaOcCommonChoicesOpts());

        var off = bootstrap.Offcanvas.getOrCreateInstance(ocEl, { scroll: true });
        off.show();

        (memberId
            ? fetch(agendaMembersServicesUrl + '/' + memberId + '/services', { headers: { 'Accept': 'application/json' } }).then(function(r) { return r.json(); })
            : Promise.resolve({ categories: [] })
        )
            .then(function(svcData) {
                agendaOcInitClientChoicesSelect();
                if (!agendaOcClientRemoteSearchBound) {
                    agendaOcClientRemoteSearchBound = true;
                    clientSel.addEventListener('search', agendaOcOnClientSearchEvent);
                }
                if (preSelectedClientId) {
                    fetch(agendaClientsUrl + '?client_id=' + encodeURIComponent(preSelectedClientId), { headers: { 'Accept': 'application/json' } })
                        .then(function(r) { return r.json(); })
                        .then(function(clients) {
                            if (!agendaOcChoicesInstances.client || !clients || !clients[0]) return;
                            var c = clients[0];
                            var label = agendaOcClientSearchChoiceLabel(c);
                            agendaOcChoicesInstances.client.setChoices(
                                [{ value: String(c.id), label: label }],
                                'value',
                                'label',
                                true
                            );
                            try {
                                agendaOcChoicesInstances.client.setChoiceByValue(String(preSelectedClientId));
                            } catch (e) { /* ignore */ }
                            agendaOcApplyClientFromApi(c);
                        })
                        .catch(function() { /* ignore */ });
                }

                agendaOcServicesFlat = agendaOcFlattenServicesFromCategories(svcData.categories);
                agendaOcRebuildServiceSelect(svcSel, svcData.categories || []);
                agendaOcChoicesInstances.service = agendaOcInitServiceChoices(svcSel);

            })
            .catch(function() {
                showToast('Erro ao preparar o formulário.', 'error');
            });

        if (!agendaOcTestFormBound) {
            agendaOcTestFormBound = true;
            $id('agendaOcMember').addEventListener('change', function() {
                agendaOcReloadServicesForMember(this.value || '', function() {
                    var retained = agendaRetainSelectedServicesOfferedByFlat(
                        agendaOcSelectedServices,
                        agendaOcServicesFlat
                    );
                    agendaOcSelectedServices = retained.kept;
                    agendaToastDroppedServicesOnMemberChange(retained.dropped);
                    agendaOcShowServicePicker = agendaOcSelectedServices.length === 0;
                agendaOcRenderSelectedServices();
                updateAgendaOcOutOfHoursWarning();
                });
            });
            var agendaOcTimeSel = $id('agendaOcTime');
            if (agendaOcTimeSel) {
                agendaOcTimeSel.addEventListener('change', updateAgendaOcOutOfHoursWarning);
                agendaOcTimeSel.addEventListener('input', updateAgendaOcOutOfHoursWarning);
            }
            $id('agendaOcService').addEventListener('change', function() {
                var raw = (this.value || '').trim();
                if (!raw) return;
                var svc = agendaOcFindFlatServiceEntry(agendaOcServicesFlat, raw);
                if (!svc) return;
                var already = agendaOcSelectedServices.some(function(s) {
                    return String(s.service_id) === String(svc.service_id) && String(s.service_option_id || '') === String(svc.service_option_id || '');
                });
                if (already) {
                    showToast('Serviço já adicionado.', 'warning');
                } else {
                    agendaOcSelectedServices.push({
                        service_id: svc.service_id,
                        service_option_id: svc.service_option_id || '',
                        name: svc.name || '',
                        duration: parseInt(svc.duration, 10) || 60,
                        price: parseFloat(svc.price) || 0,
                        original_price: svc.original_price != null ? svc.original_price : (parseFloat(svc.price) || 0),
                        formatted_duration: svc.formatted_duration || ((parseInt(svc.duration, 10) || 60) + ' min'),
                        formatted_price: svc.formatted_price || ((parseFloat(svc.price) || 0).toFixed(2).replace('.', ',') + ' €'),
                        category_id: svc.category_id != null ? svc.category_id : null,
                        category_name: svc.category_name || '',
                        available_extras: svc.available_extras || [],
                        extras: []
                    });
                    agendaOcShowServicePicker = false;
                    agendaOcRenderSelectedServices();
                }
                this.value = '';
                if (agendaOcChoicesInstances.service && typeof agendaOcChoicesInstances.service.setChoiceByValue === 'function') {
                    try { agendaOcChoicesInstances.service.setChoiceByValue(''); } catch (e) { /* ignore */ }
                }
            });
            $id('agendaOcAddMoreServicesBtn').addEventListener('click', function() {
                agendaOcShowServicePicker = true;
                agendaOcApplyServiceFieldVisibility();
                var ch = agendaOcChoicesInstances.service;
                var selWrap = $id('agendaOcServiceSelectWrap');
                setTimeout(function() {
                    if (ch && typeof ch.showDropdown === 'function') {
                        try {
                            ch.showDropdown(true);
                            return;
                        } catch (e) { /* ignore */ }
                    }
                    var inner = selWrap && selWrap.querySelector('.choices__inner');
                    if (inner) {
                        inner.click();
                    }
                }, 0);
            });
            $id('agendaMarcacaoTestForm').addEventListener('submit', function(e) {
                e.preventDefault();
                if (!canCreateMarcacao) {
                    showToast('Sem permissão para criar marcações.', 'error');
                    return;
                }
                var mid = ($id('agendaOcMember').value || '').trim();
                if (!mid) {
                    showToast('Selecione um profissional.', 'error');
                    return;
                }
                var cid = (agendaOcSelectedClient && agendaOcSelectedClient.id)
                    ? String(agendaOcSelectedClient.id).trim()
                    : ($id('agendaOcClient').value || '').trim();
                if (!cid) {
                    showToast('Selecione ou crie um cliente.', 'error');
                    return;
                }
                if (!agendaOcSelectedServices.length) {
                    showToast('Adicione pelo menos um serviço.', 'error');
                    return;
                }
                var dStr = agendaOcReadDateStr('agendaOcDate', agendaOcDateFlatpickr);
                var tStr = $id('agendaOcTime').value;
                if (!dStr || !tStr) {
                    showToast('Indique data e hora.', 'error');
                    return;
                }
                var startLocal = dStr + 'T' + tStr;
                var startDate = parseAgendaLocalDateTime(startLocal);
                if (!startDate || isNaN(startDate.getTime())) {
                    showToast('Data ou hora inválida.', 'error');
                    return;
                }
                if (agendaOcSelectedStartIsPast()) {
                    updateAgendaOcPastStartGuard();
                    showToast('Não é possível criar marcações no passado.', 'error');
                    return;
                }
                var totalDuration = agendaOcSelectedServices.reduce(function(sum, s) {
                    var base = parseInt(s.duration, 10) || 0;
                    var ex = (s.extras || []).reduce(function(s2, e) { return s2 + (parseInt(e.duration, 10) || 0); }, 0);
                    return sum + base + ex;
                }, 0);
                if (totalDuration <= 0) totalDuration = 60;
                var endDate = new Date(startDate.getTime() + totalDuration * 60000);
                var endLocal = agendaFormatLocalDateTimeForInput(endDate);

                var clientName = (agendaOcSelectedClient && agendaOcSelectedClient.name) ? agendaOcSelectedClient.name.trim() : '';
                if (!clientName) {
                    var selOpt = $id('agendaOcClient').selectedOptions && $id('agendaOcClient').selectedOptions[0];
                    if (selOpt) {
                        clientName = (selOpt.textContent || '').split('·')[0].trim();
                    }
                }
                var serviceNames = agendaOcSelectedServices.map(function(s) { return s.name || ''; }).filter(Boolean).join(', ');
                var title = (clientName || 'Cliente') + ' - ' + (serviceNames || 'Serviço');
                var btn = $id('agendaOcSubmit');
                btn.disabled = true;
                var origHtml = btn.innerHTML;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>A guardar…';
                var createStatus = (($id('agendaOcStatus') && $id('agendaOcStatus').value) || 'agendado').trim();
                var createAllowedStatuses = ['agendado', 'notificado', 'confirmado', 'chegou', 'iniciado'];
                if (createAllowedStatuses.indexOf(createStatus) === -1) createStatus = 'agendado';
                if (isPrestadorStaff && prestadorAllowedStatuses.indexOf(createStatus) === -1) {
                    createStatus = 'agendado';
                }
                var payload = {
                    title: title,
                    start_at: agendaLocalInputToUtcIso(startLocal),
                    end_at: agendaLocalInputToUtcIso(endLocal),
                    description: $id('agendaOcObs').value,
                    technical_formula: ($id('agendaOcTechnicalFormula') && $id('agendaOcTechnicalFormula').value) || '',
                    technical_products: ($id('agendaOcTechnicalProducts') && $id('agendaOcTechnicalProducts').value) || '',
                    technical_notes: ($id('agendaOcTechnicalNotes') && $id('agendaOcTechnicalNotes').value) || '',
                    event_type: 'marcacao',
                    status: createStatus,
                    user_id: mid,
                    client_id: cid,
                    services: agendaOcSelectedServices.map(function(s) {
                        var row = {
                            service_id: s.service_id,
                            duration: s.duration,
                            price: s.price,
                            original_price: s.original_price != null ? s.original_price : s.price,
                            extras: (s.extras || []).map(function(ex) {
                                return { extra_id: ex.id, duration: ex.duration || 0, price: ex.price || 0 };
                            })
                        };
                        if (s.service_option_id) {
                            row.service_option_id = parseInt(s.service_option_id, 10);
                        }
                        return row;
                    })
                };
                var clinicalPayload = agendaClinicalCollectPayload('agendaOc');
                // Só envia ficha se houver valores — campos obrigatórios não bloqueiam se a ficha não foi preenchida.
                if (clinicalPayload && agendaClinicalPayloadHasValues(clinicalPayload)) {
                    payload.clinical_sheet = clinicalPayload;
                }
                fetch((C.urlEvents || ''), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': C.csrf || '', 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify(payload)
                })
                    .then(function(r) {
                        return r.json().then(function(res) {
                            if (!r.ok) {
                                var msg = res.message || (res.errors ? Object.values(res.errors).flat().join(' ') : null) || 'Erro ao criar marcação.';
                                throw new Error(msg);
                            }
                            return res;
                        });
                    })
                    .then(function(res) {
                        if (res.success && res.event) {
                            agendaClearPendingRemarcacao();
                            var movedStore = agendaEventMovedToOtherStore(res);
                            var storeLabel = res.store_name || (res.event.extendedProps && res.event.extendedProps.store_name) || '';
                            showToast(
                                movedStore
                                    ? (res.message || ('Marcação criada em ' + (storeLabel || 'outra loja') + '.'))
                                    : 'Marcação criada com sucesso!',
                                'success'
                            );
                            if (typeof calendar !== 'undefined') {
                                calendar.refetchEvents();
                            }
                            if (movedStore) {
                                agendaOcReleaseSubmitButton();
                                bootstrap.Offcanvas.getInstance($id('agendaMarcacaoTestOffcanvas'))?.hide();
                                return;
                            }
                            var createdId = res.event.id || (res.event.extendedProps && res.event.extendedProps.id);
                            if (createdId) {
                                openMarcacaoDetailOffcanvas(createdId, {
                                    hideCreateOffcanvas: true,
                                    onDetailOffcanvasShown: function() {
                                        agendaOcReleaseSubmitButton();
                                    },
                                    onDetailOffcanvasFailed: function() {
                                        agendaOcReleaseSubmitButton();
                                    },
                                });
                            } else {
                                agendaOcReleaseSubmitButton();
                                bootstrap.Offcanvas.getInstance($id('agendaMarcacaoTestOffcanvas'))?.hide();
                            }
                        } else {
                            agendaOcReleaseSubmitButton();
                            showToast(res.message || 'Erro ao criar marcação.', 'error');
                        }
                    })
                    .catch(function(err) {
                        agendaOcReleaseSubmitButton();
                        var msg = (err && err.message && String(err.message).indexOf('Unexpected') === -1) ? err.message : 'Erro de ligação.';
                        showToast(msg, 'error');
                    });
            });

            ocEl.addEventListener('hidden.bs.offcanvas', function() {
                clearTimeout(agendaOcClientSearchTimer);
                agendaOcClientSearchTimer = null;
                agendaOcDestroyTestChoices();
                agendaOcResetClientUi();
                agendaOcServicesFlat = [];
                agendaOcSelectedServices = [];
                agendaOcShowServicePicker = true;
                agendaOcRenderSelectedServices();
                agendaOcSyncStatusSelect('agendado');
                agendaClinicalClosePanel('agendaOc');
                agendaClinicalResetState('agendaOc');
            });
            if (!agendaOcClientChangeBound) {
                agendaOcClientChangeBound = true;
                $id('agendaOcClient').addEventListener('change', function() {
                    var id = (this.value || '').trim();
                    if (!id) {
                        agendaOcSelectedClient = null;
                        return;
                    }
                    fetch(agendaClientsUrl + '?client_id=' + encodeURIComponent(id), { headers: { 'Accept': 'application/json' } })
                        .then(function(r) { return r.json(); })
                        .then(function(clients) {
                            if (clients && clients[0]) {
                                agendaOcApplyClientFromApi(clients[0]);
                            }
                        })
                        .catch(function() { /* ignore */ });
                });
                $id('agendaOcClientEditBtn').addEventListener('click', function() {
                    agendaOcEnterClientSearchMode();
                });
                agendaOcBindClientDetailsToggle('agendaOc');
                agendaOcBindClientAllergiesIcon('agendaOc');
                var ocCancelEdit = $id('agendaOcClientCancelEditBtn');
                if (ocCancelEdit) {
                    ocCancelEdit.addEventListener('click', function() { agendaOcCancelClientEdit(); });
                }
                var agendaOcProfileFieldBind = [
                    { field: 'name', text: 'agendaOcClientSelectedName', input: 'agendaOcClientNameInput' },
                    { field: 'phone', add: 'agendaOcClientPhoneAddBtn', text: 'agendaOcClientSelectedPhone', input: 'agendaOcClientPhoneInput' },
                    { field: 'email', add: 'agendaOcClientEmailAddBtn', text: 'agendaOcClientSelectedEmail', input: 'agendaOcClientEmailInput' },
                    { field: 'birth_date', add: 'agendaOcClientBirthDateAddBtn', text: 'agendaOcClientSelectedBirthDate', input: 'agendaOcClientBirthDateInput' },
                    { field: 'nif', add: 'agendaOcClientNifAddBtn', text: 'agendaOcClientSelectedNif', input: 'agendaOcClientNifInput' },
                    { field: 'origem', add: 'agendaOcClientOrigemAddBtn', text: 'agendaOcClientSelectedOrigem', input: 'agendaOcClientOrigemInput' },
                    { field: 'profissao', add: 'agendaOcClientProfissaoAddBtn', text: 'agendaOcClientSelectedProfissao', input: 'agendaOcClientProfissaoInput' },
                    { field: 'nationality', add: 'agendaOcClientNationalityAddBtn', text: 'agendaOcClientSelectedNationality', input: 'agendaOcClientNationalityInput' },
                    { field: 'preferred_schedule', add: 'agendaOcClientPreferredScheduleAddBtn', text: 'agendaOcClientSelectedPreferredSchedule', input: 'agendaOcClientPreferredScheduleInput' },
                    { field: 'allergies', add: 'agendaOcClientAllergiesAddBtn', text: 'agendaOcClientSelectedAllergies', input: 'agendaOcClientAllergiesInput' }
                ];
                agendaOcProfileFieldBind.forEach(function(cfg) {
                    var start = function() { agendaOcStartProfileInlineEdit(cfg.field); };
                    var addBtn = cfg.add ? $id(cfg.add) : null;
                    var textEl = $id(cfg.text);
                    var input = $id(cfg.input);
                    if (addBtn) addBtn.addEventListener('click', start);
                    if (textEl) {
                        textEl.addEventListener('click', function() {
                            if (textEl.classList.contains('d-none') || textEl.classList.contains('agenda-oc-client-panel__value-text--readonly')) return;
                            start();
                        });
                        textEl.addEventListener('keydown', function(ev) {
                            if (ev.key !== 'Enter' && ev.key !== ' ') return;
                            if (textEl.classList.contains('d-none') || textEl.classList.contains('agenda-oc-client-panel__value-text--readonly')) return;
                            ev.preventDefault();
                            start();
                        });
                    }
                    if (input) {
                        input.addEventListener('keydown', function(ev) {
                            if (ev.key === 'Enter') {
                                ev.preventDefault();
                                agendaOcSaveProfileInlineField(cfg.field);
                            } else if (ev.key === 'Escape') {
                                ev.preventDefault();
                                ev.stopPropagation();
                                if (agendaOcClientProfileSaving) return;
                                agendaOcSetClientProfileEditMode(false);
                            }
                        });
                        if (cfg.field === 'origem' || cfg.field === 'preferred_schedule') {
                            input.addEventListener('change', function() {
                                agendaOcSaveProfileInlineField(cfg.field);
                            });
                        }
                    }
                });
                var ocNifEdit = $id('agendaOcClientNifEditBtn');
                if (ocNifEdit) ocNifEdit.addEventListener('click', function() { agendaOcStartClientNifEdit(); });
                var ocNifSave = $id('agendaOcClientNifSaveBtn');
                if (ocNifSave) ocNifSave.addEventListener('click', function() { agendaOcSaveClientNifInline(); });
                var ocNifCancel = $id('agendaOcClientNifCancelBtn');
                if (ocNifCancel) ocNifCancel.addEventListener('click', function() { agendaOcCancelClientNifEdit(); });
                var ocNifInput = $id('agendaOcClientNifInput');
                if (ocNifInput) {
                    ocNifInput.addEventListener('blur', function() {
                        if (!agendaOcClientNifEditing || agendaOcClientNifSaving) return;
                        var card = $id('agendaOcClientSelectedCard');
                        if (card && card.classList.contains('agenda-oc-client-selected-card--panel')) return;
                        var value = String(ocNifInput.value || '').trim();
                        var current = String((agendaOcSelectedClient && agendaOcSelectedClient.nif) || '').trim();
                        if (value === current) {
                            agendaOcCancelClientNifEdit();
                        }
                    });
                }
                var showNewBtn = $id('agendaOcShowNewClientBtn');
                if (showNewBtn) showNewBtn.addEventListener('click', function() { agendaOcShowNewClientMode(); });
                var cancelNewBtn = $id('agendaOcCancelNewClientBtn');
                if (cancelNewBtn) cancelNewBtn.addEventListener('click', function() { agendaOcShowClientSearchMode(); });
                var agendaExistingCard = $id('agendaOcClientSearchMode');
                if (agendaExistingCard) {
                    agendaExistingCard.addEventListener('focusin', function() { agendaOcSetClientChoiceActive('existing'); });
                    agendaExistingCard.addEventListener('click', function() { agendaOcSetClientChoiceActive('existing'); });
                }
                var agendaNewForm = $id('agendaOcClientNewMode');
                if (agendaNewForm) {
                    agendaNewForm.addEventListener('focusin', function() { agendaOcSetClientChoiceActive('new'); });
                }
                var agendaOcNewClientSubmitBtn = $id('agendaOcNewClientSubmit');
                if (agendaOcNewClientSubmitBtn) {
                    agendaOcNewClientSubmitBtn.addEventListener('click', function() {
                        var name = ($id('agendaOcNewClientName') && $id('agendaOcNewClientName').value || '').trim();
                        var email = ($id('agendaOcNewClientEmail') && $id('agendaOcNewClientEmail').value || '').trim();
                        var nif = ($id('agendaOcNewClientNif') && $id('agendaOcNewClientNif').value || '').trim();
                        var birthDate = ($id('agendaOcNewClientBirthDate') && $id('agendaOcNewClientBirthDate').value || '').trim();
                        var newMode = $id('agendaOcClientNewMode');
                        var iti = newMode && newMode._agendaPhoneIti;
                        if (!agendaAssertClientFullName(name)) {
                            return;
                        }
                        if (nif !== '' && !/^\d{9}$/.test(nif)) {
                            showToast('O NIF deve ter 9 dígitos.', 'error');
                            return;
                        }
                        if (birthDate !== '' && !/^\d{4}-\d{2}-\d{2}$/.test(birthDate)) {
                            showToast('Indique uma data de nascimento válida.', 'error');
                            return;
                        }
                        if (!iti) {
                            agendaOcInitNewClientPhoneIntl();
                            iti = newMode && newMode._agendaPhoneIti;
                        }
                        if (!iti) {
                            showToast('Campo de telemóvel indisponível. Recarregue a página.', 'error');
                            return;
                        }
                        iti.promise.then(function() {
                            if (!iti.isValidNumber()) {
                                showToast('Indique um número de telemóvel válido para o país selecionado (ex.: 9 dígitos em Portugal).', 'error');
                                return;
                            }
                            var phone = iti.getNumber();
                            var btn = $id('agendaOcNewClientSubmit');
                            btn.disabled = true;
                            var origTxt = btn.textContent;
                            btn.textContent = 'A criar…';
                            fetch(agendaClientsUrl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                                body: JSON.stringify({
                                    name: name,
                                    email: email || null,
                                    phone: phone,
                                    nif: nif || null,
                                    birth_date: birthDate || null
                                })
                            })
                                .then(function(r) {
                                    return r.json().then(function(data) {
                                        if (!r.ok) {
                                            throw new Error(agendaStoreClientCreateErrorMessage(data));
                                        }
                                        return data;
                                    });
                                })
                                .then(function(client) {
                                    btn.disabled = false;
                                    btn.textContent = origTxt;
                                    agendaOcShowClientSearchMode();
                                    agendaOcApplyClientFromApi(client);
                                    showToast('Cliente criado com sucesso.', 'success');
                                })
                                .catch(function(err) {
                                    btn.disabled = false;
                                    btn.textContent = origTxt;
                                    showToast(err.message || 'Erro ao criar cliente.', 'error');
                                });
                        }).catch(function() {
                            showToast('Não foi possível validar o número. Verifique a ligação e tente de novo.', 'error');
                        });
                    });
                }
            }
        }
    }

    /** Cliente pendente para remarcar após pagar / Faltou / Cancelar. */
    var agendaPendingRemarcacaoClient = null;

    function agendaGetPendingRemarcacaoClientId() {
        return agendaPendingRemarcacaoClient && agendaPendingRemarcacaoClient.id
            ? String(agendaPendingRemarcacaoClient.id)
            : null;
    }

    function agendaSyncToastsAbovePendingRemarcacaoCard() {
        var toastBox = document.getElementById('appToastContainer');
        var card = $id('agendaPendingRemarcacaoCard');
        if (!toastBox) {
            return;
        }
        var visible = !!(card && !card.classList.contains('d-none') && !card.hasAttribute('hidden'));
        if (!visible) {
            toastBox.classList.remove('agenda-toast-above-remarcacao');
            toastBox.style.removeProperty('bottom');
            return;
        }
        var cardBottom = 16;
        try {
            var cs = window.getComputedStyle(card);
            var parsed = parseFloat(cs.bottom);
            if (Number.isFinite(parsed)) {
                cardBottom = parsed;
            }
        } catch (e) { /* ignore */ }
        var gap = 12;
        var lift = Math.ceil((card.offsetHeight || 48) + cardBottom + gap);
        toastBox.classList.add('agenda-toast-above-remarcacao');
        toastBox.style.bottom = lift + 'px';
    }

    function agendaClearPendingRemarcacao() {
        agendaPendingRemarcacaoClient = null;
        var card = $id('agendaPendingRemarcacaoCard');
        if (card) {
            card.classList.add('d-none');
            card.setAttribute('hidden', 'hidden');
        }
        agendaSyncToastsAbovePendingRemarcacaoCard();
    }

    function agendaArmPendingRemarcacaoFromClient(clientId, clientName) {
        var id = clientId != null ? String(clientId).trim() : '';
        if (!id) {
            return;
        }
        agendaPendingRemarcacaoClient = {
            id: id,
            name: (clientName && String(clientName).trim()) ? String(clientName).trim() : 'Cliente'
        };
        var nameEl = $id('agendaPendingRemarcacaoClientName');
        if (nameEl) {
            nameEl.textContent = agendaPendingRemarcacaoClient.name;
        }
        var card = $id('agendaPendingRemarcacaoCard');
        if (card) {
            card.classList.remove('d-none');
            card.removeAttribute('hidden');
        }
        agendaSyncToastsAbovePendingRemarcacaoCard();
    }

    function agendaMaybeArmPendingRemarcacaoFromPayment() {
        var sw = $id('paymentAgendarNovaMarcacao');
        if (!sw || !sw.checked) {
            return;
        }
        var cid = (eventDetailSelectedClient && eventDetailSelectedClient.id)
            || (eventDetailCurrentData && eventDetailCurrentData.client_id)
            || null;
        var cname = (eventDetailSelectedClient && eventDetailSelectedClient.name)
            || (eventDetailCurrentData && eventDetailCurrentData.client_name)
            || '';
        agendaArmPendingRemarcacaoFromClient(cid, cname);
    }

    function agendaResetPaymentRemarcacaoSwitch() {
        var sw = $id('paymentAgendarNovaMarcacao');
        if (sw) {
            sw.checked = false;
        }
        var wrap = $id('paymentAgendarNovaMarcacaoWrap');
        if (!wrap) {
            return;
        }
        var hasClient = !!(
            (eventDetailSelectedClient && eventDetailSelectedClient.id)
            || (eventDetailCurrentData && eventDetailCurrentData.client_id)
        );
        wrap.classList.toggle('d-none', !hasClient);
    }

    function openNovaMarcacaoModal(startStr, endStr, resourceId, preSelectedClientId) {
        if (!canCreateMarcacao) {
            showToast('Sem permissão para criar marcações.', 'error');
            return;
        }
        var clientId = preSelectedClientId || agendaGetPendingRemarcacaoClientId();
        openAgendaMarcacaoTestOffcanvas(startStr, endStr, resourceId, clientId);
    }

    /** intl-tel-input: formulário «Novo cliente» no offcanvas (nova marcação / editar marcação) */
    function destroyAgendaCreateClientIntl(popup) {
        if (popup && popup._agendaPhoneIti) {
            try {
                popup._agendaPhoneIti.destroy();
            } catch (e) { /* ignore */ }
            popup._agendaPhoneIti = null;
        }
    }
    /** Carrega i18n PT (países + interface) como em clientes/partials/intl-phone-init. */
    function initAgendaCreateClientIntl(phoneInput, popup) {
        destroyAgendaCreateClientIntl(popup);
        if (!phoneInput || typeof window.intlTelInput !== 'function') {
            return Promise.resolve();
        }
        var intlPtBase = 'https://cdn.jsdelivr.net/npm/intl-tel-input@23.8.1/build/js/i18n/pt';
        var loadPt = Promise.all([
            import(intlPtBase + '/countries.js'),
            import(intlPtBase + '/interface.js'),
        ]).then(function(mods) {
            return Object.assign({}, mods[0].default, mods[1].default);
        }).catch(function(err) {
            console.warn('intl-tel-input (agenda): locale PT não carregado', err);
            return {};
        });
        return loadPt.then(function(ptI18n) {
            var iti = window.intlTelInput(phoneInput, {
                initialCountry: 'pt',
                countryOrder: ['pt', 'br', 'es', 'fr', 'gb', 'de'],
                separateDialCode: true,
                strictMode: true,
                validationNumberType: 'MOBILE',
                utilsScript: 'https://cdn.jsdelivr.net/npm/intl-tel-input@23.8.1/build/js/utils.js',
                i18n: Object.assign({}, ptI18n, {
                    searchPlaceholder: 'Pesquisar',
                    zeroSearchResults: 'Nenhum resultado',
                }),
            });
            popup._agendaPhoneIti = iti;
        });
    }

    function eventDetailSaveBtnDefaultHtml() {
        return '<span class="event-detail-header-save-label event-detail-header-save-label--long">Guardar alterações</span><span class="event-detail-header-save-label event-detail-header-save-label--short">Guardar</span>';
    }

    function openEventDetailUnsavedChangesModal() {
        var modalEl = $id('eventDetailUnsavedChangesModal');
        if (!modalEl || typeof bootstrap === 'undefined') {
            return;
        }
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    function buildEventDetailSavePayload() {
        if (eventDetailCurrentData && eventDetailCurrentData.event_type === 'marcacao') {
            eventDetailOcSyncHiddenFromPickers();
        }
        var id = $id('eventDetailEditId').value;
        var title = eventDetailCurrentData?.title || '';
        if (eventDetailCurrentData?.event_type === 'marcacao' && eventDetailSelectedServices.length > 0) {
            var clientName = (eventDetailSelectedClient && eventDetailSelectedClient.name) || eventDetailCurrentData.client_name || '';
            var serviceNames = eventDetailSelectedServices.map(function(s) { return s.name; }).join(', ');
            title = (clientName || 'Cliente') + ' - ' + serviceNames;
        }
        var totalDur = eventDetailEffectiveDurationMinutes();
        var startStr = $id('eventDetailEditStart').value;
        var endStr = $id('eventDetailEditEnd').value || startStr;
        if (totalDur > 0 && startStr) {
            var start = new Date(startStr);
            if (!isNaN(start.getTime())) {
                var end = new Date(start.getTime() + totalDur * 60 * 1000);
                endStr = agendaFormatLocalDateTimeForInput(end);
            }
        }
        var obsVal = ($id('eventDetailOcObs') && $id('eventDetailOcObs').value) || '';
        var techFormulaVal = ($id('eventDetailOcTechnicalFormula') && $id('eventDetailOcTechnicalFormula').value) || '';
        var techProductsVal = ($id('eventDetailOcTechnicalProducts') && $id('eventDetailOcTechnicalProducts').value) || '';
        var techNotesVal = ($id('eventDetailOcTechnicalNotes') && $id('eventDetailOcTechnicalNotes').value) || '';
        var payload = {
            title: title,
            start_at: agendaLocalInputToUtcIso(startStr),
            end_at: agendaLocalInputToUtcIso(endStr),
            description: obsVal,
            technical_formula: techFormulaVal,
            technical_products: techProductsVal,
            technical_notes: techNotesVal,
            status: $id('eventDetailStatus').value
        };
        if (eventDetailCurrentData?.event_type === 'marcacao') {
            var memV = ($id('eventDetailOcMember') && $id('eventDetailOcMember').value || '').trim();
            if (memV) payload.user_id = memV;
            payload.client_id = eventDetailSelectedClient ? eventDetailSelectedClient.id : null;
            payload.services = eventDetailSelectedServices.map(function(s) {
                var row = {
                    service_id: s.service_id,
                    duration: s.duration,
                    price: s.price,
                    original_price: s.original_price != null ? s.original_price : s.price,
                    extras: (s.extras || []).map(function(e) { return { extra_id: e.id, duration: e.duration || 0, price: e.price || 0 }; })
                };
                if (s.service_option_id) {
                    row.service_option_id = parseInt(s.service_option_id, 10);
                }
                return row;
            });
            var clinicalPayload = agendaClinicalCollectPayload('eventDetailOc');
            if (clinicalPayload && agendaClinicalPayloadHasValues(clinicalPayload)) {
                payload.clinical_sheet = clinicalPayload;
            }
        }
        var needNotifyConfirm = eventDetailCurrentData
            && eventDetailCurrentData.event_type === 'marcacao'
            && payload.client_id
            && eventDetailScheduleTimesChanged(payload);

        return { id: id, payload: payload, needNotifyConfirm: needNotifyConfirm };
    }

    function eventDetailMarkPersistedSnapshot(payload) {
        eventDetailOriginalStartAt = payload.start_at;
        eventDetailOriginalEndAt = payload.end_at;
        eventDetailOriginalDescription = payload.description || '';
        eventDetailOriginalTechnicalFormula = payload.technical_formula || '';
        eventDetailOriginalTechnicalProducts = payload.technical_products || '';
        eventDetailOriginalTechnicalNotes = payload.technical_notes || '';
        eventDetailOriginalUserId = String(payload.user_id || '').trim();
        eventDetailOriginalClientId = payload.client_id || null;
        eventDetailOriginalStatus = payload.status || eventDetailOriginalStatus;
        eventDetailServicesMutated = false;
        if (payload && payload.clinical_sheet) {
            if (eventDetailCurrentData) eventDetailCurrentData.clinical_sheet = payload.clinical_sheet;
            var clinicalSt = agendaClinicalEnsureState('eventDetailOc');
            clinicalSt.sheet = payload.clinical_sheet;
            agendaClinicalMergeValuesIntoStash(clinicalSt, clinicalSt.values || {}, { clearEmpty: true });
            agendaClinicalSeedStashFromSheet(clinicalSt, payload.clinical_sheet);
        }
    }

    function eventDetailHasUnsavedChanges() {
        if (!eventDetailCurrentData || eventDetailCurrentData.event_type !== 'marcacao') return false;
        if (eventDetailIsStillHydrating()) return false;
        var desc = ($id('eventDetailOcObs') && $id('eventDetailOcObs').value) || '';
        if (desc !== eventDetailOriginalDescription) return true;
        var techFormula = ($id('eventDetailOcTechnicalFormula') && $id('eventDetailOcTechnicalFormula').value) || '';
        if (techFormula !== eventDetailOriginalTechnicalFormula) return true;
        var techProducts = ($id('eventDetailOcTechnicalProducts') && $id('eventDetailOcTechnicalProducts').value) || '';
        if (techProducts !== eventDetailOriginalTechnicalProducts) return true;
        var techNotes = ($id('eventDetailOcTechnicalNotes') && $id('eventDetailOcTechnicalNotes').value) || '';
        if (techNotes !== eventDetailOriginalTechnicalNotes) return true;
        var member = String(($id('eventDetailOcMember') && $id('eventDetailOcMember').value) || '').trim();
        if (member !== eventDetailOriginalUserId) return true;
        var clientId = eventDetailSelectedClient ? eventDetailSelectedClient.id : null;
        if ((clientId || null) != (eventDetailOriginalClientId || null)) return true;
        if (eventDetailServicesMutated) return true;
        var status = $id('eventDetailStatus')?.value || '';
        if (status !== eventDetailOriginalStatus) return true;
        var built = buildEventDetailSavePayload();
        return !!(built && built.payload && eventDetailScheduleTimesChanged(built.payload));
    }

    function eventDetailMergeCalendarEventFromSaveResponse(res) {
        if (!res || !res.event || !eventDetailCurrentData) {
            return;
        }
        var ev = res.event;
        var ep = ev.extendedProps || {};
        Object.keys(ep).forEach(function(k) {
            eventDetailCurrentData[k] = ep[k];
        });
        if (ev.title) {
            eventDetailCurrentData.title = ev.title;
        }
        if (ev.start) {
            eventDetailCurrentData.start_at = ev.start;
        }
        if (ev.end) {
            eventDetailCurrentData.end_at = ev.end;
        }
        if (typeof EventDetail !== 'undefined' && typeof EventDetail.updateTotal === 'function') {
            EventDetail.updateTotal();
        }
    }

    function persistEventDetailChanges(options) {
        options = options || {};
        var built = buildEventDetailSavePayload();
        if (!built.id) {
            if (options.onError) options.onError();
            return;
        }
        if (eventDetailCurrentData?.event_type === 'marcacao') {
            var clientId = eventDetailSelectedClient && eventDetailSelectedClient.id
                ? String(eventDetailSelectedClient.id).trim()
                : '';
            if (!clientId) {
                showToast('Selecione ou crie um cliente.', 'error');
                if (options.onError) options.onError();
                return;
            }
        }
        var id = built.id;
        var payload = built.payload;
        if (built.needNotifyConfirm) {
            if (options.skipNotifyConfirm) {
                payload = Object.assign({}, payload, { notify_client: false });
            } else {
                agendaDragPending = {
                    kind: 'eventDetail',
                    eventId: id,
                    putPayload: payload,
                    extendedProps: getEventDetailNotifyExtendedProps(),
                    resumeAfterSave: !!eventDetailPendingActionAfterSave
                };
                openAgendaDragConfirmModal(agendaDragPending.extendedProps);
                return;
            }
        }
        var btn = $id('eventDetailSaveBtn');
        eventDetailAutoSaveInProgress = true;
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span><span class="visually-hidden">A guardar…</span>';
        }
        fetch((C.urlEvents || '') + '/' + id, {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(payload)
        })
        .then(function(r) {
            return r.json().then(function(res) {
                if (!r.ok) {
                    var msg = res.message || (res.errors ? Object.values(res.errors).flat().join(' ') : null) || 'Erro ao guardar.';
                    throw new Error(msg);
                }
                return res;
            });
        })
        .then(function(res) {
            eventDetailAutoSaveInProgress = false;
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = eventDetailSaveBtnDefaultHtml();
            }
            if (res.success && res.event) {
                eventDetailWasSaved = true;
                eventDetailMarkPersistedSnapshot(payload);
                if (agendaEventMovedToOtherStore(res)) {
                    var movedEv = calendar.getEventById(id);
                    if (movedEv) {
                        movedEv.remove();
                    }
                    calendar.refetchEvents();
                    showToast(res.message || ('Marcação transferida para ' + (res.store_name || 'outra loja') + '.'), 'success');
                    eventDetailAutoSaveClosing = true;
                    bootstrap.Offcanvas.getInstance($id('eventDetailEditModal'))?.hide();
                    if (options.onSuccess) options.onSuccess(res);
                    return;
                }
                eventDetailMergeCalendarEventFromSaveResponse(res);
                var ev = calendar.getEventById(id);
                if (ev) {
                    ev.setProp('title', res.event.title);
                    ev.setStart(res.event.start);
                    ev.setEnd(res.event.end);
                    var ep = res.event.extendedProps || {};
                    Object.keys(ep).forEach(function(k) { ev.setExtendedProp(k, ep[k]); });
                }
                calendar.refetchEvents();
                if (options.closeAfterSave) {
                    eventDetailAutoSaveClosing = true;
                    bootstrap.Offcanvas.getInstance($id('eventDetailEditModal'))?.hide();
                }
                if (options.onSuccess) options.onSuccess(res);
            } else {
                showToast(res.message || 'Erro ao guardar.', 'error');
                if (options.onError) options.onError(res);
            }
        })
        .catch(function(err) {
            eventDetailAutoSaveInProgress = false;
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = eventDetailSaveBtnDefaultHtml();
            }
            var msg = agendaFriendlyNetworkErrorMessage(err, 'Erro de ligação. Verifique os logs do servidor se o problema persistir.');
            showToast(msg, 'error');
            if (options.onError) options.onError(err);
        });
    }

    function eventDetailRestorePaymentTriggerButtons() {
        ['eventDetailPaymentBtn', 'eventDetailReservaBtn', 'eventDetailPayCurrentBtn', 'eventDetailPayAllBtn'].forEach(function(id) {
            var el = $id(id);
            if (!el || !el.dataset.paymentFlowPrevHtml) {
                return;
            }
            el.innerHTML = el.dataset.paymentFlowPrevHtml;
            delete el.dataset.paymentFlowPrevHtml;
        });
    }

    function eventDetailCompletePaymentFlow() {
        eventDetailPaymentFlowInProgress = false;
        eventDetailRestorePaymentTriggerButtons();
        if (eventDetailCurrentData) {
            setEventDetailPaymentAndReadOnly(
                eventDetailExistingSale,
                eventDetailCurrentData.event_type || 'marcacao',
                (eventDetailSelectedServices && eventDetailSelectedServices.length) || 0
            );
        }
    }

    function eventDetailBeginPaymentFlow(triggerBtn) {
        if (eventDetailPaymentFlowInProgress) {
            return false;
        }
        eventDetailPaymentFlowInProgress = true;
        ['eventDetailPaymentBtn', 'eventDetailPaymentDropupToggle', 'eventDetailPayCurrentBtn', 'eventDetailPayAllBtn', 'eventDetailReservaBtn'].forEach(function(id) {
            var el = $id(id);
            if (el) {
                el.disabled = true;
            }
        });
        if (triggerBtn) {
            triggerBtn.dataset.paymentFlowPrevHtml = triggerBtn.innerHTML;
            var label = String(triggerBtn.dataset.paymentFlowLabel || triggerBtn.textContent || '').replace(/\s+/g, ' ').trim() || 'Pagamento';
            triggerBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>' + label;
        }
        return true;
    }

    function eventDetailRunPendingActionAfterSave(res) {
        var fn = eventDetailPendingActionAfterSave;
        eventDetailPendingActionAfterSave = null;
        if (typeof fn === 'function') {
            fn(res);
        }
    }

    function eventDetailEnsureSavedBeforeAction(actionFn) {
        if (typeof actionFn !== 'function') {
            return;
        }
        if (!eventDetailCurrentData || eventDetailCurrentData.event_type !== 'marcacao') {
            actionFn();
            return;
        }
        if (!eventDetailHasUnsavedChanges()) {
            actionFn();
            return;
        }
        var eventId = $id('eventDetailEditId') && $id('eventDetailEditId').value;
        if (!eventId) {
            showToast('Guarde a marcação antes de continuar.', 'warning');
            eventDetailCompletePaymentFlow();
            return;
        }
        eventDetailPendingActionAfterSave = actionFn;
        persistEventDetailChanges({
            skipNotifyConfirm: true,
            onSuccess: function(res) {
                eventDetailRunPendingActionAfterSave(res);
            },
            onError: function() {
                eventDetailPendingActionAfterSave = null;
                eventDetailCompletePaymentFlow();
            }
        });
    }

    function eventDetailLaunchPaymentFlow(triggerBtn, actionFn) {
        if (!triggerBtn || triggerBtn.disabled) {
            if (triggerBtn && triggerBtn.id === 'eventDetailPaymentBtn') {
                showToast(agendaCashRegisterClosedMessage(), 'warning');
            }
            return;
        }
        if (!eventDetailBeginPaymentFlow(triggerBtn)) {
            return;
        }
        eventDetailEnsureSavedBeforeAction(actionFn);
    }

    $id('eventDetailEditForm').addEventListener('submit', function(e) {
        e.preventDefault();
        persistEventDetailChanges({ closeAfterSave: true });
    });

    $id('eventDetailUnsavedDiscardBtn').addEventListener('click', function() {
        var modalEl = $id('eventDetailUnsavedChangesModal');
        bootstrap.Modal.getInstance(modalEl)?.hide();
        eventDetailDiscardClosing = true;
        bootstrap.Offcanvas.getInstance($id('eventDetailEditModal'))?.hide();
    });

    $id('eventDetailUnsavedSaveBtn').addEventListener('click', function() {
        var modalEl = $id('eventDetailUnsavedChangesModal');
        bootstrap.Modal.getInstance(modalEl)?.hide();
        persistEventDetailChanges({ closeAfterSave: true });
    });

    $id('eventDetailEditModal').addEventListener('hide.bs.offcanvas', function(e) {
        if (eventDetailWasSaved || eventDetailDiscardClosing || eventDetailAutoSaveClosing) {
            return;
        }
        if (eventDetailAutoSaveInProgress) {
            e.preventDefault();
            return;
        }
        if (eventDetailIsStillHydrating()) {
            eventDetailDiscardClosing = true;
            eventDetailAbortOcHydrate();
            return;
        }
        if (eventDetailHasUnsavedChanges()) {
            e.preventDefault();
            openEventDetailUnsavedChangesModal();
        }
    });

    /** Polling / modal de espera MB WAY (Stripe). */
    var MBWAY_POLL_MS = 1000;
    var MBWAY_FIRST_POLL_MS = 700;
    var MBWAY_MAX_WAIT_MS = 4 * 60 * 1000;
    var paymentMbwayFinalizeInterval = null;
    var paymentMbwayCountdownInterval = null;
    var paymentMbwayFinalizeSucceeded = false;
    var paymentMbwayFinalizeRequestPending = false;
    var paymentMbwayAwaiting = false;
    var paymentMbwayWaitState = null;
    var paymentMbwayCancelInFlight = false;
    var paymentMbwayDeadlineReached = false;

    function paymentModalStopMbwayFinalizePoll() {
        if (paymentMbwayFinalizeInterval !== null) {
            clearInterval(paymentMbwayFinalizeInterval);
            paymentMbwayFinalizeInterval = null;
        }
        paymentMbwayFinalizeRequestPending = false;
    }

    function paymentModalStopMbwayCountdown() {
        if (paymentMbwayCountdownInterval !== null) {
            clearInterval(paymentMbwayCountdownInterval);
            paymentMbwayCountdownInterval = null;
        }
    }

    function paymentModalFormatMbwayCountdown(msLeft) {
        var totalSec = Math.max(0, Math.ceil(msLeft / 1000));
        var m = Math.floor(totalSec / 60);
        var s = totalSec % 60;
        return m + ':' + String(s).padStart(2, '0');
    }

    function paymentModalUpdateMbwayCountdownDisplay(msLeft) {
        var el = $id('mbwayWaitingCountdown');
        if (el) el.textContent = paymentModalFormatMbwayCountdown(msLeft);
    }

    function paymentModalSetMbwayAwaiting(active) {
        paymentMbwayAwaiting = !!active;
        var payModal = $id('paymentModal');
        var closeBtn = $id('paymentModalCloseBtn');
        var cancelBtn = $id('paymentCancelBtn');
        if (payModal) {
            payModal.setAttribute('data-mbway-awaiting', paymentMbwayAwaiting ? '1' : '0');
            if (paymentMbwayAwaiting) {
                payModal.setAttribute('data-bs-keyboard', 'false');
            } else {
                payModal.removeAttribute('data-bs-keyboard');
            }
        }
        if (closeBtn) closeBtn.disabled = paymentMbwayAwaiting;
        if (cancelBtn) cancelBtn.disabled = paymentMbwayAwaiting;
    }

    function paymentModalHideMbwayWaitingModal() {
        var el = $id('mbwayWaitingModal');
        if (!el) return;
        var inst = bootstrap.Modal.getInstance(el);
        if (inst) inst.hide();
    }

    function paymentModalShowMbwayWaitingModal() {
        var el = $id('mbwayWaitingModal');
        if (!el || !window.bootstrap || !bootstrap.Modal) return;
        paymentModalUpdateMbwayCountdownDisplay(MBWAY_MAX_WAIT_MS);
        bootstrap.Modal.getOrCreateInstance(el, { backdrop: 'static', keyboard: false }).show();
        // Keep wait modal above payment modal backdrops.
        requestAnimationFrame(function() {
            el.style.zIndex = '1080';
            var backdrops = document.querySelectorAll('.modal-backdrop');
            if (backdrops.length) {
                backdrops[backdrops.length - 1].style.zIndex = '1075';
            }
        });
    }

    function paymentModalClearMbwayWait(opts) {
        opts = opts || {};
        paymentModalStopMbwayFinalizePoll();
        paymentModalStopMbwayCountdown();
        paymentModalSetMbwayAwaiting(false);
        paymentMbwayWaitState = null;
        paymentMbwayCancelInFlight = false;
        paymentMbwayDeadlineReached = false;
        var cancelBtn = $id('mbwayWaitingCancelBtn');
        if (cancelBtn) {
            cancelBtn.disabled = false;
            cancelBtn.textContent = 'Cancelar';
        }
        if (!opts.keepWaitingModal) {
            paymentModalHideMbwayWaitingModal();
        }
    }

    function paymentModalMbwayCancelUrl(state) {
        if (!state) return '';
        if (state.mode === 'reserva') {
            return paymentModalDepositUrl('agendaDepositMbwayCancelUrl', state.eventId);
        }
        return C.agendaCheckoutMbwayCancelUrl || '';
    }

    function paymentModalMbwayFinalizeUrl(state) {
        if (!state) return '';
        if (state.mode === 'reserva') {
            return paymentModalDepositUrl('agendaDepositMbwayFinalizeUrl', state.eventId);
        }
        return C.agendaCheckoutMbwayFinalizeUrl || '';
    }

    function paymentModalMbwayStatusUrl(state) {
        if (!state) return '';
        if (state.mode === 'reserva') {
            return paymentModalDepositUrl('agendaDepositMbwayStatusUrl', state.eventId);
        }
        return C.agendaCheckoutMbwayStatusUrl || '';
    }

    function paymentModalRequestMbwayCancel(reason, done) {
        var state = paymentMbwayWaitState;
        if (!state || !state.paymentIntentId) {
            if (typeof done === 'function') done({ ok: false });
            return;
        }
        var url = paymentModalMbwayCancelUrl(state);
        if (!url) {
            if (typeof done === 'function') done({ ok: false });
            return;
        }
        var body = {
            payment_intent_id: state.paymentIntentId,
            cancellation_reason: reason || 'requested_by_customer'
        };
        if (state.mode !== 'reserva') {
            body.event_id = state.eventId;
        }
        fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body)
        })
        .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res || {} }; }); })
        .then(function(pack) {
            if (typeof done === 'function') done(pack);
        })
        .catch(function() {
            if (typeof done === 'function') done({ ok: false, res: {} });
        });
    }

    function paymentModalOnMbwayWaitSuccess(res) {
        var state = paymentMbwayWaitState;
        paymentMbwayFinalizeSucceeded = true;
        paymentModalClearMbwayWait();
        if (state && typeof state.onSuccess === 'function') {
            state.onSuccess(res || {});
        }
    }

    function paymentModalExpireOrCancelMbwayWait(reason, toastMsg) {
        if (paymentMbwayFinalizeSucceeded || paymentMbwayCancelInFlight) return;
        paymentMbwayCancelInFlight = true;
        paymentModalStopMbwayFinalizePoll();
        paymentModalStopMbwayCountdown();
        var cancelBtn = $id('mbwayWaitingCancelBtn');
        if (cancelBtn) {
            cancelBtn.disabled = true;
            cancelBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>A cancelar...';
        }
        paymentModalRequestMbwayCancel(reason, function(pack) {
            var status = pack && pack.res ? String(pack.res.status || '') : '';
            if (status === 'succeeded') {
                // Cliente pagou no instante do cancel — tentar finalize uma vez.
                paymentMbwayCancelInFlight = false;
                paymentModalAttemptMbwayFinalize(true);
                return;
            }
            paymentModalClearMbwayWait();
            paymentModalRestoreConfirmButton();
            if (toastMsg) showToast(toastMsg, reason === 'abandoned' ? 'warning' : 'info');
        });
    }

    function paymentModalRunMbwayFinalizeRequest(isFinalAttempt) {
        var state = paymentMbwayWaitState;
        if (!state || paymentMbwayFinalizeSucceeded || paymentMbwayFinalizeRequestPending) return;
        var url = paymentModalMbwayFinalizeUrl(state);
        if (!url) return;
        paymentMbwayFinalizeRequestPending = true;
        fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(state.finalizeBody || {})
        })
        .then(function(r) { return r.json().then(function(res2) { return { ok: r.ok, status: r.status, res: res2 || {} }; }); })
        .then(function(pack) {
            paymentMbwayFinalizeRequestPending = false;
            if (paymentMbwayFinalizeSucceeded) return;
            if (pack.ok && pack.res && pack.res.success) {
                paymentModalOnMbwayWaitSuccess(pack.res);
                return;
            }
            if (pack.res && pack.res.terminal) {
                paymentModalClearMbwayWait();
                paymentModalRestoreConfirmButton();
                showToast(pack.res.message || 'O cliente recusou ou cancelou o pagamento MB Way.', 'warning');
                return;
            }
            if (pack.status === 202) {
                if (isFinalAttempt || paymentMbwayDeadlineReached) {
                    paymentModalExpireOrCancelMbwayWait('abandoned', 'Pedido MB Way expirou. Gere um novo pagamento.');
                }
                return;
            }
            if (paymentMbwayFinalizeSucceeded) return;
            paymentModalClearMbwayWait();
            paymentModalRestoreConfirmButton();
            showToast((pack.res && (pack.res.error || pack.res.message)) || 'Falha ao confirmar pagamento MB WAY.', 'error');
        })
        .catch(function() {
            paymentMbwayFinalizeRequestPending = false;
            if (paymentMbwayFinalizeSucceeded) return;
            if (isFinalAttempt) {
                paymentModalExpireOrCancelMbwayWait('abandoned', 'Pedido MB Way expirou. Gere um novo pagamento.');
            }
        });
    }

    function paymentModalAttemptMbwayFinalize(isFinalAttempt) {
        var state = paymentMbwayWaitState;
        if (!state || paymentMbwayFinalizeSucceeded || paymentMbwayFinalizeRequestPending) return;
        var statusUrl = paymentModalMbwayStatusUrl(state);
        if (!statusUrl) {
            paymentModalRunMbwayFinalizeRequest(isFinalAttempt);
            return;
        }
        paymentMbwayFinalizeRequestPending = true;
        var body = { payment_intent_id: state.paymentIntentId };
        if (state.mode !== 'reserva') {
            body.event_id = state.eventId;
        }
        fetch(statusUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body)
        })
        .then(function(r) { return r.json().then(function(res2) { return { ok: r.ok, status: r.status, res: res2 || {} }; }); })
        .then(function(pack) {
            paymentMbwayFinalizeRequestPending = false;
            if (paymentMbwayFinalizeSucceeded) return;
            var res = pack.res || {};
            var pollState = String(res.state || '');
            if (pack.ok && (res.success || pollState === 'completed')) {
                paymentModalOnMbwayWaitSuccess(res);
                return;
            }
            if (res.terminal || pollState === 'terminal') {
                paymentModalClearMbwayWait();
                paymentModalRestoreConfirmButton();
                showToast(res.message || 'O cliente recusou ou cancelou o pagamento MB Way.', 'warning');
                return;
            }
            if (pollState === 'ready_to_finalize') {
                paymentModalRunMbwayFinalizeRequest(isFinalAttempt);
                return;
            }
            if (pack.status === 202 || pollState === 'waiting') {
                if (isFinalAttempt || paymentMbwayDeadlineReached) {
                    paymentModalExpireOrCancelMbwayWait('abandoned', 'Pedido MB Way expirou. Gere um novo pagamento.');
                }
                return;
            }
            if (pollState === 'error' || !pack.ok) {
                if (isFinalAttempt) {
                    paymentModalClearMbwayWait();
                    paymentModalRestoreConfirmButton();
                    showToast(res.message || res.error || 'Falha ao confirmar pagamento MB WAY.', 'error');
                }
                return;
            }
            if (isFinalAttempt || paymentMbwayDeadlineReached) {
                paymentModalExpireOrCancelMbwayWait('abandoned', 'Pedido MB Way expirou. Gere um novo pagamento.');
            }
        })
        .catch(function() {
            paymentMbwayFinalizeRequestPending = false;
            if (paymentMbwayFinalizeSucceeded) return;
            if (isFinalAttempt) {
                paymentModalExpireOrCancelMbwayWait('abandoned', 'Pedido MB Way expirou. Gere um novo pagamento.');
            }
        });
    }

    /**
     * @param {{
     *   mode: 'caixa'|'reserva',
     *   eventId: string|number,
     *   paymentIntentId: string,
     *   finalizeBody: object,
     *   onSuccess: function(object): void
     * }} opts
     */
    function paymentModalStartMbwayWait(opts) {
        paymentMbwayFinalizeSucceeded = false;
        paymentModalStopMbwayFinalizePoll();
        paymentModalStopMbwayCountdown();
        paymentMbwayWaitState = {
            mode: opts.mode || 'caixa',
            eventId: opts.eventId,
            paymentIntentId: opts.paymentIntentId,
            finalizeBody: opts.finalizeBody || {},
            onSuccess: opts.onSuccess,
            startedAt: Date.now()
        };
        paymentModalSetMbwayAwaiting(true);
        paymentModalShowMbwayWaitingModal();

        paymentMbwayCountdownInterval = setInterval(function() {
            var state = paymentMbwayWaitState;
            if (!state) return;
            var elapsed = Date.now() - state.startedAt;
            var left = MBWAY_MAX_WAIT_MS - elapsed;
            paymentModalUpdateMbwayCountdownDisplay(left);
            if (left <= 0) {
                paymentMbwayDeadlineReached = true;
                paymentModalStopMbwayCountdown();
                paymentModalStopMbwayFinalizePoll();
                paymentModalAttemptMbwayFinalize(true);
            }
        }, 250);

        paymentMbwayFinalizeInterval = setInterval(function() {
            if (paymentMbwayFinalizeSucceeded || paymentMbwayCancelInFlight || paymentMbwayDeadlineReached) return;
            var state = paymentMbwayWaitState;
            if (!state) return;
            var elapsed = Date.now() - state.startedAt;
            if (elapsed >= MBWAY_MAX_WAIT_MS) {
                paymentMbwayDeadlineReached = true;
                paymentModalStopMbwayFinalizePoll();
                paymentModalAttemptMbwayFinalize(true);
                return;
            }
            paymentModalAttemptMbwayFinalize(false);
        }, MBWAY_POLL_MS);

        // Primeira tentativa rápida após o push MB Way.
        setTimeout(function() {
            if (!paymentMbwayFinalizeSucceeded && !paymentMbwayCancelInFlight) {
                paymentModalAttemptMbwayFinalize(false);
            }
        }, MBWAY_FIRST_POLL_MS);
    }

    function eventDetailServicesSubtotal() {
        return (eventDetailSelectedServices || []).reduce(function(sum, s) {
            var p = (parseFloat(s.price) || 0) + (s.extras || []).reduce(function(s2, e) { return s2 + (parseFloat(e.price) || 0); }, 0);
            return sum + p;
        }, 0);
    }

    function eventDetailShouldApplyCatalogFees() {
        var d = eventDetailCurrentData || {};
        if (typeof d.apply_catalog_fees === 'boolean') {
            return d.apply_catalog_fees;
        }
        return !d.invoice_settled;
    }

    function eventDetailApplicableFeesDedupe(fees) {
        var seen = {};
        var out = [];
        (fees || []).forEach(function(f) {
            var id = f.fee_id != null ? f.fee_id : f.id;
            if (!id || seen[id]) {
                return;
            }
            seen[id] = true;
            out.push({
                fee_id: id,
                name: f.name || '',
                price: parseFloat(f.price) || 0,
                formatted_price: f.formatted_price || ''
            });
        });
        return out;
    }

    function eventDetailApplicableFees() {
        if (eventDetailShouldApplyCatalogFees()) {
            var d = eventDetailCurrentData || {};
            if (Array.isArray(d.catalog_fees) && d.catalog_fees.length) {
                return eventDetailApplicableFeesDedupe(d.catalog_fees);
            }
            var merged = [];
            (eventDetailSelectedServices || []).forEach(function(s) {
                (s.fees || []).forEach(function(f) { merged.push(f); });
            });
            return eventDetailApplicableFeesDedupe(merged);
        }
        var settledData = eventDetailCurrentData || {};
        if (Array.isArray(settledData.charged_fees) && settledData.charged_fees.length) {
            return eventDetailApplicableFeesDedupe(settledData.charged_fees);
        }
        return [];
    }

    function eventDetailFeesSubtotal() {
        return eventDetailApplicableFees().reduce(function(sum, f) {
            return sum + (parseFloat(f.price) || 0);
        }, 0);
    }

    function eventDetailCheckoutSubtotal() {
        return eventDetailServicesSubtotal() + eventDetailFeesSubtotal();
    }

    function eventDetailOcRenderFeesList() {
        var wrap = $id('eventDetailOcFeesList');
        if (!wrap) {
            return;
        }
        wrap.innerHTML = '';
        var fees = eventDetailApplicableFees();
        if (!fees.length) {
            wrap.classList.add('d-none');
            return;
        }
        wrap.classList.remove('d-none');
        fees.forEach(function(f) {
            var price = parseFloat(f.price) || 0;
            var label = f.formatted_price || eventDetailMoney(price);
            var row = document.createElement('div');
            row.className = 'd-flex justify-content-between align-items-center gap-2 py-1 small border-bottom border-light-subtle agenda-oc-fee-row';
            row.innerHTML = '<span class="text-muted">' + String(f.name || 'Taxa').replace(/</g, '&lt;') + '</span><span class="fw-semibold text-body text-nowrap">' + label + '</span>';
            wrap.appendChild(row);
        });
    }

    function paymentModalEscapeHtml(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function paymentModalAppendSummaryRow(wrap, name, amountLabel, opts) {
        opts = opts || {};
        var row = document.createElement('div');
        row.className = 'payment-pos-summary-row' + (opts.isExtra ? ' payment-pos-summary-row--extra' : '');
        row.innerHTML = '<span class="payment-pos-summary-label">' + paymentModalEscapeHtml(name) + '</span>'
            + '<span class="payment-pos-summary-value">' + paymentModalEscapeHtml(amountLabel) + '</span>';
        wrap.appendChild(row);
    }

    function paymentModalRenderServiceLines() {
        var wrap = $id('paymentSummaryServiceRows');
        if (!wrap) return false;
        wrap.innerHTML = '';
        if (paymentModalIsFinalizeDraft() || paymentModalIsInvoiceOnly()) {
            wrap.classList.add('d-none');
            return false;
        }
        var hasRows = false;
        if (paymentModalIsConsolidated() && Array.isArray(paymentModalCheckoutItems)) {
            paymentModalCheckoutItems.forEach(function(row) {
                if (String(row.tipo || '').toLowerCase() === 'taxa') return;
                var qty = parseInt(row.quantidade, 10) || 1;
                var unit = parseFloat(row.preco_unitario) || 0;
                var gross = qty * unit;
                var discount = Math.max(0, Math.min(parseFloat(row.desconto) || 0, gross));
                var net = gross - discount;
                var name = String(row.descricao || 'Serviço').trim() || 'Serviço';
                paymentModalAppendSummaryRow(wrap, name, eventDetailMoney(net));
                hasRows = true;
            });
        } else if (eventDetailSelectedServices && eventDetailSelectedServices.length) {
            eventDetailSelectedServices.forEach(function(s) {
                paymentModalAppendSummaryRow(wrap, s.name || 'Serviço', eventDetailMoney(parseFloat(s.price) || 0));
                hasRows = true;
                (s.extras || []).forEach(function(e) {
                    paymentModalAppendSummaryRow(
                        wrap,
                        '+ ' + (e.name || 'Extra'),
                        e.formatted_price || eventDetailMoney(parseFloat(e.price) || 0),
                        { isExtra: true }
                    );
                });
            });
        }
        wrap.classList.toggle('d-none', !hasRows);
        return hasRows;
    }

    function paymentModalRenderFeesLines() {
        var wrap = $id('paymentFeesLines');
        if (!wrap) {
            return;
        }
        wrap.innerHTML = '';
        if (paymentModalIsFinalizeDraft() || paymentModalIsInvoiceOnly()) {
            wrap.classList.add('d-none');
            return;
        }
        var fees;
        if (paymentModalIsConsolidated() && Array.isArray(paymentModalCheckoutItems)) {
            var seenFee = {};
            fees = [];
            paymentModalCheckoutItems.forEach(function(row) {
                if (String(row.tipo || '').toLowerCase() !== 'taxa') return;
                var key = (row.fee_id != null ? ('fee_' + row.fee_id) : ('desc_' + String(row.descricao || 'Taxa')));
                if (seenFee[key]) return;
                seenFee[key] = true;
                var feeName = String(row.descricao || 'Taxa').replace(/^\s*\d{1,2}:\d{2}\s*-\s*/u, '');
                fees.push({
                    name: feeName,
                    price: parseFloat(row.preco_unitario) || 0,
                    formatted_price: null
                });
            });
        } else {
            fees = eventDetailApplicableFees();
        }
        if (!fees.length) {
            wrap.classList.add('d-none');
            return;
        }
        wrap.classList.remove('d-none');
        fees.forEach(function(f) {
            var price = parseFloat(f.price) || 0;
            var label = f.formatted_price || eventDetailMoney(price);
            paymentModalAppendSummaryRow(wrap, f.name || 'Taxa', label);
        });
    }

    function paymentModalRefreshHeroTotals() {
        var isReserva = paymentModalIsReserva();
        var isFinalizeDraft = paymentModalIsFinalizeDraft();
        var servicesSub = paymentModalServicesSubtotal();
        var checkoutSub = eventDetailCheckoutSubtotal();
        var paidOnline = Math.max(0, parseFloat(eventDetailBookingPaidAmount) || 0);
        var gorjeta = paymentModalGetGorjetaAmount();
        var deposit = paymentModalGetDepositAmountEur();

        var hasServiceLines = paymentModalRenderServiceLines();
        var subtotalLbl = $id('paymentSubtotalLineLabel');
        if (subtotalLbl) subtotalLbl.textContent = paymentModalSubtotalLineLabel().replace(/:\s*$/, '');
        var subDisp = $id('paymentSubtotalDisplay');
        if (subDisp) subDisp.textContent = eventDetailMoney(servicesSub);
        var lineServices = $id('paymentLineServices');
        if (lineServices) {
            // Linhas detalhadas substituem o agregado; no finalize/invoice-only o agregado fica visível.
            lineServices.classList.toggle('d-none', hasServiceLines && !isFinalizeDraft && !paymentModalIsInvoiceOnly());
        }

        paymentModalRenderFeesLines();

        var lineCheckout = $id('paymentLineCheckoutTotal');
        var checkoutDisp = $id('paymentCheckoutTotalDisplay');
        var linePrePaid = $id('paymentLinePrepagamentoPaid');
        var prePaidLabel = $id('paymentPrepaidLineLabel');
        var prePaidDisp = $id('paymentOnlinePaidDisplay');
        var lineDeposit = $id('paymentLineDepositAmount');
        var depositLbl = $id('paymentReservaPercentLabel');
        var depositDisp = $id('paymentReservaAmountDisplay');
        var lineTotalDue = $id('paymentLineTotalDue');
        var totalDueDisp = $id('paymentTotalDueDisplay');
        var customWrap = $id('paymentReservaCustomWrap');
        var gorjetaLine = $id('paymentGorjetaLine');
        var gorjetaDisp = $id('paymentGorjetaDisplay');
        var consolidatedWrap = $id('paymentConsolidatedDetailsWrap');
        var consolidatedList = $id('paymentConsolidatedList');

        if (isFinalizeDraft || paymentModalIsInvoiceOnly()) {
            var fixedTotal = isFinalizeDraft
                ? (Number.isFinite(paymentModalFinalizeDraftAmount) ? Math.max(0, parseFloat(paymentModalFinalizeDraftAmount) || 0) : 0)
                : (Number.isFinite(paymentModalInvoiceOnlyAmount) ? Math.max(0, parseFloat(paymentModalInvoiceOnlyAmount) || 0) : 0);
            var feesWrap = $id('paymentFeesLines');
            if (subtotalLbl) subtotalLbl.textContent = 'Total a faturar';
            if (subDisp) subDisp.textContent = eventDetailMoney(fixedTotal);
            if (lineServices) lineServices.classList.remove('d-none');
            if (feesWrap) feesWrap.classList.add('d-none');
            if (lineCheckout) lineCheckout.classList.add('d-none');
            if (linePrePaid) linePrePaid.classList.add('d-none');
            if (lineDeposit) lineDeposit.classList.add('d-none');
            if (lineTotalDue) lineTotalDue.classList.add('d-none');
            if (customWrap) customWrap.classList.add('d-none');
            if (gorjetaLine) gorjetaLine.classList.add('d-none');
            if (consolidatedWrap) consolidatedWrap.classList.add('d-none');
            if (consolidatedList) consolidatedList.innerHTML = '';
        } else if (isReserva) {
            if (lineCheckout) lineCheckout.classList.remove('d-none');
            if (checkoutDisp) checkoutDisp.textContent = eventDetailMoney(checkoutSub);
            if (linePrePaid) linePrePaid.classList.add('d-none');
            if (lineTotalDue) lineTotalDue.classList.add('d-none');
            if (lineDeposit) {
                lineDeposit.classList.remove('d-none');
                lineDeposit.classList.add('payment-pos-summary-row--total');
            }
            var policyAmt = paymentModalAmountFromDepositPolicy(checkoutSub);
            var pct = paymentModalReservaPreview
                ? parseInt(paymentModalReservaPreview.deposit_percent, 10)
                : (parseInt(C.bookingDepositPercent, 10) || 0);
            var mode = paymentModalReservaPreview && paymentModalReservaPreview.deposit_mode
                ? String(paymentModalReservaPreview.deposit_mode)
                : '';
            if (depositLbl) {
                if (mode === 'fixed' || (policyAmt > 0 && pct <= 0)) {
                    depositLbl.textContent = 'Pré-pagamento';
                } else if (pct > 0) {
                    depositLbl.textContent = 'Pré-pagamento (' + pct + '%)';
                } else {
                    depositLbl.textContent = 'Pré-pagamento';
                }
            }
            if (depositDisp) depositDisp.textContent = eventDetailMoney(deposit);
            if (customWrap) customWrap.classList.toggle('d-none', policyAmt > 0 || pct > 0);
            if (gorjetaLine) gorjetaLine.classList.add('d-none');
        } else {
            if (lineCheckout) lineCheckout.classList.add('d-none');
            if (lineDeposit) {
                lineDeposit.classList.add('d-none');
                lineDeposit.classList.remove('payment-pos-summary-row--total');
            }
            if (customWrap) customWrap.classList.add('d-none');
            var isConsolidated = paymentModalIsConsolidated();
            var consolidatedPrepaid = paymentModalConsolidatedBookingPaidFromSummary();
            if (linePrePaid) {
                var showPrepaidLine = isConsolidated ? (consolidatedPrepaid > 0.00001) : (paidOnline > 0);
                linePrePaid.classList.toggle('d-none', !showPrepaidLine);
            }
            if (prePaidLabel) {
                prePaidLabel.textContent = isConsolidated ? 'Pré-pagamentos do dia' : 'Pré-pagamento';
            }
            if (prePaidDisp) {
                var prepaidValue = isConsolidated ? consolidatedPrepaid : paidOnline;
                prePaidDisp.textContent = '-' + (prepaidValue.toFixed(2).replace('.', ',') + ' €');
            }
            var totalDue;
            if (isConsolidated) {
                totalDue = Number.isFinite(paymentModalConsolidatedAmountDue)
                    ? Math.max(0, parseFloat(paymentModalConsolidatedAmountDue) || 0)
                    : (paymentModalConsolidatedDueFromSummary() || 0);
            } else {
                totalDue = eventDetailEffectiveAmountDueEur();
            }
            totalDue = Math.max(0, totalDue + gorjeta);
            if (lineTotalDue) lineTotalDue.classList.remove('d-none');
            if (totalDueDisp) totalDueDisp.textContent = eventDetailMoney(totalDue);
            if (gorjetaLine) gorjetaLine.classList.toggle('d-none', gorjeta <= 0);
            if (gorjetaDisp) gorjetaDisp.textContent = eventDetailMoney(gorjeta);

            if (consolidatedWrap) consolidatedWrap.classList.toggle('d-none', !isConsolidated);
            if (consolidatedList && isConsolidated) {
                var rows = paymentModalConsolidatedSelectedRows();
                var feesTotal = paymentModalConsolidatedFeesTotal();
                var detailsHtml = rows.map(function(row) {
                    var safeLabel = String(row.services_label || 'Serviço').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                    var rowServicesTotal = paymentModalConsolidatedRowServicesTotal(row.id);
                    return '<div class="payment-consolidated-row mb-1">'
                        + '<span class="fw-semibold payment-consolidated-time">' + sameDayRowTimeLabel(row) + '</span>'
                        + '<span class="payment-consolidated-service">' + safeLabel + '</span>'
                        + '<span class="payment-consolidated-due fw-semibold">' + eventDetailMoney(rowServicesTotal) + '</span>'
                        + '</div>';
                }).join('');
                if (feesTotal > 0.00001) {
                    var feeNames = [];
                    if (Array.isArray(paymentModalCheckoutItems)) {
                        var seenNames = {};
                        paymentModalCheckoutItems.forEach(function(row) {
                            if (String(row.tipo || '').toLowerCase() !== 'taxa') return;
                            var nm = String(row.descricao || 'Taxa').replace(/^\s*\d{1,2}:\d{2}\s*-\s*/u, '').trim();
                            if (!nm) nm = 'Taxa';
                            if (seenNames[nm]) return;
                            seenNames[nm] = true;
                            feeNames.push(nm);
                        });
                    }
                    var feeNamesLabel = feeNames.length ? feeNames.join(', ') : 'Taxa';
                    detailsHtml += '<div class="payment-consolidated-row mt-2 pt-2 border-top">'
                        + '<span class="payment-consolidated-service">' + feeNamesLabel + '</span>'
                        + '<span class="payment-consolidated-due fw-semibold">' + eventDetailMoney(feesTotal) + '</span>'
                        + '</div>';
                }
                consolidatedList.innerHTML = detailsHtml;
            }
        }
    }

    function paymentModalSubtotal() {
        if (Array.isArray(paymentModalCheckoutItems) && paymentModalCheckoutItems.length > 0) {
            return paymentModalCheckoutItems.reduce(function(sum, row) {
                var qty = parseInt(row.quantidade, 10) || 0;
                var unit = parseFloat(row.preco_unitario) || 0;
                var gross = qty * unit;
                var discount = Math.max(0, Math.min(parseFloat(row.desconto) || 0, gross));
                return sum + (gross - discount);
            }, 0);
        }
        return eventDetailCheckoutSubtotal();
    }

    function paymentModalSubtotalLineLabel() {
        if (Array.isArray(paymentModalCheckoutItems) && paymentModalCheckoutItems.length > 0 && paymentModalConsolidatedEventIds.length > 1) {
            return 'Total ' + paymentModalConsolidatedEventIds.length + ' marcações:';
        }
        var rows = (eventDetailSelectedServices && eventDetailSelectedServices.length) ? eventDetailSelectedServices : [];
        var n = rows.length;
        var x = rows.reduce(function(acc, s) {
            return acc + ((s.extras && s.extras.length) ? s.extras.length : 0);
        }, 0);
        var svc = (n === 1) ? 'Total 1 serviço' : ('Total ' + n + ' serviços');
        if (x === 0) return svc + ':';
        var exPart = (x === 1) ? '1 extra' : (x + ' extras');
        return svc + ' + ' + exPart + ':';
    }

    function paymentModalResolveClientNifForPayment() {
        var nif = '';
        if (eventDetailSelectedClient && eventDetailSelectedClient.nif_for_payment) {
            nif = String(eventDetailSelectedClient.nif_for_payment || '').trim();
        }
        if (!nif && eventDetailCurrentData && eventDetailCurrentData.client_nif_for_payment) {
            nif = String(eventDetailCurrentData.client_nif_for_payment || '').trim();
        }
        if (!nif && eventDetailSelectedClient && eventDetailSelectedClient.nif) {
            nif = String(eventDetailSelectedClient.nif || '').trim();
        }
        if (!nif && eventDetailCurrentData && eventDetailCurrentData.client_nif) {
            nif = String(eventDetailCurrentData.client_nif || '').trim();
        }
        if (nif.indexOf('*') !== -1) {
            return '';
        }
        var digits = nif.replace(/\D/g, '');
        return digits.length === 9 ? digits : '';
    }

    function paymentModalClientNifDigits() {
        return paymentModalResolveClientNifForPayment();
    }

    function paymentModalSyncFiscalFromClient() {
        var digits = paymentModalClientNifDigits();
        var mode = digits.length === 9 ? 'with_nif' : 'consumer';
        var hidden = $id('paymentInvoiceFiscalMode');
        if (hidden) hidden.value = mode;
        $$('#paymentFaturaTilesGrid .payment-invoice-fiscal-card').forEach(function(c) {
            var active = (c.dataset.fiscalMode || '') === mode;
            c.classList.toggle('active', active);
            c.setAttribute('aria-checked', active ? 'true' : 'false');
        });
        var nifInput = $id('paymentModalBillingNif');
        if (nifInput) nifInput.value = digits;
        paymentModalApplyFiscalUi();
    }

    function paymentModalIsCompanyNifDigits(digits) {
        var d = String(digits || '').replace(/\D/g, '');
        return d.length === 9 && (d.charAt(0) === '5' || d.charAt(0) === '6');
    }

    function paymentModalEffectiveBillingNifDigits() {
        var fromClient = paymentModalClientNifDigits();
        if (fromClient.length === 9) return fromClient;
        var bill = String(($id('paymentModalBillingNif') && $id('paymentModalBillingNif').value) || '').replace(/\D/g, '');
        return bill.length === 9 ? bill : '';
    }

    function paymentModalPrefillCompanyAddressFields() {
        var d = eventDetailCurrentData || {};
        var addr = $id('paymentModalBillingAddress');
        var postal = $id('paymentModalBillingPostalCode');
        var loc = $id('paymentModalBillingLocality');
        if (addr && !String(addr.value || '').trim()) {
            addr.value = String(d.client_address || '').trim();
        }
        if (postal && !String(postal.value || '').trim()) {
            postal.value = String(d.client_postal_code || '').trim();
        }
        if (loc && !String(loc.value || '').trim()) {
            loc.value = String(d.client_locality || '').trim();
        }
    }

    function paymentModalApplyFiscalUi() {
        var mode = String(($id('paymentInvoiceFiscalMode') && $id('paymentInvoiceFiscalMode').value) || '').trim();
        var digits = paymentModalClientNifDigits();
        var wrap = $id('paymentModalNifInlineWrap');
        var nifInput = $id('paymentModalBillingNif');
        if (wrap) {
            var show = mode === 'with_nif' && digits.length !== 9;
            wrap.classList.toggle('d-none', !show);
            if (show && nifInput && String(nifInput.value || '').replace(/\D/g, '').length !== 9 && digits.length === 9) {
                nifInput.value = digits;
            }
        }
        var companyWrap = $id('paymentModalCompanyAddressWrap');
        if (companyWrap) {
            var showCompany = mode === 'with_nif' && paymentModalIsCompanyNifDigits(paymentModalEffectiveBillingNifDigits());
            companyWrap.classList.toggle('d-none', !showCompany);
            if (showCompany) {
                paymentModalPrefillCompanyAddressFields();
            }
        }
    }

    var paymentModalWalletBalanceCents = 0;

    function paymentModalResolveClientId() {
        if (eventDetailSelectedClient && eventDetailSelectedClient.id) {
            return String(eventDetailSelectedClient.id);
        }
        var d = eventDetailCurrentData || {};
        if (d.client_id) {
            return String(d.client_id);
        }
        return '';
    }

    function paymentModalWalletBalanceFormatted() {
        return (paymentModalWalletBalanceCents / 100).toFixed(2).replace('.', ',') + ' €';
    }

    function paymentModalRefreshWalletHint() {
        paymentModalSyncReservaWalletUi();
        paymentModalSyncCreditosTileVisibility();
    }

    function paymentModalFetchWalletBalance(callback) {
        paymentModalWalletBalanceCents = 0;
        paymentModalRefreshWalletHint();
        var clientId = paymentModalResolveClientId();
        if (!clientId) {
            if (typeof callback === 'function') callback();
            return;
        }
        var base = (C.agendaClientWalletUrl || C.agendaClientsUrl || '').replace(/\/$/, '');
        fetch(base + '/' + encodeURIComponent(clientId) + '/wallet', {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                if (res && res.success) {
                    paymentModalWalletBalanceCents = parseInt(res.balance_cents, 10) || 0;
                }
            })
            .catch(function() { paymentModalWalletBalanceCents = 0; })
            .finally(function() {
                paymentModalSyncWalletCheckboxDefault();
                paymentModalRefreshWalletHint();
                if (typeof callback === 'function') callback();
            });
    }

    function paymentModalValidateReadyToPay() {
        if (paymentModalIsInvoiceOnly() || paymentModalIsFinalizeDraft()) return true;
        var dueCents = paymentModalGetAmountDueCents();
        if (paymentModalIsReserva() && dueCents <= 0) return false;
        if (paymentModalIsReserva() && paymentModalWalletCoversDeposit()) {
            return paymentModalGetWalletApplyCents() > 0;
        }
        var method = String(($id('paymentMethodValue') && $id('paymentMethodValue').value) || '').trim();
        if (method === 'creditos_carteira') {
            return dueCents > 0 && paymentModalWalletBalanceCents >= dueCents;
        }
        if (method === 'cartao') {
            return (paymentModalSavedCards || []).length > 0;
        }
        if (!paymentModalIsManualPaymentMethod(method)) return false;
        if (paymentModalIsStripeMbway(method) && !paymentModalIsPortugueseMbwayPhone(paymentModalCurrentMbwayPhone())) {
            return false;
        }
        if (paymentModalIsReserva() && paymentModalIsStripeMbway(method)) {
            var stripeDue = paymentModalGetStripeDueCents();
            if (stripeDue > 0 && stripeDue < 50) return false;
        }
        if (method === 'dinheiro' && !paymentModalCashTenderIsOk()) return false;
        return true;
    }

    function paymentModalSetPayButtonEnabled() {
        var btn = $id('paymentConfirmBtn');
        if (!btn) return;
        if (btn.querySelector('.spinner-border')) return;
        if (paymentModalIsInvoiceOnly() || paymentModalIsFinalizeDraft()) {
            btn.disabled = false;
            paymentModalSyncFooterButtons();
            return;
        }
        var method = String(($id('paymentMethodValue') && $id('paymentMethodValue').value) || '').trim();
        paymentModalSyncMbwayPhoneValidityUi(method);
        btn.disabled = !paymentModalValidateReadyToPay();
        paymentModalSyncFooterButtons();
    }

    function paymentModalPosGorjetaEnabled() {
        var m = $id('paymentModal');
        return !!(m && m.getAttribute('data-pos-gorjeta-enabled') === '1');
    }

    function paymentModalGetGorjetaAmount() {
        if (paymentModalIsReserva()) return 0;
        if (!paymentModalPosGorjetaEnabled()) return 0;
        var el = $id('paymentGorjeta');
        if (!el) return 0;
        var n = parseFloat(el.value);
        if (isNaN(n) || n < 0) return 0;
        return n;
    }

    function paymentModalGetFiscalPayload() {
        var mode = String(($id('paymentInvoiceFiscalMode') && $id('paymentInvoiceFiscalMode').value) || '').trim();
        var wrap = $id('paymentModalNifInlineWrap');
        var billing = '';
        if (wrap && !wrap.classList.contains('d-none')) {
            billing = String(($id('paymentModalBillingNif') && $id('paymentModalBillingNif').value) || '').replace(/\D/g, '');
        }
        var payload = { invoice_fiscal_mode: mode, billing_nif: billing.length === 9 ? billing : '' };
        var companyWrap = $id('paymentModalCompanyAddressWrap');
        if (companyWrap && !companyWrap.classList.contains('d-none')) {
            payload.billing_address = String(($id('paymentModalBillingAddress') && $id('paymentModalBillingAddress').value) || '').trim();
            payload.billing_postal_code = String(($id('paymentModalBillingPostalCode') && $id('paymentModalBillingPostalCode').value) || '').trim();
            payload.billing_locality = String(($id('paymentModalBillingLocality') && $id('paymentModalBillingLocality').value) || '').trim();
        }
        return payload;
    }

    function paymentModalFiscalFieldsForRequest(fiscal) {
        var out = {
            invoice_fiscal_mode: fiscal.invoice_fiscal_mode,
            billing_nif: fiscal.billing_nif || null,
        };
        if (fiscal.billing_address) out.billing_address = fiscal.billing_address;
        if (fiscal.billing_postal_code) out.billing_postal_code = fiscal.billing_postal_code;
        if (fiscal.billing_locality) out.billing_locality = fiscal.billing_locality;
        return out;
    }

    function paymentModalValidateFiscalForSubmit() {
        var mode = String(($id('paymentInvoiceFiscalMode') && $id('paymentInvoiceFiscalMode').value) || '').trim();
        if (mode !== 'with_nif') return true;
        var effective = paymentModalEffectiveBillingNifDigits();
        if (effective.length !== 9) {
            if (paymentModalClientNifDigits().length === 9) {
                // ok
            } else {
        var bill = String(($id('paymentModalBillingNif') && $id('paymentModalBillingNif').value) || '').replace(/\D/g, '');
                if (bill.length !== 9) {
        showToast('Para «Com NIF», indique 9 dígitos na ficha do cliente ou no campo «NIF nesta fatura».', 'error');
        return false;
                }
                effective = bill;
            }
        }
        if (paymentModalIsCompanyNifDigits(effective)) {
            var addr = String(($id('paymentModalBillingAddress') && $id('paymentModalBillingAddress').value) || '').trim();
            var postal = String(($id('paymentModalBillingPostalCode') && $id('paymentModalBillingPostalCode').value) || '').trim();
            var loc = String(($id('paymentModalBillingLocality') && $id('paymentModalBillingLocality').value) || '').trim();
            if (!addr || !postal || !loc) {
                showToast('Para NIF de empresa, indique morada, código postal e localidade (obrigatório na Vendus).', 'error');
                var companyWrap = $id('paymentModalCompanyAddressWrap');
                if (companyWrap) companyWrap.classList.remove('d-none');
                return false;
            }
        }
        return true;
    }

    function paymentModalUpdateConfirmLabel() {
        var btn = $id('paymentConfirmBtn');
        if (!btn) return;
        if (btn.querySelector('.spinner-border')) return;
        var total = paymentModalGetAmountDueCents() / 100;
        if (paymentModalIsFinalizeDraft()) {
            btn.textContent = 'Faturar ' + total.toFixed(2).replace('.', ',') + ' €';
        } else if (paymentModalIsInvoiceOnly()) {
            btn.textContent = 'Emitir fatura final · ' + total.toFixed(2).replace('.', ',') + ' €';
        } else if (paymentModalIsReserva()) {
            var deposit = paymentModalGetDepositAmountEur();
            if (paymentModalWalletCoversDeposit()) {
                btn.textContent = 'Pré-pagamento ' + deposit.toFixed(2).replace('.', ',') + ' € (créditos)';
            } else if (paymentModalGetWalletApplyCents() > 0) {
                var stripeEur = paymentModalGetStripeDueCents() / 100;
                btn.textContent = 'Pré-pagamento ' + stripeEur.toFixed(2).replace('.', ',') + ' €';
            } else {
                btn.textContent = 'Pré-pagamento ' + deposit.toFixed(2).replace('.', ',') + ' €';
            }
        } else {
            btn.textContent = 'Pagar ' + total.toFixed(2).replace('.', ',') + ' €';
        }
        paymentModalSetPayButtonEnabled();
    }

    function paymentModalRestoreConfirmButton() {
        var btn = $id('paymentConfirmBtn');
        var draftBtn = $id('paymentDraftBtn');
        if (btn) {
            btn.textContent = '';
            paymentModalUpdateConfirmLabel();
            if (paymentMbwayFinalizeSucceeded) {
                btn.disabled = true;
            }
        }
        if (draftBtn && !draftBtn.querySelector('.spinner-border')) {
            draftBtn.textContent = 'Rascunho';
        }
        paymentModalSyncFooterButtons();
    }

    function paymentModalDisableSubmitButtons() {
        var btn = $id('paymentConfirmBtn');
        var draftBtn = $id('paymentDraftBtn');
        if (btn) btn.disabled = true;
        if (draftBtn) draftBtn.disabled = true;
    }

    function paymentModalUpdateTotals() {
        paymentModalRefreshHeroTotals();
        if (paymentModalIsReserva()) {
            paymentModalSyncReservaWalletUi();
        }
        paymentModalSyncCashChange();
        paymentModalUpdateConfirmLabel();
        paymentModalRefreshWalletHint();
    }

    function agendaPaymentModalClientSnapshot() {
        var c = eventDetailSelectedClient;
        var d = eventDetailCurrentData || {};
        return {
            name: (c && c.name) || d.client_name || '',
            email: (c && c.email) || d.client_email || '',
            nif: (c && c.nif) || d.client_nif || '',
            formatted_phone: (c && c.formatted_phone) || d.client_formatted_phone || '',
            phone: (c && c.phone) || d.client_phone || '',
            avatar_url: (c && c.avatar_url) || d.client_avatar_url || ''
        };
    }

    function paymentModalPopulateClientHero() {
        var snap = agendaPaymentModalClientSnapshot();
        var nameEl = $id('paymentModalHeroName');
        var phoneEl = $id('paymentModalHeroPhone');
        var emailEl = $id('paymentModalHeroEmail');
        var nifEl = $id('paymentModalHeroNif');
        var av = $id('paymentModalHeroAvatar');
        var fb = $id('paymentModalHeroAvatarFallback');
        if (nameEl) nameEl.textContent = (snap.name && snap.name.trim()) ? snap.name.trim() : '—';
        var mail = String(snap.email || '').trim();
        var phoneLabel = agendaClientPhoneLabel({
            formatted_phone: snap.formatted_phone,
            phone: snap.phone
        });
        var phoneOk = phoneLabel && phoneLabel !== '…' && String(phoneLabel).trim() !== '';
        if (phoneEl) phoneEl.textContent = phoneOk ? String(phoneLabel).trim() : '—';
        if (emailEl) emailEl.textContent = mail || '—';
        if (nifEl) {
            var nif = String(snap.nif || '').trim();
            nifEl.textContent = nif !== '' ? ('NIF ' + nif) : 'Sem NIF';
        }
        var url = String(snap.avatar_url || '').trim();
        if (av && fb) {
            if (url) {
                av.src = url;
                av.classList.remove('d-none');
                fb.classList.add('d-none');
            } else {
                av.classList.add('d-none');
                av.removeAttribute('src');
                var nm = (snap.name || '?').trim() || '?';
                var initials = nm.split(/\s+/).map(function(w) { return w[0] || ''; }).slice(0, 2).join('').toUpperCase() || '?';
                fb.textContent = initials;
                fb.classList.remove('d-none');
            }
        }
    }

    function paymentModalClientHasEmail() {
        var em = String(agendaPaymentModalClientSnapshot().email || '').trim();
        if (em.length < 5) return false;
        var at = em.indexOf('@');
        var dot = em.lastIndexOf('.');
        return at > 0 && dot > at + 1;
    }

    function paymentModalGetInvoiceDelivery() {
        var h = $id('paymentInvoiceDelivery');
        var v = h ? String(h.value || '').trim() : '';
        if (v === 'email') return 'email';
        if (v === 'print') return 'print';
        return 'print';
    }

    function paymentModalInitInvoiceDelivery() {
        var has = paymentModalClientHasEmail();
        var hidden = $id('paymentInvoiceDelivery');
        var mode = has ? 'email' : 'print';
        if (hidden) hidden.value = mode;
        $$('#paymentFaturaTilesGrid .payment-invoice-delivery-card').forEach(function(card) {
            var del = card.dataset.invoiceDelivery || '';
            var active = del === mode;
            card.classList.toggle('active', active);
            card.setAttribute('aria-checked', active ? 'true' : 'false');
            if (del === 'email') {
                card.classList.toggle('payment-invoice-delivery-disabled', !has);
                card.setAttribute('aria-disabled', has ? 'false' : 'true');
            }
        });
    }

    function eventDetailMergeDepositSaleFromResponse(res) {
        if (!res || !eventDetailCurrentData) {
            return;
        }
        if (res.booking_paid_amount != null) {
            var paid = Math.max(0, parseFloat(res.booking_paid_amount) || 0);
            eventDetailBookingPaidAmount = paid;
            eventDetailCurrentData.booking_paid_amount = paid;
        }
        var walletCents = parseInt(res.wallet_applied_cents, 10) || 0;
        if (walletCents > 0 && !res.sale_id) {
            eventDetailCurrentData.prepayment_wallet_only = true;
            eventDetailCurrentData.has_booking_reserva_sale = false;
        }
        if (res.sale_id) {
            eventDetailCurrentData.prepayment_wallet_only = false;
            eventDetailCurrentData.has_booking_reserva_sale = true;
            eventDetailUpsertSaleInvoice({
                id: res.sale_id,
                label: res.numero_fatura ? ('Pré-pagamento · ' + res.numero_fatura) : 'Pré-pagamento',
                numero_fatura: res.numero_fatura || '',
                pdf_url: res.pdf_url || null,
                vendus_url: res.vendus_pdf_url || null,
                scope: 'booking_reserva',
                amount: parseFloat(res.deposit_amount) || 0,
                invoice_status: res.invoice_status || 'faturado',
            });
            var amountDue = parseFloat(eventDetailCurrentData.amount_due);
            var isPartial = res.booking_paid_amount > 0.00001
                && Number.isFinite(amountDue)
                && amountDue > 0.00001;
            eventDetailExistingSale = {
                id: res.sale_id,
                numero_fatura: res.numero_fatura || null,
                pdf_url: res.pdf_url || null,
                is_partial: isPartial,
            };
            eventDetailCurrentData.existing_sale = eventDetailExistingSale;
            syncEventDetailFaturaButtons();
            if (typeof EventDetail !== 'undefined' && typeof EventDetail.updateTotal === 'function') {
                EventDetail.updateTotal();
            }
        }
    }

    function eventDetailMergeFinalizeSaleFromResponse(res) {
        if (!res || !res.sale_id || !eventDetailCurrentData) {
            return;
        }
        var scope = res.scope || 'caixa_liquidacao';
        var label = scope === 'booking_reserva'
            ? (res.numero_fatura ? ('Pré-pagamento · ' + res.numero_fatura) : 'Pré-pagamento')
            : (res.numero_fatura ? ('Pagamento em loja · ' + res.numero_fatura) : 'Pagamento final');
        eventDetailUpsertSaleInvoice({
            id: res.sale_id,
            label: label,
            numero_fatura: res.numero_fatura || '',
            pdf_url: res.pdf_url || null,
            vendus_url: res.vendus_pdf_url || null,
            scope: scope,
            amount: null,
            invoice_status: res.invoice_status || 'faturado',
        });
        if (scope === 'booking_reserva') {
            eventDetailCurrentData.prepayment_wallet_only = false;
            eventDetailCurrentData.has_booking_reserva_sale = true;
        }
        if (scope === 'caixa_liquidacao') {
            eventDetailCurrentData.active_caixa_sale = {
                id: res.sale_id,
                numero_fatura: res.numero_fatura || '',
                pdf_url: res.pdf_url || null,
                vendus_url: res.vendus_pdf_url || null,
                invoice_status: res.invoice_status || 'faturado',
                amount: null,
            };
            eventDetailCurrentData.pending_final_invoice = false;
        }
        syncEventDetailFaturaButtons();
        if (typeof EventDetail !== 'undefined' && typeof EventDetail.updateTotal === 'function') {
            EventDetail.updateTotal();
        }
    }

    function eventDetailMergeCheckoutSaleFromResponse(res) {
        if (!res || !res.sale_id || !eventDetailCurrentData) {
            return;
        }
        eventDetailUpsertSaleInvoice({
            id: res.sale_id,
            label: res.numero_fatura ? ('Pagamento em loja · ' + res.numero_fatura) : 'Pagamento final',
            numero_fatura: res.numero_fatura || '',
            pdf_url: res.pdf_url || null,
            vendus_url: res.vendus_pdf_url || null,
            scope: 'caixa_liquidacao',
            amount: null,
            invoice_status: res.invoice_status || 'faturado',
        });
        eventDetailCurrentData.active_caixa_sale = {
            id: res.sale_id,
            numero_fatura: res.numero_fatura || '',
            pdf_url: res.pdf_url || null,
            vendus_url: res.vendus_pdf_url || null,
        };
        eventDetailCurrentData.pending_final_invoice = false;
        eventDetailExistingSale = {
            id: res.sale_id,
            numero_fatura: res.numero_fatura || null,
            pdf_url: res.pdf_url || null,
            is_partial: false,
        };
        eventDetailCurrentData.existing_sale = eventDetailExistingSale;
        if (eventDetailCurrentData.amount_due != null) {
            eventDetailCurrentData.amount_due = 0;
        }
        syncEventDetailFaturaButtons();
        if (typeof EventDetail !== 'undefined' && typeof EventDetail.updateTotal === 'function') {
            EventDetail.updateTotal();
        }
    }

    function agendaAfterCheckoutPaymentSuccess(res, eventId) {
        paymentModalRestoreConfirmButton();
        agendaMaybeArmPendingRemarcacaoFromPayment();
        paymentModalHideHost();
        var delivery = (res && res.invoice_delivery) || 'print';
        var isPrepagamento = paymentModalIsReserva();
        if (isPrepagamento) {
            eventDetailMergeDepositSaleFromResponse(res);
        } else {
            eventDetailMergeCheckoutSaleFromResponse(res);
        }
        var isDraftInvoice = res && res.invoice_status === 'rascunho';
        if (isPrepagamento) {
            var prepMsg = isDraftInvoice
                ? 'Pré-pagamento registado (rascunho). PDF interno disponível.'
                : 'Pré-pagamento registado com sucesso.';
            if (!isDraftInvoice && delivery === 'email' && res && res.invoice_email_sent) {
                prepMsg = 'Pré-pagamento registado com sucesso. Fatura enviada por email ao cliente.';
            } else if (!isDraftInvoice && delivery === 'email' && res && res.invoice_email_message) {
                prepMsg += ' ' + res.invoice_email_message;
            }
            showToast(prepMsg, 'success');
        } else if (isDraftInvoice) {
            showToast('Pagamento registado (rascunho). PDF interno disponível.', 'success');
        } else if (delivery === 'email') {
            if (res && res.invoice_email_sent) {
                showToast('Venda registada. Fatura da Vendus enviada por email ao cliente.', 'success');
            } else {
                var hint = (res && res.invoice_email_message) ? (' ' + res.invoice_email_message) : '';
                showToast('Venda registada.' + hint, 'warning');
            }
        } else {
            showToast('Venda registada com sucesso.', 'success');
        }
        if (delivery === 'print') {
            var vu = res && res.vendus_pdf_url;
            if (!isDraftInvoice && vu) {
                window.open(vu, '_blank', 'noopener,noreferrer');
            } else if (!isDraftInvoice && res && res.pdf_url) {
                window.open(res.pdf_url, '_blank', 'noopener,noreferrer');
            }
        }
        if (typeof calendar !== 'undefined') {
            calendar.refetchEvents();
        }
        eventDetailModalLoading = true;
        fetch((C.urlEvents || '') + '/' + eventId, { headers: { 'Accept': 'application/json' } })
            .then(function(r2) { return r2.json(); })
            .then(function(data) {
                populateEventDetailEditModal(data);
                setEventDetailPaymentAndReadOnly(data.existing_sale || null, 'marcacao', eventDetailSelectedServices.length);
            })
            .finally(function() {
                if (!eventDetailOcHydrating) {
                    eventDetailModalLoading = false;
                }
            });
    }

    function eventDetailHidePaymentDropup() {
        var toggle = $id('eventDetailPaymentDropupToggle');
        if (!toggle || !window.bootstrap || !bootstrap.Dropdown) return;
        var inst = bootstrap.Dropdown.getInstance(toggle);
        if (inst) inst.hide();
    }

    var eventDetailReservaBtnEl = $id('eventDetailReservaBtn');
    if (eventDetailReservaBtnEl) {
        eventDetailReservaBtnEl.addEventListener('click', function() {
            if (eventDetailReservaBtnEl.disabled) {
                if (!agendaCashRegisterOpenFromData(eventDetailCurrentData)) {
                    showToast(agendaCashRegisterClosedMessage(), 'warning');
                }
                return;
            }
            eventDetailHidePaymentDropup();
            if (typeof openAgendaPaymentModalReserva === 'function') {
                eventDetailLaunchPaymentFlow(eventDetailReservaBtnEl, openAgendaPaymentModalReserva);
            }
        });
    }

    function eventDetailFinalPayDisabledToast() {
        if (eventDetailCurrentData && eventDetailCurrentData.can_mark_paid === false) {
            return 'Só disponível no dia da marcação';
        }
        return agendaCashRegisterClosedMessage();
    }

    var eventDetailPaymentBtnEl = $id('eventDetailPaymentBtn');
    if (eventDetailPaymentBtnEl) {
        eventDetailPaymentBtnEl.addEventListener('click', function() {
            if (eventDetailPaymentBtnEl.disabled) {
                showToast(eventDetailFinalPayDisabledToast(), 'warning');
                return;
            }
            eventDetailHidePaymentDropup();
            eventDetailLaunchPaymentFlow(eventDetailPaymentBtnEl, openAgendaPaymentModalCaixa);
        });
    }

    var payCurrentBtn = $id('eventDetailPayCurrentBtn');
    if (payCurrentBtn) {
        payCurrentBtn.addEventListener('click', function() {
            if (payCurrentBtn.disabled) {
                showToast(eventDetailFinalPayDisabledToast(), 'warning');
                return;
            }
            eventDetailHidePaymentDropup();
            eventDetailLaunchPaymentFlow(payCurrentBtn, openAgendaPaymentModalCaixa);
        });
    }
    var payAllBtn = $id('eventDetailPayAllBtn');
    if (payAllBtn) {
        payAllBtn.addEventListener('click', function() {
            if (payAllBtn.disabled) {
                showToast(eventDetailFinalPayDisabledToast(), 'warning');
                return;
            }
            eventDetailHidePaymentDropup();
            eventDetailLaunchPaymentFlow(payAllBtn, openAgendaPaymentModalConsolidated);
        });
    }

    document.addEventListener('crm:cash-register-changed', function(e) {
        if (!e.detail || typeof e.detail.isOpen !== 'boolean') {
            return;
        }
        cashRegisterOpenGlobal = e.detail.isOpen;
        if (eventDetailCurrentData) {
            eventDetailCurrentData.cash_register_open = e.detail.isOpen;
        }
        if (!eventDetailCurrentData) {
            return;
        }
        setEventDetailPaymentAndReadOnly(
            eventDetailExistingSale,
            eventDetailCurrentData.event_type || 'marcacao',
            (eventDetailSelectedServices && eventDetailSelectedServices.length) || 0
        );
    });

    var consolidatedToggleBtn = $id('paymentConsolidatedToggleBtn');
    if (consolidatedToggleBtn) {
        consolidatedToggleBtn.addEventListener('click', function() {
            var wrap = $id('paymentConsolidatedListWrap');
            var icon = $id('paymentConsolidatedToggleIcon');
            if (!wrap) return;
            var opening = wrap.classList.contains('d-none');
            wrap.classList.toggle('d-none', !opening);
            consolidatedToggleBtn.setAttribute('aria-expanded', opening ? 'true' : 'false');
            if (icon) {
                icon.className = opening ? 'ph ph-caret-up' : 'ph ph-caret-down';
            }
        });
    }

    $id('paymentModal').addEventListener('show.bs.modal', function() {
        var wrap = $id('paymentConsolidatedListWrap');
        var icon = $id('paymentConsolidatedToggleIcon');
        var btn = $id('paymentConsolidatedToggleBtn');
        if (wrap) wrap.classList.add('d-none');
        if (btn) btn.setAttribute('aria-expanded', 'false');
        if (icon) icon.className = 'ph ph-caret-down';
        paymentModalSyncManualPaymentTilesVisibility();
    });

    $('#paymentMethodToggleGroup').addEventListener('click', function(e) {
        var card = e.target.closest('.payment-method-card');
        if (!card) return;
        $$('#paymentMethodToggleGroup .payment-method-card').forEach(function(c) {
            c.classList.remove('active');
            c.setAttribute('aria-pressed', 'false');
        });
        card.classList.add('active');
        card.setAttribute('aria-pressed', 'true');
        var method = card.dataset.method || '';
        $id('paymentMethodValue').value = method;
        paymentModalSyncMethodExtras(method, { reset: true });
        if (method === 'creditos_carteira') {
            if (paymentModalIsReserva()) return;
            var dueCents = paymentModalGetAmountDueCents();
            if (paymentModalWalletBalanceCents < dueCents) {
                showToast('Saldo de créditos insuficiente para este pagamento.', 'error');
                var pmvEl = $id('paymentMethodValue');
                if (pmvEl) pmvEl.value = '';
                card.classList.remove('active');
                card.setAttribute('aria-pressed', 'false');
            }
        }
        paymentModalSyncReservaWalletUi();
        paymentModalUpdateConfirmLabel();
        paymentModalSetPayButtonEnabled();
    });

    (function() {
        var walletCb = $id('paymentWalletApply');
        if (!walletCb) return;
        walletCb.addEventListener('change', function() {
            walletCb.dataset.userTouched = '1';
            paymentModalSyncReservaWalletUi();
            paymentModalUpdateConfirmLabel();
            paymentModalSetPayButtonEnabled();
        });
    })();

    (function() {
        var phoneInput = $id('paymentMbwayPhone');
        if (!phoneInput) return;
        ['input', 'change', 'blur'].forEach(function(evt) {
            phoneInput.addEventListener(evt, function() {
                paymentModalSetPayButtonEnabled();
            });
        });
    })();

    (function() {
        var customIn = $id('paymentReservaCustomAmount');
        if (!customIn) return;
        var refetchTimer = null;
        customIn.addEventListener('input', function() {
            var n = parseFloat(customIn.value);
            paymentModalReservaCustomAmount = Number.isFinite(n) && n >= 0.01 ? n : null;
            paymentModalUpdateReservaHero();
            paymentModalSyncReservaWalletUi();
            paymentModalSyncCashChange();
            paymentModalUpdateConfirmLabel();
            paymentModalRefreshWalletHint();
            if (!paymentModalIsReserva()) return;
            clearTimeout(refetchTimer);
            refetchTimer = setTimeout(function() {
                paymentModalFetchDepositPreview();
            }, 400);
        });
    })();

    window.openAgendaPaymentModalReserva = openAgendaPaymentModalReserva;

    var paymentFaturaTilesGrid = $id('paymentFaturaTilesGrid');
    if (paymentFaturaTilesGrid) {
        paymentFaturaTilesGrid.addEventListener('click', function(e) {
            var deliveryCard = e.target.closest('.payment-invoice-delivery-card');
            if (deliveryCard) {
                if (deliveryCard.classList.contains('payment-invoice-delivery-disabled')) {
                    showToast('Indique um email válido na ficha do cliente para enviar a fatura por email.', 'error');
                    return;
                }
                var del = deliveryCard.dataset.invoiceDelivery || 'print';
                $$('#paymentFaturaTilesGrid .payment-invoice-delivery-card').forEach(function(c) {
                    var active = c === deliveryCard;
                    c.classList.toggle('active', active);
                    c.setAttribute('aria-checked', active ? 'true' : 'false');
                });
                var hiddenD = $id('paymentInvoiceDelivery');
                if (hiddenD) hiddenD.value = del;
                return;
            }
            var fiscalCard = e.target.closest('.payment-invoice-fiscal-card');
            if (!fiscalCard) return;
            var mode = fiscalCard.dataset.fiscalMode || 'consumer';
            $$('#paymentFaturaTilesGrid .payment-invoice-fiscal-card').forEach(function(c) {
                var active = c === fiscalCard;
                c.classList.toggle('active', active);
                c.setAttribute('aria-checked', active ? 'true' : 'false');
            });
            var hiddenF = $id('paymentInvoiceFiscalMode');
            if (hiddenF) hiddenF.value = mode;
            if (mode === 'consumer') {
                var bn = $id('paymentModalBillingNif');
                if (bn) bn.value = '';
            } else if (mode === 'with_nif') {
                var bnWith = $id('paymentModalBillingNif');
                var digitsNif = paymentModalClientNifDigits();
                if (bnWith && digitsNif.length === 9) {
                    bnWith.value = digitsNif;
                }
            }
            paymentModalApplyFiscalUi();
        });
    }

    (function() {
        var gIn = $id('paymentGorjeta');
        if (gIn && String(gIn.getAttribute('type') || '').toLowerCase() === 'number') {
            gIn.addEventListener('input', paymentModalUpdateTotals);
        }
        var cashIn = $id('paymentCashReceived');
        if (cashIn) {
            cashIn.addEventListener('input', function() {
                paymentModalSyncCashChange();
                paymentModalSetPayButtonEnabled();
            });
        }
        var cashShortcuts = $id('paymentCashShortcuts');
        if (cashShortcuts) {
            cashShortcuts.addEventListener('click', function(e) {
                var btn = e.target.closest('.payment-pos-cash-shortcut');
                if (!btn || btn.disabled) return;
                var raw = String(btn.getAttribute('data-cash-amount') || '');
                var amount = raw === 'exact'
                    ? (paymentModalGetAmountDueCents() / 100)
                    : parseFloat(raw);
                if (!Number.isFinite(amount) || amount < 0) return;
                paymentModalApplyCashReceived(amount);
            });
        }
    })();

    var paymentModalBillingNifEl = $id('paymentModalBillingNif');
    if (paymentModalBillingNifEl) {
        paymentModalBillingNifEl.addEventListener('input', function() {
            var v = String(this.value || '').replace(/\D/g, '').slice(0, 9);
            if (this.value !== v) this.value = v;
            paymentModalApplyFiscalUi();
        });
    }

    $id('paymentModal').addEventListener('keydown', function(ev) {
        if (ev.key !== 'Enter' || ev.shiftKey) return;
        var tag = (ev.target && ev.target.tagName) ? ev.target.tagName.toLowerCase() : '';
        if (tag === 'textarea') return;
        var btn = $id('paymentConfirmBtn');
        if (!btn || btn.disabled) return;
        ev.preventDefault();
        btn.click();
    });

    function paymentModalHandleDepositSuccess(res, eventId) {
        agendaAfterCheckoutPaymentSuccess(res, eventId);
    }

    function paymentModalSubmitFinalizeDraft() {
        var saleId = paymentModalFinalizeSaleId;
        if (!saleId) {
            showToast('Venda não encontrada.', 'error');
            paymentModalRestoreConfirmButton();
            return;
        }
        if (!paymentModalValidateFiscalForSubmit()) {
            paymentModalRestoreConfirmButton();
            return;
        }
        var fiscal = paymentModalGetFiscalPayload();
        var baseUrl = (C.salesFinalizeInvoiceUrl || C.salesRevertUrl || '').replace(/\/$/, '');
        if (!baseUrl) {
            paymentModalRestoreConfirmButton();
            showToast('URL de faturação não configurada.', 'error');
            return;
        }
        fetch(baseUrl + '/' + saleId + '/finalize-invoice', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(Object.assign(paymentModalFiscalFieldsForRequest(fiscal), {
                invoice_delivery: paymentModalGetInvoiceDelivery(),
            })),
        })
        .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res }; }); })
        .then(function(pack) {
            paymentModalRestoreConfirmButton();
            if (!pack.ok) {
                showToast((pack.res && (pack.res.error || pack.res.message)) || 'Erro ao faturar.', 'error');
                return;
            }
            paymentModalHideHost();
            eventDetailMergeFinalizeSaleFromResponse(pack.res);
            var delivery = (pack.res && pack.res.invoice_delivery) || 'print';
            if (delivery === 'email' && pack.res && pack.res.invoice_email_sent) {
                showToast('Fatura emitida e enviada por email ao cliente.', 'success');
            } else if (delivery === 'email' && pack.res && pack.res.invoice_email_message) {
                showToast('Fatura emitida. ' + pack.res.invoice_email_message, 'warning');
            } else {
                showToast('Fatura emitida com sucesso.', 'success');
            }
            if (delivery === 'print') {
                var vu = pack.res && pack.res.vendus_pdf_url;
                if (vu) {
                    window.open(vu, '_blank', 'noopener,noreferrer');
                }
            }
            var eventId = String($id('eventDetailEditId').value || '').trim();
            if (eventId) {
                fetch((C.urlEvents || '') + '/' + eventId, { headers: { 'Accept': 'application/json' } })
                    .then(function(r2) { return r2.json(); })
                    .then(function(data) {
                        populateEventDetailEditModal(data);
                    })
                    .catch(function() {
                        if (!eventDetailOcHydrating) {
                            eventDetailModalLoading = false;
                        }
                    });
            }
        })
        .catch(function() {
            paymentModalRestoreConfirmButton();
            showToast('Erro de ligação ao faturar.', 'error');
        });
    }

    function paymentModalSubmit(checkoutMode) {
        checkoutMode = checkoutMode === 'rascunho' ? 'rascunho' : 'faturar';
        if (paymentModalIsFinalizeDraft()) {
            if (!paymentModalValidateReadyToPay()) return;
            if (!paymentModalValidateFiscalForSubmit()) return;
            var btnFd = $id('paymentConfirmBtn');
            paymentModalDisableSubmitButtons();
            if (btnFd) btnFd.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>A faturar...';
            paymentModalSubmitFinalizeDraft();
            return;
        }
        if (!paymentModalValidateReadyToPay()) {
            if (!paymentModalIsInvoiceOnly()) {
                if (paymentModalIsReserva() && paymentModalGetStripeDueCents() > 0 && paymentModalGetStripeDueCents() < 50) {
                    var pmvMb = $id('paymentMethodValue');
                    if (pmvMb && pmvMb.value === 'mbway') {
                        showToast('O valor mínimo para MB WAY é 0,50 €.', 'error');
                        return;
                    }
                }
                showToast('Selecione um meio de pagamento.', 'error');
            }
            return;
        }
        if (!paymentModalValidateFiscalForSubmit()) return;
        var method = $id('paymentMethodValue').value;
        var gorjeta = paymentModalGetGorjetaAmount();
        var eventId = $id('eventDetailEditId').value;
        if (!eventId) {
            showToast('Evento não encontrado.', 'error');
            return;
        }
        var fiscal = paymentModalGetFiscalPayload();
        var btn = $id('paymentConfirmBtn');
        paymentModalDisableSubmitButtons();
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Em processamento...';

        if (paymentModalIsReserva()) {
            var walletPayload = paymentModalGetWalletApplyPayload();
            var reservaExtras = paymentModalGetReservaPayloadExtras();
            var depositBase = Object.assign(paymentModalFiscalFieldsForRequest(fiscal), {
                invoice_delivery: paymentModalGetInvoiceDelivery(),
                wallet_apply: walletPayload.wallet_apply,
                wallet_apply_cents: walletPayload.wallet_apply_cents,
                checkout_mode: checkoutMode,
            });
            Object.keys(reservaExtras).forEach(function(k) { depositBase[k] = reservaExtras[k]; });

            if (paymentModalWalletCoversDeposit()) {
                fetch(paymentModalDepositUrl('agendaDepositStoreUrl', eventId), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify(depositBase),
                })
                .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res }; }); })
                .then(function(_) {
                    if (!_.ok) {
                        paymentModalRestoreConfirmButton();
                        showToast((_.res && (_.res.error || _.res.message)) || 'Erro ao cobrar reserva.', 'error');
                        return;
                    }
                    paymentModalHandleDepositSuccess(_.res, eventId);
                })
                .catch(function() {
                    paymentModalRestoreConfirmButton();
                    showToast('Erro de ligação.', 'error');
                });
                return;
            }

            if (paymentModalIsStripeMbway(method)) {
                var mbwayPhoneInputR = $id('paymentMbwayPhone');
                var mbwayPhoneR = mbwayPhoneInputR ? String(mbwayPhoneInputR.value || '').trim() : '';
                fetch(paymentModalDepositUrl('agendaDepositMbwayIntentUrl', eventId), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify(Object.assign({ mbway_phone: mbwayPhoneR }, depositBase)),
                })
                .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res }; }); })
                .then(function(_) {
                    var ok = _.ok;
                    var res = _.res || {};
                    if (!ok) {
                        paymentModalRestoreConfirmButton();
                        showToast(res.error || res.message || 'Erro ao gerar pedido MB WAY.', 'error');
                        return;
                    }
                    showToast(res.message || 'Pedido MB WAY enviado para o cliente.', 'success');
                    var paymentIntentId = res.payment_intent_id;
                    if (!paymentIntentId) {
                        paymentModalRestoreConfirmButton();
                        showToast('Resposta MB WAY inválida.', 'error');
                        return;
                    }
                    paymentModalStartMbwayWait({
                        mode: 'reserva',
                        eventId: eventId,
                        paymentIntentId: paymentIntentId,
                        finalizeBody: Object.assign({ payment_intent_id: paymentIntentId }, depositBase),
                        onSuccess: function(finalRes) {
                            paymentModalHandleDepositSuccess(finalRes, eventId);
                        }
                    });
                })
                .catch(function() {
                    paymentModalRestoreConfirmButton();
                    showToast('Erro de ligação ao gerar pedido MB WAY.', 'error');
                });
                return;
            }

            if (method === 'cartao') {
                var cardBody = Object.assign({ saved_card_id: paymentModalSelectedSavedCardId || null }, depositBase);
                fetch(paymentModalDepositUrl('agendaDepositCardUrl', eventId), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify(cardBody),
                })
                .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res }; }); })
                .then(function(_) {
                    if (!_.ok) {
                        paymentModalRestoreConfirmButton();
                        showToast((_.res && (_.res.error || _.res.message)) || 'Erro ao cobrar cartão.', 'error');
                        return;
                    }
                    paymentModalHandleDepositSuccess(_.res, eventId);
                })
                .catch(function() {
                    paymentModalRestoreConfirmButton();
                    showToast('Erro de ligação ao cobrar cartão.', 'error');
                });
                return;
            }

            if (!paymentModalIsManualPaymentMethod(method)) {
                paymentModalRestoreConfirmButton();
                showToast('Selecione um meio de pagamento.', 'error');
                return;
            }
            var cashBody = Object.assign({ payment_method: method }, depositBase);
            fetch(paymentModalDepositUrl('agendaDepositStoreUrl', eventId), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(cashBody),
            })
            .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res }; }); })
            .then(function(_) {
                if (!_.ok) {
                    paymentModalRestoreConfirmButton();
                    showToast((_.res && (_.res.error || _.res.message)) || 'Erro ao cobrar reserva.', 'error');
                    return;
                }
                paymentModalHandleDepositSuccess(_.res, eventId);
            })
            .catch(function() {
                paymentModalRestoreConfirmButton();
                showToast('Erro de ligação.', 'error');
            });
            return;
        }

        var items = [];
        if (Array.isArray(paymentModalCheckoutItems) && paymentModalCheckoutItems.length > 0) {
            items = paymentModalCheckoutItems.map(function(row) {
                return Object.assign({}, row);
            });
        } else {
            eventDetailSelectedServices.forEach(function(s) {
                items.push({ tipo: 'servico', descricao: s.name || 'Serviço', quantidade: 1, preco_unitario: parseFloat(s.price) || 0, service_id: s.service_id });
                (s.extras || []).forEach(function(e) {
                    items.push({ tipo: 'extra', descricao: '+ ' + (e.name || 'Extra'), quantidade: 1, preco_unitario: parseFloat(e.price) || 0, extra_id: e.id });
                });
            });
            eventDetailApplicableFees().forEach(function(f) {
                items.push({
                    tipo: 'taxa',
                    descricao: f.name || 'Taxa',
                    quantidade: 1,
                    preco_unitario: parseFloat(f.price) || 0,
                    fee_id: f.fee_id
                });
            });
        }
        var selectedEventIds = paymentModalSelectedEventIds(eventId);
        if (items.length === 0) {
            paymentModalRestoreConfirmButton();
            showToast('Nenhum serviço para faturar.', 'error');
            return;
        }
        if (!paymentModalIsInvoiceOnly() && paymentModalIsStripeMbway(method)) {
            var mbwayPhoneInput = $id('paymentMbwayPhone');
            var mbwayPhone = mbwayPhoneInput ? String(mbwayPhoneInput.value || '').trim() : '';
            fetch(C.agendaCheckoutMbwayIntentUrl || '', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(Object.assign({
                    event_id: eventId,
                    event_ids: selectedEventIds,
                    gorjeta: gorjeta,
                    items: items,
                    mbway_phone: mbwayPhone,
                    invoice_delivery: paymentModalGetInvoiceDelivery(),
                    checkout_mode: checkoutMode
                }, paymentModalFiscalFieldsForRequest(fiscal)))
            })
            .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res }; }); })
            .then(function(_) {
                var ok = _.ok;
                var res = _.res || {};
                if (!ok) {
                    paymentModalRestoreConfirmButton();
                    showToast(res.error || res.message || 'Erro ao gerar pedido MB WAY.', 'error');
                    return;
                }
                showToast(res.message || 'Pedido MB WAY enviado para o cliente.', 'success');
                var paymentIntentId = res.payment_intent_id;
                if (!paymentIntentId) {
                    paymentModalRestoreConfirmButton();
                    showToast('Resposta MB WAY inválida.', 'error');
                    return;
                }
                paymentModalStartMbwayWait({
                    mode: 'caixa',
                    eventId: eventId,
                    paymentIntentId: paymentIntentId,
                    finalizeBody: Object.assign({
                            payment_intent_id: paymentIntentId,
                            event_id: eventId,
                            event_ids: selectedEventIds,
                            gorjeta: gorjeta,
                            items: items,
                            invoice_delivery: paymentModalGetInvoiceDelivery(),
                            checkout_mode: checkoutMode
                    }, paymentModalFiscalFieldsForRequest(fiscal)),
                    onSuccess: function(finalRes) {
                        agendaAfterCheckoutPaymentSuccess(finalRes, eventId);
                    }
                });
            })
            .catch(function() {
                paymentModalRestoreConfirmButton();
                showToast('Erro de ligação ao gerar pedido MB WAY.', 'error');
            });
            return;
        }

        // Cartão guardado: o servidor cobra no Stripe e só depois regista a venda (se falhar, nada fica registado).
        var chargeSavedCard = !paymentModalIsInvoiceOnly() && method === 'cartao';
        var checkoutBody = Object.assign({
            event_id: eventId,
            event_ids: selectedEventIds,
            payment_method: paymentModalIsInvoiceOnly() ? null : method,
            invoice_only: paymentModalIsInvoiceOnly(),
            gorjeta: gorjeta,
            items: items,
            invoice_delivery: paymentModalGetInvoiceDelivery(),
            checkout_mode: checkoutMode
        }, paymentModalFiscalFieldsForRequest(fiscal));
        if (chargeSavedCard) {
            checkoutBody.saved_card_id = paymentModalSelectedSavedCardId || null;
            checkoutBody.charge_token = (window.crypto && crypto.randomUUID)
                ? crypto.randomUUID()
                : String(Date.now()) + Math.random().toString(16).slice(2);
        }
        fetch(chargeSavedCard ? (C.agendaCheckoutSavedCardUrl || '') : (C.agendaCheckoutStoreUrl || ''), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(checkoutBody)
        })
        .then(function(r) { return r.json().then(function(res) { return { ok: r.ok, res: res }; }); })
        .then(function(_) {
            var ok = _.ok;
            var res = _.res;
            if (!ok) {
                paymentModalRestoreConfirmButton();
                showToast(res.error || res.message || (chargeSavedCard ? 'Erro ao cobrar o cartão guardado.' : 'Erro ao faturar.'), 'error');
                return;
            }
            agendaAfterCheckoutPaymentSuccess(res, eventId);
        })
        .catch(function() {
            paymentModalRestoreConfirmButton();
            showToast('Erro de ligação.', 'error');
        });
    }

    $id('paymentConfirmBtn').addEventListener('click', function() {
        paymentModalSubmit('faturar');
    });
    $id('paymentDraftBtn').addEventListener('click', function() {
        paymentModalSubmit('rascunho');
    });

    $id('paymentCancelBtn').addEventListener('click', function() {
        if (paymentMbwayAwaiting) {
            showToast('Aguarde o MB Way ou cancele no modal de espera.', 'warning');
            return;
        }
        paymentModalHideHost();
    });
    $id('paymentModalCloseBtn').addEventListener('click', function() {
        if (paymentMbwayAwaiting) {
            showToast('Aguarde o MB Way ou cancele no modal de espera.', 'warning');
            return;
        }
        paymentModalHideHost();
    });
    var eventDetailPaymentLayerClose = $id('eventDetailOcPaymentPanelClose');
    if (eventDetailPaymentLayerClose) {
        eventDetailPaymentLayerClose.addEventListener('click', function() {
            paymentModalHideHost();
        });
    }

    $id('paymentModal').addEventListener('hide.bs.modal', function(ev) {
        if (paymentMbwayAwaiting) {
            ev.preventDefault();
            showToast('Aguarde o MB Way ou cancele no modal de espera.', 'warning');
        }
    });

    var mbwayWaitingCancelBtn = $id('mbwayWaitingCancelBtn');
    if (mbwayWaitingCancelBtn) {
        mbwayWaitingCancelBtn.addEventListener('click', function() {
            if (!paymentMbwayAwaiting || paymentMbwayCancelInFlight || paymentMbwayFinalizeSucceeded) return;
            paymentModalExpireOrCancelMbwayWait('requested_by_customer', 'Pedido MB Way cancelado.');
        });
    }

    $id('paymentModal').addEventListener('show.bs.modal', function() {
        var pm = $id('paymentModal');
        if (pm) pm.style.zIndex = '1065';
        function raiseBackdrop() {
            var backdrops = document.querySelectorAll('.modal-backdrop');
            if (backdrops.length >= 2) {
                var last = backdrops[backdrops.length - 1];
                last.style.zIndex = '1060';
                last.style.transition = 'none';
                return;
            }
            requestAnimationFrame(raiseBackdrop);
        }
        requestAnimationFrame(raiseBackdrop);
    });
    $id('paymentModal').addEventListener('shown.bs.modal', function() {
        var backdrops = document.querySelectorAll('.modal-backdrop');
        if (backdrops.length > 0) {
            backdrops[backdrops.length - 1].style.zIndex = '1060';
        }
        var pm = $id('paymentModal');
        if (pm) pm.style.zIndex = '1065';
    });
    $id('paymentModal').addEventListener('hidden.bs.modal', function() {
        paymentModalClearMbwayWait({ keepWaitingModal: true });
        paymentModalHideMbwayWaitingModal();
        paymentMbwayFinalizeSucceeded = false;
        paymentModalResetToCaixa();
        paymentModalRestoreConfirmButton();
    });

    function executeSaleRevert(saleId, reason) {
        var revertUrl = (C.salesRevertUrl || '').replace(/\/$/, '') + '/' + saleId + '/revert';
        var confirmBtn = $id('revertSaleConfirmBtn');
        if (confirmBtn) {
            confirmBtn.disabled = true;
            confirmBtn.dataset.originalText = confirmBtn.dataset.originalText || confirmBtn.innerHTML;
            confirmBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>A anular...';
        }
        fetch(revertUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ reason: reason, final_invoice_only: true })
        })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (confirmBtn) {
                confirmBtn.disabled = false;
                if (confirmBtn.dataset.originalText) confirmBtn.innerHTML = confirmBtn.dataset.originalText;
            }
            if (!res.success) {
                showToast(res.error || res.message || 'Erro ao reverter.', 'error');
                return;
            }
            bootstrap.Modal.getInstance($id('revertSaleModal'))?.hide();
            showToast(res.message || 'Venda anulada.', 'success');
            if (typeof calendar !== 'undefined') {
                calendar.refetchEvents();
            }
            var eventId = $id('eventDetailEditId').value;
            if (!eventId) return;
            eventDetailModalLoading = true;
            fetch((C.urlEvents || '') + '/' + eventId, { headers: { 'Accept': 'application/json' } })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                populateEventDetailEditModal(data);
            })
            .finally(function() {
                if (!eventDetailOcHydrating) {
                    eventDetailModalLoading = false;
                }
            });
        })
        .catch(function() {
            if (confirmBtn) {
                confirmBtn.disabled = false;
                if (confirmBtn.dataset.originalText) confirmBtn.innerHTML = confirmBtn.dataset.originalText;
            }
            showToast('Erro de ligação.', 'error');
        });
    }

    $id('revertSaleConfirmBtn').addEventListener('click', function() {
        var saleId = String($id('revertSaleId').value || '').trim();
        if (!saleId) return;
        var reason = String($id('revertSaleReason').value || '').trim();
        if (!reason) {
            showToast('Indique a razão da anulação.', 'error');
            $id('revertSaleReason').focus();
            return;
        }
        executeSaleRevert(saleId, reason);
    });

    $id('revertSaleModal').addEventListener('hidden.bs.modal', function() {
        $id('revertSaleId').value = '';
        $id('revertSaleReason').value = '';
        var confirmBtn = $id('revertSaleConfirmBtn');
        if (confirmBtn) {
            confirmBtn.disabled = false;
            if (confirmBtn.dataset.originalText) confirmBtn.innerHTML = confirmBtn.dataset.originalText;
        }
    });

    function ensureAgendaSlot24hToggle() {
        if (isAgendaMobileViewport()) return;
        var leftChunk = calendarEl.querySelector('.fc-header-toolbar .fc-toolbar-chunk');
        if (!leftChunk) return;
        var existing = leftChunk.querySelector('#agendaSlot24hToggle');
        if (existing) {
            if (existing.checked !== agendaSlot24hEnabled) {
                existing.checked = agendaSlot24hEnabled;
            }
            return;
        }
        var wrap = document.createElement('div');
        wrap.className = 'form-check form-switch agenda-slot-24h-toggle d-inline-flex align-items-center ms-2 ms-md-3';
        wrap.innerHTML = '<input class="form-check-input flex-shrink-0" type="checkbox" id="agendaSlot24hToggle" role="switch" aria-label="Mostrar grelha 24 horas">' +
            '<label class="form-check-label small text-nowrap ms-2 mb-0" for="agendaSlot24hToggle">24&nbsp;h</label>';
        leftChunk.appendChild(wrap);
        var input = wrap.querySelector('#agendaSlot24hToggle');
        input.checked = agendaSlot24hEnabled;
        input.addEventListener('change', function() {
            agendaSlot24hEnabled = input.checked;
            var r = getAgendaSlotRange(agendaSlot24hEnabled);
            calendar.setOption('slotMinTime', r.min);
            calendar.setOption('slotMaxTime', r.max);
            try {
                localStorage.setItem(AGENDA_SLOT_STORAGE_KEY, agendaSlot24hEnabled ? '1' : '0');
            } catch (e) {}
            var vt = calendar.view.type;
            if (vt.indexOf('timeGrid') !== -1 || vt.indexOf('resourceTimeGrid') !== -1) {
                setTimeout(function() {
                    var now = new Date();
                    var currentTime = now.getHours() + ':' + String(now.getMinutes()).padStart(2, '0') + ':00';
                    calendar.scrollToTime(currentTime);
                }, 50);
            }
        });
    }

    let stackedClassRefreshTimer = null;

    function agendaEventResourceId(ev) {
        if (!ev) return '';
        if (typeof ev.getResources === 'function') {
            var resources = ev.getResources();
            var first = resources && resources.length ? resources[0] : null;
            if (first && first.id != null && first.id !== '') {
                return String(first.id);
            }
        }
        if (ev.resourceId != null && ev.resourceId !== '') return String(ev.resourceId);
        var ext = ev.extendedProps || {};
        if (ext.user_id != null && ext.user_id !== '') return String(ext.user_id);

        return '';
    }

    function agendaIsCountableMarcacaoEvent(ev) {
        if (!ev || ev.display === 'background') return false;
        var ext = ev.extendedProps || {};
        if ((ext.event_type || '') !== 'marcacao') return false;
        var status = String(ext.status || '').toLowerCase();

        return status !== 'cancelado' && status !== 'anulado' && status !== 'faltou';
    }

    function agendaMarcacaoCountMapForView() {
        var counts = {};
        if (!calendar || !isResourceTimeGridDayView(calendar.view.type)) return counts;
        var viewStart = calendar.view.activeStart;
        var viewEnd = calendar.view.activeEnd;
        if (!viewStart || !viewEnd) return counts;
        var events = calendar.getEvents();
        for (var i = 0; i < events.length; i++) {
            var ev = events[i];
            if (!agendaIsCountableMarcacaoEvent(ev)) continue;
            var start = ev.start;
            if (!start) continue;
            var end = ev.end || start;
            if (start >= viewEnd || end <= viewStart) continue;
            var rid = agendaEventResourceId(ev);
            if (!rid) continue;
            counts[rid] = (counts[rid] || 0) + 1;
        }

        return counts;
    }

    function agendaResourceMarcacaoCountBadgeHtml(count) {
        count = parseInt(count, 10) || 0;
        if (count <= 0) return '';
        var title = count + ' marcação' + (count === 1 ? '' : 'ões');

        return '<span class="agenda-resource-marcacao-count" title="' + title.replace(/"/g, '&quot;') + '" aria-label="' + title.replace(/"/g, '&quot;') + '">' + count + '</span>';
    }

    function agendaBuildResourceLabelHtml(title, avatarUrl, count, agentUrl) {
        var badge = agendaResourceMarcacaoCountBadgeHtml(count);
        var safeTitle = String(title || '').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        // Com acesso à ficha da técnica, o nome é uma ligação para ela.
        var name = agentUrl
            ? '<a class="fc-resource-consultant-name fc-resource-consultant-link" href="' + String(agentUrl).replace(/"/g, '&quot;') + '" title="Abrir a ficha de ' + safeTitle + '">' + safeTitle + '</a>'
            : '<span class="fc-resource-consultant-name">' + safeTitle + '</span>';
        if (avatarUrl) {
            return '<span class="fc-resource-consultant-label">' +
                '<img class="fc-resource-consultant-avatar" src="' + String(avatarUrl).replace(/"/g, '&quot;') + '" alt="" />' +
                name +
                badge + '</span>';
        }

        return '<span class="fc-resource-consultant-label fc-resource-consultant-label--text-only">' +
            name +
            badge + '</span>';
    }

    function agendaUpdateResourceMarcacaoCountBadges() {
        if (!calendarEl || !calendar || isPrestadorStaff) return;
        if (!isResourceTimeGridDayView(calendar.view.type)) {
            calendarEl.querySelectorAll('.agenda-resource-marcacao-count').forEach(function(el) { el.remove(); });

            return;
        }
        var counts = agendaMarcacaoCountMapForView();
        calendarEl.querySelectorAll('.fc-col-header-cell[data-resource-id]').forEach(function(cell) {
            var rid = String(cell.getAttribute('data-resource-id') || '');
            var count = counts[rid] || 0;
            var label = cell.querySelector('.fc-resource-consultant-label') || cell.querySelector('.fc-col-header-cell-cushion');
            if (!label) return;
            var badge = label.querySelector('.agenda-resource-marcacao-count');
            if (count <= 0) {
                if (badge) badge.remove();

                return;
            }
            if (!badge) {
                badge = document.createElement('span');
                badge.className = 'agenda-resource-marcacao-count';
                label.appendChild(badge);
            }
            badge.textContent = String(count);
            var title = count + ' marcação' + (count === 1 ? '' : 'ões');
            badge.title = title;
            badge.setAttribute('aria-label', title);
        });
    }

    function scheduleStackedEventClassRefresh() {
        if (stackedClassRefreshTimer) clearTimeout(stackedClassRefreshTimer);
        stackedClassRefreshTimer = setTimeout(function() {
            stackedClassRefreshTimer = null;
            applyStackedEventClasses();
            agendaUpdateResourceMarcacaoCountBadges();
        }, 0);
    }

    function applyStackedEventClasses() {
        if (!calendarEl) return;
        var eventEls = calendarEl.querySelectorAll('.fc-event[data-event-id]');
        eventEls.forEach(function(el) { el.classList.remove('is-stacked'); });

        var events = (calendar && typeof calendar.getEvents === 'function') ? calendar.getEvents() : [];
        if (!events || events.length < 2) return;

        var groups = new Map();
        var stackedIds = new Set();
        for (var i = 0; i < events.length; i++) {
            var ev = events[i];
            if (!ev || ev.allDay || !ev.start) continue;
            var start = ev.start;
            var end = ev.end ? ev.end : new Date(start.getTime() + 15 * 60 * 1000);
            if (!(end > start)) end = new Date(start.getTime() + 15 * 60 * 1000);

            var resourceId = '';
            if (typeof ev.getResources === 'function') {
                var resources = ev.getResources();
                resourceId = resources && resources[0] ? String(resources[0].id || '') : '';
            }
            if (!resourceId && ev.extendedProps && ev.extendedProps.user_id != null) {
                resourceId = String(ev.extendedProps.user_id);
            }
            var dayKey = String(start.getFullYear()) + '-' + String(start.getMonth() + 1).padStart(2, '0') + '-' + String(start.getDate()).padStart(2, '0');
            var groupKey = resourceId + '|' + dayKey;
            if (!groups.has(groupKey)) groups.set(groupKey, []);
            groups.get(groupKey).push({
                id: String(ev.id),
                startMs: start.getTime(),
                endMs: end.getTime(),
            });
        }

        groups.forEach(function(items) {
            for (var a = 0; a < items.length; a++) {
                for (var b = a + 1; b < items.length; b++) {
                    var x = items[a];
                    var y = items[b];
                    if (x.startMs < y.endMs && y.startMs < x.endMs) {
                        stackedIds.add(x.id);
                        stackedIds.add(y.id);
                    }
                }
            }
        });

        if (stackedIds.size === 0) return;
        eventEls.forEach(function(el) {
            var id = el.getAttribute('data-event-id');
            if (id && stackedIds.has(String(id))) el.classList.add('is-stacked');
        });
    }

    function applyAgendaEventFromServer(ev, serverEvent) {
        if (!ev || !serverEvent) return;
        ev.setProp('title', serverEvent.title);
        ev.setStart(serverEvent.start);
        ev.setEnd(serverEvent.end);
        if (serverEvent.backgroundColor !== undefined) ev.setProp('backgroundColor', serverEvent.backgroundColor);
        var ep = serverEvent.extendedProps || {};
        Object.keys(ep).forEach(function(k) { ev.setExtendedProp(k, ep[k]); });
        var newColor = serverEvent.backgroundColor;
        var el = document.querySelector('[data-event-id="' + String(ev.id) + '"]');
        if (el) {
            if (newColor) el.style.setProperty('background-color', newColor, 'important');
            else el.style.removeProperty('background-color');
        }
        scheduleStackedEventClassRefresh();
    }

    function openAgendaDragConfirmModal(extendedProps) {
        hideEventQuickview();
        var chk = $id('agendaDragConfirmNotify');
        var nameEl = $id('agendaDragConfirmClientName');
        var noEmailEl = $id('agendaDragConfirmNoEmail');
        var submitBtn = $id('agendaDragConfirmSubmit');
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = 'Atualizar';
        }
        var clientName = (extendedProps && extendedProps.client_name) ? String(extendedProps.client_name) : 'o cliente';
        if (nameEl) nameEl.textContent = clientName;
        var hasEmail = extendedProps && extendedProps.client_has_email === true;
        if (chk) {
            chk.checked = false;
            chk.disabled = !hasEmail;
        }
        if (noEmailEl) noEmailEl.classList.toggle('d-none', hasEmail);
        bootstrap.Modal.getOrCreateInstance($id('agendaDragConfirmModal')).show();
    }

    function refreshAgendaData() {
        if (!calendar) return;
        if (isResourceTimeGridDayView(calendar.view.type)) {
            calendar.refetchResources();
        }
        calendar.refetchEvents();
    }

    /**
     * Soft refresh: actualiza eventos ao retomar uso, sem polling.
     * Retoma clara (tab/focus) → só gap mínimo.
     * Mesma tab → só no primeiro gesto após idle real (≥ 2 min sem gestos).
     * Modais/offcanvas críticos abertos → nunca.
     */
    var AGENDA_SOFT_REFRESH_IDLE_MS = 120000;
    var AGENDA_SOFT_REFRESH_MIN_GAP_MS = 90000;
    var AGENDA_SOFT_REFRESH_DEBOUNCE_MS = 300;
    var agendaSoftRefreshLastActivityAt = Date.now();
    var agendaSoftRefreshLastRefreshAt = Date.now();
    var agendaSoftRefreshDebounceTimer = null;
    var AGENDA_SOFT_REFRESH_BLOCKING_IDS = [
        'eventDetailEditModal',
        'agendaMarcacaoTestOffcanvas',
        'tempoPessoalModal',
        'cancelMarcacaoModal',
        'revertSaleModal',
        'agendaDragConfirmModal',
        'eventDetailUnsavedChangesModal',
        'eventDetailActivityLogModal',
        'paymentModal',
        'agendaMobileViewModal',
        'agendaMobileAddModal',
    ];

    function agendaSoftRefreshCriticalUiOpen() {
        for (var i = 0; i < AGENDA_SOFT_REFRESH_BLOCKING_IDS.length; i++) {
            var el = $id(AGENDA_SOFT_REFRESH_BLOCKING_IDS[i]);
            if (el && el.classList.contains('show')) {
                return true;
            }
        }
        if (typeof paymentModalIsLayerHost === 'function' && paymentModalIsLayerHost()) {
            return true;
        }
        return false;
    }

    function agendaMaybeSoftRefresh(/* reason */) {
        if (agendaSoftRefreshDebounceTimer) {
            clearTimeout(agendaSoftRefreshDebounceTimer);
        }
        agendaSoftRefreshDebounceTimer = setTimeout(function() {
            agendaSoftRefreshDebounceTimer = null;
            if (!calendar) {
                return;
            }
            if (agendaSoftRefreshCriticalUiOpen()) {
                return;
            }
            var now = Date.now();
            if (now - agendaSoftRefreshLastRefreshAt < AGENDA_SOFT_REFRESH_MIN_GAP_MS) {
                return;
            }
            agendaSoftRefreshMarkDataFresh();
            refreshAgendaData();
        }, AGENDA_SOFT_REFRESH_DEBOUNCE_MS);
    }

    function agendaSoftRefreshOnResume() {
        agendaMaybeSoftRefresh('resume');
    }

    function agendaSoftRefreshOnUserGesture() {
        var now = Date.now();
        var wasIdle = (now - agendaSoftRefreshLastActivityAt) >= AGENDA_SOFT_REFRESH_IDLE_MS;
        agendaSoftRefreshLastActivityAt = now;
        if (!wasIdle) {
            return;
        }
        agendaMaybeSoftRefresh('idle_resume');
    }

    function agendaSoftRefreshMarkDataFresh() {
        var now = Date.now();
        agendaSoftRefreshLastRefreshAt = now;
        agendaSoftRefreshLastActivityAt = now;
        agendaSoftRefreshKnownVersion = null;
    }

    /**
     * Ping leve de versão (~2.5 min, só com aba visível).
     * Se a versão mudou e não há modal crítico → refetch.
     */
    var AGENDA_VERSION_PING_MS = 150000;
    var agendaVersionUrl = C.versionUrl || '';
    var agendaSoftRefreshKnownVersion = null;
    var agendaVersionPingTimer = null;
    var agendaVersionPingInFlight = false;

    function agendaVersionPingStop() {
        if (agendaVersionPingTimer) {
            clearInterval(agendaVersionPingTimer);
            agendaVersionPingTimer = null;
        }
    }

    function agendaVersionPingStart() {
        if (!agendaVersionUrl || agendaVersionPingTimer) {
            return;
        }
        agendaVersionPingTimer = setInterval(function() {
            agendaVersionPingTick();
        }, AGENDA_VERSION_PING_MS);
    }

    function agendaVersionPingTick() {
        if (!agendaVersionUrl || !calendar) {
            return;
        }
        if (document.visibilityState !== 'visible') {
            return;
        }
        if (agendaSoftRefreshCriticalUiOpen()) {
            return;
        }
        if (agendaVersionPingInFlight) {
            return;
        }
        agendaVersionPingInFlight = true;
        fetch(agendaVersionUrl, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })
            .then(function(res) {
                if (!res.ok) {
                    throw new Error('version_http_' + res.status);
                }
                return res.json();
            })
            .then(function(data) {
                var next = data && data.version != null ? String(data.version) : '';
                if (next === '') {
                    return;
                }
                if (agendaSoftRefreshKnownVersion === null) {
                    agendaSoftRefreshKnownVersion = next;
                    return;
                }
                if (next === agendaSoftRefreshKnownVersion) {
                    return;
                }
                if (agendaSoftRefreshCriticalUiOpen()) {
                    return;
                }
                agendaSoftRefreshKnownVersion = next;
                agendaSoftRefreshLastRefreshAt = Date.now();
                refreshAgendaData();
            })
            .catch(function() { /* silencioso: próximo ping tenta de novo */ })
            .finally(function() {
                agendaVersionPingInFlight = false;
            });
    }

    /** Calendário popup (Flatpickr) ao clicar no título da data — navegar para o dia escolhido (mobile e desktop). */
    function ensureAgendaToolbarDateFlatpickr() {
        if (window.agendaToolbarDateFlatpickr) {
            return window.agendaToolbarDateFlatpickr;
        }
        var input = $id('agendaToolbarDatePicker');
        if (!input || typeof flatpickr === 'undefined') {
            return null;
        }
        var toolbarFpOpts = {
            locale: 'pt',
            dateFormat: 'Y-m-d',
            allowInput: false,
            clickOpens: false,
            appendTo: document.body,
            disableMobile: true,
            onChange: function(selectedDates) {
                if (selectedDates && selectedDates[0]) {
                    calendar.gotoDate(selectedDates[0]);
                }
            }
        };
        if (typeof window.withCrmFlatpickrEnhancements === 'function') {
            toolbarFpOpts = window.withCrmFlatpickrEnhancements(toolbarFpOpts);
        }
        var fp = flatpickr(input, toolbarFpOpts);
        window.agendaToolbarDateFlatpickr = fp;
        return fp;
    }

    function openAgendaToolbarDatePicker() {
        if (!calendar) {
            return;
        }
        var fp = ensureAgendaToolbarDateFlatpickr();
        if (!fp) {
            return;
        }
        var btn = calendarEl.querySelector('.fc-currentDate-button');
        if (btn) {
            fp._positionElement = btn;
        }
        fp.setDate(calendar.getDate(), false);
        fp.open();
    }

    const calendar = new FullCalendar.Calendar(calendarEl, {
        initialView: 'resourceTimeGridDay',
        // Respeitar a ordem definida em Definições -> Equipa (agenda_order) para o eixo das "técnicas".
        resourceOrder: 'agenda_order,title',
        locale: 'pt',
        editable: true,
        customButtons: {
            currentDate: {
                text: '',
                click: function() {
                    openAgendaToolbarDatePicker();
                }
            },
            viewSelector: {
                text: 'Dia',
                click: function() {
                    // Dropdown será inicializado após render
                }
            },
            consultantFilter: {
                text: 'Toda a equipa',
                click: function() {
                    // Dropdown será inicializado após render (só visível na vista Dia)
                }
            },
            storeFilter: {
                text: 'Loja',
                click: function() {
                    // Select inicializado após render
                }
            },
            refreshAgenda: {
                text: '',
                click: function() {
                    refreshAgendaData();
                }
            },
            adicionarDropdown: {
                text: 'Adicionar',
                click: function() {
                    // Dropdown será inicializado após render
                }
            }
        },
        headerToolbar: {
            left: 'today prev currentDate next refreshAgenda',
            center: '',
            right: 'storeFilter consultantFilter viewSelector adicionarDropdown'
        },
        buttonText: {
            today: 'Hoje',
            month: 'Mês',
            week: 'Semana',
            resourceTimeGridDay: 'Dia',
            timeGridThreeDay: '3 dias',
            prev: '',
            next: ''
        },
        views: {
            timeGridThreeDay: {
                type: 'timeGridWeek',
                duration: { days: 3 }
            }
        },
        // Horário da grelha: 9h–19h ou 24h conforme toggle (futuro: config. da loja)
        slotMinTime: initialAgendaSlots.min,
        slotMaxTime: initialAgendaSlots.max,
        slotDuration: '00:15:00',
        slotLabelInterval: '00:15:00',
        allDaySlot: false,
        nowIndicator: true,
        scrollTime: new Date().toTimeString().slice(0, 5) + ':00',
        scrollTimeReset: false,
        slotLabelContent: agendaSlotLabelContent,
        /* Horário/título já vão no eventContent; sem isto o TimeGrid mostra .fc-event-time por cima e parece duplicado */
        displayEventTime: false,
        slotLaneDidMount: function(arg) {
            if (arg.el && arg.date) {
                arg.el.setAttribute('data-slot-date', arg.date.toISOString());
                var uid = resolveSlotUserId(arg);
                arg.el.classList.toggle('agenda-slot-outside-hours', uid
                    ? isOutsideEffectiveHoursAtDate(arg.date, uid)
                    : isOutsideStoreHoursAtDate(arg.date));
            }
        },
        dayCellClassNames: function(arg) {
            var out = [];
            if (isNationalHolidayPtAtDate(arg.date)) {
                out.push('agenda-day-holiday');
            }
            if (!getStoreDayConfig(arg.date).enabled) {
                out.push('agenda-day-store-closed');
            }

            return out;
        },
        dayHeaderClassNames: function(arg) {
            var out = [];
            if (isNationalHolidayPtAtDate(arg.date)) {
                out.push('agenda-day-holiday-header');
            }
            if (!getStoreDayConfig(arg.date).enabled) {
                out.push('agenda-day-store-closed');
            }

            return out;
        },
        slotLaneClassNames: function(arg) {
            var out = [];
            var uid = resolveSlotUserId(arg);
            if (uid ? isOutsideEffectiveHoursAtDate(arg.date, uid) : isOutsideStoreHoursAtDate(arg.date)) {
                out.push('agenda-slot-outside-hours');
            }
            if (isNationalHolidayPtAtDate(arg.date)) out.push('agenda-slot-holiday');
            if (arg.date && arg.date.getMinutes() !== 0) {
                out.push('agenda-grid-line-quarter');
            }

            return out;
        },
        dayMaxEvents: 2,
        dayMaxEventRows: 2,
        eventContent: function(arg) {
            if (arg.event.display === 'background') {
                return { html: '' };
            }
            if (agendaIsBookingHoldEvent(arg.event)) {
                var hp = arg.event.extendedProps || {};
                var holdSvc = String(hp.service_name || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                var holdState = hp.in_payment ? 'A pagar' : ('Reserva até às ' + agendaHoldTimeLabel(hp.expires_at));
                return { html: '<div class="fc-event-content-wrapper agenda-booking-hold__content">' +
                    '<div class="fc-event-line fc-event-line-1"><i class="ph-duotone ph-globe-hemisphere-west me-1"></i>' +
                        agendaEscapeHoldText(agendaHoldClientLabel(hp)) + '</div>' +
                    (holdSvc ? '<div class="fc-event-line fc-event-line-2">' + holdSvc + '</div>' : '') +
                    '<div class="fc-event-line fc-event-line-3">' + holdState + '</div>' +
                '</div>' };
            }
            const extProps = arg.event.extendedProps || {};
            const isTempoPessoal = (extProps.event_type || '') === 'tempo_pessoal';
            const statusIcon = agendaResolveEventStatusIcon(extProps);
            const clientName = (extProps.client_name || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            const serviceName = (extProps.service_name || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            const fallbackTitle = (arg.event.title || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');

            // Extras (nomes) a partir de event_services
            var extrasParts = [];
            (extProps.event_services || []).forEach(function(s) {
                (s.extras || []).forEach(function(e) {
                    var n = (e.name || '').trim();
                    if (n) extrasParts.push(n.replace(/</g, '&lt;').replace(/>/g, '&gt;'));
                });
            });
            const extrasStr = extrasParts.length ? extrasParts.join(', ') : '';

            var statusKey = String(extProps.status || 'agendado').toLowerCase();
            var isPaidFlowStatus = statusKey === 'terminado' || statusKey === 'completo';
            var invoiceSettled = !!(extProps.invoice_settled);
            var paymentIconTitle = !isTempoPessoal ? agendaPaymentStatusIconTitle(extProps) : '';
            var iconHtml = '';
            if (isTempoPessoal && statusIcon) {
                iconHtml = '<i class="' + statusIcon + ' fc-event-status-icon" aria-hidden="true"></i>';
            } else if (isPaidFlowStatus && canProcessPayments) {
                iconHtml = agendaFcEventPaymentIconsHtml(extProps, !!extProps.settlement_locked);
            } else if (statusIcon) {
                var iconTitle = paymentIconTitle || 'Alterar estado';
                iconHtml = '<span class="agenda-event-status-icon-btn" role="button" tabindex="-1" title="' + iconTitle.replace(/"/g, '&quot;') + '"><i class="' + statusIcon + ' fc-event-status-icon" aria-hidden="true"></i></span>';
            }

            // Linha 1: ícone + cliente (ou título)
            var birthdayHtml = '';
            if (extProps.client_birthday_on_appointment_day && !isTempoPessoal) {
                birthdayHtml = agendaBirthdayBadgeHtml('Faz anos neste dia');
            }
            var clientNameText = clientName || fallbackTitle || '…';
            if ((extProps.event_type || '') === 'marcacao' && extProps.marcacao_source === 'online') {
                clientNameText += ' <span class="agenda-online-at-mark" aria-hidden="true">@</span>';
            }
            // Pré-pagamento feito (booking ou agenda): € a amarelo num círculo, logo a seguir ao nome (e ao @, se existir).
            // Fica fora do nome (primeiro badge) para não ser cortado pelas reticências dos nomes compridos.
            var prepaidHtml = '';
            var prepaidAmount = (extProps.event_type || '') === 'marcacao' ? (parseFloat(extProps.booking_paid_amount || 0) || 0) : 0;
            if (prepaidAmount > 0.00001) {
                var prepaidTitle = 'Pré-pagamento feito: ' + prepaidAmount.toFixed(2).replace('.', ',') + ' €';
                prepaidHtml = '<span class="agenda-event-birthday-badge agenda-prepaid-badge" title="' + prepaidTitle + '" aria-label="' + prepaidTitle + '"><i class="ph ph-currency-eur" aria-hidden="true"></i></span>';
            }
            var alertHtml = (extProps.client_has_alerts && !isTempoPessoal) ? agendaClientAlertIconHtml() : '';
            var firstVisitHtml = (extProps.client_first_visit && !isTempoPessoal) ? agendaFirstVisitBadgeHtml() : '';
            var badgesInner = prepaidHtml + alertHtml + firstVisitHtml + birthdayHtml;
            var badgesWrapHtml = badgesInner ? '<span class="fc-event-client-badges">' + badgesInner + '</span>' : '';
            const line1 = iconHtml + '<span class="fc-event-client-row"><strong class="fc-event-client">' + clientNameText + '</strong>' + badgesWrapHtml + '</span>';

            // Linha 2: serviço + extras
            let line2 = serviceName || '';
            if (extrasStr) line2 += (line2 ? ' · ' : '') + extrasStr;
            const line2Html = line2 ? '<span class="fc-event-service-line">' + line2 + '</span>' : '';

            // Linha 3: hora início - fim
            const start = arg.event.start;
            const end = arg.event.end;
            const fmt = function(d) { return d ? (String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0')) : ''; };
            const startStr = fmt(start);
            const endStr = fmt(end);
            let line3 = '';
            if (startStr && endStr) {
                line3 = startStr + ' - ' + endStr;
            } else if (startStr) {
                line3 = startStr;
            }
            const line3Html = line3 ? '<span class="fc-event-time-range">' + line3 + '</span>' : '';

            let contentHtml = '<div class="fc-event-line fc-event-line-1">' + line1 + '</div>';
            if (line2Html) {
                contentHtml += '<div class="fc-event-line fc-event-line-2">' + line2Html + '</div>';
            }
            if (line3Html) {
                contentHtml += '<div class="fc-event-line fc-event-line-3">' + line3Html + '</div>';
            }

            return { html: '<div class="fc-event-content-wrapper">' + contentHtml + '</div>' };
        },
        eventAllow: function(dropInfo, draggedEvent) {
            var ext = (draggedEvent && draggedEvent.extendedProps) ? draggedEvent.extendedProps : {};
            var status = String(ext.status || '').toLowerCase();
            var settlementLocked = !!ext.settlement_locked;
            var isTimeEditable = !!ext.is_time_editable;

            // Regra de negócio: marcações concluídas ou com fatura final nunca podem ser movidas/redimensionadas
            // (paga só com pré-pagamento, ex.: 100% no booking, ainda pode).
            if (status === 'completo' || settlementLocked) {
                return false;
            }

            if ((ext.event_type || '') === 'tempo_pessoal' && !canCreateMarcacaoInPast) {
                if (agendaInstantIsPastInStore(draggedEvent && draggedEvent.start)) {
                    return false;
                }
                if (dropInfo && agendaInstantIsPastInStore(dropInfo.start)) {
                    return false;
                }
            }

            // Se o backend marcou como não editável por estado/origem, bloqueia qualquer drag.
            return isTimeEditable;
        },
        dayHeaderFormat: function(arg) {
            return agendaFormatDayHeaderLabel(arg);
        },
        dayHeaderContent: function(arg) {
            var label = agendaFormatDayHeaderLabel(arg);
            if (!label) {
                return { html: '' };
            }
            var viewType = (arg && arg.view && arg.view.type) || agendaCurrentViewType;
            var d = agendaParseDayHeaderDate(arg);
            var holidayName = '';
            if (
                d
                && (viewType === 'timeGridWeek' || viewType === 'timeGridThreeDay')
                && isNationalHolidayPtAtDate(d)
            ) {
                holidayName = nationalHolidayNameForYmd(agendaDateToYmdLocal(d));
            }
            var safeLabel = String(label).replace(/</g, '&lt;').replace(/>/g, '&gt;');
            if (!holidayName) {
                return { html: '<span class="agenda-day-header-label">' + safeLabel + '</span>' };
            }
            var safeHoliday = String(holidayName).replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            return {
                html: '<span class="agenda-day-header-stack" title="' + safeHoliday + '">'
                    + '<span class="agenda-day-header-label">' + safeLabel + '</span>'
                    + '<span class="agenda-day-header-holiday">' + safeHoliday + '</span>'
                    + '</span>',
            };
        },
        /* === 2) Clique numa célula: mostrar menu rápido; "Criar evento" abre o modal === */
        dateClick: function(info) {
            function toLocalDateTimeStr(d) {
                const y = d.getFullYear();
                const m = String(d.getMonth() + 1).padStart(2, '0');
                const day = String(d.getDate()).padStart(2, '0');
                const h = String(d.getHours()).padStart(2, '0');
                const min = String(d.getMinutes()).padStart(2, '0');
                return y + '-' + m + '-' + day + 'T' + h + ':' + min;
            }
            var startDate = info.date;
            var endDate;
            if (info.allDay) {
                endDate = new Date(startDate);
                endDate.setHours(endDate.getHours() + 1);
            } else {
                endDate = new Date(startDate.getTime() + 60 * 60 * 1000);
            }
            var resourceId = resolveSlotUserId(info) || null;
            var startStr = toLocalDateTimeStr(startDate);
            var endStr = toLocalDateTimeStr(endDate);

            var d = startDate;
            var headingLabel = DAYS_LONG[d.getDay()] + ', ' + d.getDate() + ' ' + MONTHS_LONG[d.getMonth()] + ' ' + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
            var timeLabel = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');

            clearAgendaCellHighlight();
            var target = info.jsEvent.target;
            var slotTd = null;
            var slotElFromTarget = target && target.closest ? target.closest('[data-slot-date]') : null;
            if (!slotElFromTarget) {
                // Clique em camadas intermédias (ex.: background de indisponível):
                // localizar o slot real por coordenadas para evitar highlights gigantes.
                var px = info.jsEvent.clientX;
                var py = info.jsEvent.clientY;
                if (px != null && py != null) {
                    var candidateSlots = calendarEl.querySelectorAll('[data-slot-date]');
                    for (var si = 0; si < candidateSlots.length; si++) {
                        var rs = candidateSlots[si].getBoundingClientRect();
                        if (px >= rs.left && px <= rs.right && py >= rs.top && py <= rs.bottom) {
                            slotElFromTarget = candidateSlots[si];
                            break;
                        }
                    }
                }
            }
            if (slotElFromTarget) {
                slotTd = slotElFromTarget.closest('td');
            }
            if (!slotTd && target && target.closest) {
                slotTd = target.closest('td');
            }
            if (slotTd && (slotTd.closest('.fc-timegrid-axis') || slotTd.classList.contains('fc-timegrid-slot-label'))) slotTd = null;
            if (slotTd && (resourceId || info.jsEvent.clientX != null)) {
                var wrapper = createCellHighlightForColumn(slotTd, resourceId, timeLabel, info.jsEvent.clientX);
                if (wrapper) _agendaHighlight.wrapper = wrapper;
            }
            if (!_agendaHighlight.wrapper && slotTd) {
                var dayCell = target.closest('.fc-daygrid-day');
                if (dayCell) {
                    dayCell.classList.add('agenda-cell-highlighted');
                    _agendaHighlight.wrapper = { remove: function() {}, _isDayGrid: true };
                    _agendaHighlight.wrapper._parent = dayCell;
                } else {
                    var slotRect = slotTd.getBoundingClientRect();
                    var wrapper = document.createElement('div');
                    wrapper.className = 'agenda-cell-highlight agenda-cell-highlight-active';
                    wrapper.style.position = 'fixed';
                    wrapper.style.top = slotRect.top + 'px';
                    wrapper.style.left = slotRect.left + 'px';
                    wrapper.style.width = slotRect.width + 'px';
                    wrapper.style.height = slotRect.height + 'px';
                    wrapper.style.zIndex = '4';
                    wrapper.style.pointerEvents = 'none';
                    var span = document.createElement('span');
                    span.className = 'agenda-cell-time-overlay';
                    span.textContent = timeLabel;
                    wrapper.appendChild(span);
                    if (calendarEl) calendarEl.appendChild(wrapper);
                    else document.body.appendChild(wrapper);
                    _agendaHighlight.wrapper = wrapper;
                    _agendaHighlight.wrapper._isFullRow = true;
                }
            }

            var options = [];
            var pastSlotMessage = '';
            if (agendaInstantIsPastInStore(startDate) && !canCreateMarcacaoInPast) {
                pastSlotMessage = 'Não é possível criar marcações no passado.';
            } else {
                if (canCreateMarcacao) {
                    options.push({
                        label: 'Nova marcação',
                        icon: 'bi bi-calendar-check',
                        iconColor: 'var(--accent-color, #0d6efd)',
                        action: function() {
                            openNovaMarcacaoModal(startStr, endStr, resourceId);
                        }
                    });
                }
                options.push({
                    label: 'Novo tempo pessoal',
                    icon: 'bi bi-person',
                    iconColor: 'var(--bs-secondary, #6c757d)',
                    action: function() {
                        openTempoPessoalModal(startStr, endStr, resourceId);
                    }
                });
            }
            clearAgendaHoverHighlight();
            var ev = info.jsEvent;
            var cx = ev.clientX;
            var cy = ev.clientY;
            if ((cx == null || cy == null) || (cx === 0 && cy === 0)) {
                var touch = (ev.changedTouches && ev.changedTouches[0]) || (ev.touches && ev.touches[0]);
                if (touch) {
                    cx = touch.clientX;
                    cy = touch.clientY;
                }
            }
            if (cx == null || cy == null || (cx === 0 && cy === 0)) {
                var rect = calendarEl.getBoundingClientRect();
                cx = rect.left + rect.width * 0.5;
                cy = rect.top + rect.height * 0.45;
            }
            showQuickMenu(cx, cy, headingLabel, options, pastSlotMessage);
        },
        resources: function(fetchInfo, successCallback, failureCallback) {
            fetch(resourcesUrl, { headers: { 'Accept': 'application/json' } })
            .then(r => r.json())
            .then(function(res) {
                allResources = res;
                let out = res;
                if (consultantFilterIds.length > 0) {
                    out = res.filter(function(r) { return consultantFilterIds.indexOf(r.id) !== -1; });
                }
                successCallback(out);
                
                if (viewSupportsConsultantFilter(agendaCurrentViewType)) {
                    setTimeout(function() {
                        initConsultantDropdown();
                        updateConsultantFilterButton();
                        agendaUpdateResourceMarcacaoCountBadges();
                    }, 50);
                }
            })
            .catch(failureCallback);
        },
        resourceLabelContent: function(arg) {
            if (isPrestadorStaff) {
                return { html: '' };
            }
            const res = arg.resource;
            const title = agendaTechnicianFirstName(res.title || '').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            const ext = res.extendedProps || {};
            const avatarUrl = ext.avatarUrl || '';
            const counts = agendaMarcacaoCountMapForView();

            return { html: agendaBuildResourceLabelHtml(title, avatarUrl, counts[String(res.id)] || 0, ext.agentUrl || '') };
        },
        events: function(info, successCallback, failureCallback) {
            const params = new URLSearchParams({
                start: info.startStr,
                end: info.endStr
            });
            var vtEvents = agendaCurrentViewType;
            if (vtEvents === 'resourceTimeGridDay') {
                params.set('for_resources', '1');
            } else if ((vtEvents === 'timeGridWeek' || vtEvents === 'timeGridThreeDay') && consultantFilterIds.length > 0) {
                params.set('filter_user_ids', consultantFilterIds.join(','));
            }
            fetch(eventsUrl + '?' + params.toString(), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(r => r.json())
            .then(function(events) {
                if (Array.isArray(events)) {
                    const seen = new Set();
                    events = events.filter(function(ev) {
                        var id = String(ev.id || '');
                        if (!id) return true;
                        if (seen.has(id)) return false;
                        seen.add(id);
                        return true;
                    });
                }
                var memberBgEvents = generateMemberUnavailableBackgroundEvents(info, vtEvents);
                var storeBgEvents = generateStoreUnavailableBackgroundEvents(info, vtEvents);
                if (memberBgEvents.length || storeBgEvents.length) {
                    events = (Array.isArray(events) ? events : [])
                        .concat(memberBgEvents)
                        .concat(storeBgEvents);
                }
                successCallback(events);
                scheduleStackedEventClassRefresh();
            })
            .catch(failureCallback);
        },
        eventsSet: function() {
            scheduleStackedEventClassRefresh();
        },
        eventAdd: function() {
            scheduleStackedEventClassRefresh();
        },
        eventChange: function() {
            scheduleStackedEventClassRefresh();
        },
        eventRemove: function() {
            scheduleStackedEventClassRefresh();
        },
        eventDidMount: function(info) {
            if (info.event.display === 'background') return;
            if (agendaIsBookingHoldEvent(info.event)) {
                var hpm = info.event.extendedProps || {};
                info.el.setAttribute('title', 'Reserva online · ' + agendaHoldClientLabel(hpm) + '\n' + (hpm.in_payment
                    ? 'Está a pagar este horário no booking online. Não é possível marcar por cima.'
                    : 'Está a reservar este horário no booking online (até às ' + agendaHoldTimeLabel(hpm.expires_at) + ').'));
                return;
            }
            info.el.dataset.eventId = info.event.id;
            info.el.style.setProperty('color', '#000', 'important');
            //info.el.style.setProperty('box-shadow', 'none', 'important');
            var bgColor = info.event.backgroundColor;
            if (info.event.extendedProps?.event_type === 'tempo_pessoal') bgColor = bgColor || '#dee2e6';
            if (bgColor) {
                info.el.style.setProperty('background-color', bgColor, 'important');
            }
            var sameDayCount = parseInt((info.event.extendedProps && info.event.extendedProps.same_day_payable_count) || 0, 10) || 0;
            if (sameDayCount > 1) {
                info.el.classList.add('agenda-event-has-same-day-payable');
                info.el.setAttribute('data-same-day-count', String(sameDayCount - 1));
            } else {
                info.el.classList.remove('agenda-event-has-same-day-payable');
                info.el.removeAttribute('data-same-day-count');
            }
            var hoverDelay = 200;
            info.el.addEventListener('mouseenter', function() {
                if ($id('agendaQuickMenu').classList.contains('is-open')) return;
                if (agendaEventQuickviewHideTimeout) {
                    clearTimeout(agendaEventQuickviewHideTimeout);
                    agendaEventQuickviewHideTimeout = null;
                }
                if (agendaEventQuickviewShowTimeout) clearTimeout(agendaEventQuickviewShowTimeout);
                agendaEventQuickviewShowTimeout = setTimeout(function() {
                    agendaEventQuickviewShowTimeout = null;
                    var ev = calendar.getEventById(info.event.id);
                    var showInfo = ev ? { event: ev, el: info.el } : info;
                    showEventQuickview(showInfo);
                }, hoverDelay);
            });
            info.el.addEventListener('mouseleave', function() {
                if (agendaEventQuickviewShowTimeout) {
                    clearTimeout(agendaEventQuickviewShowTimeout);
                    agendaEventQuickviewShowTimeout = null;
                }
                if (agendaEventQuickviewHideTimeout) clearTimeout(agendaEventQuickviewHideTimeout);
                agendaEventQuickviewHideTimeout = setTimeout(function() {
                    agendaEventQuickviewHideTimeout = null;
                    hideEventQuickview();
                }, 80);
            });
            scheduleStackedEventClassRefresh();
        },
        eventClick: function(info) {
            hideEventQuickview();
            info.jsEvent.preventDefault();
            if (agendaIsBookingHoldEvent(info.event)) {
                var hpc = info.event.extendedProps || {};
                if (hpc.client_url) {
                    agendaShowBookingHoldInfo(hpc);
                    return;
                }
                showToast(agendaHoldClientLabel(hpc) + (hpc.in_payment
                    ? ' está a pagar este horário no booking online. Aguarde uns minutos.'
                    : ' está a reservar este horário no booking online (até às ' + agendaHoldTimeLabel(hpc.expires_at) + ').'), 'info');
                return;
            }
            const id = info.event.id;
            if (eventDetailIsStillHydrating()) {
                eventDetailCancelPendingEventLoads();
            }
            eventDetailModalLoading = true;
            fetch((C.urlEvents || '') + '/' + id, {
                headers: { 'Accept': 'application/json' }
            })
            .then(r => r.json())
            .then(function(data) {
                if (data.event_type === 'tempo_pessoal') {
                    populateTempoPessoalModal(data);
                    bootstrap.Modal.getOrCreateInstance($id('tempoPessoalModal')).show();
                    eventDetailModalLoading = false;
                } else {
                    populateEventDetailEditModal(data);
                    bootstrap.Offcanvas.getOrCreateInstance($id('eventDetailEditModal')).show();
                }
            })
            .catch(function(error) {
                console.error('Erro ao carregar detalhes do evento:', error);
                showToast('Erro ao carregar detalhes do evento.', 'error');
                eventDetailAbortOcHydrate();
            });
        },
        eventDrop: function(info) {
            if (info.event.extendedProps.settlement_locked) { info.revert(); return; }
            if ((info.event.extendedProps.status || '') === 'completo') { info.revert(); return; }
            if ((info.event.extendedProps.event_type || '') === 'tempo_pessoal' && !canCreateMarcacaoInPast) {
                if (agendaInstantIsPastInStore(info.oldEvent && info.oldEvent.start) || agendaInstantIsPastInStore(info.event.start)) {
                    info.revert();
                    return;
                }
            }
            const timeEditable = info.event.extendedProps.is_time_editable !== false;
            const reassignOnly = info.newResource && isResourceTimeGridDayView(calendar.view.type);
            if (!timeEditable && !reassignOnly) {
                info.revert();
                return;
            }
            const id = info.event.id;
            const start = info.event.start.toISOString();
            const end = info.event.end ? info.event.end.toISOString() : start;
            const payload = { start_at: start, end_at: end };
            if (info.newResource && isResourceTimeGridDayView(calendar.view.type)) {
                payload.user_id = info.newResource.id || null;
            }
            const ext = info.event.extendedProps || {};
            if (ext.event_type === 'marcacao' && ext.client_id) {
                agendaDragPending = {
                    eventId: id,
                    payload: payload,
                    info: info,
                    kind: 'drop',
                    needsCalendarRevert: true,
                    extendedProps: ext
                };
                openAgendaDragConfirmModal(ext);
                return;
            }
            const url = (C.urlEvents || '') + '/' + id + '/update';
            fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf
                },
                body: JSON.stringify(payload)
            })
            .then(function(r) {
                if (!r.ok) throw new Error(agendaApiErrorMessage(r, null, 'Não foi possível processar o pedido.'));
                return r.json();
            })
            .then(function(res) {
                if (!res.success) {
                    showToast(res.message || 'Erro ao atualizar.', 'error');
                    info.revert();
                    return;
                }
                if (res.event && payload.user_id !== undefined) {
                    info.event.setExtendedProp('user_id', payload.user_id);
                    if (res.event.extendedProps && res.event.extendedProps.user_name) info.event.setExtendedProp('user_name', res.event.extendedProps.user_name);
                    var newColor = res.event.backgroundColor;
                    if (newColor == null && info.newResource && allResources && allResources.length) {
                        var resObj = allResources.find(function(r) { return String(r.id) === String(info.newResource.id); });
                        newColor = resObj?.extendedProps?.color || null;
                    }
                    info.event.setProp('backgroundColor', newColor || null);
                    if (newColor) {
                        info.el.style.setProperty('background-color', newColor, 'important');
                        setTimeout(function() {
                            var el = $('[data-event-id="' + info.event.id + '"]');
                            if (el) el.style.setProperty('background-color', newColor, 'important');
                        }, 0);
                    } else {
                        info.el.style.removeProperty('background-color');
                        setTimeout(function() {
                            var el = $('[data-event-id="' + info.event.id + '"]');
                            if (el) el.style.removeProperty('background-color');
                        }, 0);
                    }
                }
                scheduleStackedEventClassRefresh();
            })
            .catch(function(err) {
                console.error('eventDrop error', err);
                info.revert();
                scheduleStackedEventClassRefresh();
            });
        },
        eventResize: function(info) {
            if (info.event.extendedProps.settlement_locked) { info.revert(); return; }
            if ((info.event.extendedProps.status || '') === 'completo') { info.revert(); return; }
            if ((info.event.extendedProps.event_type || '') === 'tempo_pessoal' && !canCreateMarcacaoInPast) {
                if (agendaInstantIsPastInStore(info.event.start)) {
                    info.revert();
                    return;
                }
            }
            if (info.event.extendedProps.is_time_editable === false) { info.revert(); return; }
            const id = info.event.id;
            const start = info.event.start.toISOString();
            const end = info.event.end ? info.event.end.toISOString() : start;
            const ext = info.event.extendedProps || {};
            if (ext.event_type === 'marcacao' && ext.client_id) {
                agendaDragPending = {
                    eventId: id,
                    payload: { start_at: start, end_at: end },
                    info: info,
                    kind: 'resize',
                    needsCalendarRevert: true,
                    extendedProps: ext
                };
                openAgendaDragConfirmModal(ext);
                return;
            }
            const url = (C.urlEvents || '') + '/' + id + '/update';
            fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf
                },
                body: JSON.stringify({ start_at: start, end_at: end })
            })
            .then(function(r) {
                if (!r.ok) throw new Error(agendaApiErrorMessage(r, null, 'Não foi possível processar o pedido.'));
                return r.json();
            })
            .then(function(res) {
                if (!res.success) {
                    showToast(res.message || 'Erro ao atualizar.', 'error');
                    info.revert();
                    scheduleStackedEventClassRefresh();
                }
                scheduleStackedEventClassRefresh();
            })
            .catch(function(err) {
                console.error('eventResize error', err);
                info.revert();
                scheduleStackedEventClassRefresh();
            });
        },
        datesSet: function(info) {
            agendaCurrentViewType = info.view.type;
            if ((info.view.type.includes('timeGrid') || info.view.type.includes('resourceTimeGrid')) &&
                calendar.view.activeStart <= new Date() && calendar.view.activeEnd >= new Date()) {
                setTimeout(function() {
                    const now = new Date();
                    const currentTime = now.getHours() + ':' + String(now.getMinutes()).padStart(2, '0') + ':00';
                    calendar.scrollToTime(currentTime);
                }, 50);
            }
            requestAnimationFrame(function() {
                var viewType = calendar.view.type;
                const viewSelectorBtn = calendarEl.querySelector('.fc-viewSelector-button');
                const consultantBtn = calendarEl.querySelector('.fc-consultantFilter-button');
                const currentDateBtn = calendarEl.querySelector('.fc-currentDate-button');
                const prevBtn = calendarEl.querySelector('.fc-prev-button');
                const nextBtn = calendarEl.querySelector('.fc-next-button');
                ensureAgendaToolbarDropdowns();
                var startDate = viewType === 'dayGridMonth' ? calendar.view.currentStart : info.start;
                if (currentDateBtn) {
                    currentDateBtn.textContent = formatCurrentDateButton(viewType, startDate, info.end);
                    currentDateBtn.style.pointerEvents = 'auto';
                    currentDateBtn.style.cursor = 'pointer';
                    currentDateBtn.style.fontWeight = '500';
                    currentDateBtn.style.color = '#212529';
                    currentDateBtn.style.opacity = '1';
                    currentDateBtn.setAttribute('title', 'Escolher data');
                    currentDateBtn.setAttribute('aria-label', 'Escolher data');
                }
                if (viewSelectorBtn && viewSelectorBtn.dataset.initialized === '1') {
                    var viewLabels = {
                        timeGridWeek: 'Semana',
                        timeGridThreeDay: '3 dias',
                        resourceTimeGridDay: 'Dia'
                    };
                    viewSelectorBtn.textContent = viewLabels[viewType] || 'Dia';
                }
                if (consultantBtn && consultantBtn.dataset.initialized === '1' && viewSupportsConsultantFilter(viewType)) {
                    var res = selectedConsultantId && allResources.length ? allResources.find(function(r) { return r.id === selectedConsultantId; }) : null;
                    consultantBtn.textContent = res ? res.title : 'Toda a equipa';
                }
                updateAgendaStoreFilterButton();
                if (prevBtn) prevBtn.innerHTML = '<span class="fc-icon fc-icon-chevron-left"></span>';
                if (nextBtn) nextBtn.innerHTML = '<span class="fc-icon fc-icon-chevron-right"></span>';
                applyToolbarStyles();
                ensureAgendaSlot24hToggle();
                applyHolidayClassesToTimeGridColumns();
                syncAgendaHolidayBanner();
                scheduleApplyMemberUnavailableClasses();
                ensureAgendaMobileToolbarDateNav();
                syncAgendaMobileControls();
            });
        },
        viewDidMount: function(info) {
            agendaCurrentViewType = info.view.type;
            const isConsultant = info.view.type === 'resourceTimeGridDay';
            const nextMode = isConsultant ? 'consultant' : 'normal';
            const modeChanged = currentViewMode !== nextMode;
            currentViewMode = nextMode;

            if (isConsultant) {
                calendar.refetchResources();
                calendar.refetchEvents();
            } else if (modeChanged) {
                /* Dia (recursos) → semana/mês: refetch sem for_resources evita eventos “fantasma” / duplicados visuais */
                calendar.refetchEvents();
            }

            // Fazer scroll para a hora atual se for uma vista de tempo
            if (info.view.type.includes('timeGrid') || info.view.type.includes('resourceTimeGrid')) {
                setTimeout(function() {
                    const now = new Date();
                    const currentTime = now.getHours() + ':' + String(now.getMinutes()).padStart(2, '0') + ':00';
                    calendar.scrollToTime(currentTime);
                }, 100);
            }
            
            requestAnimationFrame(function() {
                applyToolbarStyles();
                ensureAgendaSlot24hToggle();
                applyHolidayClassesToTimeGridColumns();
                syncAgendaHolidayBanner();
                syncAgendaMobileControls();
            });
            setTimeout(function() {
                ensureAgendaToolbarDropdowns();
                updateViewSelectorButton(info.view.type);
                updateViewDropdownActive(info.view.type);
                applyToolbarStyles();
                ensureAgendaSlot24hToggle();
                applyHolidayClassesToTimeGridColumns();
                syncAgendaHolidayBanner();
            }, 0);
            
            const showConsultantFilter = viewSupportsConsultantFilter(info.view.type);
            const consultantBtn = calendarEl.querySelector('.fc-consultantFilter-button');
            if (consultantBtn) {
                consultantBtn.style.display = showConsultantFilter ? 'inline-block' : 'none';
                var parent = consultantBtn.parentElement;
                if (parent && parent.classList.contains('dropdown')) {
                    parent.style.display = showConsultantFilter ? 'inline-block' : 'none';
                }
            }
            if (showConsultantFilter) {
                setTimeout(function() {
                    ensureAgendaToolbarDropdowns();
                    updateConsultantFilterButton();
                    updateAgendaStoreFilterButton();
                    applyToolbarStyles();
                    ensureAgendaSlot24hToggle();
                    applyHolidayClassesToTimeGridColumns();
                    syncAgendaHolidayBanner();
                }, isConsultant ? 150 : 0);
            } else {
                updateAgendaStoreFilterButton();
            }
        }
    });
    calendar.render();
    syncAgendaHolidayBanner();
    if (C.holdsUrl) {
        calendar.addEventSource({ id: 'agenda-booking-holds', events: fetchAgendaBookingHolds });
        if (document.visibilityState === 'visible') agendaHoldsPollStart();
        document.addEventListener('visibilitychange', function() {
            if (document.visibilityState === 'visible') {
                refreshAgendaBookingHolds();
                agendaHoldsPollStart();
            } else {
                agendaHoldsPollStop();
            }
        });
    }

    function ensureAgendaMobileToolbarDateNav() {
        var chunk = calendarEl.querySelector('.fc-header-toolbar .fc-toolbar-chunk:first-child');
        if (!chunk) {
            return;
        }
        var isMobile = isAgendaMobileViewport();
        chunk.classList.toggle('agenda-toolbar-date-nav', isMobile);
        if (!isMobile) {
            return;
        }

        var prevBtn = chunk.querySelector('.fc-prev-button');
        var nextBtn = chunk.querySelector('.fc-next-button');
        if (!prevBtn || !nextBtn) {
            return;
        }

        prevBtn.innerHTML = '<span class="fc-icon fc-icon-chevron-left"></span>';
        nextBtn.innerHTML = '<span class="fc-icon fc-icon-chevron-right"></span>';
        prevBtn.setAttribute('aria-label', 'Dia anterior');
        prevBtn.setAttribute('title', 'Dia anterior');
        nextBtn.setAttribute('aria-label', 'Dia seguinte');
        nextBtn.setAttribute('title', 'Dia seguinte');

        if (prevBtn.dataset.agendaMobileNavBound === '1') {
            return;
        }
        prevBtn.dataset.agendaMobileNavBound = '1';
        nextBtn.dataset.agendaMobileNavBound = '1';

        function shieldToolbarNavEvent(e) {
            e.stopPropagation();
        }
        ['pointerdown', 'touchstart', 'touchend'].forEach(function(evtName) {
            prevBtn.addEventListener(evtName, shieldToolbarNavEvent, true);
            nextBtn.addEventListener(evtName, shieldToolbarNavEvent, true);
        });

        function bindMobileNavBtn(btn, direction) {
            btn.addEventListener('click', function(e) {
                if (!isAgendaMobileViewport()) {
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                if (typeof window._agendaMobileNavigateDay === 'function') {
                    window._agendaMobileNavigateDay(direction);
                } else if (direction === 'next') {
                    calendar.next();
                } else {
                    calendar.prev();
                }
            }, true);
        }
        bindMobileNavBtn(prevBtn, 'prev');
        bindMobileNavBtn(nextBtn, 'next');
    }

    /** Navegação por swipe (mobile): slide no corpo + setas na toolbar ao lado do título. */
    (function setupAgendaSwipeNavigation() {
        var startX = 0;
        var startY = 0;
        var touchId = null;
        var lastNavAt = 0;
        var minDx = 56;
        var minRatio = 1.2;
        var cooldownMs = 700;
        var agendaSlideLocked = false;
        var SLIDE_MS = 250;
        var SLIDE_EASING = 'cubic-bezier(0.22, 1, 0.36, 1)';
        var SLIDE_BG = 'var(--bs-body-bg, #fff)';

        var swipeActive = false;
        var currentDragPx = 0;
        var lastVelX = 0;
        var lastMoveX = 0;
        var lastMoveT = 0;
        var gestureAxisLock = null; // 'x' | 'y' | null
        var agendaSwipePreviewLayer = null;
        var agendaSwipePreviewHost = null;
        var agendaSwipePreviewCalendar = null;
        var agendaSwipePreviewDirection = null;
        var agendaSwipePreviewLockedDirection = null;
        var agendaSwipePreviewParent = null;
        var agendaSwipePreviewParentPrevOverflow = '';

        function prefersReducedMotion() {
            try {
                return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            } catch (e) {
                return false;
            }
        }

        function getFcRootEl() {
            if (calendarEl.classList && calendarEl.classList.contains('fc')) {
                return calendarEl;
            }
            return calendarEl.querySelector(':scope > .fc') || calendarEl;
        }

        function getScrollerHarnessInCell(td) {
            if (!td) {
                return null;
            }
            var sc = td.querySelector('.fc-scroller');
            if (sc) {
                var h0 = sc.querySelector('.fc-scroller-harness');
                if (h0) {
                    return h0;
                }
            }
            return td.querySelector('.fc-scroller-harness');
        }

        /** Slide global: move o calendário completo (toolbar + cabeçalhos + eixo + grelha). */
        function getSlideTransformEls() {
            var fcRoot = getFcRootEl();
            return fcRoot ? [fcRoot] : [];
        }

        function clearSlideElStyles() {
            var els = getSlideTransformEls();
            for (var i = 0; i < els.length; i++) {
                els[i].style.transition = '';
                els[i].style.transform = '';
                els[i].style.willChange = '';
                els[i].style.background = '';
            }
        }

        function getSlideWidth() {
            // Usar a largura do próprio painel que está a ser transformado.
            // O preview deve ter exatamente o mesmo retângulo para não sobrepor.
            var els = getSlideTransformEls();
            if (els.length) {
                var rw = Math.round(els[0].getBoundingClientRect().width);
                if (rw > 0) return rw;
            }
            if (agendaSwipePreviewLayer) {
                var pw = Math.round(agendaSwipePreviewLayer.getBoundingClientRect().width);
                if (pw > 0) return pw;
            }
            var vh = calendarEl.querySelector('.fc-view-harness');
            if (vh) {
                var vw = Math.round(vh.getBoundingClientRect().width);
                if (vw > 0) return vw;
            }
            return calendarEl ? Math.round(calendarEl.getBoundingClientRect().width) : 0;
        }

        function getAdjacentDateForDirection(direction) {
            try {
                var view = calendar.view;
                if (!view || !view.activeStart || !view.activeEnd) {
                    return null;
                }
                var spanMs = view.activeEnd.getTime() - view.activeStart.getTime();
                return new Date(view.activeStart.getTime() + (direction === 'next' ? spanMs : -spanMs));
            } catch (e) {
                return null;
            }
        }

        function destroyAgendaSwipePreview() {
            agendaSwipePreviewDirection = null;
            agendaSwipePreviewLockedDirection = null;
            if (agendaSwipePreviewCalendar) {
                try {
                    agendaSwipePreviewCalendar.destroy();
                } catch (e) {}
                agendaSwipePreviewCalendar = null;
            }
            if (agendaSwipePreviewLayer && agendaSwipePreviewLayer.parentNode) {
                agendaSwipePreviewLayer.parentNode.removeChild(agendaSwipePreviewLayer);
            }
            if (agendaSwipePreviewParent) {
                agendaSwipePreviewParent.style.overflow = agendaSwipePreviewParentPrevOverflow || '';
            }
            agendaSwipePreviewLayer = null;
            agendaSwipePreviewHost = null;
            agendaSwipePreviewParent = null;
            agendaSwipePreviewParentPrevOverflow = '';
            calendarEl.style.zIndex = '';
        }

        function syncAgendaSwipePreviewBounds() {
            if (!agendaSwipePreviewLayer || !calendarEl) return;
            var parent = agendaSwipePreviewLayer.parentElement;
            if (!parent) return;
            var pr = parent.getBoundingClientRect();
            var els = getSlideTransformEls();
            var rr = els.length ? els[0].getBoundingClientRect() : calendarEl.getBoundingClientRect();
            agendaSwipePreviewLayer.style.top = Math.round(rr.top - pr.top) + 'px';
            agendaSwipePreviewLayer.style.left = Math.round(rr.left - pr.left) + 'px';
            agendaSwipePreviewLayer.style.width = Math.round(rr.width) + 'px';
            agendaSwipePreviewLayer.style.height = Math.round(rr.height) + 'px';
        }

        function updateAgendaSwipePreviewTransform(dx, w, direction) {
            if (!agendaSwipePreviewLayer) return;
            var parent = agendaSwipePreviewLayer.parentElement;
            var slideEls = getSlideTransformEls();
            if (!parent || !slideEls.length) {
                return;
            }
            // Sincroniza com a geometria real do painel atual para ficarem sempre colados.
            var pr = parent.getBoundingClientRect();
            var cr = slideEls[0].getBoundingClientRect();
            var previewRect = agendaSwipePreviewLayer.getBoundingClientRect();
            var x;
            if (direction === 'next') {
                x = (cr.left - pr.left) + cr.width;
            } else {
                x = (cr.left - pr.left) - previewRect.width;
            }
            agendaSwipePreviewLayer.style.willChange = 'left, transform';
            agendaSwipePreviewLayer.style.transition = 'none';
            agendaSwipePreviewLayer.style.left = Math.round(x) + 'px';
            agendaSwipePreviewLayer.style.transform = 'translateX(0px)';
        }

        function buildAgendaSwipePreviewOptions(adjDate) {
            var get = function(k, fallback) {
                try {
                    var v = calendar.getOption(k);
                    return v !== undefined && v !== null ? v : fallback;
                } catch (e) {
                    return fallback;
                }
            };
            return {
                initialView: calendar.view.type,
                initialDate: adjDate,
                locale: get('locale', 'pt'),
                headerToolbar: get('headerToolbar', false),
                customButtons: get('customButtons'),
                buttonText: get('buttonText'),
                views: get('views'),
                slotMinTime: get('slotMinTime'),
                slotMaxTime: get('slotMaxTime'),
                slotDuration: get('slotDuration'),
                slotLabelInterval: get('slotLabelInterval'),
                slotLabelContent: get('slotLabelContent'),
                allDaySlot: get('allDaySlot'),
                nowIndicator: false,
                scrollTime: get('scrollTime'),
                scrollTimeReset: false,
                displayEventTime: get('displayEventTime'),
                dayHeaderFormat: get('dayHeaderFormat'),
                dayHeaderContent: get('dayHeaderContent'),
                dayHeaderClassNames: get('dayHeaderClassNames'),
                dayCellClassNames: get('dayCellClassNames'),
                slotLaneClassNames: get('slotLaneClassNames'),
                slotLaneDidMount: get('slotLaneDidMount'),
                dayMaxEvents: get('dayMaxEvents'),
                dayMaxEventRows: get('dayMaxEventRows'),
                resources: get('resources'),
                events: get('events'),
                eventContent: get('eventContent'),
                resourceLabelContent: get('resourceLabelContent'),
                editable: false,
                selectable: false,
                eventStartEditable: false,
                eventDurationEditable: false,
                eventResourceEditable: false
                ,
                datesSet: function(info) {
                    try {
                        var btn = agendaSwipePreviewHost && agendaSwipePreviewHost.querySelector('.fc-currentDate-button');
                        if (!btn) return;
                        var vt = info && info.view && info.view.type ? info.view.type : calendar.view.type;
                        var startDate = vt === 'dayGridMonth' ? info.view.currentStart : info.start;
                        btn.textContent = formatCurrentDateButton(vt, startDate, info.end);
                    } catch (e) {}
                }
            };
        }

        function ensureAgendaSwipePreview(direction) {
            if (!isAgendaMobileViewport()) return;
            if (agendaSwipePreviewCalendar && agendaSwipePreviewDirection === direction) return;
            var adjDate = getAdjacentDateForDirection(direction);
            if (!adjDate || isNaN(adjDate.getTime())) return;

            destroyAgendaSwipePreview();
            agendaSwipePreviewDirection = direction;

            var parent = calendarEl.parentElement || calendarEl;
            agendaSwipePreviewParent = parent;
            agendaSwipePreviewParentPrevOverflow = parent.style.overflow || '';
            parent.style.overflow = 'hidden';
            if (window.getComputedStyle(parent).position === 'static') {
                parent.style.position = 'relative';
            }
            calendarEl.style.position = 'relative';
            calendarEl.style.zIndex = '2';

            agendaSwipePreviewLayer = document.createElement('div');
            agendaSwipePreviewLayer.className = 'agenda-swipe-preview-layer';
            agendaSwipePreviewLayer.setAttribute('aria-hidden', 'true');
            agendaSwipePreviewHost = document.createElement('div');
            agendaSwipePreviewHost.className = 'agenda-swipe-preview-host';
            agendaSwipePreviewLayer.appendChild(agendaSwipePreviewHost);
            parent.appendChild(agendaSwipePreviewLayer);
            syncAgendaSwipePreviewBounds();

            try {
                agendaSwipePreviewCalendar = new FullCalendar.Calendar(agendaSwipePreviewHost, buildAgendaSwipePreviewOptions(adjDate));
                agendaSwipePreviewCalendar.render();
            } catch (e) {
                destroyAgendaSwipePreview();
            }
        }

        function clampDragPx(dx, w) {
            if (!w) return dx;
            var max = w;
            var min = -w;
            if (dx > max) {
                return max + (dx - max) * 0.22;
            }
            if (dx < min) {
                return min + (dx - min) * 0.22;
            }
            return dx;
        }

        function agendaNavigateSlideCleanup() {
            destroyAgendaSwipePreview();
            clearSlideElStyles();
            calendarEl.classList.remove('agenda-slide-running');
            calendarEl.style.overflow = '';
            agendaSlideLocked = false;
            lastNavAt = Date.now();
        }

        function agendaSwipeDragReset() {
            swipeActive = false;
            currentDragPx = 0;
            lastVelX = 0;
            destroyAgendaSwipePreview();
            calendarEl.classList.remove('agenda-swipe-dragging');
            clearSlideElStyles();
            calendarEl.style.overflow = '';
        }

        function agendaSwipeSnapBack(fromPx) {
            var slideEls = getSlideTransformEls();
            if (!slideEls.length) {
                agendaSwipeDragReset();
                return;
            }
            calendarEl.classList.remove('agenda-swipe-dragging');
            var w = getSlideWidth();
            if (agendaSwipePreviewLayer && w) {
                var off = agendaSwipePreviewDirection === 'next' ? w : -w;
                agendaSwipePreviewLayer.style.willChange = 'transform';
                agendaSwipePreviewLayer.style.transition = 'transform 220ms ' + SLIDE_EASING;
                agendaSwipePreviewLayer.style.transform = 'translateX(' + off + 'px)';
            }
            var si;
            for (si = 0; si < slideEls.length; si++) {
                slideEls[si].style.willChange = 'transform';
                slideEls[si].style.transition = 'transform 220ms ' + SLIDE_EASING;
                slideEls[si].style.transform = 'translateX(0px)';
                slideEls[si].style.background = SLIDE_BG;
            }
            setTimeout(function() {
                agendaSwipeDragReset();
            }, 250);
        }

        /**
         * Completa o slide a partir da posição atual do arraste (px), depois troca o dia e anima a entrada.
         */
        function agendaNavigateWithSlideFromDrag(direction, startPxPx) {
            var isNext = direction === 'next';
            if (!isAgendaMobileViewport() || prefersReducedMotion()) {
                agendaSwipeDragReset();
                if (isNext) {
                    calendar.next();
                } else {
                    calendar.prev();
                }
                lastNavAt = Date.now();
                return;
            }
            if (agendaSlideLocked) {
                return;
            }
            var slideEls = getSlideTransformEls();
            var w = getSlideWidth();
            if (!slideEls.length || !w) {
                agendaSwipeDragReset();
                if (isNext) {
                    calendar.next();
                } else {
                    calendar.prev();
                }
                lastNavAt = Date.now();
                return;
            }

            var targetPx = isNext ? -w : w;
            var remaining = Math.abs(targetPx - startPxPx);
            var exitMs = Math.min(280, Math.max(120, remaining * 0.78));
            ensureAgendaSwipePreview(direction);
            syncAgendaSwipePreviewBounds();
            updateAgendaSwipePreviewTransform(startPxPx, w, direction);
            var hasPreview = !!agendaSwipePreviewLayer;

            agendaSlideLocked = true;
            calendarEl.classList.remove('agenda-swipe-dragging');
            calendarEl.classList.add('agenda-slide-running');
            calendarEl.style.overflow = 'hidden';

            var ei;
            for (ei = 0; ei < slideEls.length; ei++) {
                slideEls[ei].style.willChange = 'transform';
                slideEls[ei].style.transition = 'transform ' + exitMs + 'ms ' + SLIDE_EASING;
                slideEls[ei].style.transform = 'translateX(' + targetPx + 'px)';
                slideEls[ei].style.background = SLIDE_BG;
            }
            if (hasPreview) {
                agendaSwipePreviewLayer.style.willChange = 'transform';
                agendaSwipePreviewLayer.style.transition = 'transform ' + exitMs + 'ms ' + SLIDE_EASING;
                agendaSwipePreviewLayer.style.transform = 'translateX(0px)';
            }

            setTimeout(function() {
                if (isNext) {
                    calendar.next();
                } else {
                    calendar.prev();
                }
                if (hasPreview) {
                    agendaNavigateSlideCleanup();
                    return;
                }

                slideEls = getSlideTransformEls();
                if (!slideEls.length) {
                    agendaNavigateSlideCleanup();
                    return;
                }
                var inFrom = isNext ? w : -w;
                var j;
                for (j = 0; j < slideEls.length; j++) {
                    slideEls[j].style.transition = 'none';
                    slideEls[j].style.transform = 'translateX(' + inFrom + 'px)';
                }
                if (slideEls[0]) {
                    slideEls[0].offsetHeight;
                }
                for (j = 0; j < slideEls.length; j++) {
                    slideEls[j].style.transition = 'transform ' + SLIDE_MS + 'ms ' + SLIDE_EASING;
                }
                requestAnimationFrame(function() {
                    requestAnimationFrame(function() {
                        var k;
                        for (k = 0; k < slideEls.length; k++) {
                            slideEls[k].style.transform = 'translateX(0px)';
                        }
                    });
                });

                setTimeout(function() {
                    agendaNavigateSlideCleanup();
                }, SLIDE_MS + 40);
            }, exitMs);
        }

        function agendaNavigateWithSlide(direction) {
            agendaNavigateWithSlideFromDrag(direction, 0);
        }

        function swipeTargetOk(el) {
            if (!el || !calendarEl.contains(el)) return false;
            if (el.closest('.fc-event')) return false;
            if (el.closest('a, button, input, select, textarea, label')) return false;
            if (el.closest('.modal')) return false;
            return true;
        }

        calendarEl.addEventListener('touchstart', function(e) {
            if (!isAgendaMobileViewport()) return;
            if (agendaSlideLocked) return;
            if (e.touches.length !== 1) return;
            var t = e.touches[0];
            if (!swipeTargetOk(t.target)) return;
            touchId = t.identifier;
            startX = t.clientX;
            startY = t.clientY;
            swipeActive = false;
            gestureAxisLock = null;
            destroyAgendaSwipePreview();
            currentDragPx = 0;
            lastVelX = 0;
            lastMoveX = t.clientX;
            lastMoveT = Date.now();
        }, { passive: true });

        calendarEl.addEventListener('touchmove', function(e) {
            if (!isAgendaMobileViewport()) return;
            if (agendaSlideLocked) return;
            if (touchId === null) return;
            if (prefersReducedMotion()) return;
            var t = null;
            for (var i = 0; i < e.touches.length; i++) {
                if (e.touches[i].identifier === touchId) {
                    t = e.touches[i];
                    break;
                }
            }
            if (!t) return;

            var dx = t.clientX - startX;
            var dy = t.clientY - startY;

            if (!swipeActive && !gestureAxisLock) {
                if (Math.abs(dx) > 12 && Math.abs(dx) > Math.abs(dy) * 1.05) {
                    gestureAxisLock = 'x';
                    swipeActive = true;
                    calendarEl.classList.add('agenda-swipe-dragging');
                    calendarEl.style.overflow = 'hidden';
                } else if (Math.abs(dy) > 12 && Math.abs(dy) > Math.abs(dx) * 1.05) {
                    gestureAxisLock = 'y';
                    return;
                } else {
                    return;
                }
            }
            if (gestureAxisLock === 'y') {
                return; // scroll vertical livre; swipe horizontal bloqueado neste toque
            }

            var w = getSlideWidth();
            currentDragPx = clampDragPx(dx, w);
            if (!agendaSwipePreviewLockedDirection && Math.abs(currentDragPx) > 6) {
                agendaSwipePreviewLockedDirection = currentDragPx < 0 ? 'next' : 'prev';
            }
            var slideElsMove = getSlideTransformEls();
            var sem;
            for (sem = 0; sem < slideElsMove.length; sem++) {
                slideElsMove[sem].style.willChange = 'transform';
                slideElsMove[sem].style.transition = 'none';
                slideElsMove[sem].style.transform = 'translateX(' + currentDragPx + 'px)';
                slideElsMove[sem].style.background = SLIDE_BG;
            }
            var dragDir = agendaSwipePreviewLockedDirection || (currentDragPx < 0 ? 'next' : 'prev');
            ensureAgendaSwipePreview(dragDir);
            syncAgendaSwipePreviewBounds();
            updateAgendaSwipePreviewTransform(currentDragPx, w, dragDir);
            var now = Date.now();
            lastVelX = (t.clientX - lastMoveX) / Math.max(1, now - lastMoveT);
            lastMoveX = t.clientX;
            lastMoveT = now;

            e.preventDefault();
        }, { passive: false });

        calendarEl.addEventListener('touchend', function(e) {
            if (!isAgendaMobileViewport()) return;
            if (agendaSlideLocked) return;
            if (touchId === null) return;
            var touch = null;
            for (var j = 0; j < e.changedTouches.length; j++) {
                if (e.changedTouches[j].identifier === touchId) {
                    touch = e.changedTouches[j];
                    break;
                }
            }
            touchId = null;
            var wasVerticalLock = gestureAxisLock === 'y';
            gestureAxisLock = null;

            if (swipeActive) {
                if (!touch || !swipeTargetOk(e.target)) {
                    agendaSwipeSnapBack(currentDragPx);
                    swipeActive = false;
                    return;
                }
                var w = getSlideWidth();
                var dx = touch.clientX - startX;
                var commitDist = w * 0.26;
                var velOk = Math.abs(lastVelX) > 0.42 && Math.abs(dx) > 22;
                var velMatches = velOk && (dx < 0 ? lastVelX < 0 : lastVelX > 0);
                var distOk = Math.abs(dx) >= commitDist;
                var shouldCommit = (distOk || velMatches) && Date.now() - lastNavAt >= cooldownMs;

                if (shouldCommit) {
                    if (dx < 0) {
                        agendaNavigateWithSlideFromDrag('next', currentDragPx);
                    } else {
                        agendaNavigateWithSlideFromDrag('prev', currentDragPx);
                    }
                } else {
                    agendaSwipeSnapBack(currentDragPx);
                }
                swipeActive = false;
                return;
            }
            if (wasVerticalLock) {
                return;
            }

            if (!touch || !swipeTargetOk(e.target)) return;

            var dxEnd = touch.clientX - startX;
            var dyEnd = touch.clientY - startY;
            if (Math.abs(dxEnd) < minDx) return;
            if (Math.abs(dxEnd) < Math.abs(dyEnd) * minRatio) return;
            if (Date.now() - lastNavAt < cooldownMs) return;

            if (dxEnd < 0) {
                agendaNavigateWithSlide('next');
            } else {
                agendaNavigateWithSlide('prev');
            }
        }, { passive: true });

        calendarEl.addEventListener('touchcancel', function() {
            if (touchId === null) return;
            touchId = null;
            gestureAxisLock = null;
            if (swipeActive) {
                agendaSwipeSnapBack(currentDragPx);
                swipeActive = false;
            }
        }, { passive: true });

        window._agendaMobileNavigateDay = agendaNavigateWithSlide;
    })();

    let agendaMobileControlsBound = false;
    function ensureAgendaMobileControls() {
        if (document.getElementById('agendaMobileControls')) return;
        var controls = document.createElement('div');
        controls.id = 'agendaMobileControls';
        controls.className = 'agenda-mobile-controls';
        controls.innerHTML =
            '<button type="button" class="agenda-mobile-fab agenda-mobile-fab-ghost agenda-mobile-fab-cog" id="agendaMobileViewBtn" aria-label="Opções" title="Opções">' +
                '<i class="ph ph-gear-six"></i>' +
            '</button>' +
            '<button type="button" class="agenda-mobile-fab agenda-mobile-fab-secondary agenda-mobile-fab-refresh" id="agendaMobileRefreshBtn" aria-label="Atualizar agenda" title="Atualizar">' +
                '<i class="ph ph-arrow-clockwise"></i>' +
            '</button>' +
            '<button type="button" class="agenda-mobile-fab agenda-mobile-fab-primary agenda-mobile-fab-add" id="agendaMobileAddBtn" aria-label="Adicionar" title="Adicionar">' +
                '<i class="ph ph-plus"></i>' +
            '</button>';
        document.body.appendChild(controls);
    }

    function ensureAgendaMobileModals() {
        if (!document.getElementById('agendaMobileViewModal')) {
            var viewModal = document.createElement('div');
            viewModal.className = 'modal fade';
            viewModal.id = 'agendaMobileViewModal';
            viewModal.tabIndex = -1;
            viewModal.setAttribute('aria-labelledby', 'agendaMobileViewModalLabel');
            viewModal.setAttribute('aria-hidden', 'true');
            viewModal.innerHTML =
                '<div class="modal-dialog modal-dialog-centered modal-sm agenda-mobile-sheet-dialog">' +
                    '<div class="modal-content agenda-mobile-sheet">' +
                        '<div class="modal-header pb-2">' +
                            '<h5 class="modal-title" id="agendaMobileViewModalLabel">Opções</h5>' +
                            '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>' +
                        '</div>' +
                        '<div class="modal-body pt-2">' +
                            '<div class="agenda-mobile-option-group">' +
                                '<label class="form-label small text-muted mb-2">Vista</label>' +
                                '<div class="list-group list-group-flush" id="agendaMobileViewList"></div>' +
                            '</div>' +
                            '<div class="agenda-mobile-option-group" id="agendaMobileStoreGroup" hidden>' +
                                '<label class="form-label small text-muted mb-2" for="agendaMobileStoreSelect">Loja</label>' +
                                '<select id="agendaMobileStoreSelect" class="form-select form-select-sm"></select>' +
                            '</div>' +
                            '<div class="agenda-mobile-option-group">' +
                                '<label class="form-label small text-muted mb-2">Equipa</label>' +
                                '<select id="agendaMobileConsultantSelect" class="form-select form-select-sm"></select>' +
                            '</div>' +
                            '<div class="agenda-mobile-option-group">' +
                                '<div class="form-check form-switch mb-0">' +
                                    '<input class="form-check-input" type="checkbox" id="agendaMobileSlot24hToggle">' +
                                    '<label class="form-check-label" for="agendaMobileSlot24hToggle">Mostrar 24 horas</label>' +
                                '</div>' +
                            '</div>' +
                        '</div>' +
                    '</div>' +
                '</div>';
            document.body.appendChild(viewModal);
        }

        // Modal já criado (ex.: cache antigo): garantir o seletor de loja no sheet do cog.
        if (!document.getElementById('agendaMobileStoreGroup')) {
            var viewBody = document.querySelector('#agendaMobileViewModal .modal-body');
            var consultantGroup = document.getElementById('agendaMobileConsultantSelect')?.closest('.agenda-mobile-option-group');
            if (viewBody) {
                var storeGroup = document.createElement('div');
                storeGroup.className = 'agenda-mobile-option-group';
                storeGroup.id = 'agendaMobileStoreGroup';
                storeGroup.hidden = true;
                storeGroup.innerHTML =
                    '<label class="form-label small text-muted mb-2" for="agendaMobileStoreSelect">Loja</label>' +
                    '<select id="agendaMobileStoreSelect" class="form-select form-select-sm"></select>';
                if (consultantGroup && consultantGroup.parentNode === viewBody) {
                    viewBody.insertBefore(storeGroup, consultantGroup);
                } else {
                    viewBody.insertBefore(storeGroup, viewBody.firstChild?.nextSibling || null);
                }
            }
        }

        if (!document.getElementById('agendaMobileAddModal')) {
            var addModal = document.createElement('div');
            addModal.className = 'modal fade';
            addModal.id = 'agendaMobileAddModal';
            addModal.tabIndex = -1;
            addModal.setAttribute('aria-labelledby', 'agendaMobileAddModalLabel');
            addModal.setAttribute('aria-hidden', 'true');
            addModal.innerHTML =
                '<div class="modal-dialog modal-dialog-centered modal-sm agenda-mobile-sheet-dialog">' +
                    '<div class="modal-content agenda-mobile-sheet">' +
                        '<div class="modal-header pb-2">' +
                            '<h5 class="modal-title" id="agendaMobileAddModalLabel">Adicionar</h5>' +
                            '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>' +
                        '</div>' +
                        '<div class="modal-body pt-2">' +
                            '<div class="d-grid gap-2">' +
                                '<button type="button" class="btn btn-outline-primary btn-sm" id="agendaMobileAddBookingBtn"><i class="bi bi-calendar-check me-1"></i>Nova marcação</button>' +
                                '<button type="button" class="btn btn-outline-secondary btn-sm" id="agendaMobileAddPersonalTimeBtn"><i class="bi bi-person me-1"></i>Novo tempo pessoal</button>' +
                            '</div>' +
                        '</div>' +
                    '</div>' +
                '</div>';
            document.body.appendChild(addModal);
        }
        if (!canCreateMarcacao) {
            document.getElementById('agendaMobileAddBookingBtn')?.classList.add('d-none');
        }
    }

    function updateAgendaMobileViewList() {
        var list = document.getElementById('agendaMobileViewList');
        if (!list) return;
        var views = [
            { type: 'resourceTimeGridDay', label: 'Dia' },
            { type: 'timeGridThreeDay', label: '3 dias' },
            { type: 'timeGridWeek', label: 'Semana' }
        ];
        list.innerHTML = '';
        views.forEach(function(view) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'list-group-item list-group-item-action d-flex align-items-center justify-content-between' + (calendar.view.type === view.type ? ' active' : '');
            btn.setAttribute('data-view-type', view.type);
            btn.innerHTML = '<span>' + view.label + '</span>' + (calendar.view.type === view.type ? '<i class="ph ph-check"></i>' : '');
            btn.addEventListener('click', function() {
                calendar.changeView(view.type);
                calendar.gotoDate(new Date());
                updateViewSelectorButton(view.type);
                updateViewDropdownActive(view.type);
                bootstrap.Modal.getOrCreateInstance(document.getElementById('agendaMobileViewModal')).hide();
                syncAgendaMobileControls();
            });
            list.appendChild(btn);
        });
    }

    function updateAgendaMobileStoreOptions() {
        var group = document.getElementById('agendaMobileStoreGroup');
        var select = document.getElementById('agendaMobileStoreSelect');
        if (!group || !select) return;

        var stores = C.selectableStores || [];
        var canChoose = !!C.canChooseStore && stores.length > 1;
        group.hidden = !canChoose;
        if (!canChoose) {
            select.innerHTML = '';
            return;
        }

        var currentId = String(C.currentStoreId || '');
        select.innerHTML = '';
        stores.forEach(function (s) {
            var opt = document.createElement('option');
            opt.value = String(s.id);
            opt.textContent = s.name;
            select.appendChild(opt);
        });
        select.value = currentId;
    }

    function updateAgendaMobileFilterOptions() {
        var select = document.getElementById('agendaMobileConsultantSelect');
        var toggle24h = document.getElementById('agendaMobileSlot24hToggle');
        if (!select || !toggle24h) return;

        updateAgendaMobileStoreOptions();

        var supportsFilter = viewSupportsConsultantFilter(calendar.view.type);
        select.innerHTML = '';
        var allOpt = document.createElement('option');
        allOpt.value = '';
        allOpt.textContent = 'Toda a equipa';
        select.appendChild(allOpt);
        (C.usersForConsultant || []).forEach(function(u) {
            var opt = document.createElement('option');
            opt.value = String(u.id);
            opt.textContent = u.name;
            select.appendChild(opt);
        });
        select.value = selectedConsultantId || '';
        select.disabled = !supportsFilter;
        toggle24h.checked = !!agendaSlot24hEnabled;
    }

    function bindAgendaMobileControls() {
        if (agendaMobileControlsBound) return;
        agendaMobileControlsBound = true;

        document.getElementById('agendaMobileRefreshBtn')?.addEventListener('click', function() {
            var btn = this;
            btn.classList.add('is-loading');
            refreshAgendaData();
            setTimeout(function() { btn.classList.remove('is-loading'); }, 500);
        });

        document.getElementById('agendaMobileViewBtn')?.addEventListener('click', function() {
            updateAgendaMobileViewList();
            if (allResources.length === 0 && resourcesUrl) {
                fetch(resourcesUrl, { headers: { 'Accept': 'application/json' } })
                    .then(function(r) { return r.json(); })
                    .then(function(res) { allResources = res || []; })
                    .catch(function() {});
            }
            updateAgendaMobileFilterOptions();
            bootstrap.Modal.getOrCreateInstance(document.getElementById('agendaMobileViewModal')).show();
        });

        document.getElementById('agendaMobileAddBtn')?.addEventListener('click', function() {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('agendaMobileAddModal')).show();
        });

        document.getElementById('agendaMobileStoreSelect')?.addEventListener('change', function() {
            var selectedId = String(this.value || '');
            var currentId = String(C.currentStoreId || '');
            if (!selectedId || selectedId === currentId) return;
            var url = new URL(window.location.href);
            url.searchParams.set('loja', selectedId);
            window.location.href = url.toString();
        });

        document.getElementById('agendaMobileConsultantSelect')?.addEventListener('change', function() {
            var selectedId = this.value || '';
            var label = 'Toda a equipa';
            if (selectedId) {
                var selectedUser = (C.usersForConsultant || []).find(function(u) { return String(u.id) === String(selectedId); });
                label = selectedUser ? selectedUser.name : label;
            }
            setConsultantFilterSelection(selectedId, label);
        });

        document.getElementById('agendaMobileSlot24hToggle')?.addEventListener('change', function() {
            agendaSlot24hEnabled = this.checked;
            var r = getAgendaSlotRange(agendaSlot24hEnabled);
            calendar.setOption('slotMinTime', r.min);
            calendar.setOption('slotMaxTime', r.max);
            try {
                localStorage.setItem(AGENDA_SLOT_STORAGE_KEY, agendaSlot24hEnabled ? '1' : '0');
            } catch (e) {}
            if (calendar.view.type.indexOf('timeGrid') !== -1 || calendar.view.type.indexOf('resourceTimeGrid') !== -1) {
                setTimeout(function() {
                    var now = new Date();
                    var currentTime = now.getHours() + ':' + String(now.getMinutes()).padStart(2, '0') + ':00';
                    calendar.scrollToTime(currentTime);
                }, 50);
            }
        });

        document.getElementById('agendaMobileAddBookingBtn')?.addEventListener('click', function() {
            openNovaMarcacaoFromToolbar();
            bootstrap.Modal.getOrCreateInstance(document.getElementById('agendaMobileAddModal')).hide();
        });

        document.getElementById('agendaMobileAddPersonalTimeBtn')?.addEventListener('click', function() {
            var slot = getClosestSlotToNow();
            var resourceId = (viewSupportsConsultantFilter(calendar.view.type) && selectedConsultantId) ? selectedConsultantId : null;
            openTempoPessoalModal(slot.startStr, slot.endStr, resourceId);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('agendaMobileAddModal')).hide();
        });
    }

    function syncAgendaMobileControls() {
        var controls = document.getElementById('agendaMobileControls');
        if (!controls) return;
        var isMobile = isAgendaMobileViewport();
        controls.classList.toggle('is-visible', isMobile);
        ensureAgendaMobileToolbarDateNav();
        if (!isMobile) return;
        updateAgendaMobileViewList();
        updateAgendaMobileFilterOptions();
    }

    ensureAgendaMobileControls();
    ensureAgendaMobileModals();
    bindAgendaMobileControls();
    syncAgendaMobileControls();
    window.addEventListener('resize', syncAgendaMobileControls);

    // Clique no ícone de estado: abre só o dropdown de estados (não o modal). Captura em fase capture para correr antes do eventClick do FullCalendar.
    // Marcações faturadas (has_invoice): não abrir menu.
    calendarEl.addEventListener('click', function(e) {
        var btn = e.target.closest('.agenda-event-status-icon-btn');
        if (!btn) return;
        var evEl = btn.closest('.fc-event');
        if (!evEl || !evEl.dataset.eventId) return;
        var ev = calendar.getEventById(evEl.dataset.eventId);
        if (!ev) return;
        if (ev.extendedProps && ev.extendedProps.settlement_locked) return;
        if (isPrestadorStaff) {
            var quickStatus = String((ev.extendedProps && ev.extendedProps.status) || 'agendado').toLowerCase();
            if (prestadorEditableStatuses.indexOf(quickStatus) === -1) return;
        }
        e.preventDefault();
        e.stopPropagation();
        e.stopImmediatePropagation();
        showEventStatusQuickMenu(ev, e.clientX, e.clientY);
    }, true);

    /* TEST: overlay fora da tabela para evitar que as horas “mexam” na vertical; reverter este bloco se não correr bem */
    (function setupSlotHoverHighlight() {
        var calendarEl = $id('calendar');

        function updateHoverOverlay(e) {
            var target = e.target;
            if (!calendarEl.contains(target)) return;
            if ($id('agendaQuickMenu').classList.contains('is-open')) return;
            /* Só mostrar overlay dentro da grelha de tempo; nunca na toolbar/cabeçalhos. */
            if (target.closest && (target.closest('.fc-header-toolbar') || target.closest('.fc-toolbar') || target.closest('.fc-col-header'))) {
                clearAgendaHoverHighlight();
                return;
            }
            var inTimeGrid = target.closest && (
                target.closest('.fc-timegrid-body') ||
                target.closest('.fc-timegrid-slots') ||
                target.closest('.fc-timegrid-cols') ||
                target.closest('.fc-timegrid-col')
            );
            if (!inTimeGrid) {
                clearAgendaHoverHighlight();
                return;
            }
            /* Por cima de um evento: não mostrar overlay de célula (evita “mancha” sobre a marcação; z-index do FC é pouco fiável) */
            if (target.closest && (target.closest('.fc-event') || target.closest('.fc-timegrid-more-link'))) {
                clearAgendaHoverHighlight();
                return;
            }
            var topAt = document.elementFromPoint(e.clientX, e.clientY);
            if (topAt && calendarEl.contains(topAt) && topAt.closest) {
                if (topAt.closest('.fc-event') || topAt.closest('.fc-timegrid-more-link') || topAt.closest('.fc-event-mirror')) {
                    clearAgendaHoverHighlight();
                    return;
                }
            }
            var slotEl = target.closest('[data-slot-date]');
            if (!slotEl) {
                // Fallback: quando o alvo é uma camada intermédia (ex.: bg-event),
                // resolve o slot pela posição do rato, igualando comportamento ao da loja.
                var probeX = e.clientX;
                var probeY = e.clientY;
                var allSlots = calendarEl.querySelectorAll('[data-slot-date]');
                for (var si = 0; si < allSlots.length; si++) {
                    var rr = allSlots[si].getBoundingClientRect();
                    if (probeX >= rr.left && probeX <= rr.right && probeY >= rr.top && probeY <= rr.bottom) {
                        slotEl = allSlots[si];
                        break;
                    }
                }
            }
            if (!slotEl) {
                clearAgendaHoverHighlight();
                return;
            }
            var slotTd = slotEl.closest('td');
            if (!slotTd) {
                clearAgendaHoverHighlight();
                return;
            }
            var dateStr = slotEl.getAttribute('data-slot-date');
            if (!dateStr) { clearAgendaHoverHighlight(); return; }
            var d = new Date(dateStr);
            var timeLabel = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
            var clientX = e.clientX;
            var colEl = null;
            var cols = $$('.fc-timegrid-col');
            for (var i = 0; i < cols.length; i++) {
                var r = cols[i].getBoundingClientRect();
                if (clientX >= r.left && clientX <= r.right) { colEl = cols[i]; break; }
            }
            if (!colEl) { clearAgendaHoverHighlight(); return; }

            var slotRect = slotTd.getBoundingClientRect();
            var colRect = colEl.getBoundingClientRect();
            if (colRect.width <= 0 || slotRect.height <= 0) return;

            /* Overlay em position:fixed; z-index baixo para ficar abaixo dos eventos (.fc-timegrid-event-harness) */
            if (!_agendaHoverHighlight) {
                var wrapper = document.createElement('div');
                wrapper.className = 'agenda-cell-highlight-hover';
                wrapper.setAttribute('role', 'presentation');
                wrapper.style.position = 'fixed';
                wrapper.style.zIndex = '4';
                wrapper.style.pointerEvents = 'none';
                var timeSpan = document.createElement('span');
                timeSpan.className = 'agenda-cell-time-overlay';
                wrapper.appendChild(timeSpan);
                _agendaHoverHighlight = wrapper;
            }
            _agendaHoverHighlight.style.top = slotRect.top + 'px';
            _agendaHoverHighlight.style.left = colRect.left + 'px';
            _agendaHoverHighlight.style.width = 'calc(' + colRect.width + 'px - 6px)';
            _agendaHoverHighlight.style.height = 'calc(' + slotRect.height + 'px - 4px)';
            _agendaHoverHighlight.style.margin = '2px 2px 0 3px';
            _agendaHoverHighlight.querySelector('.agenda-cell-time-overlay').textContent = timeLabel;
            if (!_agendaHoverHighlight.parentNode) {
                if (calendarEl) calendarEl.appendChild(_agendaHoverHighlight);
                else document.body.appendChild(_agendaHoverHighlight);
            }
        }
        function clearOnLeave(e) {
            if (!calendarEl.contains(e.relatedTarget)) clearAgendaHoverHighlight();
        }
        calendarEl.addEventListener('mousemove', updateHoverOverlay, { passive: true });
        calendarEl.addEventListener('mouseleave', clearOnLeave);
        /* Ao fazer scroll na grelha, remover o overlay para evitar desalinhamento; volta no próximo mousemove */
        calendarEl.addEventListener('scroll', function() {
            if (_agendaHoverHighlight) clearAgendaHoverHighlight();
        }, true);
    })();

    // Scroll inicial: ?event=ID (abre marcação), ?date=YYYY-MM-DD (só navega), ?novaMarcacao=1
    (function initScrollAndOpenEvent() {
        const params = new URLSearchParams(window.location.search);
        const eventId = params.get('event');
        const dateParam = params.get('date');
        const scrollTimeParam = params.get('time');
        const novaMarcacao = params.get('novaMarcacao');
        const clientId = params.get('client_id');
        const userId = params.get('user_id');
        function scrollAgendaToTime(timeStr) {
            if (!calendar.view.type.includes('timeGrid') && !calendar.view.type.includes('resourceTimeGrid')) {
                return;
            }
            var t = String(timeStr || '').trim();
            if (!/^\d{1,2}:\d{2}$/.test(t)) {
                return;
            }
            var parts = t.split(':');
            var h = String(parseInt(parts[0], 10)).padStart(2, '0');
            var m = String(parseInt(parts[1], 10)).padStart(2, '0');
            calendar.scrollToTime(h + ':' + m + ':00');
        }
        function clearAgendaDeepLinkParams() {
            if (history.replaceState) {
                history.replaceState({}, document.title, window.location.pathname);
            }
        }
        if (eventId) {
            eventDetailModalLoading = true;
            fetch((C.urlEvents || '') + '/' + eventId, { headers: { 'Accept': 'application/json' } })
                .then(function(r) {
                    if (!r.ok) throw new Error('Evento não encontrado');
                    return r.json();
                })
                .then(function(data) {
                    if (data.start_at) {
                        calendar.gotoDate(new Date(data.start_at));
                        if (calendar.view.type.includes('timeGrid') || calendar.view.type.includes('resourceTimeGrid')) {
                            var d = new Date(data.start_at);
                            calendar.scrollToTime(String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0') + ':00');
                        }
                    }
                    if (data.event_type === 'tempo_pessoal') {
                        populateTempoPessoalModal(data);
                        bootstrap.Modal.getOrCreateInstance($id('tempoPessoalModal')).show();
                    } else {
                        populateEventDetailEditModal(data);
                        bootstrap.Offcanvas.getOrCreateInstance($id('eventDetailEditModal')).show();
                    }
                })
                .catch(function() {
                    showToast('Marcação não encontrada ou sem permissão para ver.', 'error');
                    var now = new Date();
                    var currentTime = now.getHours() + ':' + String(now.getMinutes()).padStart(2, '0') + ':00';
                    if (calendar.view.type.includes('timeGrid') || calendar.view.type.includes('resourceTimeGrid')) {
                        calendar.scrollToTime(currentTime);
                    }
                })
                .finally(function() {
                    if (!eventDetailOcHydrating) {
                        eventDetailModalLoading = false;
                    }
                });
        } else if (dateParam) {
            var targetDate = parseAgendaLocalDate(dateParam) || parseAgendaLocalDateTime(dateParam);
            if (targetDate) {
                calendar.gotoDate(targetDate);
                setTimeout(function() {
                    if (scrollTimeParam) {
                        scrollAgendaToTime(scrollTimeParam);
                    } else {
                        var slotMin = (C.agendaSlotMin || '09:00').slice(0, 5);
                        scrollAgendaToTime(slotMin);
                    }
                }, 200);
            }
            clearAgendaDeepLinkParams();
        } else if (novaMarcacao === '1' && canCreateMarcacao) {
            openNovaMarcacaoFromToolbar(clientId, userId);
            clearAgendaDeepLinkParams();
        } else {
            setTimeout(function() {
                var now = new Date();
                var currentTime = now.getHours() + ':' + String(now.getMinutes()).padStart(2, '0') + ':00';
                if (calendar.view.type.includes('timeGrid') || calendar.view.type.includes('resourceTimeGrid')) {
                    calendar.scrollToTime(currentTime);
                }
            }, 200);
        }
    })();

    bindAgendaNovaMarcacaoNavLinks();

    // Função para atualizar o texto do botão de seleção de vista
    function updateViewSelectorButton(viewType) {
        const viewBtn = calendarEl.querySelector('.fc-viewSelector-button');
        if (!viewBtn) return;
        
        const viewLabels = {
            'timeGridWeek': 'Semana',
            'timeGridThreeDay': '3 dias',
            'resourceTimeGridDay': 'Dia'
        };
        
        viewBtn.textContent = viewLabels[viewType] || 'Dia';
    }

    /** Remove wrappers/menus de dropdown órfãos na toolbar (FC recria botões e deixa shells vazios). */
    function cleanupOrphanAgendaToolbarDropdowns() {
        var liveViewBtn = calendarEl.querySelector('.fc-viewSelector-button');
        var liveConsultantBtn = calendarEl.querySelector('.fc-consultantFilter-button');
        var liveAddBtn = calendarEl.querySelector('.fc-adicionarDropdown-button');
        var liveStoreBtn = calendarEl.querySelector('.fc-storeFilter-button');

        function wrapOwnsLiveButton(wrap) {
            return (liveViewBtn && wrap.contains(liveViewBtn))
                || (liveConsultantBtn && wrap.contains(liveConsultantBtn))
                || (liveAddBtn && wrap.contains(liveAddBtn))
                || (liveStoreBtn && wrap.contains(liveStoreBtn));
        }

        calendarEl.querySelectorAll('#viewSelectorDropdown, #consultantDropdown, #agendaStoreDropdown, #adicionarDropdownMenu, .agenda-adicionar-dropdown-menu').forEach(function(menu) {
            var wrap = menu.closest('.dropdown');
            if (!wrap || !wrapOwnsLiveButton(wrap)) {
                menu.remove();
            }
        });

        calendarEl.querySelectorAll('.fc-header-toolbar .dropdown').forEach(function(wrap) {
            if (!wrapOwnsLiveButton(wrap)) {
                wrap.remove();
            }
        });
    }

    function ensureAgendaToolbarDropdowns() {
        cleanupOrphanAgendaToolbarDropdowns();
        initViewSelectorDropdown();
        initAgendaStoreFilter();
        if (calendar && viewSupportsConsultantFilter(calendar.view.type)) {
            initConsultantDropdown();
        }
        initAdicionarDropdown();
    }

    /** Fecha/repara o Bootstrap Dropdown do seletor de vista (evita ficar preso após changeView). */
    function repairViewSelectorDropdownState(viewBtn, menu) {
        if (!viewBtn) return;
        viewBtn.classList.remove('show');
        viewBtn.setAttribute('aria-expanded', 'false');
        if (menu) menu.classList.remove('show');
        if (!window.bootstrap || !bootstrap.Dropdown) return;
        var inst = bootstrap.Dropdown.getInstance(viewBtn);
        if (inst) inst.dispose();
        bootstrap.Dropdown.getOrCreateInstance(viewBtn);
    }

    // Inicializar dropdown de vistas
    function initViewSelectorDropdown() {
        const viewBtn = calendarEl.querySelector('.fc-viewSelector-button');
        if (!viewBtn) return;
        
        // Se já foi inicializado, verificar se a estrutura ainda existe
        if (viewBtn.dataset.initialized === '1') {
            const wrapper = viewBtn.closest('.dropdown');
            const dropdown = wrapper ? wrapper.querySelector('#viewSelectorDropdown') : null;
            if (wrapper && dropdown) {
                // Estrutura existe — reparar estado Bootstrap (changeView pode deixar aria-expanded/show órfãos)
                wrapper.style.setProperty('padding', '0', 'important');
                wrapper.style.setProperty('display', 'inline-block', 'important');
                repairViewSelectorDropdownState(viewBtn, dropdown);
                return;
            }
            // Estrutura perdida, re-inicializar
            if (window.bootstrap && bootstrap.Dropdown) {
                bootstrap.Dropdown.getInstance(viewBtn)?.dispose();
            }
            viewBtn.dataset.initialized = '';
        }
        
        if (viewBtn.dataset.initialized === '1') return;
        
        viewBtn.dataset.initialized = '1';
        
        // Garantir que temos um wrapper próprio para este dropdown
        let btnParent = viewBtn.parentElement;
        
        // Se o parent já tem outro dropdown ou não é um dropdown isolado, criar wrapper
        if (btnParent.querySelector('#consultantDropdown') || !btnParent.classList.contains('dropdown') || btnParent.querySelector('.fc-consultantFilter-button')) {
            // Criar um wrapper específico para o view selector
            const wrapper = document.createElement('div');
            wrapper.className = 'dropdown';
            wrapper.style.setProperty('display', 'inline-block', 'important');
            wrapper.style.setProperty('padding', '0', 'important');
            viewBtn.parentElement.insertBefore(wrapper, viewBtn);
            wrapper.appendChild(viewBtn);
            btnParent = wrapper;
        } else {
            btnParent.classList.add('dropdown');
            btnParent.style.setProperty('padding', '0', 'important');
            btnParent.style.setProperty('display', 'inline-block', 'important');
        }
        
        if (window.bootstrap && bootstrap.Dropdown) {
            bootstrap.Dropdown.getInstance(viewBtn)?.dispose();
        }
        
        viewBtn.classList.add('dropdown-toggle');
        viewBtn.setAttribute('data-bs-toggle', 'dropdown');
        viewBtn.setAttribute('data-bs-target', '#viewSelectorDropdown');
        viewBtn.setAttribute('aria-expanded', 'false');
        viewBtn.classList.remove('show');
        viewBtn.setAttribute('id', 'viewSelectorBtn');
        
        calendarEl.querySelectorAll('#viewSelectorDropdown').forEach(function(el) { el.remove(); });
        
        const dropdown = document.createElement('div');
        dropdown.className = 'dropdown-menu';
        dropdown.id = 'viewSelectorDropdown';
        dropdown.setAttribute('aria-labelledby', 'viewSelectorBtn');
        
        const views = [
            { type: 'resourceTimeGridDay', label: 'Dia' },
            { type: 'timeGridThreeDay', label: '3 dias' },
            { type: 'timeGridWeek', label: 'Semana' }
        ];
        
        views.forEach(function(view) {
            const option = document.createElement('a');
            option.className = 'dropdown-item';
            option.href = '#';
            option.textContent = view.label;
            option.dataset.viewType = view.type;
            option.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                const liveBtn = calendarEl.querySelector('.fc-viewSelector-button');
                if (liveBtn && window.bootstrap && bootstrap.Dropdown) {
                    bootstrap.Dropdown.getInstance(liveBtn)?.hide();
                }
                if (liveBtn) {
                    liveBtn.textContent = view.label;
                    liveBtn.setAttribute('aria-expanded', 'false');
                    liveBtn.classList.remove('show');
                }
                // Fechar o menu antes do FC recriar a toolbar (evita dropdown preso)
                requestAnimationFrame(function() {
                calendar.changeView(view.type);
                calendar.gotoDate(new Date());
                updateViewSelectorButton(view.type);
                updateViewDropdownActive(view.type);
                    ensureAgendaToolbarDropdowns();
                });
            });
            dropdown.appendChild(option);
        });
        
        btnParent.appendChild(dropdown);
        repairViewSelectorDropdownState(viewBtn, dropdown);
        
        // Atualizar estado inicial
        updateViewSelectorButton(calendar.view.type);
        updateViewDropdownActive(calendar.view.type);
    }

    function updateViewDropdownActive(viewType) {
        const dropdown = calendarEl.querySelector('#viewSelectorDropdown');
        if (!dropdown) return;
        dropdown.querySelectorAll('.dropdown-item').forEach(function(item) {
            item.classList.remove('active');
            if (item.dataset.viewType === viewType) {
                item.classList.add('active');
            }
        });
    }

    /** Devolve início e fim no slot mais próximo da hora atual (arredondado a 15 min), formato YYYY-MM-DDTHH:mm. Fim = início + 1h */
    function getClosestSlotToNow() {
        var d = new Date();
        var y = d.getFullYear();
        var m = d.getMonth();
        var day = d.getDate();
        var h = d.getHours();
        var min = d.getMinutes();
        var slotMin = Math.floor(min / 15) * 15;
        var startDate = new Date(y, m, day, h, slotMin, 0);
        var endDate = new Date(startDate.getTime() + 60 * 60 * 1000);
        var pad = function(n) { return String(n).padStart(2, '0'); };
        var startStr = startDate.getFullYear() + '-' + pad(startDate.getMonth() + 1) + '-' + pad(startDate.getDate()) + 'T' + pad(startDate.getHours()) + ':' + pad(startDate.getMinutes());
        var endStr = endDate.getFullYear() + '-' + pad(endDate.getMonth() + 1) + '-' + pad(endDate.getDate()) + 'T' + pad(endDate.getHours()) + ':' + pad(endDate.getMinutes());
        return { startStr: startStr, endStr: endStr };
    }

    /** Mesmo fluxo que Adicionar → Nova marcação (slot ≈ agora + técnica filtrada). */
    function openNovaMarcacaoFromToolbar(preSelectedClientId, resourceIdOverride) {
        if (!canCreateMarcacao) {
            showToast('Sem permissão para criar marcações.', 'error');
            return;
        }
        var slot = getClosestSlotToNow();
        var resourceId = resourceIdOverride != null && String(resourceIdOverride) !== ''
            ? String(resourceIdOverride)
            : ((calendar && viewSupportsConsultantFilter(calendar.view.type) && selectedConsultantId) ? selectedConsultantId : null);
        openNovaMarcacaoModal(slot.startStr, slot.endStr, resourceId, preSelectedClientId || null);
    }

    function bindAgendaNovaMarcacaoNavLinks() {
        document.querySelectorAll('a[href*="novaMarcacao=1"]').forEach(function(link) {
            if (link.dataset.agendaNovaMarcacaoBound === '1') {
                return;
            }
            link.dataset.agendaNovaMarcacaoBound = '1';
            link.addEventListener('click', function(e) {
                if (!calendarEl) {
                    return;
                }
                e.preventDefault();
                var url;
                try {
                    url = new URL(link.href, window.location.origin);
                } catch (err) {
                    openNovaMarcacaoFromToolbar();
                    return;
                }
                openNovaMarcacaoFromToolbar(
                    url.searchParams.get('client_id'),
                    url.searchParams.get('user_id')
                );
                document.body.classList.remove('sidebar-panel-open');
            });
        });
    }

    function initAdicionarDropdown() {
        const addBtn = calendarEl.querySelector('.fc-adicionarDropdown-button');
        if (!addBtn) return;

        var isolated = addBtn.closest('.agenda-adicionar-dropdown-isolated');
        var existingMenu = isolated
            ? isolated.querySelector('#adicionarDropdownMenu, .agenda-adicionar-dropdown-menu')
            : null;
        var isolatedOk = isolated
            && existingMenu
            && !isolated.querySelector('.fc-viewSelector-button')
            && !isolated.querySelector('.fc-consultantFilter-button');
        if (isolatedOk) {
            return;
        }

        var existingDd = bootstrap.Dropdown.getInstance(addBtn);
        if (existingDd) existingDd.dispose();

        calendarEl.querySelectorAll('.agenda-adicionar-dropdown-menu, #adicionarDropdownMenu').forEach(function(el) { el.remove(); });

        isolated = addBtn.closest('.agenda-adicionar-dropdown-isolated');
        isolatedOk = isolated && !isolated.querySelector('.fc-viewSelector-button') && !isolated.querySelector('.fc-consultantFilter-button');
        if (!isolatedOk) {
            var nw = document.createElement('div');
            nw.className = 'dropdown agenda-adicionar-dropdown-isolated';
            nw.style.setProperty('display', 'inline-block', 'important');
            nw.style.setProperty('margin', '0', 'important');
            nw.style.setProperty('padding', '0', 'important');
            addBtn.parentElement.insertBefore(nw, addBtn);
            nw.appendChild(addBtn);
        }

        var btnParent = addBtn.parentElement;
        btnParent.querySelectorAll('.agenda-adicionar-dropdown-menu, #adicionarDropdownMenu').forEach(function(el) { el.remove(); });

        addBtn.dataset.initialized = '1';
        addBtn.classList.add('dropdown-toggle');
        addBtn.setAttribute('data-bs-toggle', 'dropdown');
        addBtn.setAttribute('data-bs-target', '#adicionarDropdownMenu');
        addBtn.setAttribute('aria-expanded', 'false');
        addBtn.id = 'adicionarDropdownBtn';
        var menu = document.createElement('div');
        menu.id = 'adicionarDropdownMenu';
        menu.className = 'dropdown-menu dropdown-menu-end agenda-adicionar-dropdown-menu';
        menu.setAttribute('aria-labelledby', 'adicionarDropdownBtn');
        if (canCreateMarcacao) {
            var optMarcacao = document.createElement('a');
            optMarcacao.className = 'dropdown-item';
            optMarcacao.href = '#';
            optMarcacao.innerHTML = '<i class="bi bi-calendar-check me-2"></i> Nova marcação';
            optMarcacao.addEventListener('click', function(e) {
                e.preventDefault();
                openNovaMarcacaoFromToolbar();
                bootstrap.Dropdown.getInstance(addBtn)?.hide();
            });
            menu.appendChild(optMarcacao);
        }
        var optTempoPessoal = document.createElement('a');
        optTempoPessoal.className = 'dropdown-item';
        optTempoPessoal.href = '#';
        optTempoPessoal.innerHTML = '<i class="bi bi-person me-2"></i> Novo tempo pessoal';
        optTempoPessoal.addEventListener('click', function(e) {
            e.preventDefault();
            var slot = getClosestSlotToNow();
            var resourceId = (viewSupportsConsultantFilter(calendar.view.type) && selectedConsultantId) ? selectedConsultantId : null;
            openTempoPessoalModal(slot.startStr, slot.endStr, resourceId);
            bootstrap.Dropdown.getInstance(addBtn)?.hide();
        });
        menu.appendChild(optTempoPessoal);
        btnParent.appendChild(menu);
        bootstrap.Dropdown.getOrCreateInstance(addBtn);
    }
    
    /** Aplica estilos estruturais da toolbar (cores vêm do CSS/theme: var(--surface-color), etc.). */
    function applyToolbarStyles() {
        var todayBtn = calendarEl.querySelector('.fc-today-button');
        if (todayBtn) {
            todayBtn.style.setProperty('border-width', '1px', 'important');
            todayBtn.style.setProperty('border-style', 'solid', 'important');
        }
        /* Não aplicar cores aos botões: agenda.css usa variáveis de tema (dark/light). Adicionar fica com estilo primary. */
    }
    
    // Observer para garantir que os estilos são mantidos após mudanças no DOM
    const toolbarObserver = new MutationObserver(function(mutations) {
        applyToolbarStyles();
    });
    
    // Observar mudanças no toolbar
    const headerToolbar = calendarEl.querySelector('.fc-header-toolbar');
    if (headerToolbar) {
        toolbarObserver.observe(headerToolbar, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['style', 'class']
        });
    }
    
    // Garantir que os botões estão corretos após render inicial
    setTimeout(function() {
        // Inicializar dropdown de vistas
        initViewSelectorDropdown();
        
        // Aplicar estilos aos botões
        applyToolbarStyles();
        
        // Atualizar botão de data atual
        const currentDateBtn = calendarEl.querySelector('.fc-currentDate-button');
        if (currentDateBtn) {
            const view = calendar.view;
            // Para vista mensal, usar currentStart que representa o início do mês visualizado
            const startDate = view.type === 'dayGridMonth' ? view.currentStart : view.activeStart;
            currentDateBtn.textContent = formatCurrentDateButton(view.type, startDate, view.activeEnd);
            currentDateBtn.style.pointerEvents = 'auto';
            currentDateBtn.style.cursor = 'pointer';
            currentDateBtn.style.fontWeight = '500';
            currentDateBtn.style.color = '#212529';
            currentDateBtn.style.opacity = '1';
            currentDateBtn.setAttribute('title', 'Escolher data');
            currentDateBtn.setAttribute('aria-label', 'Escolher data');
        }
        
        // Garantir que prev/next têm apenas ícones
        const prevBtn = calendarEl.querySelector('.fc-prev-button');
        const nextBtn = calendarEl.querySelector('.fc-next-button');
        if (prevBtn) {
            prevBtn.innerHTML = '<span class="fc-icon fc-icon-chevron-left"></span>';
        }
        if (nextBtn) {
            nextBtn.innerHTML = '<span class="fc-icon fc-icon-chevron-right"></span>';
        }
        
        // Botão de refresh da agenda com ícone
        const refreshBtn = calendarEl.querySelector('.fc-refreshAgenda-button');
        if (refreshBtn && !refreshBtn.dataset._iconApplied) {
            refreshBtn.innerHTML = '<i class="ph ph-arrow-clockwise"></i>';
            refreshBtn.dataset._iconApplied = '1';
        }

        ensureAgendaSlot24hToggle();
        ensureAgendaMobileToolbarDateNav();
        
        // Esconder título/chunk do center
        const titleEl = calendarEl.querySelector('.fc-toolbar-title');
        if (titleEl) {
            titleEl.closest('.fc-toolbar-chunk')?.style.setProperty('display', 'none', 'important');
        }
        
        // Reaplicar estilos após um pequeno delay para garantir que são aplicados
        setTimeout(function() {
            applyToolbarStyles();
        }, 50);
    }, 100);

    function setConsultantFilterSelection(userId, userLabel) {
        selectedConsultantId = userId ? String(userId) : '';
        consultantFilterIds = selectedConsultantId ? [selectedConsultantId] : [];
        const consultantBtn = calendarEl.querySelector('.fc-consultantFilter-button');
        if (consultantBtn) {
            consultantBtn.textContent = userLabel || 'Toda a equipa';
        }
        refreshAgendaData();
        updateDropdownActive();
        syncAgendaMobileControls();
    }

    // Filtro de loja (ao lado de «Toda a equipa») — muda cookie/sessão via ?loja=
    function agendaStoreFilterLabel() {
        var stores = C.selectableStores || [];
        var currentId = String(C.currentStoreId || '');
        var current = stores.find(function (s) { return String(s.id) === currentId; });
        return current ? current.name : 'Loja';
    }

    function updateAgendaStoreFilterButton() {
        var storeBtn = calendarEl.querySelector('.fc-storeFilter-button');
        if (!storeBtn || storeBtn.style.display === 'none') {
            return;
        }
        storeBtn.textContent = agendaStoreFilterLabel();
    }

    function initAgendaStoreFilter() {
        var stores = C.selectableStores || [];
        if (!C.canChooseStore || stores.length <= 1) {
            var hideBtn = calendarEl.querySelector('.fc-storeFilter-button');
            if (hideBtn) {
                hideBtn.style.display = 'none';
            }
            return;
        }
        var storeBtn = calendarEl.querySelector('.fc-storeFilter-button');
        if (!storeBtn) {
            return;
        }

        if (storeBtn.dataset.initialized === '1') {
            var existingWrap = storeBtn.closest('.dropdown');
            var existingMenu = existingWrap ? existingWrap.querySelector('#agendaStoreDropdown') : null;
            if (existingWrap && existingMenu) {
                updateAgendaStoreFilterButton();
                return;
            }
            storeBtn.dataset.initialized = '';
        }

        storeBtn.dataset.initialized = '1';
        storeBtn.textContent = agendaStoreFilterLabel();

        var currentId = String(C.currentStoreId || '');
        var btnParent = storeBtn.parentElement;
        if (!btnParent) return;
        if (!btnParent.classList.contains('dropdown')) {
            var wrapper = document.createElement('div');
            wrapper.className = 'dropdown';
            wrapper.style.setProperty('display', 'inline-block', 'important');
            wrapper.style.setProperty('margin', '0', 'important');
            wrapper.style.setProperty('padding', '0', 'important');
            btnParent.insertBefore(wrapper, storeBtn);
            wrapper.appendChild(storeBtn);
            btnParent = wrapper;
        } else {
            btnParent.classList.add('dropdown');
        }

        storeBtn.classList.add('dropdown-toggle');
        storeBtn.setAttribute('data-bs-toggle', 'dropdown');
        storeBtn.setAttribute('aria-expanded', 'false');
        storeBtn.setAttribute('id', 'agendaStoreFilterBtn');

        calendarEl.querySelectorAll('#agendaStoreDropdown').forEach(function (el) { el.remove(); });

        var dropdown = document.createElement('div');
        dropdown.className = 'dropdown-menu';
        dropdown.id = 'agendaStoreDropdown';
        dropdown.setAttribute('aria-labelledby', 'agendaStoreFilterBtn');

        stores.forEach(function (s) {
            var opt = document.createElement('a');
            opt.className = 'dropdown-item' + (String(s.id) === currentId ? ' active' : '');
            opt.href = '#';
            opt.textContent = s.name;
            opt.addEventListener('click', function (e) {
                e.preventDefault();
                if (String(s.id) === currentId) return;
                var url = new URL(window.location.href);
                url.searchParams.set('loja', String(s.id));
                window.location.href = url.toString();
            });
            dropdown.appendChild(opt);
        });
        btnParent.appendChild(dropdown);
    }

    // Inicializar dropdown de consultores após render
    function initConsultantDropdown() {
        initAgendaStoreFilter();
        const consultantBtn = calendarEl.querySelector('.fc-consultantFilter-button');
        if (!consultantBtn) return;

        if (allResources.length === 0 && resourcesUrl) {
            fetch(resourcesUrl, { headers: { 'Accept': 'application/json' } })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    allResources = res || [];
                    initConsultantDropdown();
                })
                .catch(function() {});
            return;
        }

        // Se já foi inicializado, verificar se a estrutura ainda existe
        if (consultantBtn.dataset.initialized === '1') {
            const wrapper = consultantBtn.closest('.dropdown');
            const dropdown = wrapper ? wrapper.querySelector('#consultantDropdown') : null;
            if (wrapper && dropdown) {
                // Estrutura existe, apenas atualizar estado e garantir estilos com important
                updateDropdownActive();
                wrapper.style.setProperty('padding', '0', 'important');
                wrapper.style.setProperty('display', 'inline-block', 'important');
                return;
            }
            // Estrutura perdida, re-inicializar
            consultantBtn.dataset.initialized = '';
        }
        
        consultantBtn.dataset.initialized = '1';
        
        // Garantir que temos um wrapper próprio para este dropdown
        let btnParent = consultantBtn.parentElement;
        
        // Se o parent já tem outro dropdown ou não é um dropdown isolado, criar wrapper
        if (btnParent.querySelector('#viewSelectorDropdown') || !btnParent.classList.contains('dropdown') || btnParent.querySelector('.fc-viewSelector-button')) {
            // Criar um wrapper específico para o consultant filter
            const wrapper = document.createElement('div');
            wrapper.className = 'dropdown';
            wrapper.style.setProperty('display', 'inline-block', 'important');
            wrapper.style.setProperty('padding', '0', 'important');
            consultantBtn.parentElement.insertBefore(wrapper, consultantBtn);
            wrapper.appendChild(consultantBtn);
            btnParent = wrapper;
        } else {
            btnParent.classList.add('dropdown');
            btnParent.style.setProperty('padding', '0', 'important');
            btnParent.style.setProperty('display', 'inline-block', 'important');
        }
        
        consultantBtn.classList.add('dropdown-toggle');
        consultantBtn.setAttribute('data-bs-toggle', 'dropdown');
        consultantBtn.setAttribute('data-bs-target', '#consultantDropdown');
        consultantBtn.setAttribute('aria-expanded', 'false');
        consultantBtn.setAttribute('id', 'consultantFilterBtn');
        
        calendarEl.querySelectorAll('#consultantDropdown').forEach(function(el) { el.remove(); });
        
        const dropdown = document.createElement('div');
        dropdown.className = 'dropdown-menu';
        dropdown.id = 'consultantDropdown';
        dropdown.setAttribute('aria-labelledby', 'consultantFilterBtn');
        
        const allOption = document.createElement('a');
        allOption.className = 'dropdown-item' + (selectedConsultantId === '' ? ' active' : '');
        allOption.href = '#';
        allOption.textContent = 'Toda a equipa';
        allOption.addEventListener('click', function(e) {
            e.preventDefault();
            setConsultantFilterSelection('', 'Toda a equipa');
        });
        dropdown.appendChild(allOption);
        (C.usersForConsultant || []).forEach(function(u) {
            var opt = document.createElement('a');
            opt.className = 'dropdown-item';
            opt.href = '#';
            opt.textContent = u.name;
            opt.addEventListener('click', function(e) {
                e.preventDefault();
                setConsultantFilterSelection(String(u.id), u.name);
            });
            dropdown.appendChild(opt);
        });
        btnParent.appendChild(dropdown);
    }

    function updateConsultantFilterButton() {
        const consultantBtn = calendarEl.querySelector('.fc-consultantFilter-button');
        if (consultantBtn && viewSupportsConsultantFilter(calendar.view.type)) {
            // Garantir que o dropdown está inicializado
            if (!consultantBtn.dataset.initialized) {
                initConsultantDropdown();
            }
            
            // Atualizar texto do botão (limpar primeiro)
            consultantBtn.textContent = '';
            if (selectedConsultantId && allResources.length > 0) {
                const resource = allResources.find(r => r.id === selectedConsultantId);
                if (resource) {
                    consultantBtn.textContent = resource.title;
                } else {
                    consultantBtn.textContent = 'Toda a equipa';
                }
            } else {
                consultantBtn.textContent = 'Toda a equipa';
            }
            
            // Atualizar estado ativo do dropdown
            updateDropdownActive();
            
            const consultantWrapper = consultantBtn.closest('.dropdown');
            if (consultantWrapper) {
                consultantWrapper.style.setProperty('padding', '0', 'important');
                consultantWrapper.style.setProperty('display', 'inline-block', 'important');
            }
        }
    }

    function updateDropdownActive() {
        const dropdown = calendarEl.querySelector('#consultantDropdown');
        if (!dropdown) return;
        dropdown.querySelectorAll('.dropdown-item').forEach(item => {
            item.classList.remove('active');
        });
        const items = dropdown.querySelectorAll('.dropdown-item');
        if (selectedConsultantId === '') {
            items[0]?.classList.add('active');
        } else {
            const selected = Array.from(items).find(item => {
                const resource = allResources.find(r => r.id === selectedConsultantId);
                return resource && item.textContent === resource.title;
            });
            selected?.classList.add('active');
        }
    }

    // Status é guardado ao clicar Guardar no offcanvas eventDetailEditModal

    if (typeof flatpickr !== 'undefined') {
        var tempoPessoalDatePickerWrap = $id('tempoPessoalDatePickerWrap');
        if (tempoPessoalDatePickerWrap) {
            var tempoPessoalFpOpts = {
                inline: true,
                dateFormat: 'Y-m-d',
                locale: 'pt',
                allowInput: false,
                onChange: function(selectedDates, dateStr) {
                    if (dateStr) {
                        $id('tempoPessoalDateInput').value = dateStr;
                        var d = selectedDates[0];
                        if (d) {
                            $id('tempoPessoalDateToggle').textContent = DAYS_LONG[d.getDay()] + ', ' + d.getDate() + ' ' + MONTHS_LONG[d.getMonth()];
                        }
                        TempoPessoal.syncHiddenFromInputs();
                        tempoPessoalClampTimesToStoreHours();
                        TempoPessoal.refreshTimeOptionLists();
                        updateTempoPessoalOutOfHoursWarning();
                        updateTempoPessoalPastStartGuard();
                        var toggle = $id('tempoPessoalDateToggle');
                        if (toggle && bootstrap.Dropdown) bootstrap.Dropdown.getInstance(toggle)?.hide();
                    }
                }
            };
            if (typeof window.withCrmFlatpickrEnhancements === 'function') {
                tempoPessoalFpOpts = window.withCrmFlatpickrEnhancements(tempoPessoalFpOpts);
            }
            window.tempoPessoalDateFlatpickr = flatpickr(tempoPessoalDatePickerWrap, tempoPessoalFpOpts);
        }
    }

    $id('tempoPessoalStartTimeToggle')?.addEventListener('show.bs.dropdown', function() {
        var startStr = $id('tempoPessoalStart')?.value;
        var timeStr = '';
        if (startStr) {
            var d = new Date(startStr);
            var min = d.getMinutes();
            var m = Math.round(min / 15) * 15;
            if (m === 60) { m = 0; }
            timeStr = String(d.getHours()).padStart(2, '0') + ':' + String(m).padStart(2, '0');
        }
        TempoPessoal.populateTimeOptions('.tempo-pessoal-time-options', timeStr, TempoPessoal.applyNewStartTime, false);
    });
    $id('tempoPessoalStartTimeToggle')?.addEventListener('shown.bs.dropdown', function() {
        var active = $('.tempo-pessoal-time-options .tempo-pessoal-time-opt.active');
        if (active) active.scrollIntoView({ block: 'nearest', behavior: 'instant' });
    });
    $id('tempoPessoalEndTimeToggle')?.addEventListener('show.bs.dropdown', function() {
        var endStr = $id('tempoPessoalEnd')?.value;
        var timeStr = '';
        if (endStr) {
            var d = new Date(endStr);
            var min = d.getMinutes();
            var m = Math.round(min / 15) * 15;
            if (m === 60) { m = 0; }
            timeStr = String(d.getHours()).padStart(2, '0') + ':' + String(m).padStart(2, '0');
        }
        TempoPessoal.populateTimeOptions('.tempo-pessoal-end-time-options', timeStr, TempoPessoal.applyNewEndTime, true);
    });
    $id('tempoPessoalEndTimeToggle')?.addEventListener('shown.bs.dropdown', function() {
        var active = $('.tempo-pessoal-end-time-options .tempo-pessoal-time-opt.active');
        if (active) active.scrollIntoView({ block: 'nearest', behavior: 'instant' });
    });
    $id('tempoPessoalStartTimeToggle')?.addEventListener('hidden.bs.dropdown', function() {
        updateTempoPessoalOutOfHoursWarning();
    });
    $id('tempoPessoalEndTimeToggle')?.addEventListener('hidden.bs.dropdown', function() {
        updateTempoPessoalOutOfHoursWarning();
    });
    $id('tempoPessoalMembro')?.addEventListener('change', function() {
        updateTempoPessoalOutOfHoursWarning();
    });

    $id('tempoPessoalTypeToggleGroup')?.addEventListener('click', function(e) {
        var card = e.target.closest('.tempo-pessoal-type-card');
        if (!card || card.disabled || card.classList.contains('disabled')) return;
        $$('.tempo-pessoal-type-card').forEach(function(c) { c.classList.remove('active'); });
        card.classList.add('active');
        $id('tempoPessoalTipo').value = card.dataset.id || '';
        TempoPessoal.applyTypeDuration();
        TempoPessoal.syncCustomTitleField();
        updateTempoPessoalOutOfHoursWarning();
        updateTempoPessoalPastStartGuard();
    });

    $id('tempoPessoalForm').addEventListener('submit', function(e) {
        e.preventDefault();
        var btn = $id('tempoPessoalSubmitBtn');
        if (btn && btn.classList.contains('d-none')) return;
        var originalHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> A guardar...';
        TempoPessoal.syncHiddenFromInputs();
        var id = $id('tempoPessoalEventId').value;
        var startVal = $id('tempoPessoalStart').value;
        var endVal = $id('tempoPessoalEnd').value;
        var memberVal = $id('tempoPessoalMembro').value;
        if (!id && tempoPessoalSelectedStartIsPast()) {
            showToast('Não é possível criar tempos pessoais no passado.', 'error');
            btn.disabled = false;
            btn.innerHTML = originalHtml;
            updateTempoPessoalPastStartGuard();
            return;
        }
        if (id && agendaInstantIsPastInStore(startVal)) {
            showToast('Tempos pessoais passados não podem ser editados.', 'error');
            btn.disabled = false;
            btn.innerHTML = originalHtml;
            return;
        }
        if (currentUserIsAdmin && !memberVal) {
            showToast('Selecione um membro.', 'error');
            btn.disabled = false;
            btn.innerHTML = originalHtml;
            return;
        }
        var isCustomTempoPessoal = TempoPessoal.isCustomTypeSelected();
        var payload = {
            personal_time_type_id: $id('tempoPessoalTipo').value || null,
            event_type: 'tempo_pessoal',
            start_at: agendaLocalInputToUtcIso(startVal),
            end_at: agendaLocalInputToUtcIso(endVal || startVal),
            description: $id('tempoPessoalDescricao').value.trim() || null,
            user_id: currentUserIsAdmin ? (memberVal || null) : (memberVal || String(C.authId || ''))
        };
        if (isCustomTempoPessoal) {
            payload.title = $id('tempoPessoalTitulo').value.trim() || '';
        }
        if (isCustomTempoPessoal && !payload.title) {
            showToast('Preencha o título para o tipo Outro.', 'error');
            btn.disabled = false;
            btn.innerHTML = originalHtml;
            return;
        }
        var url = id ? (C.urlEvents || '') + '/' + id + '/update' : (C.urlEventsStore || '');
        fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(payload)
        })
        .then(r => r.json())
        .then(function(res) {
            if (res.success) {
                bootstrap.Modal.getInstance($id('tempoPessoalModal')).hide();
                if (res.event) {
                    if (id) {
                        var ev = calendar.getEventById(id);
                        if (ev) {
                            applyAgendaEventFromServer(ev, res.event);
                        }
                        calendar.refetchEvents();
                    } else {
                        calendar.refetchEvents();
                    }
                }
            } else {
                showToast(res.message || 'Erro ao guardar.', 'error');
            }
            btn.disabled = false;
            btn.innerHTML = originalHtml;
        })
        .catch(function() {
            showToast('Erro de ligação.', 'error');
            btn.disabled = false;
            btn.innerHTML = originalHtml;
        });
    });

    $id('tempoPessoalDeleteBtn').addEventListener('click', function() {
        var id = $id('tempoPessoalEventId').value;
        if (!id || !confirm('Eliminar este tempo pessoal?')) return;
        if (agendaInstantIsPastInStore($id('tempoPessoalStart')?.value)) {
            showToast('Tempos pessoais passados não podem ser eliminados.', 'error');
            return;
        }
        var btn = this;
        btn.disabled = true;
        fetch((C.urlEvents || '') + '/' + id, {
            method: 'DELETE',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
        })
        .then(function(r) {
            return r.json().then(function(res) { return { ok: r.ok, res: res }; });
        })
        .then(function(payload) {
            var res = payload.res;
            if (payload.ok && res.success) {
                var ev = calendar.getEventById(id);
                if (ev) ev.remove();
                bootstrap.Modal.getInstance($id('tempoPessoalModal')).hide();
            } else {
                showToast(res.message || 'Erro ao eliminar.', 'error');
            }
            btn.disabled = false;
        })
        .catch(function() {
            showToast('Erro de ligação.', 'error');
            btn.disabled = false;
        });
    });

    (function bindEventDetailStatusSelect() {
        var menu = $id('eventDetailStatusMenu');
        if (!menu) return;
        menu.querySelectorAll('.event-detail-status-opt').forEach(function(opt) {
        opt.addEventListener('click', function(e) {
            e.preventDefault();
                var status = this.getAttribute('data-status') || '';
                var previousStatus = ($id('eventDetailStatus') && $id('eventDetailStatus').value) || 'agendado';
            var evId = $id('eventDetailEditId')?.value;
                var toggleBtn = $id('eventDetailStatusDropdownBtn');
                if (toggleBtn && window.bootstrap && bootstrap.Dropdown) {
                    bootstrap.Dropdown.getInstance(toggleBtn)?.hide();
                }
                if (status === 'cancelar' || status === 'faltou') {
                if (!canCancelOrMarkMarcacaoFalta) return;
                if (previousStatus === 'faltou' || previousStatus === 'cancelado' || previousStatus === 'anulado') return;
                window._cancelMarcacaoPreviousStatus = previousStatus;
                var total = 0;
                (eventDetailSelectedServices || []).forEach(function(s) { total += parseFloat(s.price) || 0; });
                    var calendarEv = evId && typeof calendar !== 'undefined' ? calendar.getEventById(evId) : null;
                    var startAt = (calendarEv && calendarEv.start) || $id('eventDetailEditStart')?.value || null;
                    openMarcacaoTerminalModal(status === 'faltou' ? 'faltou' : 'cancelado', evId, 'edit', startAt, total);
                return;
            }
                eventDetailSyncStatusSelect(status);
            if (evId && status !== previousStatus) {
                fetch((C.urlEvents || '') + '/' + evId + '/status', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify({ status: status })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) {
                        eventDetailOriginalStatus = res.status || status;
                            eventDetailSyncStatusSelect(res.status || status);
                        eventDetailSyncArrivedAt(res.arrived_at || null);
                        var ev = typeof calendar !== 'undefined' ? calendar.getEventById(evId) : null;
                        if (ev) {
                            ev.setExtendedProp('status', res.status);
                            ev.setExtendedProp('status_icon', res.status_icon);
                            ev.setExtendedProp('status_label', res.status_label);
                        }
                        showToast('Estado atualizado.', 'success');
                    } else {
                            eventDetailSyncStatusSelect(previousStatus);
                            showToast(res.error || res.message || 'Erro ao atualizar estado.', 'error');
                    }
                })
                .catch(function() {
                        eventDetailSyncStatusSelect(previousStatus);
                    showToast('Erro de ligação.', 'error');
                });
            }
        });
    });
    })();

    (function bindAgendaOcStatusSelect() {
        var menu = $id('agendaOcStatusMenu');
        if (!menu) return;
        menu.querySelectorAll('.event-detail-status-opt').forEach(function(opt) {
            opt.addEventListener('click', function(e) {
                e.preventDefault();
                var status = this.getAttribute('data-status') || 'agendado';
                if (['agendado', 'notificado', 'confirmado', 'chegou', 'iniciado'].indexOf(status) === -1) return;
                if (isPrestadorStaff && prestadorAllowedStatuses.indexOf(status) === -1) return;
                var toggleBtn = $id('agendaOcStatusDropdownBtn');
                if (toggleBtn && window.bootstrap && bootstrap.Dropdown) {
                    bootstrap.Dropdown.getInstance(toggleBtn)?.hide();
                }
                agendaOcSyncStatusSelect(status);
            });
        });
        agendaOcSyncStatusSelect('agendado');
    })();

    $id('cancelMarcacaoReason').addEventListener('change', function() {
        $id('cancelMarcacaoOutraWrap').classList.toggle('d-none', this.value !== 'Outra razão');
        // Correção da agenda: ninguém cancelou a sério, por isso não se pergunta.
        var reason = cancelMarcacaoSelectedReason();
        var byWrap = $id('cancelMarcacaoByWrap');
        if (byWrap) byWrap.classList.toggle('d-none', $id('cancelMarcacaoMode').value === 'faltou' || !!(reason && reason.correction));
        renderCancelMarcacaoPolicy();
    });

    $id('cancelMarcacaoNotesToggle').addEventListener('click', function() {
        $id('cancelMarcacaoNotesWrap').classList.remove('d-none');
        this.classList.add('d-none');
        this.setAttribute('aria-expanded', 'true');
        $id('cancelMarcacaoNotes').focus();
    });

    function resetCancelMarcacaoPolicyPreview(message) {
        var loading = $id('cancelMarcacaoPolicyLoading');
        var statusEl = $id('cancelMarcacaoPolicyStatus');
        var creditEl = $id('cancelMarcacaoPolicyCredit');
        var forfeitEl = $id('cancelMarcacaoPolicyForfeit');
        if (loading) loading.classList.add('d-none');
        if (statusEl) {
            statusEl.textContent = message || '';
            statusEl.classList.toggle('d-none', !message);
        }
        if (creditEl) creditEl.classList.add('d-none');
        if (forfeitEl) forfeitEl.classList.add('d-none');
    }

    /** 'cliente', 'loja' ou '' (ainda não escolhido). */
    function cancelMarcacaoSelectedBy() {
        var loja = $id('cancelMarcacaoByLoja');
        var cliente = $id('cancelMarcacaoByCliente');
        if (loja && loja.checked) return 'loja';
        return cliente && cliente.checked ? 'cliente' : '';
    }

    function setCancelMarcacaoTone(tone) {
        var block = $id('cancelMarcacaoPolicyBlock');
        if (block) block.setAttribute('data-tone', tone);
    }

    /**
     * «O que acontece» no modal, logo a seguir ao motivo: verde (não conta como falta) ou vermelho (conta), com o valor.
     * Falta: conta sempre. Cancelamento: o motivo pode decidir (Definições); senão, quem cancelou e o prazo.
     */
    function renderCancelMarcacaoPolicy() {
        var p = window._cancelMarcacaoPreview;
        var statusEl = $id('cancelMarcacaoPolicyStatus');
        var creditEl = $id('cancelMarcacaoPolicyCredit');
        var forfeitEl = $id('cancelMarcacaoPolicyForfeit');
        var overrideWrap = $id('cancelMarcacaoNoticeOverrideWrap');
        var overrideCb = $id('cancelMarcacaoNoticeOverride');
        if (!p || !statusEl) return;
        var isFaltou = $id('cancelMarcacaoMode').value === 'faltou';
        var reason = cancelMarcacaoSelectedReason();
        var by = cancelMarcacaoSelectedBy();
        var paid = p.has_paid_deposit && p.deposit_paid_cents > 0;
        var show = function(el, text) {
            if (!el) return;
            el.textContent = text || '';
            el.classList.toggle('d-none', !text);
        };
        var credit = function() { return paid ? p.deposit_paid_formatted + ' volta em créditos na carteira (não é reembolso bancário).' : ''; };
        var forfeit = function() { return paid ? 'Perde o pré-pagamento de ' + p.deposit_paid_formatted + '.' : ''; };
        var tone = 'neutral';
        var text = '';
        var canOverride = false;
        var creditText = '';
        var forfeitText = '';

        if (isFaltou) {
            tone = 'danger';
            text = 'Conta como falta.';
            forfeitText = forfeit();
        } else if (!reason) {
            text = 'Escolha o motivo para ver o que acontece.';
        } else if (reason.waives) {
            tone = 'success';
            text = 'Não conta como falta: o motivo «' + reason.label + '» nunca conta.';
            creditText = credit();
        } else if (!by) {
            text = 'Indique quem cancelou para ver o que acontece.';
        } else if (by === 'loja') {
            tone = 'success';
            text = 'Cancelado pela loja: não conta como falta.';
            creditText = credit();
        } else {
            canOverride = !p.within_notice_period;
            var overridden = canOverride && overrideCb && overrideCb.checked;
            if (p.within_notice_period || overridden) {
                tone = 'success';
                text = p.within_notice_period
                    ? 'Dentro do prazo (até ' + p.deadline_formatted + '): não conta como falta.'
                    : 'A cliente avisou dentro do prazo (registo feito depois): não conta como falta.';
                creditText = credit();
            } else {
                tone = 'danger';
                text = 'Fora do prazo (o limite era ' + p.deadline_formatted + '): conta como falta.';
                forfeitText = forfeit();
            }
        }
        setCancelMarcacaoTone(tone);
        show(statusEl, text);
        if (overrideWrap) overrideWrap.classList.toggle('d-none', !canOverride);
        show(creditEl, creditText);
        show(forfeitEl, forfeitText);
    }

    ['cancelMarcacaoByCliente', 'cancelMarcacaoByLoja', 'cancelMarcacaoNoticeOverride'].forEach(function (id) {
        var el = $id(id);
        if (el) el.addEventListener('change', renderCancelMarcacaoPolicy);
    });

    function loadCancelMarcacaoPolicyPreview(evId) {
        var loading = $id('cancelMarcacaoPolicyLoading');
        var statusEl = $id('cancelMarcacaoPolicyStatus');
        var creditEl = $id('cancelMarcacaoPolicyCredit');
        var forfeitEl = $id('cancelMarcacaoPolicyForfeit');
        window._cancelMarcacaoPreview = null;
        setCancelMarcacaoTone('neutral');
        if (loading) {
            loading.classList.remove('d-none');
            loading.textContent = 'A calcular…';
        }
        if (statusEl) statusEl.classList.add('d-none');
        if (creditEl) creditEl.classList.add('d-none');
        if (forfeitEl) forfeitEl.classList.add('d-none');

        fetch((C.urlEvents || '') + '/' + evId + '/cancellation-preview', {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
        })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (loading) loading.classList.add('d-none');
            if (!res.success || !res.preview) {
                resetCancelMarcacaoPolicyPreview('Não foi possível calcular a política.');
                return;
            }
            window._cancelMarcacaoPreview = res.preview;
            renderCancelMarcacaoPolicy();
        })
        .catch(function() {
            if (loading) loading.classList.add('d-none');
            resetCancelMarcacaoPolicyPreview('Erro ao carregar a política.');
        });
    }

    $id('agendaPendingRemarcacaoDismiss')?.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        agendaClearPendingRemarcacao();
    });
    $id('agendaPendingRemarcacaoOpen')?.addEventListener('click', function() {
        var pendingId = agendaGetPendingRemarcacaoClientId();
        if (!pendingId) {
            return;
        }
        openNovaMarcacaoFromToolbar(pendingId);
    });

    $id('cancelMarcacaoConfirmBtn').addEventListener('click', function() {
        var reasonSelect = $id('cancelMarcacaoReason');
        var preset = (reasonSelect.value || '').trim();
        if (!preset) {
            showToast('Selecione o motivo.', 'error');
            return;
        }
        var outraText = '';
        if (preset === 'Outra razão') {
            outraText = ($id('cancelMarcacaoOutraTexto').value || '').trim();
            if (!outraText) {
                showToast('Indique a razão.', 'error');
                return;
            }
        }
        var mode = ($id('cancelMarcacaoMode')?.value || 'cancelado').trim();
        var status = mode === 'faltou' ? 'faltou' : 'cancelado';
        var evId = $id('cancelMarcacaoEventId').value;
        if (!evId) return;
        var chosenReason = cancelMarcacaoSelectedReason();
        var isCorrection = !!(chosenReason && chosenReason.correction);
        if (status === 'cancelado' && !isCorrection && !cancelMarcacaoSelectedBy()) {
            showToast('Indique quem cancelou.', 'error');
            return;
        }
        var btn = $id('cancelMarcacaoConfirmBtn');
        var confirmDefault = status === 'faltou' ? 'Registar falta' : 'Cancelar marcação';
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>A guardar...';
        var payload = {
            status: status,
            cancellation_reason: preset,
            cancellation_outra_text: outraText || null,
            cancellation_notes: ($id('cancelMarcacaoNotes').value || '').trim() || null,
            cancellation_type: status,
            notify_client: status === 'cancelado' && $id('cancelMarcacaoNotifyClient').checked
        };
        if (status === 'cancelado' && !isCorrection) {
            payload.cancelled_by = cancelMarcacaoSelectedBy();
            payload.notice_override = payload.cancelled_by === 'cliente'
                && !!($id('cancelMarcacaoNoticeOverride') && $id('cancelMarcacaoNoticeOverride').checked);
        }
        fetch((C.urlEvents || '') + '/' + evId + '/status', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(payload)
        })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            btn.disabled = false;
            btn.innerHTML = confirmDefault;
            if (res.success) {
                window._cancelMarcacaoConfirmed = true;
                var cancelSwOn = $id('cancelAgendarNovaMarcacao');
                if (cancelSwOn && cancelSwOn.checked) {
                    agendaArmPendingRemarcacaoFromClient(
                        window._cancelMarcacaoClientId,
                        window._cancelMarcacaoClientName
                    );
                }
                var ev = typeof calendar !== 'undefined' ? calendar.getEventById(evId) : null;
                if (ev) ev.remove();
                bootstrap.Modal.getInstance($id('cancelMarcacaoModal'))?.hide();
                bootstrap.Offcanvas.getInstance($id('eventDetailEditModal'))?.hide();
                showToast(res.message || (status === 'faltou' ? 'Falta registada.' : 'Marcação cancelada.'), 'success');
            } else {
                showToast(res.message || 'Erro ao guardar.', 'error');
            }
        })
        .catch(function() {
            btn.disabled = false;
            btn.innerHTML = confirmDefault;
            showToast('Erro de ligação.', 'error');
        });
    });

    (function bindEventDetailConcluir() {
        var btn = $id('eventDetailConcluirBtn');
        if (!btn) return;
        btn.addEventListener('click', function() {
            var evId = eventDetailCurrentData && eventDetailCurrentData.id;
            if (!evId || btn.disabled) return;
            var original = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>A concluir...';
            fetch((C.urlEvents || '') + '/' + encodeURIComponent(evId) + '/status', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ status: 'completo' })
            })
                .then(function(r) { return r.json().catch(function() { return {}; }); })
                .then(function(res) {
                    btn.innerHTML = original;
                    btn.disabled = false;
                    if (res && res.success) {
                        bootstrap.Offcanvas.getInstance($id('eventDetailEditModal'))?.hide();
                        if (typeof calendar !== 'undefined' && calendar) calendar.refetchEvents();
                        showToast('Marcação concluída.', 'success');
                    } else {
                        showToast((res && res.message) || 'Não foi possível concluir a marcação.', 'error');
                    }
                })
                .catch(function() {
                    btn.innerHTML = original;
                    btn.disabled = false;
                    showToast('Erro de ligação.', 'error');
                });
        });
    })();

    $id('agendaDragConfirmSubmit').addEventListener('click', function() {
        if (!agendaDragPending) return;
        var p = agendaDragPending;
        var chk = $id('agendaDragConfirmNotify');
        var notify = chk && chk.checked && !chk.disabled;
        var btn = $id('agendaDragConfirmSubmit');
        var origText = 'Atualizar';
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + origText;

        if (p.kind === 'eventDetail') {
            var body = Object.assign({}, p.putPayload, { notify_client: !!notify });
            fetch((C.urlEvents || '') + '/' + p.eventId, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify(body)
            })
            .then(function(r) {
                return r.json().then(function(res) {
                    if (!r.ok) {
                        var msg = res.message || (res.errors ? Object.values(res.errors).flat().join(' ') : null) || 'Erro ao guardar.';
                        throw new Error(msg);
                    }
                    return res;
                });
            })
            .then(function(res) {
                btn.disabled = false;
                btn.textContent = origText;
                if (!res.success || !res.event) {
                    showToast(res.message || 'Erro ao guardar.', 'error');
                    return;
                }
                agendaDragConfirmSucceeded = true;
                agendaDragPending = null;
                bootstrap.Modal.getInstance($id('agendaDragConfirmModal')).hide();
                var ev = calendar.getEventById(p.eventId);
                if (ev && res.event) {
                    applyAgendaEventFromServer(ev, res.event);
                }
                // No fluxo com confirmação de notificação (agendaDragConfirm),
                // garantir re-sync completo para refletir a nova duração em tempo real.
                calendar.refetchEvents();
                eventDetailWasSaved = true;
                if (p.putPayload) {
                    eventDetailMarkPersistedSnapshot(p.putPayload);
                }
                eventDetailMergeCalendarEventFromSaveResponse(res);
                if (p.resumeAfterSave && eventDetailPendingActionAfterSave) {
                    eventDetailRunPendingActionAfterSave(res);
                } else {
                    eventDetailAutoSaveClosing = true;
                    bootstrap.Offcanvas.getInstance($id('eventDetailEditModal'))?.hide();
                }
                scheduleStackedEventClassRefresh();
            })
            .catch(function(err) {
                console.error('agendaDragConfirm eventDetail error', err);
                eventDetailPendingActionAfterSave = null;
                btn.disabled = false;
                btn.textContent = origText;
                var msg = (err && err.message && err.message.indexOf('Unexpected') === -1) ? err.message : 'Erro de ligação. Verifique os logs do servidor se o problema persistir.';
                showToast(msg, 'error');
            });
            return;
        }

        var bodyDrag = Object.assign({}, p.payload, { notify_client: !!notify });
        var url = (C.urlEvents || '') + '/' + p.eventId + '/update';
        fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf
            },
            body: JSON.stringify(bodyDrag)
        })
        .then(function(r) {
            if (!r.ok) throw new Error(agendaApiErrorMessage(r, null, 'Não foi possível processar o pedido.'));
            return r.json();
        })
        .then(function(res) {
            btn.disabled = false;
            btn.textContent = origText;
            if (!res.success) {
                showToast(res.message || 'Erro ao atualizar.', 'error');
                return;
            }
            agendaDragConfirmSucceeded = true;
            agendaDragPending = null;
            bootstrap.Modal.getInstance($id('agendaDragConfirmModal')).hide();
            var ev = calendar.getEventById(p.eventId);
            if (ev && res.event) {
                applyAgendaEventFromServer(ev, res.event);
                if (p.kind === 'drop' && p.payload.user_id !== undefined && p.info && p.info.newResource) {
                    var newColor = res.event.backgroundColor;
                    if (newColor == null && allResources && allResources.length) {
                        var resObj = allResources.find(function(r) { return String(r.id) === String(p.info.newResource.id); });
                        newColor = resObj && resObj.extendedProps ? resObj.extendedProps.color : null;
                    }
                    if (newColor) {
                        ev.setProp('backgroundColor', newColor);
                        var domEl = document.querySelector('[data-event-id="' + String(ev.id) + '"]');
                        if (domEl) domEl.style.setProperty('background-color', newColor, 'important');
                    }
                    if (typeof calendar.getResourceById === 'function' && typeof ev.setResources === 'function') {
                        var rr = calendar.getResourceById(String(p.payload.user_id));
                        if (rr) ev.setResources([rr]);
                    }
                }
            }
            scheduleStackedEventClassRefresh();
        })
        .catch(function(err) {
            console.error('agendaDragConfirm error', err);
            btn.disabled = false;
            btn.textContent = origText;
            showToast('Erro de ligação.', 'error');
        });
    });

    $id('agendaDragConfirmModal').addEventListener('shown.bs.modal', function() {
        var backs = document.querySelectorAll('.modal-backdrop');
        if (backs.length > 1) {
            backs[backs.length - 1].style.zIndex = '1070';
        }
    });

    $id('agendaDragConfirmModal').addEventListener('hidden.bs.modal', function() {
        var p = agendaDragPending;
        var succeeded = agendaDragConfirmSucceeded;
        agendaDragConfirmSucceeded = false;
        agendaDragPending = null;
        if (!succeeded) {
            eventDetailPendingActionAfterSave = null;
        }
        if (!succeeded && p && p.needsCalendarRevert && p.info && typeof p.info.revert === 'function') {
            p.info.revert();
            scheduleStackedEventClassRefresh();
        }
    });

    $id('cancelMarcacaoModal').addEventListener('hidden.bs.modal', function() {
        if (window._cancelMarcacaoConfirmed) return;
        var prev = window._cancelMarcacaoPreviousStatus;
        if (prev === undefined) return;
        eventDetailSyncStatusSelect(prev);
        window._cancelMarcacaoContext = null;
    });

    $id('eventDetailEditModal').addEventListener('hidden.bs.offcanvas', function() {
        agendaClinicalClosePanel('eventDetailOc');
        agendaClinicalResetState('eventDetailOc');
        if (typeof paymentModalIsLayerHost === 'function' && paymentModalIsLayerHost()) {
            paymentModalUnmountFromLayer();
        }
        if (!eventDetailWasSaved) {
            var evId = $id('eventDetailEditId')?.value;
            if (evId && eventDetailOriginalStartAt && eventDetailOriginalEndAt && typeof calendar !== 'undefined') {
                var ev = calendar.getEventById(evId);
                if (ev) {
                    ev.setStart(new Date(eventDetailOriginalStartAt));
                    ev.setEnd(new Date(eventDetailOriginalEndAt));
                }
            }
        }
        eventDetailWasSaved = false;
        eventDetailAutoSaveClosing = false;
        eventDetailAutoSaveInProgress = false;
        eventDetailDiscardClosing = false;
        eventDetailAbortOcHydrate();
        eventDetailSelectedClient = null;
        eventDetailSelectedServices = [];
        window._eventDetailPreviousClient = null;
        eventDetailOcTeardownUi();
        var eDetCan = $id('eventDetailClientCancelBtn');
        if (eDetCan) eDetCan.classList.add('d-none');
        eventDetailOriginalStartAt = null;
        eventDetailOriginalEndAt = null;
        agendaClearEventDeepLink();
        eventDetailOcClearDraftSnapshot();
    });

    // Antes de sair para a ficha do cliente: gravar data/hora/cliente + ?event= (iOS frequentemente faz reload ao voltar).
    document.addEventListener('click', function(e) {
        var a = e.target && e.target.closest
            ? e.target.closest(
                '#eventDetailOcClientProfileLink, #eventDetailOcClientProfileIconLink, #eventDetailOcClientProfileAvatarLink, #eventDetailOcClientMarcacoesLink'
            )
            : null;
        if (!a) return;
        var href = a.getAttribute('href');
        if (!href || href === '#') return;
        // Evita PUT do nome/campos a meio da navegação (Safari → "Load failed").
        eventDetailOcCancelInlineEditsWithoutSave();
        eventDetailOcPersistDraftSnapshot();
        var id = $id('eventDetailEditId') && $id('eventDetailEditId').value;
        if (id) agendaSetEventDeepLink(id);
    }, true);

    window.addEventListener('pagehide', function() {
        var modal = $id('eventDetailEditModal');
        if (!modal || !modal.classList.contains('show')) return;
        eventDetailOcCancelInlineEditsWithoutSave();
        eventDetailOcPersistDraftSnapshot();
        var id = $id('eventDetailEditId') && $id('eventDetailEditId').value;
        if (id) agendaSetEventDeepLink(id);
    });

    // Voltar da ficha do cliente (bfcache / tabs): repor Data/Hora e cliente se ficaram vazios.
    window.addEventListener('pageshow', function(ev) {
        if (ev.persisted || eventDetailOcVisibleDateTimeLooksEmpty() || eventDetailOcClientLooksEmpty()) {
            eventDetailOcScheduleRehydrateAfterReturn();
        }
        if (ev.persisted) {
            agendaSoftRefreshOnResume();
        }
    });
    document.addEventListener('visibilitychange', function() {
        if (document.visibilityState === 'visible') {
            eventDetailOcScheduleRehydrateAfterReturn();
            agendaSoftRefreshOnResume();
            agendaVersionPingStart();
            agendaVersionPingTick();
        } else {
            agendaVersionPingStop();
        }
    });
    window.addEventListener('focus', function() {
        agendaSoftRefreshOnResume();
    });

    // Mesma tab: primeiro gesto após idle real (≥ 2 min) → soft refresh (antes do clique numa marcação).
    ['mousemove', 'pointerdown', 'keydown', 'touchstart'].forEach(function(evtName) {
        document.addEventListener(evtName, agendaSoftRefreshOnUserGesture, { passive: true, capture: true });
    });

    if (document.visibilityState === 'visible') {
        agendaVersionPingStart();
        agendaVersionPingTick();
    }
});
