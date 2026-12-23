<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flights', function (Blueprint $table): void {
            $table->string('speed_mode', 16)->default('normal')->after('live_mach');
            $table->boolean('has_priority_approach')->default(false)->after('speed_mode');
            $table->json('atc_cooldowns_json')->nullable()->after('has_priority_approach');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->json('tutorial_progress')->nullable()->after('is_bot');
            $table->timestamp('tutorial_dismissed_at')->nullable()->after('tutorial_progress');
        });

        Schema::create('email_verification_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete()->index();
            $table->string('email')->index();
            $table->string('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(5);
            $table->timestamp('sent_at');
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'email', 'consumed_at'], 'email_verif_codes_user_email_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_verification_codes');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['tutorial_progress', 'tutorial_dismissed_at']);
        });

        Schema::table('flights', function (Blueprint $table): void {
            $table->dropColumn(['speed_mode', 'has_priority_approach', 'atc_cooldowns_json']);
        });
    }
};
