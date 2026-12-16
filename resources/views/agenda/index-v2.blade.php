{{-- Agenda v2: cópia de index.blade.php + agenda-v2.css/js (offcanvas mobile em bottom sheet). Manter sincronizado com index.blade.php. --}}
@extends('partials.layouts.main')
@section('title', 'Agenda | Beauty CRM')
@section('css')
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/fullcalendar-scheduler@6.1.15/index.global.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/intl-tel-input@23.8.1/build/css/intlTelInput.css">
    <link href="{{ asset('template/vendor/remixicon/remixicon.css') }}" rel="stylesheet">
    <link rel="stylesheet" href="{{ static_asset('template/css/agenda.css') }}">
    <link rel="stylesheet" href="{{ asset('template/css/agenda-v2.css') }}?v={{ file_exists(public_path('template/css/agenda-v2.css')) ? filemtime(public_path('template/css/agenda-v2.css')) : time() }}">
<link rel="stylesheet" href="{{ static_asset('template/css/clinical-sheet.css') }}">
    <link rel="stylesheet" href="{{ asset('template/css/payment-pos-modal.css') }}?v={{ file_exists(public_path('template/css/payment-pos-modal.css')) ? filemtime(public_path('template/css/payment-pos-modal.css')) : time() }}">
    <link rel="stylesheet" href="{{ asset('template/css/client-tags.css') }}?v={{ file_exists(public_path('template/css/client-tags.css')) ? filemtime(public_path('template/css/client-tags.css')) : time() }}">
    <style>
        body.crm-privacy-locked .agenda-oc-client-profile-btn,
        body.crm-privacy-locked #agendaOcClientProfileLink,
        body.crm-privacy-locked #agendaOcClientMarcacoesLink,
        body.crm-privacy-locked #agendaOcClientProfileEditBtn,
        body.crm-privacy-locked #eventDetailOcClientProfileLink,
        body.crm-privacy-locked #eventDetailOcClientMarcacoesLink,
        body.crm-privacy-locked #eventDetailOcClientProfileEditBtn,
        body.crm-privacy-locked #eventDetailActivityLogWrap {
            display: none !important;
        }
    </style>
@endsection
@section('content')
<div class="row g-0">
    <div class="col-12 p-0">
        <div class="card border-0 shadow-none">
            <div class="card-body p-0">
                <!-- Âncora invisível para o Flatpickr ao clicar no título da data na toolbar -->
                <input type="text" id="agendaToolbarDatePicker" class="visually-hidden" tabindex="-1" autocomplete="off" aria-hidden="true">
                <div id="calendar"></div>
            </div>
        </div>
    </div>
</div>

{{-- Atalho pós-pagamento / Faltou-Cancelar: remarcar o mesmo cliente --}}
<div id="agendaPendingRemarcacaoCard" class="agenda-pending-remarcacao-card d-none" role="status" aria-live="polite" hidden>
    <button type="button" class="agenda-pending-remarcacao-card__dismiss" id="agendaPendingRemarcacaoDismiss" aria-label="Fechar atalho de remarcação" title="Fechar">
        <i class="ph ph-x" aria-hidden="true"></i>
    </button>
    <button type="button" class="agenda-pending-remarcacao-card__body" id="agendaPendingRemarcacaoOpen" title="Nova marcação para este cliente">
        <span class="agenda-pending-remarcacao-card__title">
            <span class="agenda-pending-remarcacao-card__eyebrow">Nova marcação para</span>
            <span class="agenda-pending-remarcacao-card__name" id="agendaPendingRemarcacaoClientName">—</span>
        </span>
        <span class="agenda-pending-remarcacao-card__hint">Escolha o dia e a hora na agenda — o cliente fica já selecionado.</span>
    </button>
</div>

