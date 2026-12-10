<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per signed version of an episode summary: version 1 is the signed document, each later one a signed addendum.
     * It holds attribution only; the signed content stays in the document and its addenda.
     */
    public function up(): void
    {
        Schema::create('cd_signed_summary_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('document_id');
            $table->unsignedInteger('version');
            $table->uuid('addendum_id')->nullable()->unique();
            $table->uuid('registration_id');
            $table->string('care_context');
            $table->uuid('episode_reference_id');
            // The identity the summary was first signed under; resolved forward by consumers, never refiled.
            $table->uuid('patient_id')->index();
            $table->uuid('signed_by');
            $table->string('signed_by_name');
            $table->json('clinical_authority_snapshot')->nullable();
            $table->timestamp('signed_at')->useCurrent();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->unique(['document_id', 'version']);
            $table->index(['registration_id', 'care_context', 'episode_reference_id']);
        });
        // An episode has one summary; corrections are its later versions.
        DB::statement('create unique index cd_signed_summary_versions_one_per_episode on cd_signed_summary_versions (registration_id, care_context, episode_reference_id) where version = 1');
    }

    public function down(): void
    {
        Schema::dropIfExists('cd_signed_summary_versions');
    }
};
