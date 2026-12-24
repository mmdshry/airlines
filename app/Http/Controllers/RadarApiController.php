<?php

namespace App\Http\Controllers;

use App\Enums\AtcRequestTypeEnum;
use App\Enums\EmergencyTypeEnum;
use App\Enums\MatchStatusEnum;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\AtcRequest;
use App\Models\Flight;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Services\AtcRequestService;
use App\Services\EmergencyDiversionService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\RadarSnapshotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class RadarApiController extends Controller
{
    public function snapshot(Request $request, GameMatch $match, GameTickEngine $tickEngine, RadarSnapshotService $radar): JsonResponse
    {
        $airline = $this->resolveParticipantAirline($request, $match);

        $tickEngine->tickIfDue($match, 10);
        $match->refresh();

        $includeStatic = ! $request->boolean('compact');
        $knownFlightVersions = [];
        $rvRaw = $request->query('rv');
        if (is_string($rvRaw) && $rvRaw !== '') {
            foreach (explode(',', $rvRaw) as $entry) {
                $parts = explode(':', trim($entry));
                if (count($parts) === 3 && ctype_digit($parts[0]) && ctype_digit($parts[1]) && ctype_digit($parts[2])) {
                    $knownFlightVersions[(int) $parts[0]] = "{$parts[1]}:{$parts[2]}";
                }
            }
        }

        return response()->json($radar->buildSnapshot($match, $airline->fresh(), $includeStatic, $knownFlightVersions));
    }

    /**
     * POST /m/{match}/flights/{flight}/atc-request
     * Submits an interactive pilot-to-ATC request (FL change, Direct-To, Weather Deviation, Speed, Priority, Ground, Emergency).
     */
    public function submitAtcRequest(
        Request $request,
        GameMatch $match,
        Flight $flight,
        AtcRequestService $atcRequests,
    ): JsonResponse {
        $airline = $this->resolveParticipantAirline($request, $match);

        if ($blocked = $this->guardMatchMutable($match)) {
            return $blocked;
        }

        if ((int) $flight->game_match_id !== (int) $match->id || (int) $flight->airline_id !== (int) $airline->id) {
            return response()->json([
                'ok' => false,
                'message' => 'شما مالک این پرواز نیستید.',
            ], 403);
        }

        $validated = $request->validate([
            'request_type' => ['required', 'string', Rule::in(array_map(fn (AtcRequestTypeEnum $c) => $c->value, AtcRequestTypeEnum::cases()))],
            'payload' => ['nullable', 'array'],
        ]);

        try {
            $type = AtcRequestTypeEnum::from($validated['request_type']);
            $payload = is_array($validated['payload'] ?? null) ? $validated['payload'] : [];

            if ($type->isEmergency()) {
                $targetType = strtolower(trim((string) ($payload['target_type'] ?? '')));
                $targetId = (int) ($payload['target_id'] ?? 0);

                if ($targetType === '' && ! empty($payload['target_match_airport_id'])) {
                    $targetType = 'hub';
                    $targetId = (int) $payload['target_match_airport_id'];
                } elseif ($targetType === '' && ! empty($payload['target_diversion_airport_id'])) {
                    $targetType = 'diversion';
                    $targetId = (int) $payload['target_diversion_airport_id'];
                }

                if (! in_array($targetType, ['hub', 'diversion'], true) || $targetId <= 0) {
                    return response()->json([
                        'ok' => false,
                        'message' => 'برای اعلام تغییر مسیر اضطراری، انتخاب فرودگاه جایگزین معتبر (target_type و target_id) الزامی است.',
                    ], 422);
                }

                $payload['target_type'] = $targetType;
                $payload['target_id'] = $targetId;
                if ($targetType === 'hub') {
                    $payload['target_match_airport_id'] = $targetId;
                } else {
                    $payload['target_diversion_airport_id'] = $targetId;
                }
            }

            $atcRequest = $atcRequests->createRequest(
                $flight,
                $type,
                $payload,
                'player_command'
            );

            return response()->json([
                'ok' => true,
                'atc_request' => $atcRequests->serializeRequest($atcRequest),
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /m/{match}/atc-requests/{atcRequest}/respond
     * Allows a human Tower owner to Approve, Deny, or Hold an incoming AtcRequest.
     */
    public function respondAtcRequest(
        Request $request,
        GameMatch $match,
        AtcRequest $atcRequest,
        AtcRequestService $atcRequests,
    ): JsonResponse {
        $airline = $this->resolveParticipantAirline($request, $match);

        if ($blocked = $this->guardMatchMutable($match)) {
            return $blocked;
        }

        if ((int) $atcRequest->game_match_id !== (int) $match->id) {
            return response()->json([
                'ok' => false,
                'message' => 'این درخواست متعلق به این مسابقه نیست.',
            ], 404);
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', Rule::in(['approve', 'deny', 'hold'])],
            'reason' => ['nullable', 'string', 'max:240'],
            'payload' => ['nullable', 'array'],
        ]);

        try {
            $responsePayload = is_array($validated['payload'] ?? null) ? $validated['payload'] : [];
            if (! empty($validated['reason'])) {
                $responsePayload['reason_fa'] = trim($validated['reason']);
            }

            $resolved = $atcRequests->respondToRequest(
                $atcRequest,
                $validated['decision'],
                $responsePayload,
                $airline,
                'player_tower'
            );

            return response()->json([
                'ok' => true,
                'atc_request' => $atcRequests->serializeRequest($resolved),
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * GET /m/{match}/flights/{flight}/diversion-options
     * Returns ranked alternate airports across ALL 20 hubs + 77 real diversion airports from live coordinates.
     */
    public function diversionOptions(
        Request $request,
        GameMatch $match,
        Flight $flight,
        EmergencyDiversionService $emergencies,
    ): JsonResponse {
        $this->resolveParticipantAirline($request, $match);

        if ((int) $flight->game_match_id !== (int) $match->id) {
            return response()->json([
                'ok' => false,
                'message' => 'این پرواز متعلق به این مسابقه نیست.',
            ], 404);
        }

        $emgStr = $request->query('emergency_type');
        $emgType = is_string($emgStr) ? EmergencyTypeEnum::tryFrom($emgStr) : null;
        $limit = max(5, min(40, (int) $request->query('limit', 15)));

        $options = $emergencies->findRankedAlternateAirports($flight, null, $emgType, [], $limit);

        return response()->json([
            'ok' => true,
            'flight_id' => $flight->id,
            'flight_number' => $flight->flight_number,
            'options' => $options,
        ]);
    }

    /**
     * POST /m/{match}/flights/{flight}/emergency-divert
     * Declares PAN-PAN or MAYDAY (7700) and initiates diversion to the selected hub or diversion airport.
     */
    public function declareEmergencyDivert(
        Request $request,
        GameMatch $match,
        Flight $flight,
        EmergencyDiversionService $emergencies,
        AtcRequestService $atcRequests,
    ): JsonResponse {
        $airline = $this->resolveParticipantAirline($request, $match);

        if ($blocked = $this->guardMatchMutable($match)) {
            return $blocked;
        }

        if ((int) $flight->game_match_id !== (int) $match->id || (int) $flight->airline_id !== (int) $airline->id) {
            return response()->json([
                'ok' => false,
                'message' => 'شما مالک این پرواز نیستید.',
            ], 403);
        }

        $validated = $request->validate([
            'target_type' => ['required', 'string', Rule::in(['hub', 'diversion'])],
            'target_id' => ['required', 'integer', 'min:1'],
            'emergency_type' => ['nullable', 'string', Rule::in(array_map(fn (EmergencyTypeEnum $c) => $c->value, EmergencyTypeEnum::cases()))],
        ]);

        try {
            $emgType = ! empty($validated['emergency_type'])
                ? EmergencyTypeEnum::from($validated['emergency_type'])
                : ($flight->emergency_type ?? EmergencyTypeEnum::MAYDAY_FUEL);

            $atcRequest = $emergencies->initiateEmergencyDiversion(
                $flight,
                $validated['target_type'],
                (int) $validated['target_id'],
                $emgType,
                'player_command'
            );

            $freshFlight = $flight->fresh();

            return response()->json([
                'ok' => true,
                'flight' => [
                    'id' => $freshFlight->id,
                    'flight_number' => $freshFlight->flight_number,
                    'status' => $freshFlight->status->value,
                    'squawk_code' => $freshFlight->squawk_code,
                    'emergency_type' => $freshFlight->emergency_type?->value,
                    'diverted_to_match_airport_id' => $freshFlight->diverted_to_match_airport_id,
                    'diverted_to_diversion_airport_id' => $freshFlight->diverted_to_diversion_airport_id,
                ],
                'atc_request' => $atcRequests->serializeRequest($atcRequest),
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /m/{match}/airplanes/{airplane}/ferry-from-diversion
     * Dispatches a physical Ferry flight for a DIVERTED_GROUNDED airplane back to a permitted hub (ZERO teleport!).
     */
    public function ferryFromDiversion(
        Request $request,
        GameMatch $match,
        AirlineAirplane $airplane,
        FlightOperationsService $ops,
    ): JsonResponse {
        $airline = $this->resolveParticipantAirline($request, $match);

        if ($blocked = $this->guardMatchMutable($match)) {
            return $blocked;
        }

        if ((int) $airplane->game_match_id !== (int) $match->id || (int) $airplane->operator_airline_id !== (int) $airline->id) {
            return response()->json([
                'ok' => false,
                'message' => 'این هواپیما در اختیار ایرلاین شما نیست.',
            ], 403);
        }

        $validated = $request->validate([
            'target_match_airport_id' => ['required', 'integer', 'exists:match_airports,id'],
        ]);

        $targetHub = MatchAirport::where('game_match_id', $match->id)
            ->find($validated['target_match_airport_id']);

        if (! $targetHub) {
            return response()->json([
                'ok' => false,
                'message' => 'فرودگاه مقصد متعلق به این مسابقه نیست.',
            ], 422);
        }

        try {
            $flight = $ops->dispatchFerryFromDiversion($airline, $airplane, $targetHub);

            return response()->json([
                'ok' => true,
                'flight' => [
                    'id' => $flight->id,
                    'flight_number' => $flight->flight_number,
                    'status' => $flight->status->value,
                    'destination_match_airport_id' => $flight->destination_match_airport_id,
                    'landed_at' => $flight->landed_at?->toIso8601String(),
                ],
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function guardMatchMutable(GameMatch $match): ?JsonResponse
    {
        $match->refresh();

        if ($match->status !== MatchStatusEnum::ACTIVE) {
            return response()->json([
                'ok' => false,
                'message' => 'این مسابقه در حال اجرا نیست و امکان ثبت فرمان یا تغییر وضعیت وجود ندارد.',
            ], 422);
        }

        if ($match->is_paused) {
            return response()->json([
                'ok' => false,
                'message' => 'مسابقه در حالت توقف (Pause) است؛ ابتدا بازی را ادامه دهید سپس دستور ارسال کنید.',
            ], 422);
        }

        return null;
    }

    private function resolveParticipantAirline(Request $request, GameMatch $match): Airline
    {
        $user = $request->user();
        $airline = $user?->airlineForMatch($match);

        if (! $airline) {
            abort(403, 'دسترسی به رادار این مسابقه فقط برای شرکت‌کنندگان مجاز است.');
        }

        return $airline;
    }
}
