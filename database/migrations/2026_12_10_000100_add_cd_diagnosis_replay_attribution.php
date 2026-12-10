<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive: the table is deployed. `recorded_patient_id` is the identity an assertion was committed under, which `patient_id`
     * stops saying once a reconciliation refiles it. Earlier rows are filled by `clinicaldocumentation:backfill-diagnosis-attribution`; until then
     * their replay is held. The clinical designation is the clinician's and is null where none was stated.
     */
    public function up(): void
    {
        Schema::table('cd_diagnosis_assertions', function (Blueprint $table): void {
            $table->uuid('recorded_patient_id')->nullable()->after('patient_id');
            // principal | secondary
            $table->string('clinical_role')->nullable()->after('assertion_type');
            $table->unsignedSmallInteger('clinical_rank')->nullable()->after('clinical_role');
        });
    }

    public function down(): void
    {
        Schema::table('cd_diagnosis_assertions', function (Blueprint $table): void {
            $table->dropColumn(['recorded_patient_id', 'clinical_role', 'clinical_rank']);
        });
    }
};
