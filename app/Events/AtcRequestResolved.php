<?php

namespace App\Events;

use App\Models\AtcRequest;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AtcRequestResolved implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $matchId;

    public int $requestId;

    public int $flightId;

    public string $flightNumber;

    public int $airlineId;

    public ?int $targetOwnerAirlineId;

    public string $requestType;

    public string $requestTypeFa;

    public string $status;

    public string $statusFa;

    public string $decision;

    public ?string $responderType;

    public ?int $responderAirlineId;

    public bool $isEmergency;

    public ?string $emergencyType;

    public ?string $emergencyLabelFa;

    public ?string $squawkCode;

    /** @var array<string, mixed> */
    public array $response;

    public ?string $respondedAtIso;

    public function __construct(AtcRequest $request, string $decision = 'approve')
    {
        $request->loadMissing(['flight', 'targetMatchAirport']);

        $payload = is_array($request->payload_json) ? $request->payload_json : [];

        $this->matchId = (int) $request->game_match_id;
        $this->requestId = (int) $request->id;
        $this->flightId = (int) $request->flight_id;
        $this->flightNumber = (string) ($request->flight?->flight_number ?? '');
        $this->airlineId = (int) $request->airline_id;
        $this->targetOwnerAirlineId = $request->targetMatchAirport?->owner_airline_id
            ? (int) $request->targetMatchAirport->owner_airline_id
            : null;
        $this->requestType = $request->request_type->value;
        $this->requestTypeFa = $request->request_type->labelFa();
        $this->status = $request->status->value;
        $this->statusFa = $request->status->labelFa();
        $this->decision = $decision;
        $this->responderType = $request->responder_type;
        $this->responderAirlineId = $request->responder_airline_id ? (int) $request->responder_airline_id : null;
        $this->isEmergency = $request->isEmergency();
        $this->emergencyType = isset($payload['emergency_type'])
            ? (string) $payload['emergency_type']
            : $request->flight?->emergency_type?->value;
        $this->emergencyLabelFa = isset($payload['emergency_label_fa'])
            ? (string) $payload['emergency_label_fa']
            : $request->flight?->emergency_type?->labelFa();
        $this->squawkCode = $request->flight?->squawk_code;
        $this->response = is_array($request->response_json) ? $request->response_json : [];
        $this->respondedAtIso = $request->responded_at?->toIso8601String();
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
        return 'atc.request.resolved';
    }

    /**
     * Standardized snake_case payload for Echo/Reverb listeners.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $severity = match ($this->decision) {
            'deny' => 'danger',
            'hold' => 'warning',
            default => 'success',
        };

        return [
            'id' => $this->requestId,
            'match_id' => $this->matchId,
            'flight_id' => $this->flightId,
            'flight_number' => $this->flightNumber,
            'airline_id' => $this->airlineId,
            'responder_airline_id' => $this->responderAirlineId,
            'target_owner_airline_id' => $this->targetOwnerAirlineId,
            'request_type' => $this->requestType,
            'request_type_fa' => $this->requestTypeFa,
            'status' => $this->status,
            'status_fa' => $this->statusFa,
            'decision' => $this->decision,
            'responder_type' => $this->responderType,
            'is_emergency' => $this->isEmergency,
            'is_my_tower' => false,
            'emergency_type' => $this->emergencyType,
            'emergency_label_fa' => $this->emergencyLabelFa,
            'severity' => $severity,
            'squawk_code' => $this->squawkCode,
            'reason_fa' => isset($this->response['reason_fa']) ? (string) $this->response['reason_fa'] : null,
            'response' => $this->response,
            'responded_at' => $this->respondedAtIso,
        ];
    }
}
