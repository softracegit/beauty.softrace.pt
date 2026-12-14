<?php

namespace App\Http\Controllers;

use App\Models\CrmSetting;
use App\Services\BookingSlotHoldService;
use App\Services\OnlineBookingCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class BookingSlotHoldController extends Controller
{
    public function __construct(
        private OnlineBookingCheckoutService $checkout,
        private BookingSlotHoldService $holds,
    ) {}

    public function acquire(Request $request): JsonResponse
    {
        $validated = $request->validate($this->checkout->slotHoldRules() + [
            'hold_session_token' => ['required', 'string', 'min:16', 'max:80'],
        ]);

        $this->checkout->assertPublicBookingServicesBelongToUrlStore($validated['services'] ?? [], $request);

        $hold = $this->holds->acquire(
            $validated,
            (string) $validated['hold_session_token'],
            $request->user()
        );

        return response()->json($this->holdPayload($hold));
    }

    public function extend(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'hold_public_id' => ['required', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/i'],
            'hold_session_token' => ['required', 'string', 'min:16', 'max:80'],
            'for_payment' => ['sometimes', 'boolean'],
        ]);

        $hold = $this->holds->extend(
            (string) $validated['hold_public_id'],
            (string) $validated['hold_session_token'],
            $request->user(),
            (bool) ($validated['for_payment'] ?? false),
        );

        return response()->json($this->holdPayload($hold));
    }

    /** Cliente iniciou sessão depois de escolher a hora: associa-a à reserva (sem alterar o tempo). */
    public function claim(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'hold_public_id' => ['required', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/i'],
            'hold_session_token' => ['required', 'string', 'min:16', 'max:80'],
        ]);

        $claimed = $this->holds->claimForClient(
            (string) $validated['hold_public_id'],
            (string) $validated['hold_session_token'],
            $request->user(),
        );

        return response()->json(['claimed' => $claimed]);
    }

    public function release(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'hold_public_id' => ['required', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/i'],
            'hold_session_token' => ['required', 'string', 'min:16', 'max:80'],
            'reason' => ['nullable', 'string', 'max:32'],
        ]);

        $this->holds->release(
            (string) $validated['hold_public_id'],
            (string) $validated['hold_session_token'],
            isset($validated['reason']) ? (string) $validated['reason'] : 'manual'
        );

        return response()->json(['ok' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function holdPayload(\App\Models\BookingSlotHold $hold): array
    {
        $expiresAt = $hold->expires_at instanceof Carbon ? $hold->expires_at : Carbon::parse((string) $hold->expires_at);
        $services = is_array($hold->meta['services'] ?? null) ? $hold->meta['services'] : [];
        $storeId = $this->checkout->storeIdFromBookingServices($services);

        return [
            'ok' => true,
            'hold_public_id' => (string) $hold->public_id,
            'expires_at' => $expiresAt->toIso8601String(),
            'server_now' => now()->toIso8601String(),
            'hold_seconds' => max(10, CrmSetting::bookingSlotHoldMinutes($storeId) * 60),
        ];
    }
}
