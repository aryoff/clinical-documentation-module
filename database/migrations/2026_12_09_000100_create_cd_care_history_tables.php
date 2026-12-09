<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Authorization evidence for external care-history launches. A session is only ever closed once, a consent only
        // withdrawn once, a decision never changed (insert-only, so no soft delete). Sessions and consents are mutated, so they
        // carry soft deletes. No column holds a viewer URL or content.

        // The treating clinician's time-boxed session for one patient, registration and care episode.
        Schema::create('cd_care_history_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('handoff_id')->constrained('cd_clinical_handoffs');
            $table->uuid('patient_id');
            $table->uuid('registration_id');
            $table->string('episode_owner', 32);
            $table->uuid('episode_reference_id');
            $table->foreignUuid('practitioner_account_id')->constrained('users');
            $table->string('practitioner_name')->nullable();
            // Digest of the verified identity the session was opened on.
            $table->string('identity_revision', 64);
            $table->timestamp('opened_at')->useCurrent();
            $table->timestamp('expires_at');
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 32)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->softDeletes();
            $table->index(['practitioner_account_id', 'closed_at']);
        });

        // The patient's explicit consent for this one purpose, scoped to the care episode.
        Schema::create('cd_care_history_consents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('patient_id');
            $table->uuid('registration_id');
            $table->string('episode_owner', 32);
            $table->uuid('episode_reference_id');
            $table->string('purpose', 40);
            // patient | representative
            $table->string('given_by', 16);
            $table->string('evidence_reference', 200);
            $table->foreignUuid('recorded_by')->constrained('users');
            $table->string('recorded_by_name')->nullable();
            $table->timestamp('recorded_at', 6)->useCurrent();
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignUuid('withdrawn_by')->nullable()->constrained('users');
            $table->string('withdrawn_by_name')->nullable();
            $table->text('withdrawal_reason')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->softDeletes();
            $table->index(['registration_id', 'episode_reference_id']);
        });

        // Every launch authorization decision, granted or refused.
        Schema::create('cd_care_history_decisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('session_id')->constrained('cd_care_history_sessions');
            $table->foreignUuid('consent_id')->nullable()->constrained('cd_care_history_consents');
            $table->uuid('patient_id');
            $table->uuid('registration_id');
            $table->string('episode_owner', 32);
            $table->uuid('episode_reference_id');
            $table->foreignUuid('actor_id')->constrained('users');
            $table->string('actor_name')->nullable();
            $table->string('purpose', 40);
            $table->string('identity_revision', 64);
            $table->uuid('practitioner_id')->nullable();
            // The Clinical Authority relied on, frozen.
            $table->json('authority_snapshot')->nullable();
            // granted | refused
            $table->string('outcome', 8);
            $table->string('reason', 40)->nullable();
            $table->timestamp('decided_at')->useCurrent();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->index(['session_id', 'decided_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cd_care_history_decisions');
        Schema::dropIfExists('cd_care_history_consents');
        Schema::dropIfExists('cd_care_history_sessions');
    }
};
