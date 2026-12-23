<?php

namespace App\Events;

use App\Enums\EmergencyTypeEnum;
use App\Models\Flight;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class FlightEmergencyDeclared implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $matchId;

    public int $flightId;

    public string $flightNumber;

    public int $airlineId;

    public string $airlineName;

    public string $emergencyType;

    public string $emergencyLabelFa;

    public string $icaoCall;

    public string $severity;

    public ?string $squawkCode;

    public string $targetType;

    public ?string $targetIata;

    public ?string $targetNameFa;

    public ?int $targetOwnerAirlineId;

    public ?string $deadlineAtIso;

    public ?int $atcRequestId;

    public ?float $lat;

    public ?float $lng;

    public function __construct(
        Flight $flight,
        EmergencyTypeEnum $emergencyType,
        string $targetType = 'hub',
        ?string $targetIata = null,
        ?string $targetNameFa = null,
        ?int $targetOwnerAirlineId = null,
        ?int $atcRequestId = null,
        ?float $lat = null,
        ?float $lng = null,
    ) {
        $flight->loadMissing('airline');

        $this->matchId = (int) $flight->game_match_id;
        $this->flightId = (int) $flight->id;
        $this->flightNumber = (string) $flight->flight_number;
        $this->airlineId = (int) $flight->airline_id;
        $this->airlineName = (string) ($flight->airline?->name ?? '');
        $this->emergencyType = $emergencyType->value;
        $this->emergencyLabelFa = $emergencyType->labelFa();
        $this->icaoCall = $emergencyType->icaoCall();
        $this->severity = (string) ($flight->emergency_severity ?: $emergencyType->defaultSeverity());
        $this->squawkCode = $flight->squawk_code;
        $this->targetType = $targetType;
        $this->targetIata = $targetIata;
        $this->targetNameFa = $targetNameFa;
        $this->targetOwnerAirlineId = $targetOwnerAirlineId;
        $this->deadlineAtIso = $flight->emergency_deadline_at?->toIso8601String();
        $this->atcRequestId = $atcRequestId;
        $this->lat = $lat;
        $this->lng = $lng;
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
        return 'flight.emergency.declared';
    }

    /**
     * Standardized snake_case payload for Echo/Reverb listeners.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $isMayday = strtoupper($this->icaoCall) === 'MAYDAY';

        return [
            'id' => $this->atcRequestId ?? $this->flightId,
            'atc_request_id' => $this->atcRequestId,
            'match_id' => $this->matchId,
            'flight_id' => $this->flightId,
            'flight_number' => $this->flightNumber,
            'airline_id' => $this->airlineId,
            'airline_name' => $this->airlineName,
            'responder_airline_id' => $this->targetOwnerAirlineId,
            'target_owner_airline_id' => $this->targetOwnerAirlineId,
            'request_type' => $isMayday ? 'mayday_diversion' : 'pan_pan_diversion',
            'request_type_fa' => $this->emergencyLabelFa,
            'status' => 'pending',
            'status_fa' => $isMayday ? 'اضطراری (MAYDAY)' : 'اضطراری (PAN-PAN)',
            'is_emergency' => true,
            'is_my_tower' => false,
            'emergency_type' => $this->emergencyType,
            'emergency_label_fa' => $this->emergencyLabelFa,
            'icao_call' => $this->icaoCall,
            'severity' => $this->severity,
            'squawk_code' => $this->squawkCode,
            'target_type' => $this->targetType,
            'target_iata' => $this->targetIata,
            'target_name_fa' => $this->targetNameFa,
            'deadline_at' => $this->deadlineAtIso,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'reason_fa' => $this->emergencyLabelFa,
        ];
    }
}
