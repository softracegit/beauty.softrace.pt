<?php

namespace App\Http\Controllers;

use App\Models\CalendarEvent;
use App\Models\TerminalReason;
use App\Services\StoreSettingsActivityLogger;
use App\Support\CurrentStore;
use App\Support\MarcacaoTerminalReasons;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Definições › Cancelamentos e faltas: motivos da agenda, iguais para todas as lojas da marca.
 * Um motivo já usado desativa-se em vez de se apagar; a marcação guarda o texto da altura.
 */
class TerminalReasonController extends Controller
{
    private const TIPOS = [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_FALTOU];

    public function __construct(private StoreSettingsActivityLogger $activityLogger) {}

    public function index(Request $request): View
    {
        $orgId = (int) current_organization_id();
        TerminalReason::ensureDefaultsForOrganization($orgId);
        $reasons = TerminalReason::query()->forOrganization($orgId)->orderBy('sort_order')->orderBy('id')
            ->withCount('calendarEvents')->get()->groupBy('status');

        return view('definicoes.motivos', [
            'pageTitle' => 'Cancelamentos e faltas',
            'reasons' => $reasons,
            'tab' => in_array($request->query('tab'), self::TIPOS, true) ? $request->query('tab') : CalendarEvent::STATUS_CANCELADO,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $orgId = (int) current_organization_id();
        $status = (string) $request->input('status');
        $data = $this->validated($request, $orgId, $status);

        $reason = TerminalReason::query()->create($data + [
            'organization_id' => $orgId,
            'status' => $status,
            'is_active' => true,
            'sort_order' => (int) TerminalReason::query()->forOrganization($orgId)->where('status', $status)->max('sort_order') + 1,
        ]);
        $this->log('Motivo criado', $reason);

        return $this->back($status, 'Motivo criado.');
    }

    public function update(Request $request, TerminalReason $terminalReason): RedirectResponse
    {
        $data = $this->validated($request, (int) $terminalReason->organization_id, $terminalReason->status, (int) $terminalReason->id);
        $data['is_active'] = $request->boolean('is_active');
        $terminalReason->update($data);
        $this->log('Motivo alterado', $terminalReason);

        return $this->back($terminalReason->status, 'Motivo guardado.');
    }

    public function destroy(TerminalReason $terminalReason): RedirectResponse
    {
        if ($terminalReason->calendarEvents()->exists()) {
            $terminalReason->update(['is_active' => false]);
            $this->log('Motivo desativado', $terminalReason);

            return $this->back($terminalReason->status, 'Motivo desativado: já foi usado em marcações, por isso não se apaga.');
        }
        $this->log('Motivo eliminado', $terminalReason);
        $terminalReason->delete();

        return $this->back($terminalReason->status, 'Motivo eliminado.');
    }

    public function move(Request $request, TerminalReason $terminalReason): RedirectResponse
    {
        $up = $request->input('direcao') === 'cima';
        $list = TerminalReason::query()->forOrganization((int) $terminalReason->organization_id)
            ->where('status', $terminalReason->status)->orderBy('sort_order')->orderBy('id')->get()->values();
        $i = $list->search(fn (TerminalReason $r) => $r->is($terminalReason));
        $j = $up ? $i - 1 : $i + 1;
        if ($i !== false && isset($list[$j])) {
            [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
            foreach ($list as $pos => $r) {
                $r->update(['sort_order' => $pos + 1]);
            }
        }

        return redirect()->route('definicoes.motivos', ['tab' => $terminalReason->status]);
    }

    /** @return array{name: string, never_counts_as_incident: bool, is_correction: bool} */
    private function validated(Request $request, int $orgId, string $status, ?int $ignoreId = null): array
    {
        $request->validate([
            'status' => $ignoreId === null ? ['required', Rule::in(self::TIPOS)] : ['nullable'],
            'name' => [
                'required', 'string', 'max:120',
                Rule::notIn(['Outra razão', 'outra razão']),
                Rule::unique('terminal_reasons', 'name')->ignore($ignoreId)
                    ->where(fn ($q) => $q->where('organization_id', $orgId)->where('status', $status)),
            ],
            'conta_falta' => ['nullable', Rule::in(['prazo', 'nunca'])],
            'is_correction' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Indique o nome do motivo.',
            'name.unique' => 'Já existe um motivo com este nome.',
            'name.not_in' => '«Outra razão» já existe e não se pode repetir.',
        ]);

        // Só nos cancelamentos: uma falta conta sempre. Uma correção da agenda nunca conta.
        $correction = $status === CalendarEvent::STATUS_CANCELADO && $request->boolean('is_correction');

        return [
            'name' => trim((string) $request->input('name')),
            'is_correction' => $correction,
            'never_counts_as_incident' => $status === CalendarEvent::STATUS_CANCELADO && ($correction || $request->input('conta_falta') === 'nunca'),
        ];
    }

    private function back(string $status, string $message): RedirectResponse
    {
        return redirect()->route('definicoes.motivos', ['tab' => $status])->with('status', $message);
    }

    private function log(string $what, TerminalReason $reason): void
    {
        $store = app(CurrentStore::class)->get();
        $tipo = $reason->status === CalendarEvent::STATUS_FALTOU ? 'falta' : 'cancelamento';
        $regra = $reason->status === CalendarEvent::STATUS_FALTOU ? 'conta como falta'
            : ($reason->is_correction ? 'correção da agenda, não conta como falta' : ($reason->never_counts_as_incident ? 'nunca conta como falta' : 'segue o prazo'));
        $this->activityLogger->logSection($store, 'motivos', $what, [
            'Motivo de '.$tipo.': «'.$reason->name.'» ('.$regra.($reason->is_active ? '' : ', inativo').')',
        ]);
    }
}
