{{-- Modal: Faltou / Cancelar marcação (agenda e agenda v2). Lógica em public/template/js/agenda.js (openMarcacaoTerminalModal).
     Ordem: motivo → quem cancelou (só se o motivo não decidir) → o que acontece → opções. Motivos: Definições › Cancelamentos e faltas. --}}
<style>
    #cancelMarcacaoPolicyBlock { transition: background-color .15s ease, border-color .15s ease; }
    #cancelMarcacaoPolicyBlock[data-tone="success"] { background: var(--bs-success-bg-subtle, #e8f6ef); border-color: var(--bs-success-border-subtle, #a3d9be) !important; }
    #cancelMarcacaoPolicyBlock[data-tone="success"] #cancelMarcacaoPolicyStatus { color: var(--bs-success-text-emphasis, #0f5132); }
    #cancelMarcacaoPolicyBlock[data-tone="danger"] { background: var(--bs-danger-bg-subtle, #fbeaea); border-color: var(--bs-danger-border-subtle, #efb2b2) !important; }
    #cancelMarcacaoPolicyBlock[data-tone="danger"] #cancelMarcacaoPolicyStatus { color: var(--bs-danger-text-emphasis, #842029); }
    #cancelMarcacaoPolicyBlock[data-tone="neutral"] { background: var(--bs-tertiary-bg, #f8f9fa); }
</style>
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
                    <label for="cancelMarcacaoReason" class="form-label">Motivo <span class="text-danger">*</span></label>
                    <select class="form-select w-100" id="cancelMarcacaoReason" required>
                        <option value="">Selecionar motivo</option>
                    </select>
                </div>
                <div id="cancelMarcacaoOutraWrap" class="mb-3 d-none">
                    <label for="cancelMarcacaoOutraTexto" class="form-label">Indique a razão <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="cancelMarcacaoOutraTexto" rows="2" placeholder="Escreva a razão..."></textarea>
                </div>
                <div class="mb-3" id="cancelMarcacaoByWrap">
                    <span class="form-label d-block" id="cancelMarcacaoByLabel">Quem cancelou? <span class="text-danger">*</span></span>
                    <div class="d-flex flex-wrap gap-3" role="radiogroup" aria-labelledby="cancelMarcacaoByLabel">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="cancelMarcacaoBy" id="cancelMarcacaoByCliente" value="cliente">
                            <label class="form-check-label" for="cancelMarcacaoByCliente">Cliente</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="cancelMarcacaoBy" id="cancelMarcacaoByLoja" value="loja">
                            <label class="form-check-label" for="cancelMarcacaoByLoja">Loja</label>
                        </div>
                    </div>
                </div>
                <div class="border rounded p-3 mb-3" id="cancelMarcacaoPolicyBlock" data-tone="neutral" aria-live="polite">
                    <p class="small text-muted mb-0" id="cancelMarcacaoPolicyLoading">A calcular…</p>
                    <p class="fw-semibold mb-0 d-none" id="cancelMarcacaoPolicyStatus"></p>
                    <div class="form-check mt-2 mb-0 d-none" id="cancelMarcacaoNoticeOverrideWrap">
                        <input class="form-check-input" type="checkbox" id="cancelMarcacaoNoticeOverride">
                        <label class="form-check-label small" for="cancelMarcacaoNoticeOverride">A cliente avisou dentro do prazo (o cancelamento só está a ser registado agora)</label>
                    </div>
                    <p class="small mb-0 mt-1 d-none" id="cancelMarcacaoPolicyCredit"></p>
                    <p class="small mb-0 mt-1 d-none" id="cancelMarcacaoPolicyForfeit"></p>
                    <p class="small text-muted mb-0 mt-2">Total da marcação: <strong id="cancelMarcacaoTotalPrice">0,00 €</strong></p>
                </div>
                <div class="form-check mb-2" id="cancelMarcacaoNotifyWrap">
                    <input class="form-check-input" type="checkbox" id="cancelMarcacaoNotifyClient">
                    <label class="form-check-label" for="cancelMarcacaoNotifyClient" id="cancelMarcacaoNotifyClientLabel">Avisar cliente do cancelamento</label>
                </div>
                <div class="mb-2 d-none" id="cancelAgendarNovaMarcacaoWrap">
                    <div class="d-flex align-items-center justify-content-between gap-3">
                        <label class="mb-0" for="cancelAgendarNovaMarcacao">Agendar nova marcação</label>
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="cancelAgendarNovaMarcacao">
                        </div>
                    </div>
                    <p class="small text-muted mb-0">Após concluir, fica um atalho para marcar de novo com o mesmo cliente.</p>
                </div>
                <button type="button" class="btn btn-link btn-sm px-0 text-decoration-none" id="cancelMarcacaoNotesToggle" aria-controls="cancelMarcacaoNotesWrap" aria-expanded="false">
                    <i class="ph ph-plus" aria-hidden="true"></i> Adicionar nota
                </button>
                <div class="d-none" id="cancelMarcacaoNotesWrap">
                    <label for="cancelMarcacaoNotes" class="form-label">Nota interna (opcional)</label>
                    <textarea class="form-control" id="cancelMarcacaoNotes" rows="2" maxlength="1000" placeholder="Observações internas..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal" id="cancelMarcacaoDismissBtn">Fechar</button>
                <button type="button" class="btn btn-danger" id="cancelMarcacaoConfirmBtn">Cancelar marcação</button>
            </div>
        </div>
    </div>
</div>
