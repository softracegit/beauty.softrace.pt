<?php

namespace App\Http\Controllers;

use App\Exceptions\AppointmentCancellationException;
use App\Models\Agent;
use App\Models\Booking;
use App\Models\BookingSavedCard;
use App\Models\BookingSlotHold;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Client;
use App\Models\ClientWalletTransaction;
use App\Models\CrmSetting;
use App\Models\Extra;
use App\Models\ExtraCategory;
use App\Models\PersonalTimeType;
use App\Models\Sale;
use App\Models\Service;
use App\Models\ServiceOption;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Notifications\ClientAppointmentCancelledNotification;
use App\Notifications\ClientAppointmentCreatedNotification;
use App\Notifications\ClientAppointmentRescheduledNotification;
use App\Rules\ClientFullName;
use App\Rules\UniqueClientPhone;
use App\Services\AgendaDepositService;
use App\Services\AgendaSameDayPayableService;
use App\Services\AppointmentCancellationService;
use App\Services\BookingSlotHoldService;
use App\Services\CancellationPolicyService;
use App\Services\CashRegisterService;
use App\Services\ClientWalletService;
use App\Services\ClinicalSheetService;
use App\Services\MarcacaoServicesActivityLogger;
use App\Services\ReceptionBookingNotifier;
use App\Support\ActivityLogQuery;
use App\Support\ActivityLogSyntheticMarcacao;
use App\Support\AgentServiceExtras;
use App\Support\AgentServiceOptions;
use App\Support\ApplicableFees;
use App\Support\BookingLocale;
use App\Support\ClientContactMask;
use App\Support\CrmPrivacyLock;
use App\Support\StoreContextPreference;
use App\Support\MarcacaoMoneyBatch;
use App\Support\MarcacaoPaymentGate;
use App\Support\MarcacaoTerminalReasons;
use App\Support\PortugueseNationalHolidays;
use App\Support\StoreBusinessTime;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CalendarController extends Controller
{
    public function __construct(
        private AppointmentCancellationService $cancellationService,
        private CancellationPolicyService $policyService,
        private ClientWalletService $walletService,
        private AgendaDepositService $agendaDepositService,
        private AgendaSameDayPayableService $sameDayPayableService,
        private CashRegisterService $cashRegisterService,
        private MarcacaoServicesActivityLogger $servicesActivityLogger,
        private ReceptionBookingNotifier $receptionBookingNotifier,
        private ClinicalSheetService $clinicalSheetService,
    ) {}

    /**
     * Pré-visualização da política de cancelamento (agenda).
     */
    public function cancellationPreview(CalendarEvent $calendarEvent): JsonResponse
    {
        if (($calendarEvent->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO) {
            return response()->json(['message' => 'Evento inválido.'], 404);
        }

        if ((int) $calendarEvent->store_id !== (int) current_store_id()) {
            abort(404);
        }

        return response()->json([
            'success' => true,
            'preview' => $this->policyService->previewPayload($calendarEvent),
            'policy_notice' => CrmSetting::bookingCancellationPolicyNoticeText((int) $calendarEvent->store_id),
        ]);
    }

    /**
     * Motivo de uma marcação cancelada ou com falta, para o offcanvas (por baixo do estado). Null nas outras.
     *
     * @return array{reason: ?string, meta: list<string>, notes: ?string}|null
     */
    public static function terminalInfo(CalendarEvent $event): ?array
    {
        $status = (string) ($event->status ?? '');
        if (($event->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO
            || ! in_array($status, [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_FALTOU], true)) {
            return null;
        }

        $meta = [];
        if ($status === CalendarEvent::STATUS_CANCELADO) {
            $meta[] = match ($event->cancelled_by) {
                CalendarEvent::CANCELLED_BY_CLIENT => 'Cancelado pelo cliente',
                CalendarEvent::CANCELLED_BY_STORE => 'Cancelado pela loja',
                default => null,
            };
        }
        $meta[] = match (true) {
            $event->incident_waived_at !== null => 'Não conta como falta',
            $status === CalendarEvent::STATUS_FALTOU, $event->avisou_dentro_prazo === false => 'Conta como falta',
            $event->avisou_dentro_prazo === true => 'Não conta como falta',
            default => null,
        };
        $reason = trim((string) ($event->cancellation_reason ?? ''));
        $notes = trim((string) ($event->cancellation_notes ?? ''));

        return [
            'reason' => $reason !== '' ? $reason : null,
            'meta' => array_values(array_filter($meta)),
            'notes' => $notes !== '' ? $notes : null,
        ];
    }

    /**
     * Display the calendar (agenda) view.
     */
    public function index()
    {
        if ($redirect = $this->redirectToEventStore()) {
            return $redirect;
        }

        $eventTypes = CalendarEvent::eventTypes();
        $orgId = (int) current_organization_id();
        PersonalTimeType::ensureDefaultsForOrganization($orgId);
        $personalTimeTypes = PersonalTimeType::forOrganization($orgId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        // Mostrar apenas users com agent ativo e visível na agenda; excluir Administradores.
        $users = User::whereHas('agent', function ($query) {
            $query->where('store_id', current_store_id())
                ->where('status', Agent::STATUS_ACTIVE)
                ->where('visible_in_agenda', true);
        })
            ->with('agent')
            ->whereNotIn('role', [User::ROLE_ADMIN])
            ->orderByRaw('(select agenda_order from agents where agents.user_id = users.id limit 1)')
            ->orderBy('users.name')
            ->get();

        if (auth()->user()->isPrestador()) {
            $users = $users->where('id', auth()->id())->values();
        }

        $usersForConsultantByStore = $this->usersForConsultantGroupedByAccessibleStore($users);

        $today = now();
        $holidayYearStart = (int) $today->format('Y') - 1;
        $holidayYearEnd = (int) $today->format('Y') + 2;
        $nationalHolidayNamesPt = PortugueseNationalHolidays::namesByDateBetweenYears($holidayYearStart, $holidayYearEnd);
        $nationalHolidaysPt = array_keys($nationalHolidayNamesPt);
        $posGorjetaEnabled = CrmSetting::posGorjetaEnabled(current_store_id());
        $onlineBookingPaymentRequired = CrmSetting::onlineBookingPaymentRequired(current_store_id());
        $stripePaymentsEnabled = \App\Support\StripeCredentials::isReady(current_store_id());
        $posPaymentMethods = \App\Support\PaymentMethodCatalog::enabledForChannel(
            \App\Support\PaymentMethodCatalog::CHANNEL_AGENDA,
            current_store_id(),
        );
        $posPaymentMethodsReserva = $posPaymentMethods;
        $personalTimeLimitStoreHours = CrmSetting::personalTimeLimitStoreHours(current_store_id());

        $store = current_store()->get();
        $storeWeeklySchedule = $store->normalizedWeeklySchedule();
        [$agendaSlotMin, $agendaSlotMax] = $store->agendaSlotRange();
        $storeHoursLabel = $store->hoursDisplayLabel();
        $cashRegisterOpen = $this->cashRegisterIsOpen();
        $storeTimezone = StoreBusinessTime::timezoneForStore((int) current_store_id());

        return view('agenda.index', compact(
            'eventTypes',
            'users',
            'usersForConsultantByStore',
            'personalTimeTypes',
            'nationalHolidaysPt',
            'nationalHolidayNamesPt',
            'posGorjetaEnabled',
            'onlineBookingPaymentRequired',
            'stripePaymentsEnabled',
            'posPaymentMethods',
            'posPaymentMethodsReserva',
            'personalTimeLimitStoreHours',
            'storeWeeklySchedule',
            'agendaSlotMin',
            'agendaSlotMax',
            'storeHoursLabel',
            'cashRegisterOpen',
            'storeTimezone',
        ));
    }

    /**
     * Agenda v2 (protótipo mobile): mesmos dados do index(), view alternativa.
     */
    /**
     * Link para uma marcação (?event=ID) de outra loja a que o utilizador tem acesso: muda a loja ativa
     * (via ?loja=, que o SetCurrentStore grava na sessão) em vez de dar erro de permissão.
     * Com o posto bloqueado não muda de loja (não se sai do bloqueio por um link).
     */
    private function redirectToEventStore(): ?RedirectResponse
    {
        $request = request();
        $eventId = $request->query('event');
        if (! is_numeric($eventId) || $request->filled(StoreContextPreference::QUERY_STORE)) {
            return null;
        }
        $storeId = CalendarEvent::query()->whereKey((int) $eventId)->value('store_id');
        if ($storeId === null || (int) $storeId === (int) current_store_id()) {
            return null;
        }
        $user = $request->user();
        if (! $user instanceof User || app(CrmPrivacyLock::class)->isActive()) {
            return null;
        }
        $accessible = $user->accessibleStores()->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (! in_array((int) $storeId, $accessible, true)) {
            return null;
        }

        return redirect()->to($request->fullUrlWithQuery([StoreContextPreference::QUERY_STORE => (int) $storeId]));
    }

    public function indexV2()
    {
        if ($redirect = $this->redirectToEventStore()) {
            return $redirect;
        }

        return view('agenda.index-v2', $this->index()->getData());
    }

    /**
     * Get consultant resources for the resource view (users the current user can see).
     */
    public function resources(Request $request)
    {
        // Mostrar apenas agents ativos e visíveis na agenda como recursos.
        $agents = Agent::forStore(current_store_id())->where('status', Agent::STATUS_ACTIVE)
            ->where('visible_in_agenda', true)
            ->whereHas('user', fn ($q) => $q->where('role', '!=', User::ROLE_ADMIN))
            ->with('user')
            ->orderBy('agenda_order')
            ->orderBy('name')
            ->get();

        if (auth()->user()->isPrestador()) {
            $agents = $agents->filter(fn (Agent $agent): bool => (int) $agent->user_id === (int) auth()->id())->values();
        }

        $viewer = auth()->user();
        $result = $agents->map(function ($agent) use ($viewer) {
            $avatarNum = ($agent->id % 9) + 1;
            $avatarUrl = $agent->avatar
                ? asset('storage/'.$agent->avatar)
                : asset("template/img/avatars/avatar-{$avatarNum}.webp");

            return [
                'id' => (string) $agent->user_id, // Usar user_id como ID do recurso
                'title' => $agent->name,
                'agenda_order' => (int) ($agent->agenda_order ?? 0),
                'extendedProps' => [
                    'avatarUrl' => $avatarUrl,
                    'color' => $agent->color ?? '#6c757d',
                    // Nome da técnica no cabeçalho da coluna abre a ficha (só para quem a pode ver).
                    'agentUrl' => $viewer->can('view', $agent) ? route('equipa.show', ['agente' => $agent->id]) : null,
                ],
            ];
        })->values();

        return response()->json($result);
    }

    /**
     * Get events in FullCalendar format (JSON).
     * With for_resources=1 returns events for all consultants (for resource view).
     * Optional filter_user_ids: comma-separated user ids (active agents only) to restrict events (e.g. Semana / 3 dias).
     */
    /**
     * Sinal leve para a agenda detectar alterações sem refetch completo.
     * version = "{count}|{max(updated_at)}" no âmbito da loja (e do user, se não vê tudo).
     */
    public function version(): JsonResponse
    {
        $query = CalendarEvent::query()->forStore((int) current_store_id());
        if (! auth()->user()?->canViewAllAgenda()) {
            $query->where('user_id', auth()->id());
        }

        $row = $query
            ->toBase()
            ->selectRaw('COUNT(*) as cnt, MAX(updated_at) as max_updated')
            ->first();

        $version = ((int) ($row->cnt ?? 0)).'|'.(string) ($row->max_updated ?? '');

        return response()->json(['version' => $version]);
    }

    /**
     * Reservas online em curso (booking) na vista, por técnica, para a receção não marcar por cima.
     * Mesmo âmbito do events(): técnicas ativas e visíveis da loja; a prestadora só vê as suas.
     */
    /**
     * GET agenda/ocupacao?data=Y-m-d&user_id=&ignorar= — intervalos ocupados de um(a) prestador(a) num dia,
     * para colorir o seletor de hora do offcanvas (livre / parcial / ocupado). Sem dados da cliente.
     * Conta as marcações da técnica em todas as lojas e devolve o horário (loja + técnica) da loja dela,
     * para funcionar também quando se escolhe uma técnica de outra loja.
     */
    public function occupancy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'data' => ['required', 'date_format:Y-m-d'],
            'user_id' => ['required', 'integer', 'min:1'],
            'ignorar' => ['nullable', 'integer', 'min:1'],
        ]);
        $userId = (int) $validated['user_id'];
        $user = auth()->user();
        if (! $user->canViewAllAgenda() && $userId !== (int) $user->id) {
            return response()->json(['intervals' => [], 'window' => null]);
        }
        $storeIds = $this->accessibleAgendaStoreIds();
        $agent = Agent::query()->with('store')->where('user_id', $userId)->where('store_id', current_store_id())->first()
            ?? Agent::query()->with('store')->where('user_id', $userId)->whereIn('store_id', $storeIds)
                ->where('status', Agent::STATUS_ACTIVE)->orderBy('id')->first();
        if (! $agent) {
            return response()->json(['intervals' => [], 'window' => null]);
        }

        $tz = (string) config('booking.business_timezone', 'Europe/Lisbon');
        $dayStart = Carbon::createFromFormat('Y-m-d', $validated['data'], $tz)->startOfDay();
        $dayEnd = $dayStart->copy()->endOfDay();
        $appTz = (string) config('app.timezone', 'UTC');

        // A técnica está ocupada onde quer que tenha marcação (qualquer loja).
        $events = CalendarEvent::query()
            ->where('user_id', $userId)
            ->when(! empty($validated['ignorar']), fn ($q) => $q->whereKeyNot((int) $validated['ignorar']))
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU]);
            })
            ->where('start_at', '<', $dayEnd->copy()->setTimezone($appTz))
            ->where('end_at', '>', $dayStart->copy()->setTimezone($appTz))
            ->orderBy('start_at')
            ->get(['id', 'start_at', 'end_at', 'event_type']);

        $intervals = $events->map(fn (CalendarEvent $e) => [
            'start' => $e->start_at->toIso8601String(),
            'end' => $e->end_at->toIso8601String(),
            'kind' => ($e->event_type ?? '') === CalendarEvent::TYPE_TEMPO_PESSOAL ? 'pausa' : 'marcacao',
        ])->values()->all();

        // Reservas online em curso (lugar guardado enquanto a cliente paga).
        $holds = BookingSlotHold::query()
            ->active()
            ->where('selected_user_id', $userId)
            ->where('slot_start_at', '<', $dayEnd->copy()->utc())
            ->where('slot_end_at', '>', $dayStart->copy()->utc())
            ->get(['slot_start_at', 'slot_end_at']);
        foreach ($holds as $h) {
            $intervals[] = [
                'start' => $h->slot_start_at->toIso8601String(),
                'end' => $h->slot_end_at->toIso8601String(),
                'kind' => 'reserva_online',
            ];
        }

        return response()->json([
            'intervals' => $intervals,
            'window' => $this->occupancyDayWindow($agent, $dayStart),
        ]);
    }

    /**
     * Janela de trabalho do dia (mesma regra da agenda em JS: horário da loja, ajustado ao da técnica).
     *
     * @return array{start: string, end: string}|null
     */
    private function occupancyDayWindow(Agent $agent, Carbon $day): ?array
    {
        $key = Agent::WEEKDAY_KEYS[($day->dayOfWeekIso - 1)] ?? 'mon';
        $store = $agent->store;
        $storeDay = $store ? ($store->normalizedWeeklySchedule()[$key] ?? null) : null;
        if (! is_array($storeDay) || empty($storeDay['enabled'])) {
            return null;
        }
        $member = is_array($agent->weekly_schedule) ? ($agent->weekly_schedule[$key] ?? null) : null;
        $memberOn = is_array($member) && filter_var($member['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $memberOn) {
            return ['start' => (string) $storeDay['start'], 'end' => (string) $storeDay['end']];
        }
        $memberStart = is_string($member['start'] ?? null) && $member['start'] !== '' ? $member['start'] : '09:00';
        $memberEnd = is_string($member['end'] ?? null) && $member['end'] !== '' ? $member['end'] : '20:00';

        return [
            'start' => strcmp($memberStart, (string) $storeDay['start']) > 0 ? $memberStart : (string) $storeDay['start'],
            'end' => $memberEnd,
        ];
    }

    public function holds(Request $request): JsonResponse
    {
        $start = $request->get('start');
        $end = $request->get('end');

        $userIds = Agent::forStore(current_store_id())->where('status', Agent::STATUS_ACTIVE)
            ->where('visible_in_agenda', true)
            ->whereHas('user', fn ($q) => $q->where('role', '!=', User::ROLE_ADMIN))
            ->pluck('user_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
        if (! auth()->user()->canViewAllAgenda()) {
            $userIds = array_values(array_intersect($userIds, [(int) auth()->id()]));
        }
        if ($userIds === []) {
            return response()->json([]);
        }

        $query = BookingSlotHold::query()
            ->active()
            ->whereIn('selected_user_id', $userIds)
            ->orderBy('slot_start_at');
        if ($start) {
            $query->where('slot_end_at', '>', Carbon::parse($start)->utc());
        }
        if ($end) {
            $query->where('slot_start_at', '<', Carbon::parse($end)->utc());
        }
        $holds = $query->with('bookingUser.client')->limit(200)->get();
        // Ligação para a ficha da cliente: só receção e admin.
        $canOpenClient = auth()->user()->isAdmin() || auth()->user()->isRececao();

        $serviceIds = $holds->flatMap(function (BookingSlotHold $h) {
            $rows = is_array($h->meta['services'] ?? null) ? $h->meta['services'] : [];

            return collect($rows)->map(fn ($r) => is_array($r) ? (int) ($r['id'] ?? 0) : 0);
        })->filter()->unique()->values()->all();
        $services = $serviceIds === []
            ? collect()
            : Service::withTrashed()->with('category')->whereIn('id', $serviceIds)->get()->keyBy('id');
        // Variante escolhida no booking (ex.: «Manicure - Gel»), no mesmo formato das marcações.
        $optionIds = $holds->flatMap(function (BookingSlotHold $h) {
            $rows = is_array($h->meta['services'] ?? null) ? $h->meta['services'] : [];

            return collect($rows)->map(fn ($r) => is_array($r) ? (int) ($r['service_option_id'] ?? 0) : 0);
        })->filter()->unique()->values()->all();
        $optionNames = $optionIds === []
            ? []
            : ServiceOption::query()->whereIn('id', $optionIds)->pluck('name', 'id')->all();

        $out = $holds->map(function (BookingSlotHold $h) use ($services, $optionNames, $canOpenClient) {
            $rows = is_array($h->meta['services'] ?? null) ? $h->meta['services'] : [];
            $names = collect($rows)
                ->map(function ($r) use ($services, $optionNames) {
                    $service = is_array($r) ? $services->get((int) ($r['id'] ?? 0)) : null;
                    if (! $service) {
                        return null;
                    }

                    return CalendarEventService::formatLineLabel(
                        $service->name,
                        $optionNames[(int) ($r['service_option_id'] ?? 0)] ?? null,
                        $service->category?->name,
                    );
                })
                ->filter()
                ->values()
                ->all();
            $client = $h->bookingUser?->client;

            return [
                'id' => 'hold-'.$h->public_id,
                'start' => $h->slot_start_at->toIso8601String(),
                'end' => $h->slot_end_at->toIso8601String(),
                'resourceId' => (string) $h->selected_user_id,
                'editable' => false,
                'startEditable' => false,
                'durationEditable' => false,
                'resourceEditable' => false,
                'classNames' => array_values(array_filter([
                    'agenda-booking-hold',
                    $h->isInPayment() ? 'agenda-booking-hold--paying' : null,
                ])),
                'extendedProps' => [
                    'is_booking_hold' => true,
                    'in_payment' => $h->isInPayment(),
                    'expires_at' => $h->expires_at->toIso8601String(),
                    'user_id' => (int) $h->selected_user_id,
                    'service_name' => implode(', ', $names),
                    // Sem sessão iniciada no booking a cliente ainda não é conhecida: «Cliente convidado(a)».
                    'client_name' => $client ? trim((string) $client->name) : null,
                    'client_url' => $client && $canOpenClient ? route('clientes.show', $client) : null,
                ],
            ];
        })->values();

        return response()->json($out);
    }

    public function events(Request $request)
    {
        $start = $request->get('start');
        $end = $request->get('end');
        $forResources = $request->boolean('for_resources');

        $query = CalendarEvent::query()
            ->forStore(current_store_id())
            ->with([
                'user.agent',
                'service',
                'client.tags',
                'eventServiceItems.service.fees',
                'eventServiceItems.service.category',
                'eventServiceItems.serviceOption',
                'eventServiceItems.extras.extra',
                'personalTimeType',
                'onlineBooking',
            ])
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU]);
            });

        // Verificar se o utilizador pode ver todos os eventos (admin ou receção)
        $canViewAll = auth()->user()->canViewAllAgenda();

        $activeAgentUserIds = Agent::forStore(current_store_id())->where('status', Agent::STATUS_ACTIVE)
            ->where('visible_in_agenda', true)
            ->whereHas('user', fn ($q) => $q->where('role', '!=', User::ROLE_ADMIN))
            ->pluck('user_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        // Filtro opcional (vistas Semana / 3 dias): filter_user_ids=1,2,3 — só agents ativos; sem permissão total, só o próprio id
        $filterUserIdsRaw = $request->get('filter_user_ids');
        $requestedFilterIds = [];
        if (is_string($filterUserIdsRaw) && $filterUserIdsRaw !== '') {
            $requestedFilterIds = array_values(array_unique(array_filter(array_map('intval', explode(',', $filterUserIdsRaw)))));
        }
        $allowedFilterIds = array_values(array_intersect($requestedFilterIds, $activeAgentUserIds));
        if (! $canViewAll) {
            $allowedFilterIds = array_values(array_intersect($allowedFilterIds, [(int) auth()->id()]));
        }
        $hasConsultantFilter = count($allowedFilterIds) > 0;

        if ($hasConsultantFilter) {
            $query->whereIn('user_id', $allowedFilterIds);
        } elseif (! $forResources) {
            // Se não pode ver todos, mostrar apenas eventos do utilizador atual
            // Se pode ver todos (admin/diretor), mostrar todos os eventos
            if (! $canViewAll) {
                $query->where('user_id', auth()->id());
            } else {
                $query->whereIn('user_id', $activeAgentUserIds);
            }
        } else {
            // Na vista por recurso (dia), só eventos de consultores ativos (excluir Administradores)
            $query->whereIn('user_id', $activeAgentUserIds);
        }

        if ($start) {
            $query->where('end_at', '>=', $start);
        }
        if ($end) {
            $query->where('start_at', '<=', $end);
        }

        $events = $query->get();

        $moneyBatch = new MarcacaoMoneyBatch(
            $events->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            (int) current_store_id(),
        );

        $firstValidByClient = $this->firstValidMarcacaoByClient($events);

        $sameDayPayableCounts = [];
        foreach ($events as $candidate) {
            if (($candidate->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO || ! $candidate->client_id || $candidate->isMarcacaoStatusLocked()) {
                continue;
            }
            $serviceItems = $candidate->eventServiceItems ?? collect();
            $subtotal = ApplicableFees::servicesExtrasSubtotalFromEventItems($serviceItems);
            $amountDue = $moneyBatch->amountDue((int) $candidate->id, $subtotal);
            if ($amountDue <= 0.00001) {
                continue;
            }
            $key = ((int) $candidate->client_id).'|'.optional($candidate->start_at)->format('Y-m-d');
            $sameDayPayableCounts[$key] = (int) (($sameDayPayableCounts[$key] ?? 0) + 1);
        }

        // Na vista de recursos, apenas users com agents ativos são válidos (excluir Administradores)
        $validUserIds = $forResources
            ? collect($activeAgentUserIds)->map(fn ($id) => (string) $id)->flip()->all()
            : [];

        $result = $events->map(function (CalendarEvent $event) use ($forResources, $validUserIds, $sameDayPayableCounts, $moneyBatch, $firstValidByClient) {
            $classMap = CalendarEvent::typeClassMap();
            $className = $classMap[$event->event_type] ?? 'bg-secondary';
            $agentColor = $event->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL ? null : ($event->user?->agent?->color);
            $serviceItems = $event->eventServiceItems ?? collect();
            $serviceName = $serviceItems->isNotEmpty()
                ? $serviceItems->map(fn ($item) => self::marcacaoServiceLineLabel($item))->filter()->join(', ')
                : ($event->service?->name ?? null);

            $isTempoPessoal = $event->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL;
            $statusIcon = $isTempoPessoal ? null : $event->status_icon;
            $activeSales = $moneyBatch->activeSalesForEvent((int) $event->id);
            $hasInvoice = $activeSales->isNotEmpty();
            $isCompleted = ($event->status ?? CalendarEvent::STATUS_AGENDADO) === CalendarEvent::STATUS_COMPLETO;
            $includeCatalogFees = $moneyBatch->includeCatalogFees($event, $serviceItems);
            $subtotal = $moneyBatch->chargeSubtotal($event, $serviceItems);
            $bookingPaidAmount = $moneyBatch->bookingPaidAmount((int) $event->id);
            $discount = $moneyBatch->salesDiscount((int) $event->id);
            $netSubtotal = max(0.0, round($subtotal - $discount, 2));
            $amountDue = max(0.0, round($netSubtotal - $moneyBatch->moneyToward((int) $event->id), 2));
            $hasActiveCaixaSale = $moneyBatch->hasActiveCaixa((int) $event->id);
            $servicesSubtotal = ApplicableFees::servicesExtrasSubtotalFromEventItems($serviceItems);
            $invoiceSettled = ($event->event_type ?? '') === CalendarEvent::TYPE_MARCACAO
                && $moneyBatch->amountDue((int) $event->id, $servicesSubtotal) <= 0.00001;
            // Paga só com pré-pagamento (sem fatura final da caixa) continua editável até ficar «Pago».
            $settlementLocked = $invoiceSettled && ($isCompleted || $hasActiveCaixaSale);
            // Pré-pagamento faturado e nada em falta (ex.: 100% no booking): não há fatura final por emitir.
            $hasReservaInvoice = $activeSales->contains(fn (Sale $s): bool => $s->scope === Sale::SCOPE_BOOKING_RESERVA);
            $pendingFinalInvoice = $isCompleted && $servicesSubtotal > 0.00001 && ! $hasActiveCaixaSale && $amountDue <= 0.00001
                && ! $hasReservaInvoice;
            $catalogFees = $includeCatalogFees
                ? $moneyBatch->catalogFeesForServiceItems($serviceItems)
                : [];
            $paymentMethodLabels = Sale::paymentMethods();
            $paymentLines = $activeSales->map(function (Sale $s) use ($paymentMethodLabels) {
                $scopeLabel = match ($s->scope) {
                    Sale::SCOPE_BOOKING_RESERVA => 'Pré-pagamento',
                    Sale::SCOPE_CAIXA_LIQUIDACAO => 'Pagamento final',
                    default => 'Pagamento',
                };

                return [
                    'label' => $scopeLabel,
                    'amount' => round((float) $s->effectiveAmountPaid(), 2),
                    'method' => $paymentMethodLabels[$s->payment_method] ?? 'Outro',
                ];
            })->values()->all();
            $statusLocked = ! $isTempoPessoal && $event->isMarcacaoStatusLocked();

            $item = [
                'id' => (string) $event->id,
                'title' => $event->title,
                'start' => $event->start_at->toIso8601String(),
                'end' => $event->end_at->toIso8601String(),
                'className' => $className,
                'backgroundColor' => $agentColor ?: ($isTempoPessoal ? '#dee2e6' : null),
                'editable' => ! $settlementLocked && ! $statusLocked && ! $isCompleted,
                'startEditable' => ! $settlementLocked && ! $statusLocked && ! $isCompleted,
                'durationEditable' => ! $settlementLocked && ! $statusLocked && ! $isCompleted,
                'resourceEditable' => ! $settlementLocked && ! $statusLocked && ! $isCompleted,
                'extendedProps' => [
                    'client_name' => $event->client?->name,
                    'client_avatar_url' => $event->client?->avatar ? asset('storage/'.$event->client->avatar) : null,
                    'client_phone' => $event->client?->phone,
                    'client_formatted_phone' => $event->client?->formatted_phone,
                    'event_type' => $event->event_type,
                    'marcacao_source' => $event->resolvedMarcacaoSource(),
                    'marcacao_source_label' => $event->marcacaoSourceLabel(),
                    'status' => $event->status ?? CalendarEvent::STATUS_AGENDADO,
                    'status_icon' => $statusIcon,
                    'user_id' => $event->user_id,
                    'user_name' => $event->user?->name,
                    'service_name' => $serviceName,
                    'event_services' => $serviceItems->map(function ($item) {
                        $service = $item->service;
                        if (! $service) {
                            return null;
                        }
                        $dur = ($item->duration ?? $service->duration);
                        $price = (float) ($item->price ?? $service->price);

                        return [
                            'service_id' => (int) $item->service_id,
                            'name' => self::marcacaoServiceLineLabel($item),
                            'duration' => $dur,
                            'price' => $price,
                            'fees' => ($item->service?->fees ?? collect())->map(fn ($f) => [
                                'fee_id' => (int) $f->id,
                                'name' => $f->name,
                                'price' => (float) $f->price,
                                'formatted_price' => $f->formatted_price,
                            ])->values()->all(),
                            'extras' => $item->extras->map(function ($pe) {
                                $extraDuration = $pe->duration ?? $pe->extra?->duration ?? 0;
                                $extraPrice = (float) ($pe->price ?? $pe->extra?->price ?? 0);

                                return [
                                    'name' => $pe->extra?->name ?? '',
                                    'duration' => $extraDuration,
                                    'price' => $extraPrice,
                                ];
                            })->values()->all(),
                        ];
                    })->filter()->values()->all(),
                    'is_time_editable' => $event->isTimeEditable(),
                    'personal_time_type' => $event->personalTimeType ? [
                        'name' => $event->personalTimeType->name,
                        'icon' => $event->personalTimeType->icon,
                        'formatted_duration' => $event->personalTimeType->formatted_duration,
                    ] : null,
                    'has_invoice' => $hasInvoice,
                    'invoice_settled' => $invoiceSettled,
                    'settlement_locked' => $settlementLocked,
                    'total_amount' => round($subtotal, 2),
                    'apply_catalog_fees' => $includeCatalogFees,
                    'catalog_fees' => $catalogFees,
                    'charged_fees' => $includeCatalogFees
                        ? []
                        : $moneyBatch->chargedFees((int) $event->id),
                    'booking_paid_amount' => $bookingPaidAmount,
                    'amount_due' => $amountDue,
                    'pending_final_invoice' => $pendingFinalInvoice,
                    'can_mark_paid' => MarcacaoPaymentGate::canMarkPaid($event),
                    'same_day_payable_count' => (int) ($sameDayPayableCounts[(int) ($event->client_id ?? 0).'|'.optional($event->start_at)->format('Y-m-d')] ?? 0),
                    'payment_lines' => $paymentLines,
                    'client_id' => $event->client_id,
                    'client_tags' => $this->clientTagsPayload($event->client),
                    'client_has_email' => (bool) ($event->client_id && $event->client?->email && filter_var($event->client->email, FILTER_VALIDATE_EMAIL)),
                    'client_has_alerts' => $this->clientHasTechnicalAlerts($event->client),
                    ...$this->clientBirthdayMetaForEvent($event->client, $event->start_at, (int) $event->store_id),
                    'client_first_visit' => $this->isFirstVisitFromBatch($event, $firstValidByClient),
                ],
            ];
            $item['extendedProps'] = $this->sanitizeEventExtendedPropsForUser($item['extendedProps']);
            if ($forResources && $event->user_id) {
                $uid = (string) $event->user_id;
                if (isset($validUserIds[$uid])) {
                    $item['resourceId'] = $uid;
                }
            }

            return $item;
        })->filter(function ($item) use ($forResources) {
            // Filtrar eventos sem resourceId válido na vista de consultor
            if ($forResources && ! isset($item['resourceId'])) {
                return false;
            }

            return true;
        })->values();

        return response()->json($result);
    }

    /**
     * Get services for a member (user with agent), grouped by category (for event type "Marcação").
     * Aceita técnicos de qualquer loja acessível (reatribuição cross-store).
     */
    public function memberServices(Request $request, User $user)
    {
        $storeIds = $this->accessibleAgendaStoreIds();
        $agent = Agent::query()
            ->whereIn('store_id', $storeIds)
            ->where('user_id', $user->id)
            ->where('status', Agent::STATUS_ACTIVE)
            ->first();
        if (! $agent) {
            return response()->json(['categories' => []]);
        }

        $agentStoreId = (int) $agent->store_id;

        $includeServiceIds = [];
        $includeRaw = $request->get('include_service_ids');
        if (is_string($includeRaw) && $includeRaw !== '') {
            $includeServiceIds = array_values(array_unique(array_filter(array_map('intval', explode(',', $includeRaw)))));
        } elseif (is_array($includeRaw)) {
            $includeServiceIds = array_values(array_unique(array_filter(array_map('intval', $includeRaw))));
        }
        $includeLookup = array_fill_keys($includeServiceIds, true);

        $services = $agent->services()
            ->with([
                'category',
                'extras' => fn ($q) => $q->orderBy('extras.sort_order'),
                'fees' => fn ($q) => $q->orderBy('fees.sort_order'),
                'options' => fn ($q) => $q->orderBy('sort_order'),
            ])
            ->get()
            ->filter(function (Service $s) use ($includeLookup) {
                if (isset($includeLookup[(int) $s->id])) {
                    return true;
                }

                return $s->isSelectableInAgenda();
            })
            ->sortBy(function ($s) {
                $catOrder = $s->category?->sort_order ?? 999999;

                return sprintf('%010d-%010d', $catOrder, $s->sort_order);
            })
            ->values();

        // Só as variantes que esta técnica faz; sem nenhuma variante base, o serviço sai da lista.
        $excludedOptionIds = AgentServiceOptions::excludedByAgent([(int) $agent->id])[(int) $agent->id] ?? [];
        $services = $services->filter(function (Service $s) use ($excludedOptionIds): bool {
            $available = AgentServiceOptions::availableOptions($s->options, $excludedOptionIds);
            if ($available === null) {
                return false;
            }
            $s->setRelation('options', $available);

            return true;
        })->values();

        $allowedExtras = AgentServiceExtras::allowedPairSet((int) $agent->id);

        $byCategory = $services->groupBy(function ($s) {
            return $s->category_id ?: 0;
        });

        $categoryNames = \App\Models\Category::forStore($agentStoreId)->whereIn('id', $byCategory->keys()->filter(fn ($id) => $id !== 0))->pluck('name', 'id');
        $categoryColors = \App\Models\Category::forStore($agentStoreId)->whereIn('id', $byCategory->keys()->filter(fn ($id) => $id !== 0))->pluck('color', 'id');

        $categories = [];
        foreach ($byCategory as $categoryId => $items) {
            $categories[] = [
                'id' => $categoryId ?: null,
                'name' => $categoryId ? ($categoryNames[$categoryId] ?? 'Outros') : 'Sem categoria',
                'color' => $categoryId ? ($categoryColors[$categoryId] ?? '#6c757d') : '#6c757d',
                'services' => $items->map(fn ($s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'duration' => $s->duration,
                    'formatted_duration' => $s->formatted_duration,
                    'price' => (float) $s->price,
                    'formatted_price' => $s->formatted_price,
                    'has_options' => $s->options->isNotEmpty(),
                    'options' => $s->options->map(fn ($o) => [
                        'id' => $o->id,
                        'name' => $o->name,
                        'duration' => $o->duration,
                        'price' => (float) $o->price,
                        'online_price' => (float) $o->online_price,
                        'is_baseline' => (bool) $o->is_baseline,
                        'type' => \App\Models\ServiceOption::normalizeType($o->type),
                        'sort_order' => $o->sort_order,
                        'formatted_duration' => $o->formatted_duration,
                        'formatted_price' => $o->formatted_price,
                    ])->values()->all(),
                    'extras' => $s->extras
                        ->filter(fn ($e): bool => isset($allowedExtras[(int) $s->id.':'.(int) $e->id]))
                        ->map(fn ($e) => [
                        'id' => $e->id,
                        'name' => $e->name,
                        'duration' => $e->duration,
                        'price' => (float) $e->price,
                        'formatted_duration' => $e->formatted_duration,
                        'formatted_price' => $e->formatted_price,
                    ])->values()->all(),
                    'fees' => $s->fees->map(fn ($f) => [
                        'fee_id' => (int) $f->id,
                        'name' => $f->name,
                        'price' => (float) $f->price,
                        'formatted_price' => $f->formatted_price,
                    ])->values()->all(),
                ])->values()->all(),
            ];
        }

        return response()->json(['categories' => $categories]);
    }

    /**
     * Saldo da carteira de créditos do cliente (caixa na agenda).
     */
    public function clientWallet(Client $client): JsonResponse
    {
        if (auth()->user()->isPrestador()) {
            return response()->json(['message' => 'Sem permissão.'], 403);
        }

        if (! $client->belongsToOrganizationOfStore((int) current_store_id())) {
            abort(404);
        }

        $balanceCents = $this->walletService->getBalanceCents($client);

        return response()->json([
            'success' => true,
            'balance_cents' => $balanceCents,
            'balance_formatted' => number_format($balanceCents / 100, 2, ',', ' ').' €',
        ]);
    }

    /**
     * Cartões guardados do cliente (cobrança de reserva na receção).
     */
    public function clientSavedCards(Client $client): JsonResponse
    {
        if (auth()->user()->isPrestador()) {
            return response()->json(['message' => 'Sem permissão.'], 403);
        }

        if (! $client->belongsToOrganizationOfStore((int) current_store_id())) {
            abort(404);
        }

        return response()->json([
            'success' => true,
            'cards' => BookingSavedCard::payloadListForClient($client),
        ]);
    }

    /**
     * Search clients for Nova Marcação modal (JSON).
     */
    public function clients(\Illuminate\Http\Request $request)
    {
        $search = $request->get('q', '');
        $clientId = $request->get('client_id');

        if ($clientId) {
            $client = \App\Models\Client::forOrganization(current_organization_id())->with('tags')->whereKey($clientId)->first();
            if ($client) {
                return response()->json([$this->sanitizeClientPayloadForUser($this->clientAgendaPayload($client))]);
            }

            return response()->json([]);
        }

        $query = \App\Models\Client::query()->forOrganization(current_organization_id())->orderBy('name')->limit(50);

        if (strlen($search) >= 1) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
                if (auth()->user()->canViewClientContactDetails()) {
                    $q->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                }
            });
        }

        $clients = $query->with('tags')->get(['id', 'name', 'email', 'phone', 'nif', 'avatar']);
        $result = $clients->map(function ($c) {
            $arr = $c->only(['id', 'name', 'email', 'phone', 'nif']);
            $arr['formatted_phone'] = $c->formatted_phone;
            $arr['avatar_url'] = $c->avatar ? asset('storage/'.$c->avatar) : null;
            $arr['tags'] = $this->clientTagsPayload($c);

            return $this->sanitizeClientPayloadForUser($arr);
        });

        return response()->json($result);
    }

    /**
     * Create a new client from the agenda (quick create).
     * Returns JSON in the same format as clients() search.
     */
    public function storeClient(Request $request)
    {
        if ($request->input('email') === '') {
            $request->merge(['email' => null]);
        }
        if ($request->input('nif') === '') {
            $request->merge(['nif' => null]);
        }
        if ($request->input('birth_date') === '') {
            $request->merge(['birth_date' => null]);
        }

        // Ordem: telemóvel (obrigatório) primeiro; só depois email (opcional).
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', new ClientFullName],
            'phone' => ['required', 'string', 'max:50'],
        ]);

        if (Client::existsWithSamePhoneAs($validated['phone'])) {
            throw ValidationException::withMessages([
                'phone' => ['Este número de telemóvel já está associado a um cliente.'],
            ]);
        }

        $validated = array_merge($validated, $request->validate([
            'email' => ['nullable', 'email', 'max:255', Rule::unique('clients', 'email')->where(fn ($q) => $q->where('organization_id', current_organization_id()))],
            'nif' => ['nullable', 'digits:9'],
            'birth_date' => ['nullable', 'date', 'before_or_equal:today'],
        ], [
            'email.unique' => 'Este email já está associado a um cliente.',
            'nif.digits' => 'O NIF deve ter 9 dígitos.',
            'birth_date.date' => 'Indique uma data de nascimento válida.',
            'birth_date.before_or_equal' => 'A data de nascimento não pode ser no futuro.',
        ]));

        $client = Client::create([
            'organization_id' => current_organization_id(),
            'store_id' => current_store_id(),
            'name' => $validated['name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'],
            'nif' => $validated['nif'] ?? null,
            'birth_date' => $validated['birth_date'] ?? null,
        ]);

        $client->load('tags');

        return response()->json($this->sanitizeClientPayloadForUser($this->clientAgendaPayload($client)));
    }

    public function updateClientNif(Request $request, Client $client)
    {
        if (auth()->user()->isPrestador()) {
            return response()->json(['message' => 'Sem permissão.'], 403);
        }
        $validated = $request->validate([
            'nif' => ['required', 'digits:9'],
        ], [
            'nif.required' => 'Indique o NIF do cliente.',
            'nif.digits' => 'O NIF deve ter 9 dígitos.',
        ]);

        $client->nif = $validated['nif'];
        $client->save();
        $client->load('tags');

        return response()->json($this->clientAgendaPayload($client));
    }

    /**
     * Actualiza campos do cliente a partir do offcanvas da agenda (nome, NIF, email, data de nascimento, origem, profissão).
     */
    public function updateClientProfile(Request $request, Client $client)
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', new ClientFullName],
            'nif' => ['sometimes', 'nullable', 'digits:9'],
            'email' => [
                'sometimes',
                'nullable',
                'email',
                'max:255',
                Rule::unique('clients', 'email')
                    ->ignore($client->id)
                    ->where(fn ($q) => $q->where('organization_id', current_organization_id())),
            ],
            'phone' => ['sometimes', 'required', 'string', 'max:50', new UniqueClientPhone($client->id)],
            'birth_date' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'origem' => ['sometimes', 'nullable', 'string', 'max:255'],
            'profissao' => ['sometimes', 'nullable', 'string', 'max:255'],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:100'],
            'preferred_schedule' => ['sometimes', 'nullable', Rule::in(array_keys(Client::preferredSchedules()))],
            'allergies' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'contraindications' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'preferences_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'service_preferences' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ], [
            'name.required' => 'Indique o nome.',
            'nif.digits' => 'O NIF deve ter 9 dígitos.',
            'email.email' => 'Indique um email válido.',
            'email.unique' => 'Este email já está associado a um cliente.',
            'phone.required' => 'Indique o telemóvel.',
            'birth_date.date' => 'Indique uma data de nascimento válida.',
            'birth_date.before_or_equal' => 'A data de nascimento não pode ser no futuro.',
        ]);

        $actor = auth()->user();
        $prestadorBlocksContacts = $actor instanceof User && $actor->isPrestador();

        // Prestador de serviço não pode alterar o nome do cliente.
        if ($prestadorBlocksContacts && array_key_exists('name', $validated)
            && trim((string) $validated['name']) !== trim((string) $client->name)) {
            return response()->json(['message' => 'Sem permissão para alterar o nome do cliente.'], 403);
        }

        if (array_key_exists('name', $validated)) {
            $client->name = trim((string) $validated['name']);
        }
        if (array_key_exists('nif', $validated)) {
            $client->nif = $validated['nif'] !== null && $validated['nif'] !== ''
                ? $validated['nif']
                : null;
        }
        // Prestador: pode ver telm/email mascarados, mas não alterar.
        if (array_key_exists('email', $validated) && ! $prestadorBlocksContacts) {
            $email = is_string($validated['email'] ?? null) ? trim($validated['email']) : '';
            $client->email = $email !== '' ? $email : null;
        }
        if (array_key_exists('phone', $validated) && ! $prestadorBlocksContacts) {
            $client->phone = trim((string) $validated['phone']);
        }
        if (array_key_exists('birth_date', $validated)) {
            $client->birth_date = $validated['birth_date'] ?: null;
        }
        if (array_key_exists('origem', $validated)) {
            $origem = is_string($validated['origem'] ?? null) ? trim($validated['origem']) : '';
            $client->origem = $origem !== '' ? $origem : null;
        }
        if (array_key_exists('profissao', $validated)) {
            $profissao = is_string($validated['profissao'] ?? null) ? trim($validated['profissao']) : '';
            $client->profissao = $profissao !== '' ? $profissao : null;
        }
        if (array_key_exists('nationality', $validated)) {
            $nationality = is_string($validated['nationality'] ?? null) ? trim($validated['nationality']) : '';
            $client->nationality = $nationality !== '' ? $nationality : null;
        }
        if (array_key_exists('preferred_schedule', $validated)) {
            $schedule = is_string($validated['preferred_schedule'] ?? null) ? trim($validated['preferred_schedule']) : '';
            $client->preferred_schedule = $schedule !== '' ? $schedule : null;
        }
        if (array_key_exists('allergies', $validated)) {
            $allergies = is_string($validated['allergies'] ?? null) ? trim($validated['allergies']) : '';
            $client->allergies = $allergies !== '' ? $allergies : null;
        }
        if (array_key_exists('contraindications', $validated)) {
            $contraindications = is_string($validated['contraindications'] ?? null) ? trim($validated['contraindications']) : '';
            $client->contraindications = $contraindications !== '' ? $contraindications : null;
        }
        if (array_key_exists('preferences_notes', $validated) || array_key_exists('service_preferences', $validated)) {
            $prefsRaw = $validated['preferences_notes'] ?? $validated['service_preferences'] ?? null;
            $prefs = is_string($prefsRaw) ? trim($prefsRaw) : '';
            $client->preferences_notes = $prefs !== '' ? $prefs : null;
        }

        try {
            $client->save();
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? '');
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($sqlState === '23000' && $driverCode === 1062) {
                $message = $e->getMessage();
                if (str_contains($message, 'email')) {
                    return response()->json([
                        'message' => 'Este email já está associado a um cliente.',
                        'errors' => ['email' => ['Este email já está associado a um cliente.']],
                    ], 422);
                }

                return response()->json([
                    'message' => 'Este telemóvel já está registado noutro cliente.',
                    'errors' => ['phone' => ['Este telemóvel já está registado noutro cliente.']],
                ], 422);
            }

            throw $e;
        }

        $client->load('tags');

        return response()->json($this->sanitizeClientPayloadForUser($this->clientAgendaPayload($client)));
    }

    /**
     * Schema de ficha clínica para serviços seleccionados (+ preferências do cliente).
     */
    public function clinicalSchema(Request $request): JsonResponse
    {
        $serviceIds = $request->input('service_ids', []);
        if (! is_array($serviceIds)) {
            $serviceIds = [];
        }
        $serviceIds = array_values(array_filter(array_map('intval', $serviceIds)));
        $categoryIds = $this->clinicalSheetService->categoryIdsForServiceIds($serviceIds);
        $schema = $this->clinicalSheetService->schemaPayload($categoryIds);
        $clientId = (int) $request->input('client_id', 0);
        $prefs = ['by_category' => []];
        if ($clientId > 0) {
            $client = Client::query()
                ->forOrganization((int) current_organization_id())
                ->whereKey($clientId)
                ->first();
            if ($client) {
                $prefs = $this->clinicalSheetService->preferencesPayload($client, $categoryIds);
            }
        }

        return response()->json([
            'clinical_field_schema' => $schema,
            'client_clinical_preferences' => $prefs,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function clientAgendaPayload(Client $client): array
    {
        $storeId = $client->store_id ? (int) $client->store_id : null;

        return [
            'id' => (string) $client->id,
            'name' => $client->name,
            'email' => $client->email,
            'phone' => $client->phone,
            'nif' => $client->nif,
            'birth_date' => $client->birth_date?->format('Y-m-d'),
            'origem' => $client->origem,
            'profissao' => $client->profissao,
            'nationality' => $client->nationality,
            'preferred_schedule' => $client->preferred_schedule,
            'allergies' => $client->allergies,
            'contraindications' => $client->contraindications,
            'service_preferences' => $client->preferences_notes,
            'clinical_preferences' => $this->clinicalSheetService->preferencesPayload(
                $client,
                $this->clinicalSheetService->categoryIdsWithFields((int) ($client->organization_id ?: current_organization_id()))
            ),
            'client_since' => $client->created_at
                ? $client->created_at->locale('pt')->diffForHumans()
                : null,
            'client_since_date' => $client->created_at
                ? \App\Support\DateTimeDisplay::formatInstant($client->created_at, $storeId, 'd/m/Y')
                : null,
            'client_last_update' => $client->updated_at
                ? \App\Support\DateTimeDisplay::formatInstant($client->updated_at, $storeId, 'd/m/Y H:i')
                : null,
            'formatted_phone' => $client->formatted_phone,
            'avatar_url' => $client->avatar ? asset('storage/'.$client->avatar) : null,
            'tags' => $this->clientTagsPayload($client),
            'deposit_standing' => app(\App\Services\DepositRequirementService::class)->standingForClient($client, (int) current_store_id()),
        ];
    }

    /**
     * @return array{client_since: ?string, client_since_date: ?string}
     */
    private function clientSincePayload(?Client $client, ?int $fallbackStoreId = null): array
    {
        if (! $client?->created_at) {
            return ['client_since' => null, 'client_since_date' => null];
        }
        $storeId = $client->store_id ? (int) $client->store_id : $fallbackStoreId;

        return [
            'client_since' => $client->created_at->locale('pt')->diffForHumans(),
            'client_since_date' => \App\Support\DateTimeDisplay::formatInstant($client->created_at, $storeId, 'd/m/Y'),
        ];
    }

    /**
     * Show a single event (for modal/details).
     * In resource view the user may view events of other consultants (permission check can be added).
     */
    public function show(CalendarEvent $calendarEvent)
    {
        $this->assertCanAccessCalendarEvent($calendarEvent);

        try {
            $calendarEvent->load(['user', 'service', 'client.tags', 'eventServices.category', 'eventServices.fees', 'eventable', 'personalTimeType', 'sales', 'sale']);
            $calendarEvent->eventServices->each(fn ($s) => $s->pivot->load(['extras', 'extras.extra']));

            $userAvatarUrl = null;
            try {
                if ($calendarEvent->user) {
                    $calendarEvent->user->load('agent');
                    if ($calendarEvent->user->agent) {
                        $agent = $calendarEvent->user->agent;
                        $avatarNum = ($agent->id % 9) + 1;
                        $userAvatarUrl = $agent->avatar
                            ? asset('storage/'.$agent->avatar)
                            : asset("template/img/avatars/avatar-{$avatarNum}.webp");
                    }
                }
            } catch (\Exception $e) {
                // Se houver erro ao carregar agent, continua sem avatar
                $userAvatarUrl = null;
            }

            $isTempoPessoal = ($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_TEMPO_PESSOAL;
            $payload = [
                'id' => $calendarEvent->id,
                'title' => $calendarEvent->title ?? '',
                'start_at' => $calendarEvent->start_at ? $calendarEvent->start_at->toIso8601String() : null,
                'end_at' => $calendarEvent->end_at ? $calendarEvent->end_at->toIso8601String() : null,
                'description' => $calendarEvent->description,
                'technical_formula' => $calendarEvent->technical_formula,
                'technical_products' => $calendarEvent->technical_products,
                'technical_notes' => $calendarEvent->technical_notes,
                'clinical_sheet' => $calendarEvent->clinical_sheet,
                'clinical_field_schema' => $this->clinicalSheetService->schemaPayload(
                    $this->clinicalSheetService->categoryIdsForEvent($calendarEvent)
                ),
                'client_clinical_preferences' => $calendarEvent->client
                    ? $this->clinicalSheetService->preferencesPayload(
                        $calendarEvent->client,
                        $this->clinicalSheetService->categoryIdsForEvent($calendarEvent)
                    )
                    : ['by_category' => []],
                'event_type' => $calendarEvent->event_type ?? 'manual',
                'event_type_label' => CalendarEvent::eventTypes()[$calendarEvent->event_type] ?? ($calendarEvent->event_type ?? 'Manual'),
                'marcacao_source' => $calendarEvent->resolvedMarcacaoSource(),
                'marcacao_source_label' => $calendarEvent->marcacaoSourceLabel(),
                'status' => $calendarEvent->status ?? CalendarEvent::STATUS_AGENDADO,
                'status_label' => $isTempoPessoal ? 'Tempo pessoal' : (CalendarEvent::statuses()[$calendarEvent->status ?? CalendarEvent::STATUS_AGENDADO] ?? 'Agendado'),
                'status_icon' => $isTempoPessoal ? null : $calendarEvent->status_icon,
                'arrived_at' => $calendarEvent->arrived_at?->toIso8601String(),
                'cancellation_reason' => $calendarEvent->cancellation_reason,
                'cancellation_notes' => $calendarEvent->cancellation_notes,
                'terminal_info' => self::terminalInfo($calendarEvent),
                'user_id' => $calendarEvent->user_id,
                'user_name' => $calendarEvent->user?->name,
                'user_avatar_url' => $userAvatarUrl,
                'service_id' => $calendarEvent->service_id,
                'service_name' => $calendarEvent->eventServices->isNotEmpty()
                    ? $calendarEvent->eventServices->map(fn ($s) => self::marcacaoServiceLineLabel($s->pivot))->join(', ')
                    : ($calendarEvent->service?->name ?? null),
                'client_id' => $calendarEvent->client_id,
                'client_name' => $calendarEvent->client?->name,
                'client_has_email' => (bool) ($calendarEvent->client_id && $calendarEvent->client?->email && filter_var($calendarEvent->client->email, FILTER_VALIDATE_EMAIL)),
                'client_email' => $calendarEvent->client?->email,
                'client_phone' => $calendarEvent->client?->phone,
                'client_nif' => $calendarEvent->client?->nif,
                'client_address' => $calendarEvent->client?->address,
                'client_postal_code' => $calendarEvent->client?->postal_code,
                'client_locality' => $calendarEvent->client?->locality,
                'client_formatted_phone' => $calendarEvent->client?->formatted_phone,
                'client_avatar_url' => $calendarEvent->client?->avatar ? asset('storage/'.$calendarEvent->client->avatar) : null,
                'client_birth_date' => $calendarEvent->client?->birth_date?->format('Y-m-d'),
                'client_origem' => $calendarEvent->client?->origem,
                'client_profissao' => $calendarEvent->client?->profissao,
                'client_nationality' => $calendarEvent->client?->nationality,
                'client_preferred_schedule' => $calendarEvent->client?->preferred_schedule,
                'client_allergies' => $calendarEvent->client?->allergies,
                'client_contraindications' => $calendarEvent->client?->contraindications,
                'client_has_alerts' => $this->clientHasTechnicalAlerts($calendarEvent->client),
                'client_service_preferences' => $calendarEvent->client?->preferences_notes,
                ...$this->clientSincePayload(
                    $calendarEvent->client,
                    $calendarEvent->client?->store_id ? (int) $calendarEvent->client->store_id : (int) $calendarEvent->store_id
                ),
                'client_last_update' => $calendarEvent->client?->updated_at
                    ? \App\Support\DateTimeDisplay::formatInstant(
                        $calendarEvent->client->updated_at,
                        $calendarEvent->client->store_id ? (int) $calendarEvent->client->store_id : (int) $calendarEvent->store_id,
                        'd/m/Y H:i'
                    )
                    : null,
                'client_tags' => $this->clientTagsPayload($calendarEvent->client),
                ...$this->clientBirthdayMetaForEvent($calendarEvent->client, $calendarEvent->start_at, (int) $calendarEvent->store_id),
                'client_first_visit' => $this->clientFirstVisitForEvent($calendarEvent),
                'client_deposit_standing' => $calendarEvent->client
                    ? app(\App\Services\DepositRequirementService::class)->standingForClient($calendarEvent->client, (int) current_store_id())
                    : null,
                'event_services' => $calendarEvent->eventServices->map(function ($s) {
                    $cat = $s->category;
                    $color = $cat?->color ?? '#6c757d';
                    $duration = $s->pivot->duration ?? $s->duration;
                    $price = (float) ($s->pivot->price ?? $s->price);
                    $extras = $s->pivot->extras->map(fn ($pe) => [
                        'extra_id' => $pe->extra_id,
                        'name' => $pe->extra?->name ?? '',
                        'duration' => $pe->duration ?? $pe->extra?->duration ?? 0,
                        'price' => (float) ($pe->price ?? $pe->extra?->price ?? 0),
                        'formatted_duration' => $this->formatDurationMinutes((int) ($pe->duration ?? $pe->extra?->duration ?? 0)),
                        'formatted_price' => number_format((float) ($pe->price ?? $pe->extra?->price ?? 0), 2, ',', '.').' €',
                    ])->values()->all();

                    return [
                        'id' => $s->id,
                        'service_id' => (int) $s->id,
                        'name' => self::marcacaoServiceLineLabel($s->pivot),
                        'fees' => $s->fees->map(fn ($f) => [
                            'fee_id' => (int) $f->id,
                            'name' => $f->name,
                            'price' => (float) $f->price,
                            'formatted_price' => $f->formatted_price,
                        ])->values()->all(),
                        'service_option_id' => $s->pivot->service_option_id,
                        'option_name' => $s->pivot->option_name,
                        'duration' => $duration,
                        'price' => $price,
                        'original_price' => $s->pivot->original_price !== null ? (float) $s->pivot->original_price : $price,
                        'formatted_price' => $s->pivot->price !== null ? number_format((float) $s->pivot->price, 2, ',', '.').' €' : $s->formatted_price,
                        'formatted_duration' => $this->formatDurationMinutes((int) $duration),
                        'color' => $color,
                        'category_id' => $cat?->id ? (int) $cat->id : null,
                        'category_name' => $cat?->name ?? '',
                        'extras' => $extras,
                    ];
                })->values()->all(),
                'is_source_editable' => $calendarEvent->isSourceEditable(),
                'is_deletable' => $calendarEvent->isDeletableFromCalendar(),
                'is_time_editable' => $calendarEvent->isTimeEditable(),
                'personal_time_type_id' => $calendarEvent->personal_time_type_id,
                'personal_time_type' => $calendarEvent->personalTimeType ? [
                    'id' => $calendarEvent->personalTimeType->id,
                    'name' => $calendarEvent->personalTimeType->name,
                    'icon' => $calendarEvent->personalTimeType->icon,
                    'duration' => $calendarEvent->personalTimeType->duration,
                    'formatted_duration' => $calendarEvent->personalTimeType->formatted_duration,
                ] : null,
                'existing_sale' => null,
                'sales_invoices' => [],
                'booking_paid_amount' => 0.0,
                'invoice_settled' => false,
            ];

            $servicesSubtotal = (float) collect($payload['event_services'] ?? [])->sum(function (array $row): float {
                $base = (float) ($row['price'] ?? 0);
                $extras = collect($row['extras'] ?? [])->sum(fn (array $ex): float => (float) ($ex['price'] ?? 0));

                return $base + $extras;
            });
            $includeCatalogFees = ApplicableFees::includeCatalogFeesForCalendarEvent($calendarEvent);
            $catalogFees = $includeCatalogFees
                ? ApplicableFees::forEventServicesPayload($payload['event_services'], (int) $calendarEvent->store_id)
                : [];
            $subtotalForDue = $includeCatalogFees
                ? round($servicesSubtotal + ApplicableFees::sumPrices($catalogFees), 2)
                : $servicesSubtotal;
            $payload['apply_catalog_fees'] = $includeCatalogFees;
            $payload['catalog_fees'] = $catalogFees;
            $payload['charged_fees'] = $includeCatalogFees
                ? []
                : ApplicableFees::chargedFeesForCalendarEvent((int) $calendarEvent->id);
            $isCancelledEvent = in_array(($calendarEvent->status ?? ''), [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO], true);
            $salesPaidHistorical = (float) Sale::query()
                ->where('calendar_event_id', $calendarEvent->id)
                ->sum(\Illuminate\Support\Facades\DB::raw('COALESCE(valor_pago, total)'));
            $bookingPaid = (float) Booking::query()
                ->where('calendar_event_id', $calendarEvent->id)
                ->where('payment_status', Booking::PAYMENT_PAID)
                ->orderByDesc('id')
                ->value('paid_amount');
            $activeSalesForPaid = $calendarEvent->sales->filter(fn (Sale $s) => $s->status !== Sale::STATUS_ANULADO);
            $bookingReservaPaid = round((float) $activeSalesForPaid
                ->where('scope', Sale::SCOPE_BOOKING_RESERVA)
                ->sum(fn (Sale $s): float => (float) $s->effectiveAmountPaid()), 2);
            $historicalPaid = round(max($salesPaidHistorical, $bookingPaid, $bookingReservaPaid, 0.0), 2);
            $payload['booking_paid_amount'] = ApplicableFees::marcacaoBookingPaidAmountForEvent((int) $calendarEvent->id);
            $payload['invoice_settled'] = $this->isMarcacaoFullySettled($calendarEvent);
            if ($isCancelledEvent && $historicalPaid > 0.00001 && $servicesSubtotal > 0.00001) {
                // Em marcações anuladas preservamos o histórico de pagamentos no resumo do offcanvas.
                $payload['invoice_settled'] = ($historicalPaid + 0.00001) >= $servicesSubtotal;
            }
            $amountDue = ApplicableFees::amountDueCashFromEventId((int) $calendarEvent->id, $subtotalForDue);
            $payload['amount_due'] = $amountDue;
            $pivotSaleIds = \Illuminate\Support\Facades\DB::table('sale_calendar_events')
                ->where('calendar_event_id', (int) $calendarEvent->id)
                ->pluck('sale_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $activeCaixaSaleRecord = Sale::query()
                ->where(function ($q) use ($calendarEvent, $pivotSaleIds): void {
                    $q->where('calendar_event_id', $calendarEvent->id);
                    if ($pivotSaleIds !== []) {
                        $q->orWhereIn('id', $pivotSaleIds);
                    }
                })
                ->where('status', '!=', Sale::STATUS_ANULADO)
                ->where('scope', Sale::SCOPE_CAIXA_LIQUIDACAO)
                ->orderByDesc('id')
                ->first();
            $payload['active_caixa_sale'] = $activeCaixaSaleRecord ? [
                'id' => $activeCaixaSaleRecord->id,
                'numero_fatura' => $activeCaixaSaleRecord->numero_fatura,
                'pdf_url' => route('sales.pdf', $activeCaixaSaleRecord),
                'vendus_url' => $activeCaixaSaleRecord->vendus_document_id ? route('sales.vendus.pdf', $activeCaixaSaleRecord) : null,
                'scope' => $activeCaixaSaleRecord->scope,
                'invoice_status' => $activeCaixaSaleRecord->invoice_status ?? Sale::INVOICE_STATUS_FATURADO,
                'amount' => round($activeCaixaSaleRecord->effectiveAmountPaid(), 2),
            ] : null;
            $payload['settlement_locked'] = $this->isMarcacaoSettlementLocked($calendarEvent);
            // O pré-pagamento já faturado (marcação online paga a 100%) não deixa «fatura final» em falta.
            $payload['pending_final_invoice'] = ($calendarEvent->status === CalendarEvent::STATUS_COMPLETO)
                && $servicesSubtotal > 0.00001
                && $activeCaixaSaleRecord === null
                && $amountDue <= 0.00001
                && ! $activeSalesForPaid->contains(fn (Sale $s): bool => $s->scope === Sale::SCOPE_BOOKING_RESERVA);
            $payload['can_mark_paid'] = MarcacaoPaymentGate::canMarkPaid($calendarEvent);
            // Fatura final anulada: guarda o valor original (para re-emitir) e, se houver, o link da nota de crédito.
            $cancelledCaixaSaleRecord = Sale::query()
                ->where(function ($q) use ($calendarEvent, $pivotSaleIds): void {
                    $q->where('calendar_event_id', $calendarEvent->id);
                    if ($pivotSaleIds !== []) {
                        $q->orWhereIn('id', $pivotSaleIds);
                    }
                })
                ->where('status', Sale::STATUS_ANULADO)
                ->where('scope', Sale::SCOPE_CAIXA_LIQUIDACAO)
                ->whereNull('payment_reversed_at')
                ->orderByDesc('id')
                ->first();
            $payload['cancelled_final_invoice'] = $cancelledCaixaSaleRecord ? [
                'id' => $cancelledCaixaSaleRecord->id,
                'numero_fatura' => $cancelledCaixaSaleRecord->numero_fatura,
                'credit_note_pdf_url' => $cancelledCaixaSaleRecord->hasCreditNote()
                    ? route('sales.credit-note.pdf', $cancelledCaixaSaleRecord)
                    : null,
                'amount' => round($cancelledCaixaSaleRecord->effectiveAmountPaid(), 2),
            ] : null;
            $payload['event_detail_nif_only_editable'] = ($calendarEvent->status === CalendarEvent::STATUS_COMPLETO)
                && $this->isMarcacaoFullySettled($calendarEvent)
                && $activeCaixaSaleRecord === null;
            // Só pré-pagamento (sem fatura final): a marcação continua editável, mesmo paga a 100%.
            $isPartial = ($payload['booking_paid_amount'] > 0.00001 && $amountDue > 0.00001)
                || ($activeCaixaSaleRecord === null && ! $payload['settlement_locked']);

            $sale = Sale::query()
                ->where(function ($q) use ($calendarEvent, $pivotSaleIds): void {
                    $q->where('calendar_event_id', $calendarEvent->id);
                    if ($pivotSaleIds !== []) {
                        $q->orWhereIn('id', $pivotSaleIds);
                    }
                })
                ->where('status', '!=', Sale::STATUS_ANULADO)
                ->latest('id')
                ->first();
            if ($sale && $sale->status !== Sale::STATUS_ANULADO) {
                $payload['existing_sale'] = [
                    'id' => $sale->id,
                    'numero_fatura' => $sale->numero_fatura,
                    'amount_due' => $amountDue,
                    'is_partial' => $isPartial,
                    'pdf_url' => route('sales.pdf', $sale),
                ];
            }

            $payload['sales_invoices'] = $this->salesInvoicesForCalendarEvent($calendarEvent->id);

            if (($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_MARCACAO) {
                $payload = array_merge($payload, $this->marcacaoDepositPayloadForEvent($calendarEvent, $servicesSubtotal));
                $payload['prepayment_wallet_only'] = $this->marcacaoPrepaymentWalletOnly(
                    $calendarEvent,
                    (float) ($payload['booking_paid_amount'] ?? 0),
                );
                $payload['same_day_payable'] = $this->sameDayPayableService->summaryForEvent($calendarEvent);
            }

            if ($calendarEvent->eventable_type === \App\Models\Visit::class && $calendarEvent->eventable_id && $calendarEvent->eventable) {
                try {
                    $visit = $calendarEvent->eventable->load(['opportunity.client', 'property']);
                    $payload['visit'] = [
                        'id' => $visit->id,
                        'scheduled_at' => $visit->scheduled_at?->toIso8601String(),
                        'status' => $visit->status,
                        'opportunity_id' => $visit->opportunity_id,
                        'opportunity_reference' => $visit->opportunity?->reference ?? null,
                        'property_id' => $visit->property_id,
                        'property_title' => $visit->property?->title ?? null,
                        'property_reference' => $visit->property?->reference ?? null,
                        'client_name' => $visit->opportunity?->client?->name ?? null,
                    ];
                } catch (\Exception $e) {
                    // Se houver erro ao carregar visit, continua sem detalhes
                }
            }

            if ($calendarEvent->eventable_type === \App\Models\Lead::class && $calendarEvent->eventable_id && $calendarEvent->eventable) {
                try {
                    $lead = $calendarEvent->eventable;
                    $payload['lead'] = [
                        'id' => $lead->id,
                        'name' => $lead->name,
                        'email' => $lead->email,
                        'phone' => $lead->phone,
                        'formatted_phone' => $lead->formatted_phone,
                        'status' => $lead->status,
                    ];
                } catch (\Exception $e) {
                    // Se houver erro ao carregar lead, continua sem detalhes
                }
            }

            $payload['cash_register_open'] = $this->cashRegisterIsOpen();

            return response()->json($this->sanitizeEventPayloadForUser($payload));
        } catch (\Exception $e) {
            \Log::error('Erro ao carregar evento: '.$e->getMessage(), [
                'event_id' => $calendarEvent->id,
                'exception' => $e,
            ]);

            return response()->json([
                'error' => 'Erro ao carregar detalhes do evento.',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /** Agenda → botão «Pago» → «Ver pagamento»: detalhes do pagamento da marcação (só leitura). */
    public function paymentDetails(CalendarEvent $calendarEvent): JsonResponse
    {
        $user = auth()->user();
        if (! $user instanceof User || $user->isPrestador()) {
            abort(403);
        }
        $this->assertCanAccessCalendarEvent($calendarEvent);
        if (($calendarEvent->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO) {
            abort(404);
        }

        $details = app(\App\Services\MarcacaoPaymentDetailsService::class)->forEvent($calendarEvent);

        return response()->json([
            'success' => true,
            'html' => view('agenda.partials.payment-details', $details + ['event' => $calendarEvent])->render(),
        ]);
    }

    public function activityLog(CalendarEvent $calendarEvent): JsonResponse
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->isAdmin()) {
            abort(403);
        }

        $this->assertCanAccessCalendarEvent($calendarEvent);

        if (($calendarEvent->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO) {
            return response()->json([
                'success' => true,
                'count' => 0,
                'html' => view('activity.partials.activity-log-list', [
                    'activities' => collect(),
                    'hideSubjectLinks' => true,
                ])->render(),
            ]);
        }

        $calendarEvent->loadMissing(['client', 'eventServices', 'service', 'onlineBooking']);

        $activities = ActivityLogSyntheticMarcacao::injectLegalAcceptance(
            ActivityLogSyntheticMarcacao::injectMissingZappyCreation(
                ActivityLogQuery::forSubject($calendarEvent),
                $calendarEvent,
            ),
            $calendarEvent,
        );

        $html = view('activity.partials.activity-log-list', [
            'activities' => $activities,
            'hideSubjectLinks' => true,
        ])->render();

        return response()->json([
            'success' => true,
            'count' => $activities->count(),
            'html' => $html,
        ]);
    }

    public function sameDayPayable(CalendarEvent $calendarEvent): JsonResponse
    {
        if ((int) $calendarEvent->store_id !== (int) current_store_id()) {
            abort(404);
        }

        $this->assertCanAccessCalendarEvent($calendarEvent);

        if (auth()->user()->isPrestador()) {
            return response()->json([
                'count' => 0,
                'total_due' => 0.0,
                'rows' => [],
            ]);
        }

        if (($calendarEvent->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO) {
            return response()->json([
                'count' => 0,
                'total_due' => 0.0,
                'rows' => [],
            ]);
        }

        return response()->json($this->sameDayPayableService->summaryForEvent($calendarEvent));
    }

    /**
     * Store a new manual (or outro) event.
     */
    public function store(Request $request)
    {
        $eventTypeForUserRule = (string) $request->input('event_type', '');
        $userIdStoreIds = $eventTypeForUserRule === CalendarEvent::TYPE_MARCACAO
            ? $this->accessibleAgendaStoreIds()
            : [(int) current_store_id()];

        $rules = [
            'title' => ['required_without:personal_time_type_id', 'nullable', 'string', 'max:255'],
            'personal_time_type_id' => ['nullable', Rule::exists('personal_time_types', 'id')->where(fn ($q) => $q->where('organization_id', current_organization_id()))],
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after_or_equal:start_at'],
            'description' => ['nullable', 'string'],
            'technical_formula' => ['nullable', 'string', 'max:5000'],
            'technical_products' => ['nullable', 'string', 'max:5000'],
            'technical_notes' => ['nullable', 'string', 'max:5000'],
            'clinical_sheet' => ['nullable', 'array'],
            'clinical_sheet.by_category' => ['nullable', 'array'],
            'event_type' => ['required', 'in:manual,outro,marcacao,tempo_pessoal'],
            // Na criação: só estados operacionais (sem faltou/cancelado/completo)
            'status' => ['sometimes', 'nullable', 'string', 'in:agendado,notificado,confirmado,chegou,iniciado'],
            'user_id' => ['nullable', Rule::exists('agents', 'user_id')->where(fn ($q) => $q->whereIn('store_id', $userIdStoreIds)->where('status', Agent::STATUS_ACTIVE))],
            'client_id' => ['nullable', Rule::exists('clients', 'id')->where(fn ($q) => $q->where('organization_id', current_organization_id()))],
            'service_id' => ['nullable', Rule::exists('services', 'id')->where(fn ($q) => $q->where('organization_id', current_organization_id())->whereNull('deleted_at'))],
            'services' => ['nullable', 'array'],
            'services.*.service_id' => ['required_with:services', Rule::exists('services', 'id')->where(fn ($q) => $q->where('organization_id', current_organization_id())->whereNull('deleted_at'))],
            'services.*.service_option_id' => ['nullable', 'integer', 'exists:service_options,id'],
            'services.*.duration' => ['nullable', 'integer', 'min:1'],
            'services.*.price' => ['nullable', 'numeric', 'min:0'],
            'services.*.original_price' => ['nullable', 'numeric', 'min:0'],
            'services.*.extras' => ['nullable', 'array'],
            'services.*.extras.*.extra_id' => [
                'nullable',
                Rule::exists('extras', 'id')->where(fn ($q) => $q->whereIn(
                    'extra_category_id',
                    ExtraCategory::query()->forStore(current_store_id())->select('id')
                )),
            ],
            'services.*.extras.*.duration' => ['nullable', 'integer', 'min:0'],
            'services.*.extras.*.price' => ['nullable', 'numeric', 'min:0'],
        ];
        $validated = $request->validate($rules);

        $servicesPayload = $request->input('services', []);
        if (is_array($servicesPayload) && $servicesPayload !== []) {
            $this->assertMarcacaoServicesOptionsValid($servicesPayload, false);
        }

        if (($validated['event_type'] ?? '') === CalendarEvent::TYPE_TEMPO_PESSOAL) {
            $personalTypeId = $validated['personal_time_type_id'] ?? null;
            if ($personalTypeId) {
                $type = PersonalTimeType::forOrganization((int) current_organization_id())->find($personalTypeId);
                $validated['title'] = $type?->name ?? $validated['title'] ?? 'Tempo pessoal';
                $validated['personal_time_type_id'] = (int) $personalTypeId;
            } else {
                $validated['title'] = $validated['title'] ?? 'Tempo pessoal';
            }
        }

        if (($validated['event_type'] ?? '') === CalendarEvent::TYPE_MARCACAO) {
            $this->assertMarcacaoClientRequired($request);
            if (! empty($servicesPayload)) {
                $validated['service_id'] = (int) $servicesPayload[0]['service_id'];
            } else {
                $request->validate(['service_id' => ['required', Rule::exists('services', 'id')->where(fn ($q) => $q->where('organization_id', current_organization_id())->whereNull('deleted_at'))]]);
                $validated['service_id'] = $request->input('service_id');
            }
        } else {
            $validated['service_id'] = null;
        }

        $eventType = (string) ($validated['event_type'] ?? '');
        if (in_array($eventType, [CalendarEvent::TYPE_MARCACAO, CalendarEvent::TYPE_TEMPO_PESSOAL], true)) {
            $actor = auth()->user();
            if ($actor instanceof User && ! $actor->isAdmin()) {
                $storeId = (int) current_store_id();
                $startUtc = Carbon::parse($validated['start_at'])->utc();
                if (CalendarEvent::startIsTooFarInPastForStore($startUtc, $storeId)) {
                    throw ValidationException::withMessages([
                        'start_at' => [
                            $eventType === CalendarEvent::TYPE_TEMPO_PESSOAL
                                ? 'Não é possível criar tempos pessoais no passado.'
                                : 'Não é possível criar marcações no passado.',
                        ],
                    ]);
                }
            }
        }

        if ($eventType === CalendarEvent::TYPE_TEMPO_PESSOAL) {
            $this->assertTempoPessoalWithinStoreHoursIfEnabled(
                (string) $validated['start_at'],
                (string) $validated['end_at'],
                (int) current_store_id(),
            );
        }

        $validated['user_id'] = $validated['user_id'] ?? auth()->id();
        if (auth()->user()->isPrestador()) {
            $validated['user_id'] = auth()->id();
        }
        $validated['client_id'] = $request->input('client_id');
        if ($validated['user_id'] && User::find($validated['user_id'])?->role === User::ROLE_ADMIN) {
            return response()->json([
                'success' => false,
                'message' => 'Não é possível atribuir o evento a um Administrador.',
            ], 422);
        }
        $createStatus = (string) ($validated['status'] ?? '');
        $validated['status'] = $createStatus !== '' ? $createStatus : CalendarEvent::STATUS_AGENDADO;
        $validated['store_id'] = current_store_id();
        if (($validated['event_type'] ?? '') === CalendarEvent::TYPE_MARCACAO) {
            $validated['marcacao_source'] = \App\Support\ActivityLogMarcacaoOrigin::AGENDA;
            $agentStoreId = $this->resolveAgentStoreIdForUser(
                $validated['user_id'] ? (int) $validated['user_id'] : null,
                $this->accessibleAgendaStoreIds(),
            );
            if ($agentStoreId !== null) {
                $validated['store_id'] = $agentStoreId;
            }
            if (is_array($servicesPayload) && $servicesPayload !== []) {
                $this->assertMarcacaoOptionsAllowedForAgent(
                    $servicesPayload,
                    $validated['user_id'] ? (int) $validated['user_id'] : null,
                    (int) $validated['store_id'],
                );
                $this->assertMarcacaoExtrasAllowedForAgent(
                    $servicesPayload,
                    $validated['user_id'] ? (int) $validated['user_id'] : null,
                    (int) $validated['store_id'],
                    null,
                );
            }
        }

        $holdGuard = $this->bookingSlotHoldGuard(
            $request,
            $validated['user_id'] ? (int) $validated['user_id'] : null,
            (string) $validated['start_at'],
            (string) $validated['end_at'],
        );
        if ($holdGuard['response'] !== null) {
            return $holdGuard['response'];
        }

        $clinicalSubmitted = $request->input('clinical_sheet');
        unset($validated['clinical_sheet']);
        $categoryIdsForSheet = $this->clinicalSheetService->categoryIdsForServiceIds(
            collect(is_array($servicesPayload) ? $servicesPayload : [])
                ->map(fn ($row) => (int) ($row['service_id'] ?? 0))
                ->filter()
                ->values()
                ->all()
                ?: [((int) ($validated['service_id'] ?? 0))]
        );
        if (is_array($clinicalSubmitted)) {
            $this->clinicalSheetService->validateSubmitted($categoryIdsForSheet, $clinicalSubmitted);
            $validated['clinical_sheet'] = $this->clinicalSheetService->buildSnapshot($categoryIdsForSheet, $clinicalSubmitted);
        }

        $event = CalendarEvent::create($validated);
        app(BookingSlotHoldService::class)->releaseForAgendaOverride($holdGuard['holds']);

        if (! empty($servicesPayload)) {
            $servicesById = Service::query()
                ->forStore(current_store_id())
                ->whereIn('id', array_values(array_unique(array_map(fn ($row) => (int) ($row['service_id'] ?? 0), $servicesPayload))))
                ->with(['options' => fn ($q) => $q->orderBy('sort_order')])
                ->get()
                ->keyBy('id');
            foreach ($servicesPayload as $i => $item) {
                $pivot = $this->pivotAttributesForMarcacaoServiceLine($item, $i, $servicesById);
                $event->eventServices()->attach((int) $item['service_id'], $pivot);
            }
            $event->load('eventServices');
            $ordered = $event->eventServices->sortBy(fn ($s) => $s->pivot->sort_order)->values();
            foreach ($ordered as $i => $svc) {
                $extras = $servicesPayload[$i]['extras'] ?? [];
                foreach ($extras as $j => $ex) {
                    \App\Models\CalendarEventServiceExtra::create([
                        'calendar_event_service_id' => $svc->pivot->id,
                        'extra_id' => (int) ($ex['extra_id'] ?? 0),
                        'duration' => isset($ex['duration']) ? (int) $ex['duration'] : null,
                        'price' => isset($ex['price']) ? (float) $ex['price'] : null,
                        'sort_order' => $j,
                    ]);
                }
            }
            if ($event->event_type === CalendarEvent::TYPE_MARCACAO) {
                $this->servicesActivityLogger->logAssociated(
                    $event,
                    $this->marcacaoServicesSnapshotFromPayload($servicesPayload),
                    auth()->user(),
                );
            }
        }

        if ($event->event_type === CalendarEvent::TYPE_MARCACAO && $event->user_id) {
            $event->load(['client', 'service', 'eventServices']);
            $this->notifyMarcacaoRecipient((int) $event->user_id, $event, 'assigned');
            $this->notifyClientAppointmentCreated($event);
        }

        $createdStoreId = (int) $event->store_id;
        $currentStoreId = (int) current_store_id();
        $createdOnOtherStore = $createdStoreId !== $currentStoreId;
        $createdStoreName = null;
        if ($createdOnOtherStore) {
            $event->loadMissing('store');
            $createdStoreName = $event->store?->name;
        }

        return response()->json([
            'success' => true,
            'message' => $createdOnOtherStore && $createdStoreName
                ? 'Marcação criada em '.$createdStoreName.'.'
                : 'Evento criado com sucesso.',
            'event' => $this->formatEventForCalendar($event),
            'store_transferred' => $createdOnOtherStore,
            'store_id' => $createdStoreId,
            'store_name' => $createdStoreName,
        ]);
    }

    /**
     * Update an event. For source-linked events only start_at/end_at can be updated.
     * user_id can be updated when reassigning consultant (e.g. drag to another column in resource view).
     */
    public function update(Request $request, CalendarEvent $calendarEvent)
    {
        $this->assertCanAccessCalendarEvent($calendarEvent);

        if ($denied = $this->denyPrestadorRestrictedMarcacaoUpdate($request, $calendarEvent)) {
            return $denied;
        }

        if ($this->isMarcacaoSettlementLocked($calendarEvent)) {
            return response()->json([
                'success' => false,
                'message' => 'Marcação faturada; reverta a venda para editar.',
            ], 422);
        }

        if (($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_MARCACAO && $calendarEvent->isMarcacaoStatusLocked()) {
            return response()->json([
                'success' => false,
                'message' => 'Marcações com estado «Faltou» ou «Cancelado» não podem ser alteradas.',
            ], 422);
        }

        $actor = auth()->user();
        $isAdmin = $actor instanceof User && $actor->isAdmin();
        if (
            ! $isAdmin
            && ($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_TEMPO_PESSOAL
            && $calendarEvent->startsInPastForStore(CalendarEvent::PAST_CREATE_GRACE_MINUTES)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Tempos pessoais passados não podem ser editados.',
            ], 422);
        }

        $userIdStoreIds = ($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_MARCACAO
            ? $this->accessibleAgendaStoreIds()
            : [(int) current_store_id()];

        $rules = [
            'start_at' => ['sometimes', 'date'],
            'end_at' => ['sometimes', 'date'],
            'user_id' => ['nullable', Rule::exists('agents', 'user_id')->where(fn ($q) => $q->whereIn('store_id', $userIdStoreIds)->where('status', Agent::STATUS_ACTIVE))],
            'status' => ['sometimes', 'string', 'in:agendado,notificado,confirmado,chegou,iniciado,terminado,faltou,cancelado'],
            'cancellation_reason' => ['nullable', 'string', 'max:1000'],
            'cancellation_outra_text' => ['nullable', 'string', 'max:1000'],
            'cancellation_notes' => ['nullable', 'string', 'max:1000'],
            'cancellation_type' => ['nullable', 'string', 'in:faltou,cancelado'],
            'refund_reserva' => ['nullable', 'boolean'],
            'avisou_dentro_prazo' => ['nullable', 'boolean'],
            'client_id' => ['nullable', Rule::exists('clients', 'id')->where(fn ($q) => $q->where('organization_id', current_organization_id()))],
            'services' => ['nullable', 'array'],
            'services.*.service_id' => ['required_with:services', Rule::exists('services', 'id')->where(fn ($q) => $q->where('organization_id', current_organization_id()))],
            'services.*.service_option_id' => ['nullable', 'integer', 'exists:service_options,id'],
            'services.*.duration' => ['nullable', 'integer', 'min:1'],
            'services.*.price' => ['nullable', 'numeric', 'min:0'],
            'services.*.original_price' => ['nullable', 'numeric', 'min:0'],
            'services.*.extras' => ['nullable', 'array'],
            'services.*.extras.*.extra_id' => [
                'nullable',
                Rule::exists('extras', 'id')->where(fn ($q) => $q->whereIn(
                    'extra_category_id',
                    ExtraCategory::query()->forStore(current_store_id())->select('id')
                )),
            ],
            'services.*.extras.*.duration' => ['nullable', 'integer', 'min:0'],
            'services.*.extras.*.price' => ['nullable', 'numeric', 'min:0'],
            'notify_client' => ['sometimes', 'boolean'],
        ];

        if ($calendarEvent->isSourceEditable()) {
            $rules['title'] = ['sometimes', 'string', 'max:255'];
            $rules['personal_time_type_id'] = ['nullable', Rule::exists('personal_time_types', 'id')->where(fn ($q) => $q->where('organization_id', current_organization_id()))];
            $rules['description'] = ['nullable', 'string'];
            $rules['technical_formula'] = ['nullable', 'string', 'max:5000'];
            $rules['technical_products'] = ['nullable', 'string', 'max:5000'];
            $rules['technical_notes'] = ['nullable', 'string', 'max:5000'];
            $rules['clinical_sheet'] = ['nullable', 'array'];
            $rules['clinical_sheet.by_category'] = ['nullable', 'array'];
            $rules['event_type'] = ['sometimes', 'in:manual,outro,marcacao,tempo_pessoal'];
            $rules['service_id'] = ['nullable', Rule::exists('services', 'id')->where(fn ($q) => $q->where('organization_id', current_organization_id()))];
        }

        $validated = $request->validate($rules);

        if (($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_MARCACAO && $request->has('client_id')) {
            $this->assertMarcacaoClientRequired($request);
        }

        $servicesPayload = $request->input('services', []);
        $keepOptionIds = [];
        if (is_array($servicesPayload) && $servicesPayload !== []) {
            // withTrashed: permite manter/editar marcações cujo serviço já foi para o Arquivo.
            $keepOptionIds = $calendarEvent->eventServices()
                ->pluck('calendar_event_services.service_option_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
            $this->assertMarcacaoServicesOptionsValid($servicesPayload, true, $keepOptionIds);
        }
        if (($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_MARCACAO) {
            $targetUserId = $request->exists('user_id')
                ? ($request->input('user_id') ? (int) $request->input('user_id') : null)
                : ($calendarEvent->user_id ? (int) $calendarEvent->user_id : null);
            $userChanged = (int) ($calendarEvent->user_id ?? 0) !== (int) ($targetUserId ?? 0);
            $payloadForOptions = is_array($servicesPayload) && $servicesPayload !== []
                ? $servicesPayload
                : ($userChanged ? $this->marcacaoOptionsPayloadFromEvent($calendarEvent) : []);
            if ($payloadForOptions !== []) {
                $this->assertMarcacaoOptionsAllowedForAgent(
                    $payloadForOptions,
                    $targetUserId,
                    (int) ($calendarEvent->store_id ?: current_store_id()),
                    $userChanged ? [] : $keepOptionIds,
                );
            }
            $payloadForExtras = is_array($servicesPayload) && $servicesPayload !== []
                ? $servicesPayload
                : ($userChanged ? $this->marcacaoExtrasPayloadFromEvent($calendarEvent) : []);
            if ($payloadForExtras !== []) {
                $this->assertMarcacaoExtrasAllowedForAgent(
                    $payloadForExtras,
                    $targetUserId,
                    (int) ($calendarEvent->store_id ?: current_store_id()),
                    $userChanged ? null : $calendarEvent,
                );
            }
        }

        if (
            ! $isAdmin
            && ($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_TEMPO_PESSOAL
            && isset($validated['start_at'])
        ) {
            $storeId = (int) ($calendarEvent->store_id ?: current_store_id());
            $startUtc = Carbon::parse($validated['start_at'])->utc();
            if (CalendarEvent::startIsTooFarInPastForStore($startUtc, $storeId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Não é possível mover tempos pessoais para o passado.',
                ], 422);
            }
        }

        if (($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_TEMPO_PESSOAL) {
            $startAt = isset($validated['start_at'])
                ? (string) $validated['start_at']
                : ($calendarEvent->start_at?->toIso8601String() ?? '');
            $endAt = isset($validated['end_at'])
                ? (string) $validated['end_at']
                : ($calendarEvent->end_at?->toIso8601String() ?? '');
            if ($startAt !== '' && $endAt !== '') {
                try {
                    $this->assertTempoPessoalWithinStoreHoursIfEnabled(
                        $startAt,
                        $endAt,
                        (int) ($calendarEvent->store_id ?: current_store_id()),
                    );
                } catch (ValidationException $e) {
                    return response()->json([
                        'success' => false,
                        'message' => collect($e->errors())->flatten()->first() ?: 'Horário inválido.',
                    ], 422);
                }
            }
        }

        $holdGuardHolds = collect();
        $guardUserId = array_key_exists('user_id', $validated)
            ? ($validated['user_id'] ? (int) $validated['user_id'] : null)
            : ($calendarEvent->user_id ? (int) $calendarEvent->user_id : null);
        $guardTimeChanges = $calendarEvent->isTimeEditable() && (isset($validated['start_at']) || isset($validated['end_at']));
        $guardUserChanges = $guardUserId !== null && $guardUserId !== (int) ($calendarEvent->user_id ?? 0);
        if ($guardTimeChanges || $guardUserChanges) {
            $holdGuard = $this->bookingSlotHoldGuard(
                $request,
                $guardUserId,
                isset($validated['start_at']) ? (string) $validated['start_at'] : ($calendarEvent->start_at?->toIso8601String() ?? ''),
                isset($validated['end_at']) ? (string) $validated['end_at'] : ($calendarEvent->end_at?->toIso8601String() ?? ''),
            );
            if ($holdGuard['response'] !== null) {
                return $holdGuard['response'];
            }
            $holdGuardHolds = $holdGuard['holds'];
        }

        $prevStatus = $calendarEvent->status ?? CalendarEvent::STATUS_AGENDADO;
        $timeChanged = false;
        $userIdChanged = false;
        $servicesWillChange = false;
        $beforeServicesSnapshot = [];
        $afterServicesSnapshot = [];
        $newAssigneeUserId = null;
        $previousTechnicianName = null;
        $statusChangedInUpdate = false;
        $notifyPrevStart = $calendarEvent->start_at?->copy();
        $notifyPrevEnd = $calendarEvent->end_at?->copy();

        if (isset($validated['event_type']) && $validated['event_type'] === CalendarEvent::TYPE_MARCACAO && $calendarEvent->isSourceEditable()) {
            if (! empty($servicesPayload)) {
                $validated['service_id'] = (int) $servicesPayload[0]['service_id'];
            } elseif (! array_key_exists('service_id', $validated)) {
                $request->validate(['service_id' => ['required', Rule::exists('services', 'id')->where(fn ($q) => $q->where('organization_id', current_organization_id()))]]);
                $validated['service_id'] = $request->input('service_id');
            }
        } elseif (isset($validated['event_type']) && $validated['event_type'] !== CalendarEvent::TYPE_MARCACAO) {
            $validated['service_id'] = null;
        }

        $tz = config('app.timezone');
        $storeTz = StoreBusinessTime::timezoneForStore((int) ($calendarEvent->store_id ?? 0));

        if ($calendarEvent->isTimeEditable() && (isset($validated['start_at']) || isset($validated['end_at']))) {
            $updates = [];
            $oldStartDay = $calendarEvent->start_at?->copy()->timezone($storeTz)->toDateString();
            if (isset($validated['start_at'])) {
                $newStart = Carbon::parse($validated['start_at'])->timezone($tz)->format('Y-m-d H:i:s');
                $oldStart = $calendarEvent->start_at?->copy()->timezone($tz)->format('Y-m-d H:i:s');
                if ($newStart !== $oldStart) {
                    $updates['start_at'] = $validated['start_at'];
                }
            }
            if (isset($validated['end_at'])) {
                $newEnd = Carbon::parse($validated['end_at'])->timezone($tz)->format('Y-m-d H:i:s');
                $oldEnd = $calendarEvent->end_at?->copy()->timezone($tz)->format('Y-m-d H:i:s');
                if ($newEnd !== $oldEnd) {
                    $updates['end_at'] = $validated['end_at'];
                }
            }
            if (isset($updates['start_at'])
                && ($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_MARCACAO
                && $oldStartDay !== null) {
                $newStartDay = Carbon::parse($updates['start_at'])->timezone($storeTz)->toDateString();
                if ($newStartDay !== $oldStartDay) {
                    $updates['booking_sms_reminder_sent_at'] = null;
                    $updates['booking_sms_reminder_failed_at'] = null;
                    $updates['booking_sms_same_day_sent_at'] = null;
                    $updates['booking_sms_same_day_failed_at'] = null;
                    $updates['booking_email_reminder_sent_at'] = null;
                    $updates['booking_email_reminder_failed_at'] = null;
                    $updates['booking_email_same_day_sent_at'] = null;
                    $updates['booking_email_same_day_failed_at'] = null;
                    if ((string) $calendarEvent->status === CalendarEvent::STATUS_NOTIFICADO) {
                        $updates['status'] = CalendarEvent::STATUS_AGENDADO;
                    }
                }
            }
            if ($updates !== []) {
                $timeChanged = true;
                $calendarEvent->update($updates);

                if ($calendarEvent->eventable_type === \App\Models\Visit::class && $calendarEvent->eventable) {
                    $calendarEvent->eventable->update([
                        'scheduled_at' => $calendarEvent->start_at,
                    ]);
                }
                if ($calendarEvent->eventable_type === \App\Models\Lead::class && $calendarEvent->eventable) {
                    $calendarEvent->eventable->update([
                        'scheduled_at' => $calendarEvent->start_at,
                    ]);
                }
            }
        }

        $storeTransferred = false;
        $destinationStoreName = null;
        $previousStoreId = (int) ($calendarEvent->store_id ?? 0);

        if (array_key_exists('user_id', $validated)) {
            $newUserId = $validated['user_id'] ? (int) $validated['user_id'] : null;
            if ($newUserId && User::find($newUserId)?->role === User::ROLE_ADMIN) {
                return response()->json([
                    'success' => false,
                    'message' => 'Não é possível atribuir o evento a um Administrador.',
                ], 422);
            }
            $currentUserId = $calendarEvent->user_id ? (int) $calendarEvent->user_id : null;
            if ($currentUserId !== $newUserId) {
                $userIdChanged = true;
                $newAssigneeUserId = $newUserId;
                if ($currentUserId) {
                    $previousTechnicianName = User::query()->find($currentUserId)?->name;
                }
                $calendarEvent->user_id = $newUserId;

                if (($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_MARCACAO && $newUserId) {
                    $agentStoreId = $this->resolveAgentStoreIdForUser($newUserId, $userIdStoreIds);
                    if ($agentStoreId !== null && $agentStoreId !== (int) $calendarEvent->store_id) {
                        $calendarEvent->store_id = $agentStoreId;
                        $storeTransferred = true;
                    }
                }

                $calendarEvent->save();

                if ($storeTransferred) {
                    $calendarEvent->loadMissing('store');
                    $destinationStoreName = $calendarEvent->store?->name;
                    $booking = $calendarEvent->onlineBooking;
                    if ($booking && (int) $booking->store_id !== (int) $calendarEvent->store_id) {
                        $booking->update(['store_id' => (int) $calendarEvent->store_id]);
                    }
                }
            }
        }

        if (isset($validated['status'])) {
            $newStatus = $validated['status'];
            $update = ['status' => $newStatus];
            if (in_array($newStatus, [CalendarEvent::STATUS_FALTOU, CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO], true)) {
                $update['cancellation_reason'] = isset($validated['cancellation_reason']) ? trim($validated['cancellation_reason']) ?: null : null;
                $update['cancellation_notes'] = isset($validated['cancellation_notes']) ? trim($validated['cancellation_notes']) ?: null : null;
                $update['cancellation_type'] = $validated['cancellation_type'] ?? $newStatus;
                $update['refund_reserva'] = array_key_exists('refund_reserva', $validated) ? (bool) $validated['refund_reserva'] : null;
                $update['avisou_dentro_prazo'] = array_key_exists('avisou_dentro_prazo', $validated) ? (bool) $validated['avisou_dentro_prazo'] : null;
                if ($newStatus === CalendarEvent::STATUS_CANCELADO) {
                    $update['cancellation_channel'] = CalendarEvent::CANCEL_CHANNEL_AGENDA;
                }
            } else {
                $update['cancellation_reason'] = null;
                $update['terminal_reason_id'] = null;
                $update['cancellation_channel'] = null;
                $update['cancellation_notes'] = null;
                $update['cancellation_type'] = null;
                $update['refund_reserva'] = null;
                $update['avisou_dentro_prazo'] = null;
            }
            if ($this->calendarEventStatusPayloadDiffers($calendarEvent, $update)) {
                $calendarEvent->update($update);
                $statusChangedInUpdate = true;
            }
        }

        if ($calendarEvent->isSourceEditable()) {
            $allowed = ['title', 'description', 'technical_formula', 'technical_products', 'technical_notes', 'event_type', 'service_id', 'client_id', 'personal_time_type_id'];
            $toUpdate = array_filter($validated, fn ($k) => in_array($k, $allowed, true), ARRAY_FILTER_USE_KEY);
            if ($request->has('clinical_sheet')) {
                $clinicalSubmitted = $request->input('clinical_sheet');
                $categoryIdsForSheet = $this->clinicalSheetService->categoryIdsForServiceIds(
                    collect(is_array($servicesPayload) ? $servicesPayload : [])
                        ->map(fn ($row) => (int) ($row['service_id'] ?? 0))
                        ->filter()
                        ->values()
                        ->all()
                );
                if ($categoryIdsForSheet === []) {
                    $categoryIdsForSheet = $this->clinicalSheetService->categoryIdsForEvent($calendarEvent);
                }
                if (is_array($clinicalSubmitted)) {
                    $this->clinicalSheetService->validateSubmitted($categoryIdsForSheet, $clinicalSubmitted);
                    $toUpdate['clinical_sheet'] = $this->clinicalSheetService->buildSnapshot($categoryIdsForSheet, $clinicalSubmitted);
                } else {
                    $toUpdate['clinical_sheet'] = null;
                }
            }
            if (isset($toUpdate['personal_time_type_id']) && $calendarEvent->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL) {
                $type = PersonalTimeType::forOrganization((int) current_organization_id())->find($toUpdate['personal_time_type_id']);
                if ($type) {
                    $toUpdate['title'] = $type->name;
                }
            }
            $toUpdate = $this->filterCalendarEventScalarChanges($calendarEvent, $toUpdate);

            $servicesWillChange = false;
            $beforeServicesSnapshot = [];
            $afterServicesSnapshot = [];
            if (! empty($servicesPayload) && $calendarEvent->event_type === CalendarEvent::TYPE_MARCACAO) {
                $beforeServicesSnapshot = $this->marcacaoServicesSnapshotFromModel($calendarEvent);
                $afterServicesSnapshot = $this->marcacaoServicesSnapshotFromPayload($servicesPayload);
                $servicesWillChange = json_encode($beforeServicesSnapshot) !== json_encode($afterServicesSnapshot);
            }

            $pendingTitleForServices = null;
            if ($servicesWillChange && array_key_exists('title', $toUpdate)) {
                $pendingTitleForServices = $toUpdate['title'];
                unset($toUpdate['title']);
            }

            if ($toUpdate !== []) {
                $calendarEvent->update($toUpdate);
            }

            if ($servicesWillChange) {
                $calendarEvent->eventServices()->detach();
                $servicesById = Service::query()
                    ->withTrashed()
                    ->forStore(current_store_id())
                    ->whereIn('id', array_values(array_unique(array_map(fn ($row) => (int) ($row['service_id'] ?? 0), $servicesPayload))))
                    ->with(['allOptions'])
                    ->get()
                    ->keyBy('id');
                foreach ($servicesPayload as $i => $item) {
                    $pivot = $this->pivotAttributesForMarcacaoServiceLine($item, $i, $servicesById);
                    $calendarEvent->eventServices()->attach((int) $item['service_id'], $pivot);
                }
                $calendarEvent->load('eventServices');
                $ordered = $calendarEvent->eventServices->sortBy(fn ($s) => $s->pivot->sort_order)->values();
                foreach ($ordered as $i => $svc) {
                    $extras = $servicesPayload[$i]['extras'] ?? [];
                    foreach ($extras as $j => $ex) {
                        \App\Models\CalendarEventServiceExtra::create([
                            'calendar_event_service_id' => $svc->pivot->id,
                            'extra_id' => (int) ($ex['extra_id'] ?? 0),
                            'duration' => isset($ex['duration']) ? (int) $ex['duration'] : null,
                            'price' => isset($ex['price']) ? (float) $ex['price'] : null,
                            'sort_order' => $j,
                        ]);
                    }
                }
                $calendarEvent->refresh();

                if ($pendingTitleForServices !== null) {
                    $calendarEvent->disableLogging();
                    $calendarEvent->update(['title' => $pendingTitleForServices]);
                    $calendarEvent->enableLogging();
                }

                $this->servicesActivityLogger->logChanged(
                    $calendarEvent,
                    $beforeServicesSnapshot,
                    $afterServicesSnapshot,
                    auth()->user(),
                );
            }
        }

        $freshEvent = $calendarEvent->fresh(['client', 'service', 'eventServices', 'user', 'store']);
        $servicesAdded = [];
        $servicesRemoved = [];
        if ($servicesWillChange && $freshEvent) {
            $diff = $this->servicesActivityLogger->addedAndRemovedLabels(
                $beforeServicesSnapshot,
                $afterServicesSnapshot,
                (int) ($freshEvent->store_id ?? 0),
            );
            $servicesAdded = $diff['added'];
            $servicesRemoved = $diff['removed'];
        }

        if ($freshEvent && $freshEvent->event_type === CalendarEvent::TYPE_MARCACAO) {
            $prevStartIso = $notifyPrevStart?->toIso8601String();
            $prevEndIso = $notifyPrevEnd?->toIso8601String();

            if ($userIdChanged && $newAssigneeUserId !== null) {
                $this->notifyMarcacaoRecipient(
                    $newAssigneeUserId,
                    $freshEvent,
                    'reassigned',
                    null,
                    $prevStartIso,
                    $prevEndIso,
                    $previousTechnicianName,
                    $servicesAdded,
                    $servicesRemoved,
                );
            } elseif (($timeChanged || $servicesWillChange) && $freshEvent->user_id) {
                $this->notifyMarcacaoRecipient(
                    (int) $freshEvent->user_id,
                    $freshEvent,
                    'rescheduled',
                    null,
                    $prevStartIso,
                    $prevEndIso,
                    null,
                    $servicesAdded,
                    $servicesRemoved,
                );
            }
            if ($statusChangedInUpdate && $freshEvent->user_id) {
                $this->notifyMarcacaoRecipient((int) $freshEvent->user_id, $freshEvent, 'status_changed', $prevStatus);
            }
        }

        $notifyClientWanted = $request->boolean('notify_client');
        if (
            $notifyClientWanted
            && ($timeChanged || $servicesWillChange)
            && $freshEvent
            && $freshEvent->event_type === CalendarEvent::TYPE_MARCACAO
            && $freshEvent->shouldSendBookingNotifications()
            && $freshEvent->client_id
        ) {
            $clientEmail = $freshEvent->client?->email;
            if (
                $this->clientAllowsEmailBookingUpdates($freshEvent->client)
                && $clientEmail
                && filter_var($clientEmail, FILTER_VALIDATE_EMAIL)
            ) {
                try {
                    Notification::route('mail', $this->resolveClientNotificationRecipientEmail($clientEmail))
                        ->notify(
                            (new ClientAppointmentRescheduledNotification(
                                (int) $freshEvent->id,
                                $notifyPrevStart?->toIso8601String(),
                                $notifyPrevEnd?->toIso8601String(),
                                $servicesAdded,
                                $servicesRemoved,
                            ))->locale(BookingLocale::emailLocale())
                        );
                } catch (\Throwable $e) {
                    \Log::warning('Falha ao enviar email de remarcação ao cliente.', [
                        'calendar_event_id' => $freshEvent->id,
                        'client_email' => $clientEmail,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        app(BookingSlotHoldService::class)->releaseForAgendaOverride($holdGuardHolds);

        $freshForResponse = $calendarEvent->fresh(['eventServices', 'store']);
        $message = 'Evento atualizado com sucesso.';
        if ($storeTransferred && $destinationStoreName) {
            $message = 'Marcação transferida para '.$destinationStoreName.'.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'event' => $this->formatEventForCalendar($freshForResponse),
            'store_transferred' => $storeTransferred,
            'store_id' => $freshForResponse ? (int) $freshForResponse->store_id : null,
            'store_name' => $destinationStoreName,
            'previous_store_id' => $previousStoreId,
        ]);
    }

    /**
     * Delete an event. Only manual/outro events can be deleted from calendar.
     * Only the responsible user can delete, except for tempo_pessoal: admin/receção can delete any.
     */
    public function destroy(CalendarEvent $calendarEvent)
    {
        $this->assertCanAccessCalendarEvent($calendarEvent);

        $user = auth()->user();
        $isOwner = $calendarEvent->user_id === null || $calendarEvent->user_id === auth()->id();
        $staffCanDeleteTempoPessoal = $calendarEvent->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL
            && $user instanceof User
            && $user->canDeleteAnyPersonalTimeOnAgenda();
        if (! $isOwner && ! $staffCanDeleteTempoPessoal) {
            abort(403, 'Apenas o consultor responsável pode eliminar este evento.');
        }
        if (! $calendarEvent->isDeletableFromCalendar()) {
            return response()->json([
                'success' => false,
                'message' => 'Este evento não pode ser eliminado pela agenda. Elimine-o na origem (visita ou lead).',
            ], 422);
        }

        if (
            $calendarEvent->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL
            && (! $user instanceof User || ! $user->isAdmin())
            && $calendarEvent->startsInPastForStore(CalendarEvent::PAST_CREATE_GRACE_MINUTES)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Tempos pessoais passados não podem ser eliminados.',
            ], 422);
        }

        $calendarEvent->delete();

        return response()->json([
            'success' => true,
            'message' => 'Evento eliminado com sucesso.',
        ]);
    }

    /**
     * Update the status of an event.
     */
    public function updateStatus(Request $request, CalendarEvent $calendarEvent)
    {
        $this->assertCanAccessCalendarEvent($calendarEvent);

        $user = auth()->user();
        if ($denied = $this->denyPrestadorMarcacaoStatusChange($user, $calendarEvent, (string) $request->input('status', ''))) {
            return $denied;
        }

        if ($this->isMarcacaoSettlementLocked($calendarEvent)) {
            return response()->json([
                'success' => false,
                'message' => 'Marcação faturada; reverta a venda para editar.',
            ], 422);
        }

        if (($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_MARCACAO && $calendarEvent->isMarcacaoStatusLocked()) {
            return response()->json([
                'success' => false,
                'message' => 'Marcações com estado «Faltou» ou «Cancelado» não podem ser alteradas.',
            ], 422);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:agendado,notificado,confirmado,chegou,iniciado,terminado,faltou,cancelado,completo'],
            'cancellation_reason' => ['nullable', 'string', 'max:1000'],
            'cancellation_outra_text' => ['nullable', 'string', 'max:1000'],
            'cancellation_notes' => ['nullable', 'string', 'max:1000'],
            'cancellation_type' => ['nullable', 'string', 'in:faltou,cancelado'],
            'notify_client' => ['sometimes', 'boolean'],
            'cancelled_by' => ['nullable', 'string', 'in:cliente,loja'],
            'notice_override' => ['sometimes', 'boolean'],
        ]);

        $newStatus = $validated['status'];
        $marcacao = ($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_MARCACAO;
        $previousStatus = $calendarEvent->status ?? CalendarEvent::STATUS_AGENDADO;

        if ($marcacao && $newStatus === CalendarEvent::STATUS_COMPLETO && ! MarcacaoPaymentGate::canMarkPaid($calendarEvent)) {
            return MarcacaoPaymentGate::jsonDenied();
        }

        if ($marcacao && in_array($newStatus, [CalendarEvent::STATUS_FALTOU, CalendarEvent::STATUS_CANCELADO], true)) {
            $terminal = $this->resolveTerminalMarcacaoFields($request, $calendarEvent, $newStatus);
            if ($terminal instanceof JsonResponse) {
                return $terminal;
            }
            $validated['cancellation_reason'] = $terminal['reason'];
            $validated['cancellation_notes'] = $terminal['notes'];
            $validated['terminal_reason_id'] = $terminal['reason_id'];
            $validated['waives_incident'] = $terminal['waives'];
            $validated['is_correction'] = $terminal['correction'];
            // Quem cancelou: obrigatório (sem valor por omissão), menos nas correções da agenda.
            if ($newStatus === CalendarEvent::STATUS_CANCELADO && ! $terminal['correction'] && empty($validated['cancelled_by'])) {
                return response()->json(['success' => false, 'message' => 'Indique quem cancelou.'], 422);
            }
        }

        if ($marcacao && $newStatus === CalendarEvent::STATUS_CANCELADO) {
            return $this->updateStatusViaCancellationService($request, $calendarEvent, $validated, $previousStatus);
        }

        // Verificar se a transição é válida
        $currentStatus = $calendarEvent->status ?? CalendarEvent::STATUS_AGENDADO;
        if (! $calendarEvent->canTransitionTo($newStatus)) {
            return response()->json([
                'success' => false,
                'message' => 'Não é possível alterar o estado de "'.CalendarEvent::statuses()[$currentStatus].'" para "'.CalendarEvent::statuses()[$newStatus].'".',
            ], 422);
        }

        $update = ['status' => $newStatus];
        if (in_array($newStatus, [CalendarEvent::STATUS_FALTOU, CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO], true)) {
            $update['cancellation_reason'] = isset($validated['cancellation_reason']) ? trim($validated['cancellation_reason']) ?: null : null;
            $update['cancellation_notes'] = isset($validated['cancellation_notes']) ? trim($validated['cancellation_notes']) ?: null : null;
            $update['cancellation_type'] = $validated['cancellation_type'] ?? $newStatus;
            $update['terminal_reason_id'] = $validated['terminal_reason_id'] ?? null;
            $update['refund_reserva'] = false;
            $update['avisou_dentro_prazo'] = $newStatus === CalendarEvent::STATUS_FALTOU ? false : null;
        } else {
            $update['cancellation_reason'] = null;
            $update['terminal_reason_id'] = null;
            $update['cancellation_notes'] = null;
            $update['cancellation_type'] = null;
            $update['refund_reserva'] = null;
            $update['avisou_dentro_prazo'] = null;
        }
        $statusUpdateApplied = false;

        if ($this->calendarEventStatusPayloadDiffers($calendarEvent, $update)) {
            $calendarEvent->update($update);
            $statusUpdateApplied = true;
        }

        if ($statusUpdateApplied && $marcacao) {
            $this->afterMarcacaoStatusChange($calendarEvent, $previousStatus, $newStatus, (bool) ($validated['notify_client'] ?? false));
        }

        return response()->json([
            'success' => true,
            'message' => $newStatus === CalendarEvent::STATUS_FALTOU
                ? 'Falta registada.'
                : 'Estado atualizado com sucesso.',
            'event' => $this->formatEventForCalendar($calendarEvent->fresh()),
            'status' => $newStatus,
            'status_label' => CalendarEvent::statuses()[$newStatus],
            'status_icon' => $calendarEvent->fresh()->status_icon,
            'arrived_at' => $calendarEvent->fresh()->arrived_at?->toIso8601String(),
        ]);
    }

    /**
     * @return array{reason: string, notes: ?string}|JsonResponse
     */
    private function resolveTerminalMarcacaoFields(
        Request $request,
        CalendarEvent $calendarEvent,
        string $newStatus,
    ): array|JsonResponse {
        if ($newStatus === CalendarEvent::STATUS_FALTOU && ! $calendarEvent->hasStartedForStore()) {
            return response()->json([
                'success' => false,
                'message' => 'Só é possível registar falta depois do horário de início da marcação.',
            ], 422);
        }

        $resolved = MarcacaoTerminalReasons::resolveStoredReason(
            $newStatus,
            $request->input('cancellation_reason'),
            $request->input('cancellation_outra_text'),
            $request->input('cancellation_notes'),
            (int) ($calendarEvent->store?->organization_id ?? current_organization_id()),
        );

        if ($resolved === null) {
            return response()->json([
                'success' => false,
                'message' => 'Selecione uma razão válida.',
            ], 422);
        }

        return $resolved;
    }

    /**
     * Cancelamento de marcação com política automática e crédito na carteira.
     */
    private function updateStatusViaCancellationService(
        Request $request,
        CalendarEvent $calendarEvent,
        array $validated,
        string $previousStatus,
    ): JsonResponse {
        if (! $calendarEvent->canTransitionTo(CalendarEvent::STATUS_CANCELADO)) {
            $currentStatus = $calendarEvent->status ?? CalendarEvent::STATUS_AGENDADO;

            return response()->json([
                'success' => false,
                'message' => 'Não é possível alterar o estado de "'.CalendarEvent::statuses()[$currentStatus].'" para "'.CalendarEvent::statuses()[CalendarEvent::STATUS_CANCELADO].'".',
            ], 422);
        }

        $reason = isset($validated['cancellation_reason']) ? trim((string) $validated['cancellation_reason']) : '';
        $notes = isset($validated['cancellation_notes']) ? trim((string) $validated['cancellation_notes']) : '';
        $notifyClient = (bool) ($validated['notify_client'] ?? false);

        try {
            $result = $this->cancellationService->cancel($calendarEvent, [
                'cancellation_reason' => $reason !== '' ? $reason : null,
                'cancellation_notes' => $notes !== '' ? $notes : null,
                'cancellation_type' => $validated['cancellation_type'] ?? CalendarEvent::STATUS_CANCELADO,
                'notify_client' => $notifyClient,
                'from_public_booking' => false,
                // Correção da agenda: ninguém cancelou a sério.
                'cancelled_by' => ! empty($validated['is_correction']) ? null : ($validated['cancelled_by'] ?? null),
                'terminal_reason_id' => $validated['terminal_reason_id'] ?? null,
                'waives_incident' => (bool) ($validated['waives_incident'] ?? false),
                'channel' => CalendarEvent::CANCEL_CHANNEL_AGENDA,
                'notice_override' => (bool) ($validated['notice_override'] ?? false),
                'created_by_type' => ClientWalletTransaction::CREATED_BY_STAFF,
                'created_by_user_id' => $request->user()?->id,
            ]);
        } catch (AppointmentCancellationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $event = $result->event;
        $this->afterMarcacaoStatusChange($event, $previousStatus, CalendarEvent::STATUS_CANCELADO, false);

        $message = 'Marcação cancelada.';
        if ($result->walletCredited && $result->walletCreditAmountCents > 0) {
            $amount = number_format($result->walletCreditAmountCents / 100, 2, ',', ' ');
            $message .= ' Crédito de '.$amount.' € na carteira do cliente.';
        } elseif (! $event->avisou_dentro_prazo && $result->policy->hasPaidDeposit) {
            $message .= ' Fora do prazo — sinal não convertido em créditos.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'event' => $this->formatEventForCalendar($event),
            'status' => CalendarEvent::STATUS_CANCELADO,
            'status_label' => CalendarEvent::statuses()[CalendarEvent::STATUS_CANCELADO],
            'status_icon' => $event->status_icon,
            'cancellation_preview' => $this->policyService->previewPayload($event),
        ]);
    }

    private function afterMarcacaoStatusChange(
        CalendarEvent $calendarEvent,
        string $previousStatus,
        string $newStatus,
        bool $notifyClient,
    ): void {
        $ev = $calendarEvent->fresh(['client', 'service', 'eventServices']);
        if ($ev && $ev->event_type === CalendarEvent::TYPE_MARCACAO && $ev->user_id) {
            $this->notifyMarcacaoRecipient((int) $ev->user_id, $ev, 'status_changed', $previousStatus);
        }

        if (
            $notifyClient
            && $calendarEvent->shouldSendBookingNotifications()
            // As faltas não avisam o cliente.
            && in_array($newStatus, [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO], true)
        ) {
            $clientEv = $calendarEvent->fresh(['client']);
            $email = $clientEv?->client?->email;
            if (
                $this->clientAllowsEmailBookingUpdates($clientEv?->client)
                && $email
                && filter_var($email, FILTER_VALIDATE_EMAIL)
            ) {
                try {
                    Notification::route('mail', $this->resolveClientNotificationRecipientEmail($email))
                        ->notify(
                            (new ClientAppointmentCancelledNotification($calendarEvent->id))
                                ->locale(BookingLocale::emailLocale())
                        );
                } catch (\Throwable $e) {
                    \Log::warning('Falha ao enviar email de cancelamento ao cliente.', [
                        'calendar_event_id' => $calendarEvent->id,
                        'client_email' => $email,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    private function calendarEventStatusPayloadDiffers(CalendarEvent $event, array $update): bool
    {
        foreach ($update as $key => $val) {
            $cur = $event->getAttribute($key);
            if (in_array($key, ['refund_reserva', 'avisou_dentro_prazo'], true)) {
                if ((bool) $cur !== (bool) $val) {
                    return true;
                }

                continue;
            }
            if ($key === 'cancellation_reason' || $key === 'cancellation_notes') {
                if (trim((string) ($cur ?? '')) !== trim((string) ($val ?? ''))) {
                    return true;
                }

                continue;
            }
            if ((string) ($cur ?? '') !== (string) ($val ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $validatedSubset
     * @return array<string, mixed>
     */
    private function filterCalendarEventScalarChanges(CalendarEvent $event, array $validatedSubset): array
    {
        $out = [];
        foreach ($validatedSubset as $key => $val) {
            $cur = $event->getAttribute($key);
            switch ($key) {
                case 'client_id':
                case 'service_id':
                case 'personal_time_type_id':
                    if ((int) ($cur ?? 0) !== (int) ($val ?? 0)) {
                        $out[$key] = $val;
                    }
                    break;
                case 'description':
                case 'technical_formula':
                case 'technical_products':
                case 'technical_notes':
                    if (trim((string) ($cur ?? '')) !== trim((string) ($val ?? ''))) {
                        $out[$key] = $val;
                    }
                    break;
                case 'clinical_sheet':
                    if (json_encode($cur) !== json_encode($val)) {
                        $out[$key] = $val;
                    }
                    break;
                default:
                    if ($cur != $val) {
                        $out[$key] = $val;
                    }
            }
        }

        return $out;
    }

    /**
     * @return list<array{service_id: int, service_option_id: int|null, duration: int, price: float, original_price: float, extras: list<array{extra_id: int, duration: int, price: float}>}>
     */
    private function marcacaoServicesSnapshotFromModel(CalendarEvent $event): array
    {
        $items = $event->eventServiceItems()->orderBy('sort_order')->with(['extras' => fn ($q) => $q->orderBy('sort_order')])->get();
        $snapshot = [];
        foreach ($items as $ces) {
            $extras = [];
            foreach ($ces->extras as $e) {
                $extras[] = [
                    'extra_id' => (int) $e->extra_id,
                    'duration' => (int) ($e->duration ?? 0),
                    'price' => round((float) ($e->price ?? 0), 4),
                ];
            }
            $snapshot[] = [
                'service_id' => (int) $ces->service_id,
                'service_option_id' => $ces->service_option_id ? (int) $ces->service_option_id : null,
                'duration' => (int) ($ces->duration ?? 0),
                'price' => round((float) ($ces->price ?? 0), 4),
                'original_price' => round((float) ($ces->original_price ?? $ces->price ?? 0), 4),
                'extras' => $extras,
            ];
        }

        return $snapshot;
    }

    /**
     * @param  array<int, array<string, mixed>>  $servicesPayload
     * @return list<array{service_id: int, service_option_id: int|null, duration: int, price: float, original_price: float, extras: list<array{extra_id: int, duration: int, price: float}>}>
     */
    private function marcacaoServicesSnapshotFromPayload(array $servicesPayload): array
    {
        $snapshot = [];
        foreach ($servicesPayload as $item) {
            $extrasList = [];
            foreach ($item['extras'] ?? [] as $ex) {
                $extrasList[] = [
                    'extra_id' => (int) ($ex['extra_id'] ?? 0),
                    'duration' => (int) ($ex['duration'] ?? 0),
                    'price' => round((float) ($ex['price'] ?? 0), 4),
                ];
            }
            $snapshot[] = [
                'service_id' => (int) ($item['service_id'] ?? 0),
                'service_option_id' => isset($item['service_option_id']) && $item['service_option_id'] !== '' && $item['service_option_id'] !== null
                    ? (int) $item['service_option_id']
                    : null,
                'duration' => (int) ($item['duration'] ?? 0),
                'price' => round((float) ($item['price'] ?? 0), 4),
                'original_price' => round((float) ($item['original_price'] ?? $item['price'] ?? 0), 4),
                'extras' => $extrasList,
            ];
        }

        return $snapshot;
    }

    private function formatEventForCalendar(CalendarEvent $event, bool $withResourceId = false): array
    {
        $classMap = CalendarEvent::typeClassMap();
        $className = $classMap[$event->event_type] ?? 'bg-secondary';

        $event->loadMissing(['client', 'eventServices.category', 'eventServices.fees', 'user.agent', 'personalTimeType', 'sales', 'onlineBooking', 'store']);
        $event->eventServices->each(fn ($s) => $s->pivot->load(['extras', 'extras.extra']));
        $isTempoPessoal = $event->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL;
        $agentColor = $isTempoPessoal ? null : ($event->user?->agent?->color);
        $eventServicesData = $event->eventServices->isNotEmpty()
            ? $event->eventServices->map(function ($s) {
                $dur = ($s->pivot->duration ?? $s->duration);
                $cat = $s->category;

                return [
                    'id' => $s->id,
                    'service_id' => (int) $s->id,
                    'name' => self::marcacaoServiceLineLabel($s->pivot),
                    'service_option_id' => $s->pivot->service_option_id,
                    'option_name' => $s->pivot->option_name,
                    'duration' => $dur,
                    'price' => (float) ($s->pivot->price ?? $s->price),
                    'original_price' => $s->pivot->original_price !== null ? (float) $s->pivot->original_price : (float) ($s->pivot->price ?? $s->price),
                    'formatted_price' => $s->pivot->price !== null ? number_format((float) $s->pivot->price, 2, ',', '.').' €' : $s->formatted_price,
                    'formatted_duration' => $this->formatDurationMinutes((int) $dur),
                    'color' => $cat?->color ?? '#6c757d',
                    'category_id' => $cat?->id ? (int) $cat->id : null,
                    'category_name' => $cat?->name ?? '',
                    'fees' => $s->fees->map(fn ($f) => [
                        'fee_id' => (int) $f->id,
                        'name' => $f->name,
                        'price' => (float) $f->price,
                        'formatted_price' => $f->formatted_price,
                    ])->values()->all(),
                    'extras' => $s->pivot->extras->map(function ($pe) {
                        $extraDuration = $pe->duration ?? $pe->extra?->duration ?? 0;
                        $extraPrice = (float) ($pe->price ?? $pe->extra?->price ?? 0);

                        return [
                            'extra_id' => $pe->extra_id,
                            'name' => $pe->extra?->name ?? '',
                            'duration' => $extraDuration,
                            'price' => $extraPrice,
                            'formatted_duration' => $this->formatDurationMinutes((int) $extraDuration),
                            'formatted_price' => number_format($extraPrice, 2, ',', '.').' €',
                        ];
                    })->values()->all(),
                ];
            })->values()->all()
            : [];
        $serviceName = $event->eventServices->isNotEmpty()
            ? $event->eventServices->map(fn ($s) => self::marcacaoServiceLineLabel($s->pivot))->join(', ')
            : ($event->service?->name ?? null);

        $statusLabel = $isTempoPessoal ? 'Tempo pessoal' : (CalendarEvent::statuses()[$event->status ?? CalendarEvent::STATUS_AGENDADO] ?? 'Agendado');
        $statusIcon = $isTempoPessoal ? null : $event->status_icon;
        $bgColor = $agentColor ?: ($isTempoPessoal ? '#dee2e6' : null);
        if ($isTempoPessoal) {
            $className = 'agenda-event-tempo-pessoal';
        }
        $isCompleted = ($event->status ?? CalendarEvent::STATUS_AGENDADO) === CalendarEvent::STATUS_COMPLETO;

        $activeSales = $this->activeSalesForEvent((int) $event->id);
        $hasInvoice = $activeSales->isNotEmpty();
        $includeCatalogFees = ApplicableFees::includeCatalogFeesForCalendarEvent($event);
        $servicesSubtotal = ApplicableFees::servicesExtrasSubtotalFromEventItems($eventServicesData);
        $subtotal = $includeCatalogFees
            ? round($servicesSubtotal + ApplicableFees::sumPrices(
                ApplicableFees::forEventServicesPayload($eventServicesData, (int) $event->store_id)
            ), 2)
            : $servicesSubtotal;
        $catalogFees = $includeCatalogFees
            ? ApplicableFees::forEventServicesPayload($eventServicesData, (int) $event->store_id)
            : [];
        $bookingPaidAmount = ApplicableFees::marcacaoBookingPaidAmountForEvent((int) $event->id);
        $amountDue = self::marcacaoAmountDueFromTotals($subtotal, $activeSales, (int) $event->id);
        $hasActiveCaixaSale = $activeSales->contains(fn (Sale $s) => $s->scope === Sale::SCOPE_CAIXA_LIQUIDACAO);
        $invoiceSettled = $this->isMarcacaoFullySettled($event);
        $settlementLocked = $invoiceSettled && ($isCompleted || $hasActiveCaixaSale);
        $hasReservaInvoice = $activeSales->contains(fn (Sale $s): bool => $s->scope === Sale::SCOPE_BOOKING_RESERVA);
        $pendingFinalInvoice = $isCompleted && $servicesSubtotal > 0.00001 && ! $hasActiveCaixaSale && $amountDue <= 0.00001
            && ! $hasReservaInvoice;
        $paymentMethodLabels = Sale::paymentMethods();
        $paymentLines = $activeSales->map(function (Sale $s) use ($paymentMethodLabels) {
            $scopeLabel = match ($s->scope) {
                Sale::SCOPE_BOOKING_RESERVA => 'Pré-pagamento',
                Sale::SCOPE_CAIXA_LIQUIDACAO => 'Pagamento final',
                default => 'Pagamento',
            };

            return [
                'label' => $scopeLabel,
                'amount' => round((float) $s->effectiveAmountPaid(), 2),
                'method' => $paymentMethodLabels[$s->payment_method] ?? 'Outro',
            ];
        })->values()->all();
        $arr = [
            'id' => (string) $event->id,
            'title' => $event->title,
            'start' => $event->start_at->toIso8601String(),
            'end' => $event->end_at->toIso8601String(),
            'className' => $className,
            'backgroundColor' => $bgColor,
            'editable' => ! $settlementLocked && ! $isCompleted,
            'startEditable' => ! $settlementLocked && ! $isCompleted,
            'durationEditable' => ! $settlementLocked && ! $isCompleted,
            'resourceEditable' => ! $settlementLocked && ! $isCompleted,
            'extendedProps' => [
                'client_id' => $event->client_id,
                'client_name' => $event->client?->name,
                'client_phone' => $event->client?->phone,
                'client_formatted_phone' => $event->client?->formatted_phone,
                'client_has_email' => (bool) ($event->client_id && $event->client?->email && filter_var($event->client->email, FILTER_VALIDATE_EMAIL)),
                'client_has_alerts' => $this->clientHasTechnicalAlerts($event->client),
                'client_birth_date' => $event->client?->birth_date?->format('Y-m-d'),
                'client_origem' => $event->client?->origem,
                'client_profissao' => $event->client?->profissao,
                'client_nationality' => $event->client?->nationality,
                'client_preferred_schedule' => $event->client?->preferred_schedule,
                'client_allergies' => $event->client?->allergies,
                'client_contraindications' => $event->client?->contraindications,
                'client_service_preferences' => $event->client?->preferences_notes,
                ...$this->clientSincePayload(
                    $event->client,
                    $event->client?->store_id ? (int) $event->client->store_id : (int) $event->store_id
                ),
                'client_last_update' => $event->client?->updated_at
                    ? \App\Support\DateTimeDisplay::formatInstant(
                        $event->client->updated_at,
                        $event->client->store_id ? (int) $event->client->store_id : (int) $event->store_id,
                        'd/m/Y H:i'
                    )
                    : null,
                ...$this->clientBirthdayMetaForEvent($event->client, $event->start_at, (int) $event->store_id),
                'client_first_visit' => $this->clientFirstVisitForEvent($event),
                'description' => $event->description,
                'technical_formula' => $event->technical_formula,
                'technical_products' => $event->technical_products,
                'technical_notes' => $event->technical_notes,
                'event_type' => $event->event_type,
                'event_type_label' => CalendarEvent::eventTypes()[$event->event_type] ?? $event->event_type,
                'marcacao_source' => $event->resolvedMarcacaoSource(),
                'marcacao_source_label' => $event->marcacaoSourceLabel(),
                'status' => $event->status ?? CalendarEvent::STATUS_AGENDADO,
                'status_label' => $statusLabel,
                'status_icon' => $statusIcon,
                'user_id' => $event->user_id,
                'user_name' => $event->user?->name,
                'store_id' => (int) $event->store_id,
                'store_name' => $event->store?->name,
                'service_id' => $event->service_id,
                'service_name' => $serviceName,
                'event_services' => $eventServicesData,
                'is_source_editable' => $event->isSourceEditable(),
                'is_deletable' => $event->isDeletableFromCalendar(),
                'is_time_editable' => $event->isTimeEditable(),
                'personal_time_type_id' => $event->personal_time_type_id,
                'personal_time_type' => $event->personalTimeType ? [
                    'id' => $event->personalTimeType->id,
                    'name' => $event->personalTimeType->name,
                    'icon' => $event->personalTimeType->icon,
                    'duration' => $event->personalTimeType->duration,
                    'formatted_duration' => $event->personalTimeType->formatted_duration,
                ] : null,
                'cancellation_type' => $event->cancellation_type,
                'refund_reserva' => $event->refund_reserva,
                'avisou_dentro_prazo' => $event->avisou_dentro_prazo,
                'has_invoice' => $hasInvoice,
                'invoice_settled' => $invoiceSettled,
                'settlement_locked' => $settlementLocked,
                'total_amount' => round($subtotal, 2),
                'apply_catalog_fees' => $includeCatalogFees,
                'catalog_fees' => $catalogFees,
                'charged_fees' => $includeCatalogFees
                    ? []
                    : ApplicableFees::chargedFeesForCalendarEvent((int) $event->id),
                'booking_paid_amount' => $bookingPaidAmount,
                'amount_due' => $amountDue,
                'pending_final_invoice' => $pendingFinalInvoice,
                'can_mark_paid' => MarcacaoPaymentGate::canMarkPaid($event),
                'payment_lines' => $paymentLines,
            ],
        ];
        $arr['extendedProps'] = $this->sanitizeEventExtendedPropsForUser($arr['extendedProps']);
        if ($withResourceId) {
            $arr['resourceId'] = $event->user_id ? (string) $event->user_id : 'unassigned';
        }

        return $arr;
    }

    private function clientHasTechnicalAlerts(?Client $client): bool
    {
        if (! $client) {
            return false;
        }

        return trim((string) ($client->allergies ?? '')) !== ''
            || trim((string) ($client->contraindications ?? '')) !== '';
    }

    /**
     * Aniversário: só conta quando a cliente faz anos no próprio dia da marcação (grelha e painel da cliente).
     *
     * @return array{client_birthday_on_appointment_day: bool, client_birthday_age: ?int}
     */
    private function clientBirthdayMetaForEvent(?Client $client, ?Carbon $startAt, int $storeId): array
    {
        $highlight = $client && $startAt ? $client->birthdayHighlight($startAt, $storeId) : null;

        return [
            'client_birthday_on_appointment_day' => $highlight !== null,
            'client_birthday_age' => $highlight['age'] ?? null,
        ];
    }

    /**
     * Grelha: 1.ª marcação válida (sem canceladas, anuladas e faltas) de cada cliente das marcações carregadas — uma consulta.
     *
     * @param  \Illuminate\Support\Collection<int, CalendarEvent>  $events
     * @return array<int, string> client_id => start_at (UTC) da 1.ª marcação válida
     */
    private function firstValidMarcacaoByClient($events): array
    {
        $ids = $events->where('event_type', CalendarEvent::TYPE_MARCACAO)->pluck('client_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        return CalendarEvent::query()
            ->whereIn('client_id', $ids)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU]))
            ->groupBy('client_id')
            ->selectRaw('client_id, MIN(start_at) as first_at')
            ->pluck('first_at', 'client_id')
            ->mapWithKeys(fn ($at, $id) => [(int) $id => (string) $at])
            ->all();
    }

    /** Mesma regra de clientFirstVisitForEvent, a partir do lote da grelha. */
    private function isFirstVisitFromBatch(CalendarEvent $event, array $firstValidByClient): bool
    {
        if (! $event->client_id || ! $event->start_at || $event->event_type !== CalendarEvent::TYPE_MARCACAO) {
            return false;
        }
        $first = $firstValidByClient[(int) $event->client_id] ?? null;
        if ($first === null) {
            return false;
        }
        $dayStart = \App\Support\StoreBusinessTime::toUtcInstant(
            $event->start_at->copy()->setTimezone(\App\Support\StoreBusinessTime::timezoneForStore((int) $event->store_id))->startOfDay()
        );

        return Carbon::parse($first, 'UTC')->gte($dayStart);
    }

    /**
     * 1.ª visita: a cliente não tem marcações válidas (sem canceladas, anuladas e faltas) antes do dia desta marcação.
     * Mesma regra do quadro do dia nos dashboards. Só no detalhe da marcação (uma consulta por marcação).
     */
    private function clientFirstVisitForEvent(CalendarEvent $event): bool
    {
        if (! $event->client_id || ! $event->start_at || $event->event_type !== CalendarEvent::TYPE_MARCACAO) {
            return false;
        }
        $dayStart = \App\Support\StoreBusinessTime::toUtcInstant(
            $event->start_at->copy()->setTimezone(\App\Support\StoreBusinessTime::timezoneForStore((int) $event->store_id))->startOfDay()
        );

        return ! CalendarEvent::query()
            ->where('client_id', $event->client_id)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU]))
            ->where('start_at', '<', $dayStart)
            ->exists();
    }

    private static function marcacaoServiceLineLabel(CalendarEventService $item): string
    {
        return $item->lineLabel();
    }

    /**
     * @param  array<int, array<string, mixed>>  $servicesPayload
     */
    /**
     * @param  list<int>  $keepOptionIds  Variantes que a marcação já tem: podem estar arquivadas e continuam válidas ao editar.
     */
    private function assertMarcacaoServicesOptionsValid(array $servicesPayload, bool $allowTrashed = false, array $keepOptionIds = []): void
    {
        $serviceIds = array_values(array_unique(array_map(fn ($row) => (int) ($row['service_id'] ?? 0), $servicesPayload)));
        $serviceIds = array_values(array_filter($serviceIds, fn (int $id) => $id > 0));
        $servicesQuery = Service::query()->forStore(current_store_id());
        if ($allowTrashed) {
            $servicesQuery->withTrashed();
        }
        $services = $servicesQuery
            ->whereIn('id', $serviceIds)
            ->with(['allOptions'])
            ->get()
            ->keyBy('id');

        foreach ($servicesPayload as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $sid = (int) ($item['service_id'] ?? 0);
            $service = $services->get($sid);
            if (! $service) {
                throw ValidationException::withMessages([
                    "services.{$idx}.service_id" => ['Serviço inválido.'],
                ]);
            }
            $activeOptions = $service->allOptions->filter(fn ($o) => $o->archived_at === null);
            $hasVariants = $activeOptions->isNotEmpty();
            $optRaw = $item['service_option_id'] ?? null;
            $optId = ($optRaw !== null && $optRaw !== '') ? (int) $optRaw : null;
            // Variante arquivada que esta marcação já tinha: continua aceite (não obriga a trocar de variante).
            $keptArchived = $optId
                && in_array($optId, $keepOptionIds, true)
                && $service->allOptions->contains('id', $optId);
            if ($keptArchived) {
                continue;
            }
            if ($hasVariants) {
                if (! $optId) {
                    throw ValidationException::withMessages([
                        "services.{$idx}.service_option_id" => ['Selecione a variante do serviço.'],
                    ]);
                }
                if (! $activeOptions->contains('id', $optId)) {
                    throw ValidationException::withMessages([
                        "services.{$idx}.service_option_id" => ['A variante não pertence a este serviço.'],
                    ]);
                }
            } elseif ($optId) {
                throw ValidationException::withMessages([
                    "services.{$idx}.service_option_id" => ['Este serviço não tem variantes.'],
                ]);
            }
        }
    }

    /**
     * Bloqueia variantes que a técnica não faz (desmarcadas em «Serviços por equipa» ou de um serviço que não lhe está atribuído).
     *
     * @param  array<int, array<string, mixed>>  $servicesPayload
     * @param  list<int>  $keepOptionIds  Variantes que a marcação já tem com esta técnica: continuam válidas ao editar.
     */
    private function assertMarcacaoOptionsAllowedForAgent(
        array $servicesPayload,
        ?int $userId,
        int $storeId,
        array $keepOptionIds = [],
    ): void {
        $optionIdByLine = [];
        foreach ($servicesPayload as $idx => $item) {
            $optionId = is_array($item) ? (int) ($item['service_option_id'] ?? 0) : 0;
            if ($optionId > 0 && ! in_array($optionId, $keepOptionIds, true)) {
                $optionIdByLine[$idx] = $optionId;
            }
        }
        if ($optionIdByLine === [] || ! $userId) {
            return;
        }

        $agent = Agent::query()->where('user_id', $userId)->where('store_id', $storeId)->first()
            ?? Agent::query()->where('user_id', $userId)->whereIn('store_id', $this->accessibleAgendaStoreIds())->first();
        if (! $agent) {
            throw ValidationException::withMessages([
                'user_id' => ['Escolhe um técnico que faça as variantes desta marcação.'],
            ]);
        }

        $excluded = AgentServiceOptions::excludedByAgent([(int) $agent->id])[(int) $agent->id] ?? [];
        $agentServiceIds = $agent->services()->withTrashed()->pluck('services.id')->map(fn ($id) => (int) $id)->all();
        $options = ServiceOption::query()
            ->with(['service' => fn ($q) => $q->withTrashed()])
            ->whereIn('id', $optionIdByLine)
            ->get()
            ->keyBy('id');

        $errors = [];
        foreach ($optionIdByLine as $idx => $optionId) {
            $option = $options->get($optionId);
            if (! $option) {
                continue;
            }
            if (in_array((int) $option->service_id, $agentServiceIds, true) && ! in_array($optionId, $excluded, true)) {
                continue;
            }
            $errors['services.'.$idx.'.service_option_id'] = [
                $agent->name.' não faz a variante «'.$option->name.'» em '.($option->service?->name ?? 'serviço').'.',
            ];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return list<array{service_id: int, service_option_id: int}>
     */
    private function marcacaoOptionsPayloadFromEvent(CalendarEvent $event): array
    {
        $event->loadMissing('eventServiceItems');

        return $event->eventServiceItems
            ->filter(fn ($item): bool => (int) $item->service_option_id > 0)
            ->map(fn ($item): array => [
                'service_id' => (int) $item->service_id,
                'service_option_id' => (int) $item->service_option_id,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $servicesPayload
     */
    private function assertMarcacaoExtrasAllowedForAgent(
        array $servicesPayload,
        ?int $userId,
        int $storeId,
        ?CalendarEvent $keepExistingOn,
    ): void {
        $pairs = [];
        foreach ($servicesPayload as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $serviceId = (int) ($item['service_id'] ?? 0);
            foreach ($item['extras'] ?? [] as $extraIndex => $extra) {
                if (! is_array($extra)) {
                    continue;
                }
                $extraId = (int) ($extra['extra_id'] ?? 0);
                if ($serviceId <= 0 || $extraId <= 0) {
                    continue;
                }
                $pairs[] = [
                    'idx' => (int) $idx,
                    'extra_index' => (int) $extraIndex,
                    'service_id' => $serviceId,
                    'extra_id' => $extraId,
                ];
            }
        }
        if ($pairs === []) {
            return;
        }

        $agent = null;
        if ($userId) {
            $agent = Agent::query()->where('user_id', $userId)->where('store_id', $storeId)->first()
                ?? Agent::query()->where('user_id', $userId)->whereIn('store_id', $this->accessibleAgendaStoreIds())->first();
        }
        if (! $agent) {
            throw ValidationException::withMessages([
                'user_id' => ['Escolhe um técnico que faça os extras desta marcação.'],
            ]);
        }

        $allowed = AgentServiceExtras::allowedPairSet((int) $agent->id);
        $kept = [];
        if ($keepExistingOn) {
            $keepExistingOn->loadMissing('eventServiceItems.extras');
            foreach ($keepExistingOn->eventServiceItems as $item) {
                foreach ($item->extras as $extra) {
                    $kept[(int) $item->service_id.':'.(int) $extra->extra_id] = true;
                }
            }
        }

        $missing = [];
        foreach ($pairs as $pair) {
            $key = $pair['service_id'].':'.$pair['extra_id'];
            if (isset($allowed[$key]) || isset($kept[$key])) {
                continue;
            }
            $missing[] = $pair;
        }
        if ($missing === []) {
            return;
        }

        $serviceNames = Service::query()->whereIn('id', array_column($missing, 'service_id'))->pluck('name', 'id');
        $extraNames = Extra::query()->withTrashed()->whereIn('id', array_column($missing, 'extra_id'))->pluck('name', 'id');
        $errors = [];
        foreach ($missing as $pair) {
            $serviceName = (string) ($serviceNames[$pair['service_id']] ?? 'serviço');
            $extraName = (string) ($extraNames[$pair['extra_id']] ?? 'extra');
            $errors['services.'.$pair['idx'].'.extras.'.$pair['extra_index'].'.extra_id'] = [
                $agent->name.' não faz o extra «'.$extraName.'» em '.$serviceName.'.',
            ];
        }

        throw ValidationException::withMessages($errors);
    }

    /**
     * @return list<array{service_id: int, extras: list<array{extra_id: int}>}>
     */
    private function marcacaoExtrasPayloadFromEvent(CalendarEvent $event): array
    {
        $event->loadMissing('eventServiceItems.extras');
        $payload = [];
        foreach ($event->eventServiceItems as $item) {
            $extras = [];
            foreach ($item->extras as $extra) {
                $extraId = (int) $extra->extra_id;
                if ($extraId > 0) {
                    $extras[] = ['extra_id' => $extraId];
                }
            }
            if ($extras === []) {
                continue;
            }
            $payload[] = [
                'service_id' => (int) $item->service_id,
                'extras' => $extras,
            ];
        }

        return $payload;
    }

    private function assertMarcacaoClientRequired(Request $request): void
    {
        if (! $request->input('client_id')) {
            throw ValidationException::withMessages([
                'client_id' => ['A marcação tem de ter um cliente associado.'],
            ]);
        }
    }

    /**
     * @param  Collection<int, Service>  $servicesById
     * @return array<string, mixed>
     */
    private function pivotAttributesForMarcacaoServiceLine(array $item, int $sortOrder, Collection $servicesById): array
    {
        $sid = (int) ($item['service_id'] ?? 0);
        $duration = isset($item['duration']) ? (int) $item['duration'] : null;
        $price = isset($item['price']) ? (float) $item['price'] : null;
        $original = isset($item['original_price']) ? (float) $item['original_price'] : $price;

        $row = [
            'duration' => $duration,
            'price' => $price,
            'original_price' => $original,
            'sort_order' => $sortOrder,
            'service_option_id' => null,
            'option_name' => null,
            'option_duration' => null,
            'option_price' => null,
            'option_online_price' => null,
        ];

        $optRaw = $item['service_option_id'] ?? null;
        $optId = ($optRaw !== null && $optRaw !== '') ? (int) $optRaw : null;
        if ($optId > 0) {
            $service = $servicesById->get($sid);
            // Na edição vem `allOptions` (inclui arquivadas, já validadas); na criação, só as ativas.
            $catalogOptions = $service?->relationLoaded('allOptions') ? $service->allOptions : $service?->options;
            $opt = $catalogOptions?->firstWhere('id', $optId);
            if ($opt) {
                $row['service_option_id'] = $opt->id;
                $row['option_name'] = $opt->name;
                $row['option_duration'] = $opt->duration;
                $row['option_price'] = $opt->price;
                $row['option_online_price'] = $opt->online_price;
            }
        }

        return $row;
    }

    private function formatDurationMinutes(int $minutes): string
    {
        $hours = floor($minutes / 60);
        $mins = $minutes % 60;
        if ($hours > 0 && $mins > 0) {
            return $hours.'h '.$mins.'min';
        }
        if ($hours > 0) {
            return $hours.'h';
        }

        return $mins.'min';
    }

    /**
     * Evita enviar emails de testes para clientes reais.
     * Em produção, mantém o email original; noutros ambientes, redireciona para suporte.
     */
    private function resolveClientNotificationRecipientEmail(?string $originalEmail): string
    {
        $originalEmail = $originalEmail ?? '';
        $supportEmail = env('MAIL_CLIENT_TEST_REDIRECT_TO', 'suporte@softrace.pt');

        if (app()->environment('production')) {
            return $originalEmail;
        }

        return $supportEmail;
    }

    /**
     * Notifica o utilizador responsável pela marcação (sem auto-notificação) e a receção.
     */
    private function notifyMarcacaoRecipient(
        int $userId,
        CalendarEvent $event,
        string $type,
        ?string $previousStatus = null,
        ?string $previousStartIso = null,
        ?string $previousEndIso = null,
        ?string $previousTechnicianName = null,
        array $servicesAdded = [],
        array $servicesRemoved = [],
    ): void {
        if (
            $event->event_type !== CalendarEvent::TYPE_MARCACAO
            || ! $this->cancellationService->shouldSendCancellationNotifications($event)
        ) {
            return;
        }
        $user = User::find($userId);
        if ($user && auth()->id() !== $user->id) {
            try {
                $user->notify(new AppointmentNotification(
                    $event->id,
                    $type,
                    $previousStatus,
                    false,
                    false,
                    $previousStartIso,
                    $previousEndIso,
                    $previousTechnicianName,
                    $servicesAdded,
                    $servicesRemoved,
                ));
            } catch (\Throwable $e) {
                // Falha de email/notificação não deve bloquear criação/edição da marcação.
                \Log::warning('Falha ao enviar notificação de marcação.', [
                    'calendar_event_id' => $event->id,
                    'recipient_user_id' => $user->id,
                    'type' => $type,
                    'previous_status' => $previousStatus,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (in_array($type, ['assigned', 'reassigned', 'rescheduled'], true)) {
            $this->receptionBookingNotifier->notify(
                $event,
                $type,
                $previousStatus,
                false,
                $previousStartIso,
                $previousEndIso,
                $previousTechnicianName,
                $servicesAdded,
                $servicesRemoved,
            );
        } elseif (
            $type === 'status_changed'
            && in_array($event->status ?? '', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_FALTOU], true)
        ) {
            $this->receptionBookingNotifier->notifyCancellation($event, $previousStatus, false);
        }
    }

    private function notifyClientAppointmentCreated(CalendarEvent $event): void
    {
        if (! $event->shouldSendBookingNotifications()) {
            return;
        }

        $client = $event->client;
        if (! $this->clientAllowsEmailBookingUpdates($client)) {
            return;
        }

        $email = trim((string) ($client?->email ?? ''));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            Notification::route('mail', $this->resolveClientNotificationRecipientEmail($email))
                ->notify(
                    (new ClientAppointmentCreatedNotification((int) $event->id))
                        ->locale(BookingLocale::emailLocale())
                );
        } catch (\Throwable $e) {
            \Log::warning('Falha ao enviar email de marcacao criada ao cliente.', [
                'calendar_event_id' => $event->id,
                'client_email' => $email,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function clientAllowsEmailBookingUpdates(?Client $client): bool
    {
        if (! $client instanceof Client) {
            return false;
        }

        return (bool) ($client->notify_email_booking_updates ?? true);
    }

    /**
     * @return list<array{id: int, label: string, numero_fatura: string, pdf_url: string, vendus_url: string|null, scope: string|null, amount: float, invoice_status: string}>
     */
    private function salesInvoicesForCalendarEvent(int $calendarEventId): array
    {
        $pivotSaleIds = \Illuminate\Support\Facades\DB::table('sale_calendar_events')
            ->where('calendar_event_id', $calendarEventId)
            ->pluck('sale_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return Sale::query()
            ->where(function ($q) use ($calendarEventId, $pivotSaleIds): void {
                $q->where('calendar_event_id', $calendarEventId);
                if ($pivotSaleIds !== []) {
                    $q->orWhereIn('id', $pivotSaleIds);
                }
            })
            ->where('status', '!=', Sale::STATUS_ANULADO)
            ->orderBy('id')
            ->get()
            ->map(function (Sale $s) {
                return [
                    'id' => $s->id,
                    'label' => $s->invoiceListLabel(),
                    'numero_fatura' => $s->numero_fatura,
                    'pdf_url' => route('sales.pdf', $s),
                    'vendus_url' => $s->vendus_document_id ? route('sales.vendus.pdf', $s) : null,
                    'scope' => $s->scope,
                    'amount' => round($s->effectiveAmountPaid(), 2),
                    'invoice_status' => $s->invoice_status ?? Sale::INVOICE_STATUS_FATURADO,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Sale>
     */
    private function activeSalesForEvent(int $calendarEventId): \Illuminate\Support\Collection
    {
        $pivotSaleIds = \Illuminate\Support\Facades\DB::table('sale_calendar_events')
            ->where('calendar_event_id', $calendarEventId)
            ->pluck('sale_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return Sale::query()
            ->where(function ($q) use ($calendarEventId, $pivotSaleIds): void {
                $q->where('calendar_event_id', $calendarEventId);
                if ($pivotSaleIds !== []) {
                    $q->orWhereIn('id', $pivotSaleIds);
                }
            })
            ->where('status', '!=', Sale::STATUS_ANULADO)
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Sale>  $activeSales
     */
    private static function marcacaoAmountDueFromTotals(
        float $subtotal,
        \Illuminate\Support\Collection $activeSales,
        int $calendarEventId,
    ): float {
        $discount = round((float) $activeSales->sum(fn (Sale $s): float => (float) ($s->desconto ?? 0)), 2);
        $netSubtotal = max(0.0, round($subtotal - $discount, 2));
        $moneyTowardSubtotal = ApplicableFees::marcacaoMoneyTowardSubtotal($calendarEventId);

        return max(0.0, round($netSubtotal - $moneyTowardSubtotal, 2));
    }

    /**
     * Bloqueada para edição e mudança de estado: tudo pago e fechada («Pago») ou com fatura final da caixa.
     * Paga só com pré-pagamento (ex.: 100% no booking) continua a comportar-se como uma marcação normal.
     */
    private function isMarcacaoSettlementLocked(CalendarEvent $calendarEvent): bool
    {
        if (! $this->isMarcacaoFullySettled($calendarEvent)) {
            return false;
        }

        return ($calendarEvent->status ?? null) === CalendarEvent::STATUS_COMPLETO
            || ApplicableFees::hasActiveCaixaLiquidacaoSaleForEvent((int) $calendarEvent->id);
    }

    private function isMarcacaoFullySettled(CalendarEvent $calendarEvent): bool
    {
        if (($calendarEvent->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO) {
            return false;
        }

        $serviceItems = $calendarEvent->eventServiceItems()->with('extras.extra')->get();
        $subtotal = ApplicableFees::servicesExtrasSubtotalFromEventItems($serviceItems);

        return ApplicableFees::amountDueCashFromEventId((int) $calendarEvent->id, $subtotal) <= 0.00001;
    }

    /**
     * Campos de reserva/adiantamento para o offcanvas e modal de pagamento (receção).
     *
     * @return array{
     *     deposit_percent: int,
     *     deposit_amount_expected: float,
     *     can_collect_deposit: bool,
     *     has_booking_reserva_sale: bool,
     *     has_saved_cards: bool
     * }
     */
    private function marcacaoPrepaymentWalletOnly(CalendarEvent $calendarEvent, float $bookingPaidAmount): bool
    {
        if ($bookingPaidAmount <= 0.00001) {
            return false;
        }

        $hasReservaSale = Sale::query()
            ->where('calendar_event_id', $calendarEvent->id)
            ->where('scope', Sale::SCOPE_BOOKING_RESERVA)
            ->where('status', '!=', Sale::STATUS_ANULADO)
            ->exists();
        if ($hasReservaSale) {
            return false;
        }

        $walletAppliedCents = (int) (Booking::query()
            ->where('calendar_event_id', $calendarEvent->id)
            ->orderByDesc('id')
            ->value('wallet_applied_cents') ?? 0);

        return $walletAppliedCents > 0;
    }

    private function marcacaoDepositPayloadForEvent(CalendarEvent $calendarEvent, float $subtotal): array
    {
        $calendarEvent->loadMissing('client');

        try {
            $preview = $this->agendaDepositService->preview($calendarEvent);
        } catch (\App\Exceptions\AgendaDepositException) {
            $resolved = \App\Support\DepositPolicy::resolve(
                (int) $calendarEvent->store_id,
                $subtotal,
                \App\Support\DepositPolicy::CHANNEL_AGENDA,
            );
            $preview = [
                'deposit_percent' => $resolved['percent_equivalent'],
                'deposit_amount' => $resolved['amount'],
                'deposit_enabled' => $resolved['enabled'],
                'deposit_mode' => $resolved['mode'],
                'deposit_policy' => \App\Support\DepositPolicy::forStore((int) $calendarEvent->store_id),
                'can_collect' => false,
                'has_reserva_sale' => $this->agendaDepositService->hasActiveReservaSale((int) $calendarEvent->id),
            ];
        }

        $client = $calendarEvent->client;
        $hasSavedCards = $client instanceof Client
            && BookingSavedCard::query()
                ->where('client_id', $client->id)
                ->whereNull('detached_at')
                ->exists();

        $policy = $preview['deposit_policy'] ?? \App\Support\DepositPolicy::forStore((int) $calendarEvent->store_id);

        return [
            'deposit_percent' => (int) ($preview['deposit_percent'] ?? 0),
            'deposit_amount_expected' => round((float) ($preview['deposit_amount'] ?? 0), 2),
            'deposit_enabled' => (bool) ($preview['deposit_enabled'] ?? ($policy['agenda_enabled'] ?? false)),
            'deposit_mode' => $preview['deposit_mode'] ?? null,
            'deposit_policy' => $policy,
            'can_collect_deposit' => (bool) ($preview['can_collect'] ?? false),
            'has_booking_reserva_sale' => (bool) ($preview['has_reserva_sale'] ?? false),
            'has_saved_cards' => $hasSavedCards,
        ];
    }

    /**
     * Reserva online em curso no horário (booking): se a cliente já está a pagar → bloqueia;
     * se ainda está a escolher → pede confirmação (confirm_hold_override=1) e, confirmando, a reserva é libertada.
     *
     * @return array{response: ?JsonResponse, holds: Collection<int, BookingSlotHold>}
     */
    /** Nome da cliente da reserva online, ou «Cliente convidado(a)» se ainda não iniciou sessão no booking. */
    private function bookingHoldClientLabel(BookingSlotHold $hold, bool $midSentence = false): string
    {
        $name = trim((string) ($hold->bookingUser?->client?->name ?? ''));

        return $name !== '' ? $name : ($midSentence ? 'um(a) cliente convidado(a)' : 'Cliente convidado(a)');
    }

    private function bookingSlotHoldGuard(Request $request, ?int $userId, string $startAt, string $endAt): array
    {
        $none = ['response' => null, 'holds' => collect()];
        if ($userId === null || $userId <= 0 || $startAt === '' || $endAt === '') {
            return $none;
        }
        $start = Carbon::parse($startAt)->utc();
        $end = Carbon::parse($endAt)->utc();
        if ($end->lte($start)) {
            return $none;
        }

        $holds = app(BookingSlotHoldService::class)->activeHoldsOverlapping($userId, $start, $end);
        if ($holds->isEmpty()) {
            return $none;
        }

        $tz = StoreBusinessTime::timezoneForStore((int) current_store_id());
        $inPayment = $holds->first(fn (BookingSlotHold $h) => $h->isInPayment());
        if ($inPayment instanceof BookingSlotHold) {
            return [
                'response' => response()->json([
                    'success' => false,
                    'code' => 'booking_hold_in_payment',
                    'message' => $this->bookingHoldClientLabel($inPayment).' está a pagar este horário no booking online (até às '
                        .$inPayment->expires_at->copy()->timezone($tz)->format('H:i')
                        .'). Aguarde uns minutos ou escolha outro horário.',
                ], 409),
                'holds' => collect(),
            ];
        }

        if (! $request->boolean('confirm_hold_override')) {
            $first = $holds->first();

            return [
                'response' => response()->json([
                    'success' => false,
                    'code' => 'booking_hold_active',
                    'requires_confirmation' => true,
                    'message' => 'Este horário está reservado por '.$this->bookingHoldClientLabel($first, true).' no booking online (até às '
                        .$first->expires_at->copy()->timezone($tz)->format('H:i')
                        .'). Se marcar na mesma, a cliente é avisada de que o horário ficou ocupado e terá de escolher outro.',
                ], 409),
                'holds' => collect(),
            ];
        }

        return ['response' => null, 'holds' => $holds];
    }

    private function cashRegisterIsOpen(): bool
    {
        return $this->cashRegisterService->getOpenSession((int) current_store_id()) !== null;
    }

    private function assertCanAccessCalendarEvent(CalendarEvent $calendarEvent): void
    {
        if ((int) $calendarEvent->store_id !== (int) current_store_id()) {
            abort(404);
        }

        $user = auth()->user();
        if (! $user instanceof User) {
            abort(403);
        }

        if ($user->isPrestador() && (int) $calendarEvent->user_id !== (int) $user->id) {
            abort(403, 'Sem permissão para aceder a esta marcação.');
        }
    }

    /**
     * IDs das lojas em que o utilizador pode escolher técnicos na agenda.
     *
     * @return list<int>
     */
    private function accessibleAgendaStoreIds(): array
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return [(int) current_store_id()];
        }

        $ids = $user->accessibleStores()->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $ids !== [] ? $ids : [(int) current_store_id()];
    }

    /**
     * Loja do agent ativo do user, se estiver numa das lojas permitidas.
     */
    private function resolveAgentStoreIdForUser(?int $userId, array $allowedStoreIds): ?int
    {
        if ($userId === null || $userId <= 0 || $allowedStoreIds === []) {
            return null;
        }

        $storeId = Agent::query()
            ->where('user_id', $userId)
            ->whereIn('store_id', $allowedStoreIds)
            ->where('status', Agent::STATUS_ACTIVE)
            ->value('store_id');

        return $storeId !== null ? (int) $storeId : null;
    }

    /**
     * Técnicos para selects de marcação, agrupados por loja acessível (optgroups).
     *
     * @param  Collection<int, User>  $currentStoreUsers
     * @return list<array{store_id: int, store_name: string, users: list<array{id: int, name: string}>}>
     */
    private function usersForConsultantGroupedByAccessibleStore(Collection $currentStoreUsers): array
    {
        $actor = auth()->user();
        $currentStoreId = (int) current_store_id();
        $currentStoreName = (string) (current_store()->get()?->name ?? '');

        if ($actor instanceof User && $actor->isPrestador()) {
            return [[
                'store_id' => $currentStoreId,
                'store_name' => $currentStoreName,
                'users' => $currentStoreUsers
                    ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => (string) $u->name])
                    ->values()
                    ->all(),
            ]];
        }

        $stores = $actor instanceof User
            ? $actor->accessibleStores()
            : collect([current_store()->get()])->filter();

        $storeIds = $stores->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($storeIds === []) {
            $storeIds = [$currentStoreId];
        }

        $allUsers = User::query()
            ->whereHas('agent', function ($query) use ($storeIds) {
                $query->whereIn('store_id', $storeIds)
                    ->where('status', Agent::STATUS_ACTIVE)
                    ->where('visible_in_agenda', true);
            })
            ->with('agent')
            ->whereNotIn('role', [User::ROLE_ADMIN])
            ->orderBy('users.name')
            ->get();

        $sortedStores = $stores
            ->sortBy(fn ($s): array => [
                (int) $s->id === $currentStoreId ? 0 : 1,
                mb_strtolower((string) $s->name),
            ])
            ->values();

        if ($sortedStores->isEmpty() && $currentStoreName !== '') {
            $sortedStores = collect([(object) ['id' => $currentStoreId, 'name' => $currentStoreName]]);
        }

        $groups = [];
        foreach ($sortedStores as $store) {
            $sid = (int) $store->id;
            $storeUsers = $allUsers
                ->filter(fn (User $u) => (int) ($u->agent?->store_id ?? 0) === $sid)
                ->sortBy(fn (User $u) => sprintf('%010d-%s', (int) ($u->agent?->agenda_order ?? 999999), mb_strtolower((string) $u->name)))
                ->values()
                ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => (string) $u->name])
                ->all();

            if ($storeUsers === []) {
                continue;
            }

            $groups[] = [
                'store_id' => $sid,
                'store_name' => (string) ($store->name ?? ''),
                'users' => $storeUsers,
            ];
        }

        return $groups;
    }

    private function denyPrestadorRestrictedMarcacaoUpdate(Request $request, CalendarEvent $calendarEvent): ?JsonResponse
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->isPrestador()) {
            return null;
        }

        if ($request->has('user_id')) {
            $newUserId = $request->input('user_id') ? (int) $request->input('user_id') : null;
            $currentUserId = $calendarEvent->user_id ? (int) $calendarEvent->user_id : null;
            if ($newUserId !== $currentUserId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Não pode reatribuir a marcação a outro profissional.',
                ], 403);
            }
        }

        if ($request->has('client_id') && ($calendarEvent->event_type ?? '') === CalendarEvent::TYPE_MARCACAO) {
            $newClientId = $request->input('client_id') ? (int) $request->input('client_id') : null;
            $currentClientId = $calendarEvent->client_id ? (int) $calendarEvent->client_id : null;
            if ($newClientId !== $currentClientId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Não pode alterar o cliente desta marcação.',
                ], 403);
            }
        }

        if ($request->has('status')) {
            if ($denied = $this->denyPrestadorMarcacaoStatusChange($user, $calendarEvent, (string) $request->input('status'))) {
                return $denied;
            }
        }

        return null;
    }

    private function denyPrestadorMarcacaoStatusChange(?User $user, CalendarEvent $calendarEvent, string $requestedStatus): ?JsonResponse
    {
        if (! $user instanceof User || ! $user->isPrestador()) {
            return null;
        }

        $currentStatus = (string) ($calendarEvent->status ?? CalendarEvent::STATUS_AGENDADO);

        if ($requestedStatus === $currentStatus) {
            if (! in_array($currentStatus, $user->prestadorEditableMarcacaoStatuses(), true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Não pode editar marcações neste estado.',
                ], 403);
            }

            return null;
        }

        if (! in_array($currentStatus, $user->prestadorEditableMarcacaoStatuses(), true)) {
            return response()->json([
                'success' => false,
                'message' => 'Não pode editar marcações neste estado.',
            ], 403);
        }

        if (! in_array($requestedStatus, $user->prestadorAllowedMarcacaoStatuses(), true)) {
            return response()->json([
                'success' => false,
                'message' => 'Sem permissão para alterar para este estado.',
            ], 403);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizeEventPayloadForUser(array $payload): array
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return $payload;
        }

        if ($this->shouldMaskClientContactData($user)) {
            $realPhone = trim((string) ($payload['client_phone'] ?? ''));
            $realEmail = trim((string) ($payload['client_email'] ?? ''));
            $realNif = trim((string) ($payload['client_nif'] ?? ''));
            $payload['client_email'] = ClientContactMask::email($realEmail);
            $payload['client_phone'] = ClientContactMask::phone($realPhone);
            // Prestador / CRM bloqueado: NIF só com os últimos 3 dígitos.
            $payload['client_nif'] = ClientContactMask::nif($realNif);
            $payload['client_formatted_phone'] = $payload['client_phone'];
            $payload['client_has_email'] = $payload['client_email'] !== '';
            // Valores reais para edição inline / pagamento (display continua mascarado).
            if ($realPhone !== '') {
                $payload['client_phone_for_payment'] = $realPhone;
            } else {
                unset($payload['client_phone_for_payment']);
            }
            if ($realEmail !== '') {
                $payload['client_email_for_edit'] = $realEmail;
            } else {
                unset($payload['client_email_for_edit']);
            }
            if ($realNif !== '') {
                $payload['client_nif_for_payment'] = $realNif;
            } else {
                unset($payload['client_nif_for_payment']);
            }
        }

        if (! $user->isPrestador()) {
            return $payload;
        }

        $payload['existing_sale'] = null;
        $payload['sales_invoices'] = [];
        $payload['active_caixa_sale'] = null;
        $payload['cancelled_final_invoice'] = null;
        $payload['event_detail_nif_only_editable'] = false;
        $payload['booking_paid_amount'] = 0.0;
        $payload['invoice_settled'] = false;
        $payload['pending_final_invoice'] = false;
        $payload['cash_register_open'] = false;
        $payload['can_collect_deposit'] = false;
        $payload['has_booking_reserva_sale'] = false;
        $payload['has_saved_cards'] = false;
        $payload['deposit_percent'] = 0;
        $payload['deposit_amount_expected'] = 0.0;
        $payload['prepayment_wallet_only'] = false;
        $payload['same_day_payable'] = ['count' => 0, 'total_due' => 0.0, 'rows' => []];

        return $payload;
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function clientTagsPayload(?Client $client): array
    {
        if ($client === null) {
            return [];
        }

        $client->loadMissing('tags');

        return $client->tags
            ->map(fn (\App\Models\ClientTag $tag) => $tag->toPickerArray())
            ->values()
            ->all();
    }

    private function assertTempoPessoalWithinStoreHoursIfEnabled(string $startAt, string $endAt, int $storeId): void
    {
        if (! CrmSetting::personalTimeLimitStoreHours($storeId)) {
            return;
        }

        $store = current_store()->get();
        if ((int) $store->id !== $storeId) {
            $store = \App\Models\Store::query()->findOrFail($storeId);
        }

        $tz = StoreBusinessTime::timezoneForStore($storeId);
        $startLocal = Carbon::parse($startAt)->timezone($tz);
        $endLocal = Carbon::parse($endAt)->timezone($tz);

        if ($startLocal->toDateString() !== $endLocal->toDateString()) {
            throw ValidationException::withMessages([
                'start_at' => ['O tempo pessoal deve estar num único dia dentro do horário da loja.'],
            ]);
        }

        if ($store->storeHoursWindowForDate($startLocal) === null) {
            throw ValidationException::withMessages([
                'start_at' => ['A loja está fechada neste dia.'],
            ]);
        }

        if (! $store->isInstantWithinStoreHours($startLocal) || ! $store->isInstantWithinStoreHours($endLocal)) {
            throw ValidationException::withMessages([
                'start_at' => ['O tempo pessoal deve estar dentro do horário da loja ('.$store->hoursDisplayLabel().').'],
            ]);
        }

        if ($endLocal->lte($startLocal)) {
            throw ValidationException::withMessages([
                'end_at' => ['A hora de fim deve ser posterior à hora de início.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizeClientPayloadForUser(array $payload): array
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return $payload;
        }

        if ($this->shouldMaskClientContactData($user)) {
            $realPhone = trim((string) ($payload['phone'] ?? ''));
            $realEmail = trim((string) ($payload['email'] ?? ''));
            $realNif = trim((string) ($payload['nif'] ?? ''));
            $payload['email'] = ClientContactMask::email($realEmail);
            $payload['phone'] = ClientContactMask::phone($realPhone);
            $payload['formatted_phone'] = $payload['phone'];
            $payload['nif'] = ClientContactMask::nif($realNif);
            // Valores reais para edição inline / pagamento (display continua mascarado).
            if ($realPhone !== '') {
                $payload['phone_for_payment'] = $realPhone;
            } else {
                unset($payload['phone_for_payment']);
            }
            if ($realEmail !== '') {
                $payload['email_for_edit'] = $realEmail;
            } else {
                unset($payload['email_for_edit']);
            }
            if ($realNif !== '') {
                $payload['nif_for_payment'] = $realNif;
            } else {
                unset($payload['nif_for_payment']);
            }
        } elseif (! $user->canViewClientContactDetails()) {
            unset(
                $payload['email'],
                $payload['phone'],
                $payload['formatted_phone'],
                $payload['nif'],
                $payload['phone_for_payment'],
                $payload['email_for_edit'],
                $payload['nif_for_payment'],
            );
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function sanitizeEventExtendedPropsForUser(array $props): array
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $this->shouldMaskClientContactData($user)) {
            return $props;
        }

        $props['client_phone'] = ClientContactMask::phone((string) ($props['client_phone'] ?? ''));
        $props['client_formatted_phone'] = $props['client_phone'];
        $props['client_has_email'] = false;

        return $props;
    }

    private function shouldMaskClientContactData(User $user): bool
    {
        if (app(CrmPrivacyLock::class)->isActive()) {
            return true;
        }

        return ! $user->canViewClientContactDetails();
    }

}