<!-- Nova marcação: offcanvas lateral (mesmo shell / footer / close do detalhe) -->
<div class="offcanvas offcanvas-end agenda-marcacao-test-offcanvas agenda-marcacao-test-offcanvas--wide event-detail-offcanvas--no-header" tabindex="-1" id="agendaMarcacaoTestOffcanvas" aria-labelledby="agendaMarcacaoTestOffcanvasLabel" data-bs-scroll="true">
    <span class="visually-hidden" id="agendaMarcacaoTestOffcanvasLabel">Nova marcação</span>
    <button type="button" class="btn-close event-detail-oc-close" data-bs-dismiss="offcanvas" data-agenda-oc-close aria-label="Fechar"></button>
    <div class="offcanvas-body agenda-oc-offcanvas-body">
        <form id="agendaMarcacaoTestForm" class="agenda-oc-test-form agenda-oc-shell" autocomplete="off" novalidate>
            <div class="agenda-oc-shell__grid">
                <div class="agenda-oc-split__client">
                    @include('agenda.partials.oc-client-picker', ['prefix' => 'agendaOc'])
                    @include('agenda.partials.oc-client-selected-panel', ['prefix' => 'agendaOc'])
                </div>
                <div class="agenda-oc-shell__right">
                    <div class="agenda-oc-shell__right-body">
                        @include('agenda.partials.oc-status-select', ['prefix' => 'agendaOc', 'withTerminal' => false])
                        <div class="agenda-oc-field agenda-oc-schedule-row">
                            <div class="mb-2 d-none" id="agendaOcHorarioAvisoWrap">
                                <div class="alert alert-warning mb-0 py-2 small" id="agendaOcHorarioAviso" role="alert">
                                    <i class="ph ph-warning-circle me-1"></i>
                                    Horário fora do período habitual da loja ({{ $storeHoursLabel ?? '09:00–20:00' }}) ou do membro. Pode guardar na mesma, se for excecional.
                                </div>
                            </div>
                            <div class="agenda-oc-schedule-row__grid">
                                <div class="agenda-oc-schedule-row__date">
                                    <label class="form-label fw-semibold" for="agendaOcDate">Data</label>
                                    <input type="text" id="agendaOcDate" class="form-control" placeholder="Selecionar data">
                                </div>
                                <div class="agenda-oc-schedule-row__time">
                                    <label class="form-label fw-semibold" for="agendaOcTime">Hora</label>
                                    <select id="agendaOcTime" class="form-select"></select>
                                </div>
                            </div>
                        </div>
                        <div class="agenda-oc-field agenda-oc-field--member">
                            <label class="form-label fw-semibold" for="agendaOcMember">Prestador(a) do serviço</label>
                            <select id="agendaOcMember" class="form-select form-select-sm">
                                <option value="">Selecionar</option>
                            </select>
                        </div>
                        <div class="agenda-oc-field agenda-oc-field--services">
                            <div class="d-flex align-items-center justify-content-between gap-2 mb-1 agenda-oc-services-head">
                                <label class="form-label fw-semibold mb-0" for="agendaOcService">Serviços</label>
                                <div id="agendaOcAddMoreServicesWrap" class="d-none flex-shrink-0">
                                    <button type="button" id="agendaOcAddMoreServicesBtn" class="btn btn-link btn-sm px-0 text-decoration-none agenda-oc-add-services-btn d-inline-flex align-items-center gap-1">
                                        <i class="ph ph-plus" aria-hidden="true"></i>
                                        <span>Adicionar serviços</span>
                                    </button>
                                </div>
                            </div>
                            <div id="agendaOcServiceSelectWrap">
                                <select id="agendaOcService" class="form-select form-select-sm" disabled>
                                    <option value="">Escolha primeiro o prestador(a)</option>
                                </select>
                            </div>
                            <div id="agendaOcSelectedServicesList" class="mt-2 d-none"></div>
                            <div class="event-detail-services-total mt-2 d-none" id="agendaOcTotalRow">
                                <div class="event-detail-total-line" id="agendaOcTotalLeft">
                                    <span class="event-detail-total-line__part" id="agendaOcTotalMain">
                                        <span class="small text-muted">Total:</span>
                                        <span class="fw-semibold text-body" id="agendaOcTotalPrice">0,00 €</span>
                                    </span>
                                </div>
                            </div>
                        </div>
                        @include('agenda.partials.oc-visit-notes', ['prefix' => 'agendaOc'])
                    </div>
                    <div class="agenda-marcacao-test-offcanvas-footer border-top" id="agendaOcOffcanvasFooter">
                        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between w-100 event-detail-oc-footer-actions">
                            <small id="agendaOcPastStartHint" class="text-danger d-none mb-0">Não é possível criar marcações no passado.</small>
                            <div class="d-flex flex-wrap gap-2 align-items-center ms-auto">
                                <button type="button" class="btn btn-light" data-bs-dismiss="offcanvas" data-agenda-oc-close>Cancelar</button>
                                <button type="submit" class="btn btn-primary event-detail-footer-save-btn" id="agendaOcSubmit" form="agendaMarcacaoTestForm">Criar marcação</button>
                            </div>
                        </div>
                    </div>
                    @include('agenda.partials.oc-clinical-panel', ['prefix' => 'agendaOc'])
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Quick menu popup (ao clicar numa célula) - mesmo aspeto do quick access da navbar -->
<div id="agendaQuickMenu" role="menu" aria-label="Opções"></div>

<!-- Quickview do evento (ao passar o rato por cima do evento) -->
<div id="agendaEventQuickview" role="tooltip" aria-label="Detalhe do evento" class="agenda-event-quickview"></div>

<!-- Modal: confirmar arrastar/redimensionar marcação (avisar cliente) -->
<div class="modal fade" id="agendaDragConfirmModal" tabindex="-1" aria-labelledby="agendaDragConfirmModalLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header pb-3">
                <h4 class="modal-title mb-0 fw-semibold" id="agendaDragConfirmModalLabel">Confirmar alteração</h4>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="agendaDragConfirmNotify">
                    <label class="form-check-label" for="agendaDragConfirmNotify">Avisar cliente da mudança da marcação</label>
                </div>
                <p class="small text-muted mb-2">
                    Enviar uma mensagem a <strong id="agendaDragConfirmClientName">…</strong> a avisar que a marcação foi alterada.
                </p>
                <p class="small text-warning mb-0 d-none" id="agendaDragConfirmNoEmail">Este cliente não tem email válido; não será enviada mensagem.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal" id="agendaDragConfirmCancel">Cancelar</button>
                <button type="button" class="btn btn-primary" id="agendaDragConfirmSubmit">Atualizar</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: alterações não guardadas (fechar offcanvas de editar marcação) -->
<div class="modal fade" id="eventDetailUnsavedChangesModal" tabindex="-1" aria-labelledby="eventDetailUnsavedChangesModalLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header pb-3">
                <h4 class="modal-title mb-0 fw-semibold" id="eventDetailUnsavedChangesModalLabel">Alterações não guardadas</h4>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <p class="mb-0">Atenção, existem alterações não guardadas. Deseja continuar?</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" id="eventDetailUnsavedDiscardBtn">Continuar sem guardar</button>
                <button type="button" class="btn btn-primary" id="eventDetailUnsavedSaveBtn">Guardar alterações</button>
            </div>
        </div>
    </div>
</div>

<!-- Quick menu: editar duração/preço do serviço (offcanvas detalhe da marcação) -->
<div id="novaMarcacaoEditServiceQuickMenu" role="dialog" aria-label="Alterar opções do serviço"></div>
<!-- Quick menu: adicionar extra (offcanvas detalhe da marcação) -->
<div id="eventDetailAddExtrasQuickMenu" role="dialog" aria-label="Adicionar extra" class="nova-marcacao-quick-menu-extras" style="position: absolute;"></div>

