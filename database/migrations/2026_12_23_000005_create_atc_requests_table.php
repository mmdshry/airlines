<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atc_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->foreignId('flight_id')->constrained('flights')->cascadeOnDelete();
            $table->foreignId('airline_id')->constrained('airlines')->cascadeOnDelete();
            $table->foreignId('target_match_airport_id')->nullable()->constrained('match_airports')->nullOnDelete();
            $table->foreignId('target_diversion_airport_id')->nullable()->constrained('diversion_airports')->nullOnDelete();
            $table->string('request_type', 32)->index();
            $table->unsignedTinyInteger('priority')->default(1);
            $table->string('status', 24)->default('pending')->index();
            $table->string('initiator', 16)->default('pilot_auto');
            $table->string('responder_type', 24)->nullable();
            $table->foreignId('responder_airline_id')->nullable()->constrained('airlines')->nullOnDelete();
            $table->json('payload_json')->nullable();
            $table->json('response_json')->nullable();
            $table->timestamp('requested_at')->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['game_match_id', 'status', 'expires_at'], 'atc_req_match_status_exp_idx');
            $table->index(['target_match_airport_id', 'status'], 'atc_req_airport_status_idx');
            $table->index(['flight_id', 'status'], 'atc_req_flight_status_idx');
        });

        Schema::table('atc_transmissions', function (Blueprint $table): void {
            $table->foreignId('atc_request_id')
                ->nullable()
                ->after('match_airport_id')
                ->constrained('atc_requests')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('atc_transmissions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('atc_request_id');
        });

        Schema::dropIfExists('atc_requests');
    }
};
