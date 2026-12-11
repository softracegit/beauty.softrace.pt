<?php

namespace App\Http\Controllers;

use App\Models\CalendarEvent;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Revisão humana (Política de Privacidade, sec. 10): marcar uma falta ou cancelamento fora do prazo
 * como «não conta» para as regras do pré-pagamento, com motivo; ou voltar a contar.
 */
class MarcacaoIncidentWaiverController extends Controller
{
    public function store(Request $request, CalendarEvent $calendarEvent): JsonResponse|RedirectResponse
    {
        $user = $this->authorizeWaiver($calendarEvent);
        if (! $calendarEvent->isDepositIncidentCandidate()) {
            abort(422, 'Esta marcação não é uma falta nem um cancelamento fora do prazo.');
        }

        $validated = $request->validate([
            'incident_waived_reason' => ['required', 'string', 'max:255'],
        ], [
            'incident_waived_reason.required' => 'Indique o motivo.',
        ]);

        $calendarEvent->update([
            'incident_waived_at' => now(),
            'incident_waived_reason' => trim($validated['incident_waived_reason']),
            'incident_waived_by_user_id' => $user->id,
        ]);

        return $this->respond($request, 'Esta falta deixou de contar para o pré-pagamento.');
    }

    public function destroy(Request $request, CalendarEvent $calendarEvent): JsonResponse|RedirectResponse
    {
        $this->authorizeWaiver($calendarEvent);

        $calendarEvent->update([
            'incident_waived_at' => null,
            'incident_waived_reason' => null,
            'incident_waived_by_user_id' => null,
        ]);

        return $this->respond($request, 'Esta falta volta a contar para o pré-pagamento.');
    }

    private function authorizeWaiver(CalendarEvent $calendarEvent): User
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->isAdmin()) {
            abort(403);
        }
        if (($calendarEvent->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO) {
            abort(404);
        }

        return $user;
    }

    private function respond(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }
}