<!-- Modal: Tempo pessoal (criar/editar) -->
<div class="modal fade" id="tempoPessoalModal" tabindex="-1" aria-labelledby="tempoPessoalModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header pb-3 d-flex align-items-center justify-content-between">
                <h4 class="modal-title mb-0 fw-semibold" id="tempoPessoalModalLabel">Tempo pessoal</h4>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <form id="tempoPessoalForm">
                <input type="hidden" id="tempoPessoalEventId" name="event_id">
                <input type="hidden" id="tempoPessoalStart" name="start_at">
                <input type="hidden" id="tempoPessoalEnd" name="end_at">
                <div class="modal-body">
                    <div class="alert alert-info d-none" id="tempoPessoalPastReadonlyHint" role="alert">
                        <i class="ph ph-info me-1"></i>
                        Tempo pessoal passado — apenas visualização. Não é possível editar nem eliminar.
                    </div>
                    <div class="alert alert-warning d-none" id="tempoPessoalHorarioAviso" role="alert">
                        <i class="ph ph-warning-circle me-1"></i>
                        Horário fora do período habitual da loja ({{ $storeHoursLabel ?? '09:00–20:00' }}) ou do membro. Pode guardar na mesma, se for excecional.
                    </div>
                    <div class="alert alert-danger d-none" id="tempoPessoalPastStartHint" role="alert">
                        <i class="ph ph-warning-circle me-1"></i>
                        Não é possível criar tempos pessoais no passado.
                    </div>
                    <div class="mb-3">
                        <label class="form-label d-block">Tipo de tempo pessoal</label>
                        <div class="tempo-pessoal-type-toggle-wrapper" role="group" id="tempoPessoalTypeToggleGroup">
                            @foreach($personalTimeTypes ?? [] as $pt)
                            <button type="button" class="tempo-pessoal-type-card btn border rounded-2 {{ $loop->first ? 'active' : '' }}" data-id="{{ $pt->id }}" data-duration="{{ $pt->duration }}" data-name="{{ $pt->name }}" title="{{ $pt->name }} · {{ $pt->formatted_duration }}">
                                <i class="ph {{ $pt->icon }} tempo-pessoal-type-card-icon"></i>
                                <span class="fw-semibold tempo-pessoal-type-card-name">{{ $pt->name }}</span>
                                <span class="text-muted small tempo-pessoal-type-card-duration">{{ $pt->formatted_duration }}</span>
                            </button>
                            @endforeach
                            <button type="button" class="tempo-pessoal-type-card btn border rounded-2 {{ empty($personalTimeTypes) || count($personalTimeTypes) === 0 ? 'active' : '' }}" data-id="" data-duration="60" data-name="Outro" data-is-custom="1" title="Outro · 1h">
                                <i class="ph ph-pencil tempo-pessoal-type-card-icon"></i>
                                <span class="fw-semibold tempo-pessoal-type-card-name">Outro</span>
                                <span class="text-muted small tempo-pessoal-type-card-duration">1h</span>
                            </button>
                        </div>
                        <input type="hidden" id="tempoPessoalTipo" name="personal_time_type_id" value="{{ ($personalTimeTypes ?? collect())->first()?->id ?? '' }}">
                    </div>
                    <div class="mb-3 d-none" id="tempoPessoalTituloWrap">
                        <label for="tempoPessoalTitulo" class="form-label">Título do Tempo Pessoal</label>
                        <input type="text" class="form-control" id="tempoPessoalTitulo" name="title" maxlength="255" placeholder="Escreva o título...">
                    </div>
                    <div class="mb-3">
                        <label for="tempoPessoalDateToggle" class="form-label">Data</label>
                        <div class="dropdown w-100">
                            <span class="form-control dropdown-toggle d-flex align-items-center text-start" id="tempoPessoalDateToggle" data-bs-toggle="dropdown" aria-expanded="false" role="button" style="cursor: pointer">…</span>
                            <div class="dropdown-menu dropdown-menu-start p-0" id="tempoPessoalDateDropdownMenu">
                                <div class="picker-inline-wrapper" id="tempoPessoalDatePickerWrap"></div>
                            </div>
                        </div>
                        <input type="hidden" id="tempoPessoalDateInput">
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="tempoPessoalStartTimeToggle" class="form-label">Hora de início</label>
                            <div class="dropdown w-100">
                                <span class="form-control dropdown-toggle d-flex align-items-center text-start" id="tempoPessoalStartTimeToggle" data-bs-toggle="dropdown" aria-expanded="false" role="button" style="cursor: pointer">…</span>
                                <div class="dropdown-menu dropdown-menu-start p-0 w-100" id="tempoPessoalStartTimeDropdownMenu">
                                    <div class="tempo-pessoal-time-options agenda-time-options-scroll"></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6">
                            <label for="tempoPessoalEndTimeToggle" class="form-label">Hora de fim</label>
                            <div class="dropdown w-100">
                                <span class="form-control dropdown-toggle d-flex align-items-center text-start" id="tempoPessoalEndTimeToggle" data-bs-toggle="dropdown" aria-expanded="false" role="button" style="cursor: pointer">…</span>
                                <div class="dropdown-menu dropdown-menu-start p-0 w-100" id="tempoPessoalEndTimeDropdownMenu">
                                    <div class="tempo-pessoal-end-time-options agenda-time-options-scroll"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="tempoPessoalMembro" class="form-label">Membro</label>
                        <select class="form-select" id="tempoPessoalMembro" name="user_id">
                            @if(auth()->user()->isAdmin() || auth()->user()->isRececao())
                                <option value="">Selecionar membro</option>
                                @foreach($users as $u)
                                    @if($u->id !== auth()->id() && $u->role !== \App\Models\User::ROLE_ADMIN)
                                        <option value="{{ $u->id }}">{{ $u->name }}</option>
                                    @endif
                                @endforeach
                            @else
                                <option value="{{ auth()->id() }}">{{ auth()->user()->name }}</option>
                            @endif
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="tempoPessoalDescricao" class="form-label">Descrição</label>
                        <textarea class="form-control" id="tempoPessoalDescricao" name="description" rows="2" placeholder="Observações..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-danger btn-sm me-auto" id="tempoPessoalDeleteBtn" style="display: none;">Eliminar</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary" id="tempoPessoalSubmitBtn">Guardar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: Faltou / Cancelar marcação -->
