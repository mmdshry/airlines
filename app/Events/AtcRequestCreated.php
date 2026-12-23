<?php

namespace App\Events;

use App\Models\AtcRequest;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AtcRequestCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $matchId;

    public int $requestId;

    public int $flightId;

    public string $flightNumber;

    public int $airlineId;

    public string $airlineName;

    public ?int $targetOwnerAirlineId;

    public ?int $responderAirlineId;

    public ?string $targetIata;

    public string $targetType;

    public string $requestType;

    public string $requestTypeFa;

    public string $category;

    public int $priority;

    public string $status;

    public string $statusFa;

    public string $initiator;

    public ?string $responderType;

    public bool $isEmergency;

    public ?string $squawkCode;

    public ?string $expiresAtIso;

    public ?int $expiresAtMs;

    public int $remainingSeconds;

    /** @var array<string, mixed> */
    public array $payload;

    public function __construct(AtcRequest $request)
    {
        $request->loadMissing([
            'flight',
            'airline',
            'targetMatchAirport.airport',
            'targetMatchAirport.ownerAirline',
            'targetDiversionAirport',
        ]);

        $this->matchId = (int) $request->game_match_id;
        $this->requestId = (int) $request->id;
        $this->flightId = (int) $request->flight_id;
        $this->flightNumber = (string) ($request->flight?->flight_number ?? '');
        $this->airlineId = (int) $request->airline_id;
        $this->airlineName = (string) ($request->airline?->name ?? '');
        $this->targetOwnerAirlineId = $request->targetMatchAirport?->owner_airline_id
            ? (int) $request->targetMatchAirport->owner_airline_id
            : null;
        $this->responderAirlineId = $request->responder_airline_id
            ? (int) $request->responder_airline_id
            : $this->targetOwnerAirlineId;

        if ($request->targetDiversionAirport) {
            $this->targetType = 'diversion';
            $this->targetIata = (string) $request->targetDiversionAirport->iata_code;
        } elseif ($request->targetMatchAirport?->airport) {
            $this->targetType = 'hub';
            $this->targetIata = (string) $request->targetMatchAirport->airport->iata_code;
        } else {
            $this->targetType = 'center';
            $this->targetIata = null;
        }

        $this->requestType = $request->request_type->value;
        $this->requestTypeFa = $request->request_type->labelFa();
        $this->category = $request->request_type->category();
        $this->priority = (int) $request->priority;
        $this->status = $request->status->value;
        $this->statusFa = $request->status->labelFa();
        $this->initiator = (string) $request->initiator;
        $this->responderType = $request->responder_type;
        $this->isEmergency = $request->isEmergency();
        $this->squawkCode = $request->flight?->squawk_code;
        $this->expiresAtIso = $request->expires_at?->toIso8601String();
        $this->expiresAtMs = $request->expires_at?->getTimestampMs();
        $this->remainingSeconds = $request->remainingSeconds();
        $this->payload = is_array($request->payload_json) ? $request->payload_json : [];
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel("match.{$this->matchId}"),
            new PrivateChannel("airline.{$this->airlineId}"),
        ];

        if ($this->targetOwnerAirlineId !== null && $this->targetOwnerAirlineId !== $this->airlineId) {
            $channels[] = new PrivateChannel("airline.{$this->targetOwnerAirlineId}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'atc.request.created';
    }

    /**
     * Standardized snake_case payload for Echo/Reverb listeners.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $emergencyType = isset($this->payload['emergency_type']) ? (string) $this->payload['emergency_type'] : null;
        $emergencyLabelFa = isset($this->payload['emergency_label_fa']) ? (string) $this->payload['emergency_label_fa'] : null;
        $reasonFa = isset($this->payload['reason_fa']) ? (string) $this->payload['reason_fa'] : null;
        $severity = $this->isEmergency
            ? ($this->requestType === 'mayday_diversion' ? 'danger' : 'warning')
            : 'info';

        return [
            'id' => $this->requestId,
            'match_id' => $this->matchId,
            'flight_id' => $this->flightId,
            'flight_number' => $this->flightNumber,
            'airline_id' => $this->airlineId,
            'airline_name' => $this->airlineName,
            'responder_airline_id' => $this->responderAirlineId,
            'target_owner_airline_id' => $this->targetOwnerAirlineId,
            'target_type' => $this->targetType,
            'target_iata' => $this->targetIata,
            'request_type' => $this->requestType,
            'request_type_fa' => $this->requestTypeFa,
            'category' => $this->category,
            'priority' => $this->priority,
            'status' => $this->status,
            'status_fa' => $this->statusFa,
            'initiator' => $this->initiator,
            'responder_type' => $this->responderType,
            'is_emergency' => $this->isEmergency,
            'is_my_tower' => false,
            'emergency_type' => $emergencyType,
            'emergency_label_fa' => $emergencyLabelFa,
            'severity' => $severity,
            'squawk_code' => $this->squawkCode,
            'reason_fa' => $reasonFa,
            'expires_at' => $this->expiresAtIso,
            'expires_at_ms' => $this->expiresAtMs,
            'remaining_seconds' => $this->remainingSeconds,
            'payload' => $this->payload,
        ];
    }
}
