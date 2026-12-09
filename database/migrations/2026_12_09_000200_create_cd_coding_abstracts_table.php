<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per signed revision. Insert-only evidence (the model refuses update and delete), so the timestamps are database-defaults and the model keeps $timestamps = false.
        Schema::create('cd_coding_abstracts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('coding_reference')->index();
            $table->unsignedInteger('revision');
            // registration, care context and episode reference in one non-null value, so the unique revision also holds for a stay.
            $table->string('scope_key');
            $table->uuid('registration_id')->index();
            $table->string('care_context');
            $table->uuid('episode_reference_id')->nullable();
            $table->uuid('patient_id')->index();
            $table->uuid('summary_document_id');
            $table->json('diagnoses');
            $table->json('procedures');
            $table->json('evidence_refs');
            $table->json('episode_manifest');
            $table->text('correction_reason')->nullable();
            $table->uuid('coder_id')->index();
            $table->string('coder_name');
            $table->timestamp('signed_at')->useCurrent();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->unique(['scope_key', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cd_coding_abstracts');
    }
};