<div class="modal fade" id="cancelMarcacaoModal" tabindex="-1" aria-labelledby="cancelMarcacaoModalLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header pb-3">
                <h4 class="modal-title mb-0 fw-semibold" id="cancelMarcacaoModalLabel">Cancelar marcação</h4>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="cancelMarcacaoEventId" value="">
                <input type="hidden" id="cancelMarcacaoMode" value="cancelado">
                <div class="mb-3">
                    <label for="cancelMarcacaoReason" class="form-label">Razão <span class="text-danger">*</span></label>
                    <select class="form-select w-100" id="cancelMarcacaoReason" required>
                        <option value="">Selecionar razão</option>
                    </select>
                </div>
                <div id="cancelMarcacaoOutraWrap" class="mb-3 d-none">
                    <label for="cancelMarcacaoOutraTexto" class="form-label">Indique a razão <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="cancelMarcacaoOutraTexto" rows="2" placeholder="Escreva a razão..."></textarea>
                </div>
                <div class="mb-3">
                    <label for="cancelMarcacaoNotes" class="form-label">Notas (opcional)</label>
                    <textarea class="form-control" id="cancelMarcacaoNotes" rows="2" maxlength="1000" placeholder="Observações internas..."></textarea>
                </div>
                <div class="form-check mb-3" id="cancelMarcacaoNotifyWrap">
                    <input class="form-check-input" type="checkbox" id="cancelMarcacaoNotifyClient">
                    <label class="form-check-label" for="cancelMarcacaoNotifyClient" id="cancelMarcacaoNotifyClientLabel">Avisar cliente do cancelamento</label>
                </div>
                <div class="mb-3 d-none" id="cancelAgendarNovaMarcacaoWrap">
                    <div class="d-flex align-items-center justify-content-between gap-3">
                        <label class="fw-semibold mb-0" for="cancelAgendarNovaMarcacao">Agendar nova marcação</label>
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="cancelAgendarNovaMarcacao">
                        </div>
                    </div>
                    <p class="small text-muted mb-0 mt-1">Após concluir, fica um atalho para marcar de novo com o mesmo cliente.</p>
                </div>
                <div class="mb-3" id="cancelMarcacaoByWrap">
                    <label class="form-label d-block">Quem cancelou?</label>
                    <div class="d-flex flex-wrap gap-3">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="cancelMarcacaoBy" id="cancelMarcacaoByCliente" value="cliente" checked>
                            <label class="form-check-label" for="cancelMarcacaoByCliente">Cliente</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="cancelMarcacaoBy" id="cancelMarcacaoByLoja" value="loja">
                            <label class="form-check-label" for="cancelMarcacaoByLoja">Loja</label>
                        </div>
                    </div>
                    <p class="small text-muted mb-0 mt-1">Se foi a loja a cancelar, não conta como falta e o valor pago volta em créditos.</p>
                </div>
                <div class="border rounded p-3 bg-light" id="cancelMarcacaoPolicyBlock">
                    <h6 class="nova-marcacao-section-title mb-2">Política de cancelamento</h6>
                    <div class="mb-0">
                        <span class="text-muted">Total da marcação:</span>
                        <strong id="cancelMarcacaoTotalPrice" class="ms-1">0,00 €</strong>
                    </div>
                    <p class="small text-muted mb-0" id="cancelMarcacaoPolicyLoading">A calcular…</p>
                    <p class="small mb-0 d-none" id="cancelMarcacaoPolicyStatus"></p>
                    <div class="form-check mt-2 mb-0 d-none" id="cancelMarcacaoNoticeOverrideWrap">
                        <input class="form-check-input" type="checkbox" id="cancelMarcacaoNoticeOverride">
                        <label class="form-check-label small" for="cancelMarcacaoNoticeOverride">A cliente avisou dentro do prazo (o cancelamento só está a ser registado agora)</label>
                    </div>
                    <p class="small text-muted mb-0 mt-2 d-none" id="cancelMarcacaoPolicyCredit"></p>
                    <p class="small text-danger mb-0 mt-2 d-none" id="cancelMarcacaoPolicyForfeit"></p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal" id="cancelMarcacaoDismissBtn">Fechar</button>
                <button type="button" class="btn btn-danger" id="cancelMarcacaoConfirmBtn">Cancelar marcação</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Anular fatura (pagamento em loja) -->
<div class="modal fade" id="revertSaleModal" tabindex="-1" aria-labelledby="revertSaleModalLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header pb-3">
                <h4 class="modal-title mb-0 fw-semibold" id="revertSaleModalLabel">Anular fatura</h4>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="revertSaleId" value="">
                <p class="text-muted mb-3" id="revertSaleImpactText">Será gerada uma nota de crédito. A fatura de pré-pagamento mantém-se. A marcação continua paga; depois pode emitir uma nova fatura final (ex.: corrigir NIF).</p>
                <div class="mb-0">
                    <label for="revertSaleReason" class="form-label">Razão da anulação</label>
                    <textarea class="form-control" id="revertSaleReason" rows="3" maxlength="1000" placeholder="Ex.: cliente pediu NIF na fatura final, erro no documento, etc."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-danger" id="revertSaleConfirmBtn">Anular fatura</button>
            </div>
        </div>
    </div>
