<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\BookingSavedCard;
use App\Models\BookingSlotHold;
use App\Models\CalendarEvent;
use App\Models\Category;
use App\Models\Client;
use App\Models\CrmSetting;
use App\Models\ExtraCategory;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use App\Services\CancellationPolicyService;
use App\Services\ClientWalletService;
use App\Services\DepositRequirementService;
use App\Support\AgentServiceExtras;
use App\Support\AgentServiceOptions;
use App\Support\BookingLinkOrigin;
use App\Support\CurrentStore;
use App\Support\DepositPolicy;
use App\Support\PaymentMethodCatalog;
use App\Support\PortugueseNationalHolidays;
use App\Support\WeeklyScheduleWindow;
use App\Rules\ClientFullName;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BookingController extends Controller
{
    /**
     * Lista de serviços para marcação online (estilo Square).
     * Categorias e serviços com hidden_from_booking ficam ocultos.
     */
    public function index(): View
    {
        $this->forgetPresetAgent();
        BookingLinkOrigin::rememberGeral($this->bookingStoreId());

        return view('booking.index', array_merge(
            $this->bookingServicesIndexViewData(),
            [
                'bookingPresetAgent' => null,
                'bookingSkipStaffStep' => false,
                'bookingAgentEmpty' => false,
            ],
        ));
    }

    /**
     * Marcação online com técnica pré-definida pelo URL (/booking/{loja}/{booking_slug}).
     */
    public function indexForAgent(Store $store, Agent $agent): View
    {
        if ((int) $agent->store_id !== (int) $store->id) {
            abort(404);
        }
        BookingLinkOrigin::rememberTecnica((int) $store->id, (int) $agent->id);

        $agent->loadMissing(['user', 'services.category']);
        $canBook = $agent->isEligibleForPublicBookingPage();
        $serviceIds = $canBook
            ? $agent->services
                ->filter(fn (Service $service): bool => $service->isBookableOnline())
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all()
            : [];

        $viewData = $this->bookingServicesIndexViewData(
            $serviceIds !== [] ? $serviceIds : null,
            $canBook ? (int) $agent->id : null,
        );

        $usePreset = $canBook && $serviceIds !== [];
        if ($usePreset) {
            $this->rememberPresetAgent($agent);
        } else {
            $this->forgetPresetAgent();
        }

        return view('booking.index', array_merge($viewData, [
            'bookingPresetAgent' => $usePreset
                ? $this->bookingPresetAgentPayload($agent)
                : null,
            'bookingSkipStaffStep' => $usePreset,
            'bookingAgentEmpty' => ! $canBook || $serviceIds === [] || $viewData['categories']->isEmpty(),
        ]));
    }

    /**
     * @param  list<int>|null  $onlyServiceIds
     * @return array{categories: \Illuminate\Support\Collection, businessName: string}
     */
    private function bookingServicesIndexViewData(?array $onlyServiceIds = null, ?int $onlyAgentId = null): array
    {
        $store = $this->bookingStore();
        $storeId = (int) $store->id;
        $organizationId = (int) $store->organization_id;
        // ?preview_hidden=1 — só categorias ocultas no booking (para testar antes de ativar).
        // Não inclui arquivados (soft-deleted) nem serviços avulsos ocultos em categorias públicas.
        $previewHidden = request()->boolean('preview_hidden');

        $categoriesQuery = Category::query()
            ->forOrganization($organizationId)
            ->orderBy('sort_order');

        if ($previewHidden) {
            $categoriesQuery->where('hidden_from_booking', true);
        } else {
            $categoriesQuery->visibleInBooking();
        }

        $categories = $categoriesQuery
            ->with([
                'services' => function ($q) use ($storeId, $onlyServiceIds, $previewHidden) {
                    $q->activeInStore($storeId)
                        ->orderBy('sort_order')
                        ->with([
                            'options' => function ($oq) {
                                $oq->orderBy('sort_order');
                            },
                            'extras' => function ($eq) {
                                // Mesma ordem do CRM: categoria de extras → sort_order do extra
                                $eq->with('extraCategory')
                                    ->orderBy(
                                        ExtraCategory::query()
                                            ->select('sort_order')
                                            ->whereColumn('extra_categories.id', 'extras.extra_category_id')
                                            ->limit(1)
                                    )
                                    ->orderBy('extras.sort_order')
                                    ->orderBy('extras.id');
                            },
                            'fees' => function ($fq) {
                                $fq->orderBy('sort_order')->orderBy('name');
                            },
                        ]);
                    // Em preview de categoria oculta: todos os serviços activos (não arquivados).
                    // No booking público: só serviços visíveis.
                    if (! $previewHidden) {
                        $q->visibleInBooking();
                    }
                    if ($onlyServiceIds !== null) {
                        $q->whereIn('id', $onlyServiceIds);
                    }
                },
            ])
            ->whereHas('services', function ($q) use ($storeId, $onlyServiceIds, $previewHidden) {
                $q->activeInStore($storeId);
                if (! $previewHidden) {
                    $q->visibleInBooking();
                }
                if ($onlyServiceIds !== null) {
                    $q->whereIn('id', $onlyServiceIds);
                }
            })
            ->get();

        if ($onlyServiceIds !== null) {
            $categories = $categories
                ->map(function (Category $category) use ($onlyServiceIds) {
                    $category->setRelation(
                        'services',
                        $category->services
                            ->filter(fn (Service $service): bool => in_array((int) $service->id, $onlyServiceIds, true))
                            ->values()
                    );

                    return $category;
                })
                ->filter(fn (Category $category): bool => $category->services->isNotEmpty())
                ->values();
        }

        $categories = AgentServiceOptions::applyToBookingCatalog($categories, $storeId, $onlyAgentId);

        $bookableExtras = AgentServiceExtras::bookableExtraIdsByService($storeId, $onlyAgentId);
        $categories->each(function (Category $category) use ($bookableExtras): void {
            $category->services->each(function (Service $service) use ($bookableExtras): void {
                $allowed = $bookableExtras[(int) $service->id] ?? [];
                $service->setRelation(
                    'extras',
                    $service->extras
                        ->filter(fn ($extra): bool => in_array((int) $extra->id, $allowed, true))
                        // Um único callback (tuplo): sortBy([fn, fn, ...]) trata cada fn como comparador ($a,$b),
                        // o que inverte / baralha a ordem em vez de extrair chaves de ordenação.
                        ->sortBy(fn ($extra): array => [
                            (int) ($extra->extraCategory?->sort_order ?? PHP_INT_MAX),
                            (int) ($extra->sort_order ?? 0),
                            (int) $extra->id,
                        ])
                        ->values(),
                );
            });
        });

        return [
            'categories' => $categories,
            'businessName' => $this->bookingBusinessName(),
            'bookingPreviewHidden' => $previewHidden,
        ];
    }

    /**
     * @return array{
     *     id: int,
     *     name: string,
     *     slug: string,
     *     specialization: string,
     *     avatar: ?string,
     *     url: string,
     * }
     */
    private function bookingPresetAgentPayload(Agent $agent): array
    {
        $store = $this->bookingStore();

        return [
            'id' => (int) $agent->id,
            'name' => (string) $agent->name,
            'slug' => (string) Agent::normalizeBookingSlug($agent->booking_slug),
            'specialization' => Agent::specializationLabel($agent->specialization) ?? __('booking.flow.default_specialization'),
            'avatar' => $agent->avatar ? asset('storage/'.$agent->avatar) : null,
            'url' => booking_route('booking.agent', [
                'store' => $store->slug,
                'agent' => Agent::normalizeBookingSlug($agent->booking_slug),
            ], false),
        ];
    }

    /**
     * Passo seguinte no fluxo (data / hora — a completar no servidor).
     */
    public function datetime(): View
    {
        $storeId = $this->bookingStoreId();
        $validAgentIds = Agent::query()
            ->where('store_id', $storeId)
            ->where('status', Agent::STATUS_ACTIVE)
            ->where('visible_in_booking', true)
            ->whereHas('user', function ($q): void {
                $q->eligibleForPublicBooking();
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return view('booking.datetime', array_merge($this->bookingPresetFlowViewData(), [
            'businessName' => $this->bookingBusinessName(),
            'bookingValidAgentIds' => $validAgentIds,
        ]));
    }

    /**
     * Horários livres (JSON) para o passo data/hora: loja 9h–20h se "qualquer staff";
     * caso contrário, interseção loja ∩ horário semanal do agente, excluindo eventos na agenda.
     *
     * Query: date=Y-m-d, agent_id=any|<agente id>, duration=minutos (soma dos serviços no carrinho),
     * service_ids=1,2, option_ids=3,4 (variantes escolhidas, incluindo adicionais), extra_pairs=serviço:extra,...
     */
    public function availability(Request $request): JsonResponse
    {
        $dateStr = (string) $request->query('date', '');
        $agentKey = $request->query('agent_id', 'any');
        $duration = (int) $request->query('duration', 30);
        $duration = max(5, min(24 * 60, $duration));
        $serviceIdsRaw = trim((string) $request->query('service_ids', ''));
        $serviceIds = $serviceIdsRaw !== ''
            ? array_values(array_unique(array_filter(array_map('intval', explode(',', $serviceIdsRaw)))))
            : [];
        $serviceIds = $this->serviceIdsBelongingToBookingStore($serviceIds);
        $extraPairs = AgentServiceExtras::parsePairQuery((string) $request->query('extra_pairs', ''));
        $optionIds = AgentServiceOptions::parseIdQuery((string) $request->query('option_ids', ''));
        $holdSessionToken = trim((string) $request->query('hold_session_token', ''));

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
            return response()->json(['slots' => []]);
        }

        /** Fuso da loja / cliente — ver config/booking.php (não altera APP_TIMEZONE do CRM). */
        $tz = (string) config('booking.business_timezone');
        try {
            $day = Carbon::parse($dateStr, $tz)->startOfDay()->timezone($tz);
        } catch (\Throwable) {
            return response()->json(['slots' => []]);
        }

        if ($day->lt(now($tz)->startOfDay())) {
            return response()->json(['slots' => []]);
        }

        if (PortugueseNationalHolidays::isHoliday($day)) {
            return response()->json(['slots' => []]);
        }

        $storeSchedule = $this->bookingStore()->normalizedWeeklySchedule();
        $dayKey = $this->carbonToWeekdayKey($day);
        $storeDayWindow = WeeklyScheduleWindow::resolveDayWindow($storeSchedule, $dayKey);
        if ($storeDayWindow === null) {
            return response()->json(['slots' => []]);
        }
        $minLeadMinutes = CrmSetting::bookingMinLeadMinutes((int) $this->bookingStore()->id);
        $nowLocal = now($tz);
        $minLeadStart = null;
        // Antecedência mínima (por loja, pode passar de um dia): dias antes do limite ficam sem slots;
        // no dia do limite só a partir dessa hora.
        $leadMoment = $nowLocal->copy()->addMinutes($minLeadMinutes);
        if ($day->copy()->startOfDay()->lt($leadMoment->copy()->startOfDay())) {
            return response()->json(['slots' => []]);
        }
        if ($leadMoment->isSameDay($day)) {
            $minLeadStart = ((int) $leadMoment->hour * 60) + (int) $leadMoment->minute;
        }

        if ($agentKey === 'any' || $agentKey === '' || $agentKey === null) {
            $winStart = (int) $storeDayWindow[0];
            $storeEnd = (int) $storeDayWindow[1];
            if ($minLeadStart !== null) {
                $winStart = max($winStart, (int) $minLeadStart);
            }
            if ($winStart >= $storeEnd) {
                return response()->json(['slots' => []]);
            }

            $eligibleAgents = $this->bookingEligibleAgentsForServices($serviceIds, $this->bookingStoreId(), $extraPairs, $optionIds);
            if ($eligibleAgents->isEmpty()) {
                return response()->json(['slots' => []]);
            }

            $latestEnd = (int) $storeDayWindow[1];
            foreach ($eligibleAgents as $agent) {
                $window = WeeklyScheduleWindow::resolveMinutesWindow($agent->weekly_schedule, $dayKey, $storeSchedule);
                if ($window !== null) {
                    $latestEnd = max($latestEnd, (int) $window[1]);
                }
            }

            $candidateSlots = $this->buildAvailableSlots(
                $winStart,
                $latestEnd,
                $duration,
                [],
                CrmSetting::bookingSlotIntervalMinutes($this->bookingStoreId()),
            );
            $slots = array_values(array_filter($candidateSlots, function (string $time) use ($eligibleAgents, $day, $duration, $storeSchedule, $holdSessionToken): bool {
                [$h, $m] = array_map('intval', explode(':', $time));
                $slotStartMin = $h * 60 + $m;
                $slotEndMin = $slotStartMin + $duration;
                $dayKey = $this->carbonToWeekdayKey($day);
                foreach ($eligibleAgents as $agent) {
                    $window = WeeklyScheduleWindow::resolveMinutesWindow($agent->weekly_schedule, $dayKey, $storeSchedule);
                    if ($window === null) {
                        continue;
                    }
                    if ($slotStartMin < (int) $window[0] || $slotEndMin > (int) $window[1]) {
                        continue;
                    }
                    $busy = $this->busyIntervalsForUserOnDay((int) $agent->user_id, $day, $holdSessionToken !== '' ? $holdSessionToken : null, $this->bookingStoreId());
                    if (! $this->proposalOverlapsBusy($slotStartMin, $slotEndMin, $busy)) {
                        return true;
                    }
                }

                return false;
            }));

            return response()->json(['slots' => $slots]);
        }

        if (! ctype_digit((string) $agentKey)) {
            return response()->json(['slots' => []]);
        }

        $agent = Agent::query()
            ->where('store_id', $this->bookingStoreId())
            ->where('status', Agent::STATUS_ACTIVE)
            ->where('visible_in_booking', true)
            ->whereHas('user', function ($q): void {
                $q->eligibleForPublicBooking();
            })
            ->with('user:id')
            ->find((int) $agentKey);

        if (! $agent || ! $agent->user_id) {
            return response()->json(['slots' => []]);
        }

        if ($extraPairs !== [] && AgentServiceExtras::filterAgents(collect([$agent]), $extraPairs)->isEmpty()) {
            return response()->json(['slots' => []]);
        }

        if (AgentServiceOptions::filterAgents(collect([$agent]), $optionIds)->isEmpty()) {
            return response()->json(['slots' => []]);
        }

        $dowKey = $this->carbonToWeekdayKey($day);
        $window = WeeklyScheduleWindow::resolveMinutesWindow($agent->weekly_schedule, $dowKey, $storeSchedule);
        if ($window === null) {
            return response()->json(['slots' => []]);
        }
        $winStart = (int) $window[0];
        $winEnd = (int) $window[1];
        if ($minLeadStart !== null) {
            $winStart = max($winStart, (int) $minLeadStart);
        }
        if ($winStart >= $winEnd) {
            return response()->json(['slots' => []]);
        }

        $busy = $this->busyIntervalsForUserOnDay((int) $agent->user_id, $day, $holdSessionToken !== '' ? $holdSessionToken : null, $this->bookingStoreId());
        $slots = $this->buildAvailableSlots(
            $winStart,
            $winEnd,
            $duration,
            $busy,
            CrmSetting::bookingSlotIntervalMinutes($this->bookingStoreId()),
        );

        return response()->json(['slots' => $slots]);
    }

    /**
     * Escolha de técnica (passo intermédio entre serviços e data/hora).
     */
    public function technician(): View|RedirectResponse
    {
        $preset = $this->bookingPresetFlowViewData();
        if ($preset['bookingSkipStaffStep'] && is_array($preset['bookingPresetAgent'] ?? null)) {
            $agentUrl = (string) ($preset['bookingPresetAgent']['url'] ?? '');
            if ($agentUrl !== '') {
                return redirect()->to($agentUrl);
            }
        }

        $technicians = Agent::query()
            ->where('store_id', $this->bookingStoreId())
            ->where('status', Agent::STATUS_ACTIVE)
            ->where('visible_in_booking', true)
            ->whereHas('user', function ($q): void {
                $q->eligibleForPublicBooking();
            })
            ->withServicesForStore($this->bookingStoreId())
            ->orderBy('agenda_order')
            ->orderBy('name')
            ->get();

        $extraPairsByAgent = AgentServiceExtras::pairsGroupedByAgent(
            $technicians->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        $excludedOptionsByAgent = AgentServiceOptions::excludedByAgent($technicians->pluck('id')->all());

        $technicians = $technicians
            ->map(function (Agent $agent) use ($extraPairsByAgent, $excludedOptionsByAgent): array {
                return [
                    'id' => (int) $agent->id,
                    'name' => (string) $agent->name,
                    'specialization' => Agent::specializationLabel($agent->specialization) ?? __('booking.flow.default_specialization'),
                    'avatar' => $agent->avatar ? asset('storage/'.$agent->avatar) : null,
                    'serviceIds' => $agent->services->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                    'extraPairs' => $extraPairsByAgent[(int) $agent->id] ?? [],
                    'excludedOptionIds' => $excludedOptionsByAgent[(int) $agent->id] ?? [],
                ];
            })
            ->values();

        return view('booking.technician', array_merge($preset, [
            'businessName' => $this->bookingBusinessName(),
            'technicians' => $technicians,
        ]));
    }

    /**
     * Passo 3 do fluxo público (placeholder).
     */
    public function step3(): View|RedirectResponse
    {
        $user = auth()->user();
        $isBookingClient = $user instanceof User && $user->isBookingClient();
        if (! $isBookingClient) {
            return redirect()->to(booking_route('booking.index', ['store' => $this->bookingStoreSlug()]));
        }

        $client = $isBookingClient ? $user->loadMissing('client')->client : null;
        if ($client && ! $client->belongsToOrganizationOfStore($this->bookingStore())) {
            return redirect()->to(booking_route('booking.index', ['store' => $this->bookingStoreSlug()]));
        }

        $savedCards = collect();
        if ($client) {
            $savedCards = BookingSavedCard::query()
                ->where('client_id', $client->id)
                ->whereNull('detached_at')
                ->orderByDesc('is_default')
                ->orderByDesc('updated_at')
                ->get();
        }
        $onlineBookingPaymentRequired = CrmSetting::onlineBookingPaymentRequired($this->bookingStoreId());
        $depositHelp = $onlineBookingPaymentRequired ? $this->depositHelpData() : null;
        $depositExemptMessage = null;
        if ($onlineBookingPaymentRequired && $client) {
            // Cliente habitual sem faltas: a dispensa não depende do valor, por isso decide-se já ao abrir a página.
            $requirement = app(DepositRequirementService::class)->forClient(
                $client,
                (int) $this->bookingStoreId(),
                DepositPolicy::CHANNEL_BOOKING,
                1.0,
            );
            if ($requirement['reason'] === 'regular_client') {
                $onlineBookingPaymentRequired = false;
                $depositExemptMessage = __('booking.deposit_requirement.regular_client');
            }
        }
        $walletBalanceCents = $client
            ? app(ClientWalletService::class)->getBalanceCents($client)
            : 0;

        return view('booking.step3', array_merge($this->bookingPresetFlowViewData(), [
            'businessName' => $this->bookingBusinessName(),
            'bookingClientUser' => $isBookingClient ? $user : null,
            'bookingClient' => $client,
            'bookingStore' => $this->bookingStore(),
            'savedCards' => $savedCards,
            'walletBalanceCents' => $walletBalanceCents,
            'onlineBookingPaymentRequired' => $onlineBookingPaymentRequired,
            'depositExemptMessage' => $depositExemptMessage,
            'depositHelp' => $depositHelp,
            'bookingStripeMethods' => PaymentMethodCatalog::bookingStripeTypes($this->bookingStoreId()),
            'bookingPaymentIntentUrl' => route('booking.payment.intent', ['store' => $this->bookingStoreSlug()]),
            'bookingPaymentCompleteUrl' => route('booking.payment.complete', ['store' => $this->bookingStoreSlug()]),
            'bookingAcceptTermsUrl' => route('booking.payment.accept_terms', ['store' => $this->bookingStoreSlug()]),
            'bookingConfirmWithoutPaymentUrl' => route('booking.confirm.without_payment', ['store' => $this->bookingStoreSlug()]),
            'bookingCancellationPreviewUrl' => route('booking.cancellation.preview', ['store' => $this->bookingStoreSlug()]),
        ]));
    }

    /**
     * Regras do pré-pagamento para o modal de ajuda junto a «Hoje paga…» (null se o booking não pede pré-pagamento).
     *
     * @return array{who_pays: string, deposit_after: int, full_after: int, months: int, reset_after_full_paid: bool}|null
     */
    private function depositHelpData(): ?array
    {
        $policy = DepositPolicy::forStore($this->bookingStoreId());
        if (! ($policy['booking_enabled'] ?? false) || ($policy['who_pays'] ?? null) === DepositPolicy::WHO_NONE) {
            return null;
        }

        return [
            'who_pays' => (string) $policy['who_pays'],
            'deposit_after' => (int) $policy['rules_deposit_after'],
            'full_after' => (int) $policy['rules_full_after'],
            'months' => (int) $policy['rules_window_months'],
            'reset_after_full_paid' => (bool) ($policy['rules_reset_after_full_paid'] ?? true),
        ];
    }

    /**
     * Pré-visualização da política de cancelamento (linha temporal no checkout).
     */
    public function cancellationPolicyPreview(Request $request, CancellationPolicyService $policyService): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'regex:/^\d{2}:\d{2}$/'],
        ]);

        return response()->json(
            $policyService->timelinePreviewForAppointment(
                (string) $validated['date'],
                (string) $validated['time'],
                $this->bookingStoreId(),
            ),
        );
    }

    /**
     * Passo seguinte após escolher serviço (data / técnico — a completar).
     */
    public function showService(Store $store, Service $service): View
    {
        abort_unless(
            Service::query()
                ->whereKey($service->id)
                ->forOrganization((int) $store->organization_id)
                ->activeInStore((int) $store->id)
                ->exists(),
            404,
        );
        abort_unless($service->isBookableOnline(), 404);

        return view('booking.service', [
            'service' => $service,
            'businessName' => $this->bookingBusinessName(),
        ]);
    }

    /**
     * Confirmação após marcação online criada com sucesso.
     * Clientes autenticados são enviados para a listagem de marcações com o mesmo resumo visual.
     */
    public function confirm(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if ($user instanceof User && $user->isBookingClient()) {
            $query = ['marcacao_confirmada' => '1'];
            if ($request->boolean('primeira_marcacao')) {
                $query['primeira_marcacao'] = '1';
            }

            return redirect()->route('booking.conta.marcacoes', array_merge(['store' => $this->bookingStoreSlug()], $query));
        }

        return view('booking.confirm', [
            'businessName' => $this->bookingBusinessName(),
            'primeiraMarcacao' => $request->boolean('primeira_marcacao'),
        ]);
    }

    /**
     * Página "A minha conta" (cliente de marcação — middleware auth + booking.client).
     */
    public function account(Request $request): View
    {
        $user = $request->user();
        $client = $user?->loadMissing('client')->client;

        if ($client && ! $client->belongsToOrganizationOfStore($this->bookingStore())) {
            abort(404);
        }

        return view('booking.conta.index', [
            'businessName' => $this->bookingBusinessName(),
            'user' => $user,
            'client' => $client,
        ]);
    }

    public function appointments(Request $request): View
    {
        $user = $request->user();
        $client = $user?->loadMissing('client')->client;
        if ($client && ! $client->belongsToOrganizationOfStore($this->bookingStore())) {
            abort(404);
        }

        $marcacoes = $this->loadClientMarcacoes($client?->id);

        return view('booking.conta.marcacoes', [
            'businessName' => $this->bookingBusinessName(),
            'user' => $user,
            'client' => $client,
            'marcacoes' => $marcacoes,
            'enableClientCancel' => true,
            'bookingStoreSlug' => $this->bookingStoreSlug(),
            'onlineBookingPaymentRequired' => CrmSetting::onlineBookingPaymentRequired($this->bookingStoreId()),
        ]);
    }

    public function settings(Request $request): View
    {
        $user = $request->user();
        $client = $user?->loadMissing('client')->client;
        if ($client && ! $client->belongsToOrganizationOfStore($this->bookingStore())) {
            abort(404);
        }

        $cards = collect();
        if ($client) {
            $cards = BookingSavedCard::query()
                ->where('client_id', $client->id)
                ->whereNull('detached_at')
                ->orderByDesc('is_default')
                ->orderByDesc('updated_at')
                ->get();
        }

        $bookingStripeEnabled = CrmSetting::onlineBookingStripeEnabled($this->bookingStoreId());

        return view('booking.conta.settings', [
            'businessName' => $this->bookingBusinessName(),
            'user' => $user,
            'client' => $client,
            'savedCards' => $cards,
            'bookingStripeEnabled' => $bookingStripeEnabled,
            'stripePublishableKey' => $bookingStripeEnabled ? \App\Support\StripeCredentials::publishableKey($this->bookingStoreId()) : '',
        ]);
    }

    private function loadClientMarcacoes(?int $clientId)
    {
        if (! $clientId) {
            return collect();
        }

        return CalendarEvent::query()
            ->where('store_id', $this->bookingStoreId())
            ->where('client_id', $clientId)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->with([
                'user:id,name',
                'service:id,name,category_id',
                'service.category:id,name',
                'eventServiceItems.service:id,name,category_id',
                'eventServiceItems.service.category:id,name',
                'eventServiceItems.extras' => fn ($q) => $q->orderBy('sort_order'),
                'eventServiceItems.extras.extra:id,name,price,duration',
                'onlineBooking',
                'sale',
            ])
            ->orderByDesc('start_at')
            ->limit(100)
            ->get();
    }

    /**
     * Atualiza nome, género e data de nascimento (ficha de cliente da marcação online).
     */
    public function updateProfilePersonal(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $client = $user?->client;

        if (! $client instanceof Client) {
            abort(404);
        }

        if (! $client->belongsToOrganizationOfStore($this->bookingStore())) {
            abort(404);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', new ClientFullName(__('booking.validation.name_full_required'))],
            'gender' => ['required', 'string', 'in:M,F,O'],
            'birth_date' => ['required', 'date', 'after_or_equal:1900-01-01', 'before_or_equal:today'],
        ]);

        $client->name = $validated['name'];
        $client->gender = $validated['gender'];
        $client->birth_date = $validated['birth_date'];
        $client->save();

        $trimmedName = trim($validated['name']);
        if ($trimmedName !== '' && $user->name !== $trimmedName) {
            $user->name = $trimmedName;
            $user->save();
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('booking.messages.personal_data_saved'),
            ]);
        }

        return redirect()
            ->route('booking.conta.index', ['store' => $this->bookingStoreSlug()])
            ->with('success', __('booking.messages.personal_data_saved'));
    }

    /**
     * Atualiza preferências de notificações do cliente de marcação.
     */
    public function updateNotificationPreferences(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $client = $user?->client;

        if (! $client instanceof Client) {
            abort(404);
        }

        if (! $client->belongsToOrganizationOfStore($this->bookingStore())) {
            abort(404);
        }

        $request->validate([
            'notify_email_booking_updates' => ['nullable', 'boolean'],
            'notify_email_booking_reminders' => ['nullable', 'boolean'],
            'notify_sms_booking_reminders' => ['nullable', 'boolean'],
        ]);

        $client->forceFill([
            'notify_email_booking_updates' => $request->boolean('notify_email_booking_updates'),
            'notify_email_booking_reminders' => $request->boolean('notify_email_booking_reminders'),
            'notify_sms_booking_reminders' => $request->boolean('notify_sms_booking_reminders'),
        ])->save();

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('booking.messages.notification_preferences_saved'),
            ]);
        }

        return redirect()
            ->route('booking.conta.settings', ['store' => $this->bookingStoreSlug()])
            ->with('success', __('booking.messages.notification_preferences_saved'));
    }

    private function carbonToWeekdayKey(Carbon $day): string
    {
        return WeeklyScheduleWindow::carbonIsoToWeekdayKey($day->dayOfWeekIso);
    }

    private function bookingStore(): Store
    {
        return app(CurrentStore::class)->get();
    }

    private function presetAgentSessionKey(): string
    {
        return 'booking.preset_agent_id.'.$this->bookingStoreId();
    }

    private function rememberPresetAgent(Agent $agent): void
    {
        session([$this->presetAgentSessionKey() => (int) $agent->id]);
    }

    private function forgetPresetAgent(): void
    {
        session()->forget($this->presetAgentSessionKey());
    }

    /**
     * Mantém o fluxo «URL da técnica» nos passos seguintes (data/hora, checkout),
     * para o «Voltar» não cair no staff geral.
     *
     * @return array{bookingPresetAgent: array<string, mixed>|null, bookingSkipStaffStep: bool}
     */
    private function bookingPresetFlowViewData(): array
    {
        $agentId = (int) session($this->presetAgentSessionKey(), 0);
        if ($agentId <= 0) {
            return [
                'bookingPresetAgent' => null,
                'bookingSkipStaffStep' => false,
            ];
        }

        $agent = Agent::query()
            ->whereKey($agentId)
            ->where('store_id', $this->bookingStoreId())
            ->with(['user', 'services'])
            ->first();

        if (! $agent instanceof Agent || ! $agent->isEligibleForPublicBookingPage()) {
            $this->forgetPresetAgent();

            return [
                'bookingPresetAgent' => null,
                'bookingSkipStaffStep' => false,
            ];
        }

        $hasBookableService = $agent->services
            ->contains(fn (Service $service): bool => $service->isBookableOnline());
        if (! $hasBookableService) {
            $this->forgetPresetAgent();

            return [
                'bookingPresetAgent' => null,
                'bookingSkipStaffStep' => false,
            ];
        }

        return [
            'bookingPresetAgent' => $this->bookingPresetAgentPayload($agent),
            'bookingSkipStaffStep' => true,
        ];
    }

    /**
     * @return list<array{0: int, 1: int}> Intervalos ocupados em minutos desde meia-noite (dia local), [início, fim).
     */
    private function busyIntervalsForUserOnDay(int $userId, Carbon $day, ?string $excludeHoldSessionToken = null, ?int $storeId = null): array
    {
        $tz = (string) config('booking.business_timezone');
        $rangeStart = $day->copy()->timezone($tz)->startOfDay();
        $rangeEnd = $rangeStart->copy()->addDay();

        $events = CalendarEvent::query()
            ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->where('user_id', $userId)
            ->where(function ($q): void {
                $q->whereNull('status')
                    ->orWhereNotIn('status', [
                        CalendarEvent::STATUS_CANCELADO,
                        CalendarEvent::STATUS_ANULADO,
                        CalendarEvent::STATUS_FALTOU,
                    ]);
            })
            ->where('start_at', '<', $rangeEnd)
            ->where('end_at', '>', $rangeStart)
            ->orderBy('start_at')
            ->get(['start_at', 'end_at']);

        $out = [];
        foreach ($events as $ev) {
            if (! $ev->start_at || ! $ev->end_at) {
                continue;
            }
            $st = $ev->start_at->copy()->timezone($tz);
            $en = $ev->end_at->copy()->timezone($tz);
            $evStart = max($st->timestamp, $rangeStart->timestamp);
            $evEnd = min($en->timestamp, $rangeEnd->timestamp);
            if ($evEnd <= $evStart) {
                continue;
            }
            $sMin = (int) floor(($evStart - $rangeStart->timestamp) / 60);
            $eMin = (int) ceil(($evEnd - $rangeStart->timestamp) / 60);
            if ($eMin > $sMin) {
                $out[] = [$sMin, $eMin];
            }
        }

        $holdQuery = BookingSlotHold::query()
            ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->active()
            ->where('selected_user_id', $userId)
            ->where('slot_start_at', '<', $rangeEnd)
            ->where('slot_end_at', '>', $rangeStart);
        if (is_string($excludeHoldSessionToken) && $excludeHoldSessionToken !== '') {
            $holdQuery->where('session_token', '!=', $excludeHoldSessionToken);
        }
        foreach ($holdQuery->get(['slot_start_at', 'slot_end_at']) as $hold) {
            if (! $hold->slot_start_at || ! $hold->slot_end_at) {
                continue;
            }
            $st = $hold->slot_start_at->copy()->timezone($tz);
            $en = $hold->slot_end_at->copy()->timezone($tz);
            $holdStart = max($st->timestamp, $rangeStart->timestamp);
            $holdEnd = min($en->timestamp, $rangeEnd->timestamp);
            if ($holdEnd <= $holdStart) {
                continue;
            }
            $sMin = (int) floor(($holdStart - $rangeStart->timestamp) / 60);
            $eMin = (int) ceil(($holdEnd - $rangeStart->timestamp) / 60);
            if ($eMin > $sMin) {
                $out[] = [$sMin, $eMin];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $busyIntervals
     * @return list<string> Horários HH:MM no intervalo configurado (ex.: 15 ou 30 min).
     */
    private function buildAvailableSlots(
        int $winStart,
        int $winEnd,
        int $durationMinutes,
        array $busyIntervals,
        int $step = 15,
    ): array {
        $step = max(5, min(60, $step));
        $slots = [];
        $first = (int) (ceil($winStart / $step) * $step);
        for ($m = $first; $m + $durationMinutes <= $winEnd; $m += $step) {
            if (! $this->proposalOverlapsBusy($m, $m + $durationMinutes, $busyIntervals)) {
                $h = intdiv($m, 60);
                $min = $m % 60;
                $slots[] = sprintf('%02d:%02d', $h, $min);
            }
        }

        return $slots;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $busyIntervals
     */
    private function proposalOverlapsBusy(int $startMin, int $endMin, array $busyIntervals): bool
    {
        foreach ($busyIntervals as $b) {
            $a = $b[0];
            $c = $b[1];
            if ($startMin < $c && $endMin > $a) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $serviceIds
     * @param  list<array{service_id: int, extra_id: int}>  $extraPairs
     * @param  list<int>  $optionIds
     * @return \Illuminate\Support\Collection<int, Agent>
     */
    private function bookingEligibleAgentsForServices(array $serviceIds, int $storeId, array $extraPairs = [], array $optionIds = [])
    {
        $query = Agent::query()
            ->where('store_id', $storeId)
            ->where('status', Agent::STATUS_ACTIVE)
            ->where('visible_in_booking', true)
            ->whereHas('user', function ($q): void {
                $q->eligibleForPublicBooking();
            })
            ->withServicesForStore($storeId)
            ->orderBy('agenda_order')
            ->orderBy('name');

        $agents = $query->get();
        if ($serviceIds !== []) {
            $agents = $agents->filter(function (Agent $agent) use ($serviceIds): bool {
                $techIds = $agent->services->pluck('id')->map(fn ($id) => (int) $id)->all();
                foreach ($serviceIds as $sid) {
                    if (! in_array((int) $sid, $techIds, true)) {
                        return false;
                    }
                }

                return true;
            })->values();
        }

        return AgentServiceOptions::filterAgents(
            AgentServiceExtras::filterAgents($agents, $extraPairs),
            $optionIds,
        );
    }

    private function bookingStoreId(): int
    {
        return $this->bookingStore()->getKey();
    }

    private function bookingStoreSlug(): string
    {
        return (string) $this->bookingStore()->slug;
    }

    private function bookingBusinessName(): string
    {
        return (string) $this->bookingStore()->name;
    }

    /**
     * Ignora IDs do carrinho que não estão activos na loja da URL (ex.: localStorage partilhado entre lojas).
     *
     * @param  list<int>  $serviceIds
     * @return list<int>
     */
    private function serviceIdsBelongingToBookingStore(array $serviceIds): array
    {
        if ($serviceIds === []) {
            return [];
        }

        $store = $this->bookingStore();

        return Service::query()
            ->forOrganization((int) $store->organization_id)
            ->activeInStore((int) $store->id)
            ->whereIn('id', $serviceIds)
            ->visibleInBooking()
            ->where(function (Builder $q): void {
                $q->whereNull('category_id')
                    ->orWhereHas('category', fn (Builder $cq) => $cq->where('hidden_from_booking', false));
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Mantém a sessão web ativa e devolve o token CSRF atual (para keep-alive no browser).
     */
    public function sessionPing(Request $request): JsonResponse
    {
        $request->session()->put('_booking_keepalive_at', now()->toIso8601String());

        return response()->json([
            'ok' => true,
            'csrf_token' => csrf_token(),
        ]);
    }
}