</div>

<!-- Offcanvas: Ver/Editar marcação (estrutura igual à nova marcação: cliente, serviços, profissional, data, notas) -->
<div class="offcanvas offcanvas-end agenda-marcacao-test-offcanvas agenda-marcacao-test-offcanvas--wide event-detail-offcanvas--no-header" tabindex="-1" id="eventDetailEditModal" aria-labelledby="eventDetailEditOffcanvasLabel" data-bs-scroll="true">
    <span class="visually-hidden" id="eventDetailEditOffcanvasLabel">Detalhe da marcação</span>
    <button type="button" class="btn-close event-detail-oc-close" data-bs-dismiss="offcanvas" aria-label="Fechar"></button>
    <div id="eventDetailEditPanel" class="offcanvas-body agenda-oc-offcanvas-body">
        <form id="eventDetailEditForm" class="agenda-oc-test-form agenda-oc-shell" autocomplete="off" novalidate>
            <input type="hidden" id="eventDetailEditId" name="event_id">
            <input type="hidden" id="eventDetailEditUserId" name="user_id">
            <input type="hidden" id="eventDetailEditStart" name="start_at">
            <input type="hidden" id="eventDetailEditEnd" name="end_at">
            <div class="agenda-oc-shell__grid" id="eventDetailOcMarcacaoSection">
                <div class="agenda-oc-split__client">
                    @include('agenda.partials.oc-client-picker', ['prefix' => 'eventDetailOc'])
                    @include('agenda.partials.oc-client-selected-panel', ['prefix' => 'eventDetailOc'])
                </div>
                <div class="agenda-oc-shell__right">
                    <div class="agenda-oc-shell__right-body">
                        <div id="eventDetailVisitLeadBlock" class="d-none mb-3"></div>
                        <div id="eventDetailOcBookingFields">
                            @include('agenda.partials.oc-status-select', [
                                'prefix' => 'eventDetail',
                                'withTerminal' => true,
                                'withSourceBadge' => true,
                            ])
                            <div class="agenda-oc-field agenda-oc-schedule-row">
                                <div class="mb-2 d-none" id="eventDetailHorarioAvisoWrap">
                                    <div class="alert alert-warning mb-0 py-2 small" id="eventDetailHorarioAviso" role="alert">
                                        <i class="ph ph-warning-circle me-1"></i>
                                        Horário fora do período habitual da loja ({{ $storeHoursLabel ?? '09:00–20:00' }}) ou do membro. Pode guardar na mesma, se for excecional.
                                    </div>
                                </div>
                                <div class="agenda-oc-schedule-row__grid">
                                    <div class="agenda-oc-schedule-row__date">
                                        <label class="form-label fw-semibold" for="eventDetailOcDate">Data</label>
                                        <input type="text" id="eventDetailOcDate" class="form-control" placeholder="Selecionar data" autocomplete="off">
                                    </div>
                                    <div class="agenda-oc-schedule-row__time">
                                        <label class="form-label fw-semibold" for="eventDetailOcTime">Hora</label>
                                        <select id="eventDetailOcTime" class="form-select"></select>
                                    </div>
                                </div>
                            </div>
                            <div class="agenda-oc-field agenda-oc-field--member">
                                <label class="form-label fw-semibold" for="eventDetailOcMember">Prestador(a) do serviço</label>
                                <select id="eventDetailOcMember" class="form-select form-select-sm">
                                    <option value="">Selecionar</option>
                                </select>
                            </div>
                            <div class="agenda-oc-field agenda-oc-field--services">
                                <div class="d-flex align-items-center justify-content-between gap-2 mb-1 agenda-oc-services-head">
                                    <label class="form-label fw-semibold mb-0" for="eventDetailOcService">Serviços</label>
                                    <div id="eventDetailOcAddMoreServicesWrap" class="d-none flex-shrink-0">
                                        <button type="button" id="eventDetailOcAddMoreServicesBtn" class="btn btn-link btn-sm px-0 text-decoration-none agenda-oc-add-services-btn d-inline-flex align-items-center gap-1">
                                            <i class="ph ph-plus" aria-hidden="true"></i>
                                            <span>Adicionar serviços</span>
                                        </button>
                                    </div>
                                </div>
                                <div id="eventDetailOcServiceSelectWrap">
                                    <select id="eventDetailOcService" class="form-select form-select-sm" disabled>
                                        <option value="">Escolha primeiro o prestador(a)</option>
                                    </select>
                                </div>
                                <div id="eventDetailOcSelectedServicesList" class="mt-2 d-none"></div>
                                <div id="eventDetailOcFeesList" class="mt-2 d-none"></div>
                                <div class="event-detail-services-total mt-2" id="eventDetailTotalRow">
                                    <div class="event-detail-total-line" id="eventDetailTotalLeft">
                                        <span class="event-detail-total-line__part d-none small text-muted" id="eventDetailReservaSummary">
                                            <span id="eventDetailReservaSummaryText">Pré-pagamento <span class="fw-semibold text-body" id="eventDetailReservaAmount">0,00 €</span> &bull; Falta pagar <span class="fw-semibold text-body" id="eventDetailFaltaPagarAmount">0,00 €</span></span>
                                        </span>
                                        <span class="event-detail-total-line__part d-none small text-muted" id="eventDetailPagoSummary">
                                            <span id="eventDetailPagoSummaryText">Pré-pagamento <span class="fw-semibold text-body" id="eventDetailReservaAmountPaid">0,00 €</span> &bull; Pagamento final <span class="fw-semibold text-body" id="eventDetailPagoAmount">0,00 €</span></span>
                                        </span>
                                        <span class="event-detail-total-line__part" id="eventDetailTotalMain">
                                            <span class="small text-muted">Total:</span>
                                            <span class="fw-semibold text-body" id="eventDetailTotalPrice">0,00 €</span>
                                        </span>
                                    </div>
                                </div>
                            </div>
                            @include('agenda.partials.oc-visit-notes', ['prefix' => 'eventDetailOc'])
                        </div>
                    </div>
                    <div class="agenda-marcacao-test-offcanvas-footer border-top" id="eventDetailOffcanvasFooter">
                        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between w-100 event-detail-oc-footer-actions" id="eventDetailFooterActionsRow">
                            <div class="d-flex flex-wrap gap-2 align-items-center" id="eventDetailPaymentWrap">
                                <div class="dropup d-none" id="eventDetailPaymentDropup">
                                    <button class="btn btn-success dropdown-toggle" type="button" id="eventDetailPaymentDropupToggle" data-bs-toggle="dropdown" aria-expanded="false">
                                        Pagamento
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end event-detail-payment-menu" aria-labelledby="eventDetailPaymentDropupToggle" id="eventDetailPaymentDropupMenu">
                                        <li class="d-none" id="eventDetailPayMenuConcluirLi">
                                            <button type="button" class="dropdown-item d-flex justify-content-between align-items-center gap-3 event-detail-pay-menu-item--primary" id="eventDetailConcluirBtn">
                                                <span class="d-flex flex-column align-items-start text-start min-w-0">
                                                    <span>Concluir</span>
                                                    <span class="small text-muted" id="eventDetailConcluirHint">Pré-pagamento feito a 100%</span>
                                                    <span class="small text-muted event-detail-pay-day-hint d-none" id="eventDetailConcluirDayHint">Só disponível no dia da marcação</span>
                                                </span>
                                                <i class="ph ph-check-circle" aria-hidden="true"></i>
                                            </button>
                                        </li>
                                        <li class="d-none" id="eventDetailPayMenuReservaLi">
                                            <button type="button" class="dropdown-item d-flex justify-content-between align-items-center gap-3" id="eventDetailReservaBtn" data-payment-flow-label="Pré-pagamento">
                                                <span>Pré-pagamento</span>
                                                <span class="small fw-semibold text-nowrap" id="eventDetailReservaMenuAmount">0,00 €</span>
                                            </button>
                                        </li>
                                        <li class="d-none" id="eventDetailPayMenuDividerLi"><hr class="dropdown-divider"></li>
                                        <li class="d-none" id="eventDetailPayMenuSimpleLi">
                                            <button type="button" class="dropdown-item d-flex justify-content-between align-items-center gap-3 event-detail-pay-menu-item--primary" id="eventDetailPaymentBtn" data-payment-flow-label="Pagamento final">
                                                <span class="d-flex flex-column align-items-start text-start min-w-0">
                                                    <span id="eventDetailPaymentBtnLabel">Pagamento final</span>
                                                    <span class="small text-muted event-detail-pay-day-hint d-none" id="eventDetailPaymentBtnDayHint">Só disponível no dia da marcação</span>
                                                </span>
                                                <span class="small fw-bold text-nowrap" id="eventDetailPaymentBtnAmount">0,00 €</span>
                                            </button>
                                        </li>
                                        <li class="d-none" id="eventDetailPayMenuCurrentLi">
                                            <button type="button" class="dropdown-item d-flex justify-content-between align-items-center gap-3 event-detail-pay-menu-item--primary" id="eventDetailPayCurrentBtn" data-payment-flow-label="Pagamento final">
                                                <span class="d-flex flex-column align-items-start text-start min-w-0">
                                                    <span>Pagar esta marcação</span>
                                                    <span class="small text-muted event-detail-pay-day-hint d-none" id="eventDetailPayCurrentDayHint">Só disponível no dia da marcação</span>
                                                </span>
                                                <span class="small fw-bold text-nowrap" id="eventDetailPayCurrentAmount">0,00 €</span>
                                            </button>
                                        </li>
                                        <li class="d-none" id="eventDetailPayMenuAllLi">
                                            <button type="button" class="dropdown-item d-flex justify-content-between align-items-center gap-3" id="eventDetailPayAllBtn" data-payment-flow-label="Pagar todas do dia">
                                                <span class="d-flex flex-column align-items-start text-start min-w-0">
                                                    <span>Pagar todas do dia</span>
                                                    <span class="small text-muted event-detail-pay-day-hint d-none" id="eventDetailPayAllDayHint">Só disponível no dia da marcação</span>
                                                </span>
                                                <span class="small fw-semibold text-nowrap" id="eventDetailPayAllAmount">0,00 €</span>
                                            </button>
                                        </li>
                                    </ul>
                                </div>
                                <button type="button" class="btn btn-outline-success d-none" id="eventDetailOpenCashRegisterBtn" data-crm-cash-register-trigger="open" data-crm-cash-register-fixed="open">
                                    <span class="event-detail-pay-btn-label event-detail-pay-btn-label--long">Abrir caixa</span>
                                    <span class="event-detail-pay-btn-label event-detail-pay-btn-label--short">Caixa</span>
                                </button>
                                <div class="dropup d-none event-detail-paid-dropup" id="eventDetailPagoBadge">
                                    <button type="button" class="event-detail-paid-badge event-detail-paid-toggle dropdown-toggle" id="eventDetailPagoToggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Pago — opções">
                                        <i class="ph ph-check" aria-hidden="true"></i>
                                        <span>Pago</span>
                                    </button>
                                    <ul class="dropdown-menu event-detail-payment-menu" aria-labelledby="eventDetailPagoToggle">
                                        <li>
                                            <button type="button" class="dropdown-item d-flex justify-content-between align-items-center gap-3" id="eventDetailPaymentDetailsBtn">
                                                <span>Ver pagamento</span>
                                                <i class="ph ph-receipt" aria-hidden="true"></i>
                                            </button>
                                        </li>
                                        @if(auth()->user()->canAnnulPayments())
                                        <li><hr class="dropdown-divider"></li>
                                        <li>
                                            <button type="button" class="dropdown-item d-flex justify-content-between align-items-center gap-3 text-danger" id="eventDetailAnnulPaymentBtn">
                                                <span>Anular pagamento</span>
                                                <i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i>
                                            </button>
                                        </li>
                                        @endif
                                    </ul>
                                </div>
                                <div class="d-none d-flex flex-wrap gap-1 align-items-center" id="eventDetailFaturasWrap"></div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 align-items-center ms-auto" id="eventDetailFooterRightActions">
                                @if(auth()->user()->isAdmin())
                                <div class="d-none" id="eventDetailActivityLogWrap">
                                    <button type="button" class="btn btn-light event-detail-history-btn" id="eventDetailViewLogsBtn" title="Ver histórico de alterações" aria-label="Ver histórico de alterações">
                                        <i class="ph ph-clock-counter-clockwise" aria-hidden="true"></i>
                                    </button>
                                </div>
                                @endif
                                <button type="submit" class="btn btn-primary event-detail-footer-save-btn" id="eventDetailSaveBtn" form="eventDetailEditForm" aria-label="Guardar alterações" title="Guardar alterações">
                                    <span class="event-detail-header-save-label event-detail-header-save-label--long">Guardar alterações</span>
                                    <span class="event-detail-header-save-label event-detail-header-save-label--short">Guardar</span>
                                </button>
                            </div>
                        </div>
                    </div>
                    @include('agenda.partials.oc-clinical-panel', ['prefix' => 'eventDetailOc'])
                    @include('agenda.partials.oc-payment-panel')
                </div>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="eventDetailActivityLogModal" tabindex="-1" aria-labelledby="eventDetailActivityLogModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-semibold" id="eventDetailActivityLogModalLabel">Histórico da marcação</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body py-3" id="eventDetailActivityLogBody">
                <p class="text-muted text-center py-3 mb-0">A carregar…</p>
            </div>
        </div>
    </div>
</div>

@include('partials.payment-modal', [
    'posGorjetaEnabled' => $posGorjetaEnabled ?? true,
    'stripePaymentsEnabled' => $stripePaymentsEnabled ?? false,
])
@include('partials.mbway-waiting-modal')
@endsection

@section('js')
<script src="https://cdn.jsdelivr.net/npm/intl-tel-input@23.8.1/build/js/intlTelInput.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/fullcalendar-scheduler@6.1.15/index.global.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@fullcalendar/core@6.1.15/locales/pt.global.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/l10n/pt.js"></script>

@php
    $me = auth()->user();
    $crmPrivacyLocked = app(\App\Support\CrmPrivacyLock::class)->isActive();
    $agendaPermissions = [
        'isPrestador' => $me->isPrestador(),
        'canCreateMarcacao' => $me->canCreateMarcacao(),
        'canCreateMarcacaoInPast' => $me->isAdmin(),
        'canProcessPayments' => $me->canProcessPayments(),
        'canUsePaymentDraft' => ! $crmPrivacyLocked,
        'canViewClientContacts' => $me->canViewClientContactDetails(),
        'canViewClientProfile' => $me->canViewClientProfile(),
        'canViewInvoices' => $me->canViewInvoices(),
        'canReassignMarcacao' => $me->canReassignMarcacao(),
        'canChangeMarcacaoClient' => $me->canChangeMarcacaoClient(),
        'canCancelOrMarkMarcacaoFalta' => $me->canCancelOrMarkMarcacaoFalta(),
        'prestadorAllowedStatuses' => $me->prestadorAllowedMarcacaoStatuses(),
        'prestadorEditableStatuses' => $me->prestadorEditableMarcacaoStatuses(),
    ];
    $agendaEventsBase = rtrim(url('agenda/events'), '/');
    $agendaClientsBase = rtrim(url('agenda/clients'), '/');
    $usersForConsultant = ($users ?? collect())->map(fn($u) => ['id' => $u->id, 'name' => $u->name])->values()->all();
    $usersForConsultantByStore = $usersForConsultantByStore ?? [];
    $memberWeeklySchedules = collect($users ?? [])
        ->filter(fn ($u) => filled($u->agent?->weekly_schedule))
        ->mapWithKeys(fn ($u) => [(string) $u->id => $u->agent->weekly_schedule]);
    if ($me && $me->agent && filled($me->agent->weekly_schedule) && ! $memberWeeklySchedules->has((string) $me->id)) {
        $memberWeeklySchedules->put((string) $me->id, $me->agent->weekly_schedule);
    }
    $memberWeeklySchedules = $memberWeeklySchedules->all();
@endphp
<script>
window.AGENDA_CONFIG = {
    csrf: @json(csrf_token()),
    eventsUrl: @json(route('agenda.events')),
    versionUrl: @json(route('agenda.version')),
    resourcesUrl: @json(route('agenda.resources')),
    clientesBaseUrl: @json(url('clientes')),
    currentUserIsAdmin: @json(auth()->user()->role === \App\Models\User::ROLE_ADMIN),
    pastCreateGraceMinutes: @json(\App\Models\CalendarEvent::PAST_CREATE_GRACE_MINUTES),
    terminalReasons: @json([
        'faltou' => \App\Support\MarcacaoTerminalReasons::FALTOU,
        'cancelado' => \App\Support\MarcacaoTerminalReasons::CANCELADO,
    ]),
    permissions: @json($agendaPermissions),
    authId: @json(auth()->id()),
    authName: @json(auth()->user()->name ?? 'Eu'),
    authEmail: @json(auth()->user()->email ?? ''),
    agendaMembersServicesUrl: @json(url('agenda/members')),
    agendaClientsUrl: @json(url('agenda/clients')),
    agendaClinicalSchemaUrl: @json(route('agenda.clinical_schema')),
    agendaClientWalletUrl: @json(url('agenda/clients')),
    urlEvents: @json(url('agenda/events')),
    urlEventsStore: @json(route('agenda.events.store')),
    agendaCheckoutStoreUrl: @json(route('agenda.checkout.store')),
    agendaCheckoutSavedCardUrl: @json(route('agenda.checkout.saved-card')),
    agendaCheckoutMbwayIntentUrl: @json(route('agenda.checkout.mbway.intent')),
    agendaCheckoutMbwayStatusUrl: @json(route('agenda.checkout.mbway.status')),
    agendaCheckoutMbwayFinalizeUrl: @json(route('agenda.checkout.mbway.finalize')),
    agendaCheckoutMbwayCancelUrl: @json(route('agenda.checkout.mbway.cancel')),
    agendaSameDayPayableUrl: @json($agendaEventsBase . '/__EVENT_ID__/same-day-payable'),
    bookingDepositPercent: @json((int) (\App\Support\DepositPolicy::resolve(current_store_id(), 100, \App\Support\DepositPolicy::CHANNEL_AGENDA)['percent_equivalent'] ?? config('booking.deposit_percent'))),
    bookingDepositPolicy: @json(\App\Support\DepositPolicy::forStore(current_store_id())),
    agendaDepositShowUrl: @json($agendaEventsBase . '/__EVENT_ID__/deposit'),
    agendaDepositStoreUrl: @json($agendaEventsBase . '/__EVENT_ID__/deposit'),
    agendaDepositMbwayIntentUrl: @json($agendaEventsBase . '/__EVENT_ID__/deposit/mbway/intent'),
    agendaDepositMbwayStatusUrl: @json($agendaEventsBase . '/__EVENT_ID__/deposit/mbway/status'),
    agendaDepositMbwayFinalizeUrl: @json($agendaEventsBase . '/__EVENT_ID__/deposit/mbway/finalize'),
    agendaDepositMbwayCancelUrl: @json($agendaEventsBase . '/__EVENT_ID__/deposit/mbway/cancel'),
    agendaDepositCardUrl: @json($agendaEventsBase . '/__EVENT_ID__/deposit/card'),
    agendaClientSavedCardsUrl: @json($agendaClientsBase . '/__CLIENT_ID__/saved-cards'),
    agendaEventActivityLogUrl: @json($agendaEventsBase . '/__EVENT_ID__/activity-log'),
    agendaEventPaymentDetailsUrl: @json($agendaEventsBase . '/__EVENT_ID__/pagamento'),
    agendaEventAnnulPaymentUrl: @json($agendaEventsBase . '/__EVENT_ID__/anular-pagamento'),
    agendaOccupancyUrl: @json(route('agenda.occupancy')),
    salesRevertUrl: @json(url('sales')),
    salesFinalizeInvoiceUrl: @json(url('sales')),
    urlOpportunities: @json(url('opportunities')),
    urlLeads: @json(url('leads')),
    usersForConsultant: @json($usersForConsultant),
    usersForConsultantByStore: @json($usersForConsultantByStore),
    nationalHolidaysPt: @json($nationalHolidaysPt ?? []),
    nationalHolidayNamesPt: @json($nationalHolidayNamesPt ?? []),
    memberWeeklySchedules: @json($memberWeeklySchedules ?? []),
    storeWeeklySchedule: @json($storeWeeklySchedule ?? []),
    agendaSlotMin: @json($agendaSlotMin ?? '09:00'),
    agendaSlotMax: @json($agendaSlotMax ?? '20:00'),
    cashRegisterOpen: @json($cashRegisterOpen ?? false),
    onlineBookingPaymentRequired: @json($onlineBookingPaymentRequired ?? true),
    stripePaymentsEnabled: @json($stripePaymentsEnabled ?? false),
    posPaymentMethods: @json($posPaymentMethods ?? []),
    posPaymentMethodsReserva: @json($posPaymentMethodsReserva ?? []),
    storeTimezone: @json($storeTimezone ?? 'Europe/Lisbon'),
    personalTimeLimitStoreHours: @json($personalTimeLimitStoreHours ?? false),
    canChooseStore: @json($canChooseStoreContext ?? false),
    currentStoreId: @json((int) ($activeStore->id ?? current_store_id())),
    selectableStores: @json(($selectableStores ?? collect())->map(fn ($s) => ['id' => (int) $s->id, 'name' => $s->name])->values()->all()),
};
</script>
<script>window.CLIENT_TAGS_CONFIG = { catalogUrl: @json(route('client-tags.index')), maxPerClient: {{ \App\Services\ClientTagService::MAX_TAGS_PER_CLIENT }} };</script>
<script src="{{ asset('template/js/client-tags.js') }}?v={{ file_exists(public_path('template/js/client-tags.js')) ? filemtime(public_path('template/js/client-tags.js')) : time() }}"></script>
<script src="{{ static_asset('template/js/agenda.js') }}"></script>
<script src="{{ asset('template/js/agenda-v2.js') }}?v={{ file_exists(public_path('template/js/agenda-v2.js')) ? filemtime(public_path('template/js/agenda-v2.js')) : time() }}"></script>

@endsection