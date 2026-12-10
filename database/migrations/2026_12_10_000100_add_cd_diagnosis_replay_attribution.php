<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive: the table is deployed. `recorded_patient_id` is the identity an assertion was committed under, which `patient_id`
     * stops saying once a reconciliation refiles it. The clinical designation is the clinician's and is null where none was stated.
     */
    public function up(): void
    {
        Schema::table('cd_diagnosis_assertions', function (Blueprint $table): void {
            $table->uuid('recorded_patient_id')->nullable()->after('patient_id');
            // principal | secondary
            $table->string('clinical_role')->nullable()->after('assertion_type');
            $table->unsignedSmallInteger('clinical_rank')->nullable()->after('clinical_role');
        });

        // The assertion's own audit event was never refiled, so it still names the original identity.
        foreach (DB::table('cd_clinical_audit_events')->where('action', 'diagnosis_asserted')->whereNotNull('patient_id')->orderBy('id')->cursor() as $event) {
            $assertionId = json_decode((string) $event->metadata, true)['assertion_id'] ?? null;
            if (is_string($assertionId)) {
                DB::table('cd_diagnosis_assertions')->where('id', $assertionId)->update(['recorded_patient_id' => $event->patient_id]);
            }
        }
        // Without that event the filed identity is the original only if it never absorbed another one. Otherwise it stays unknown.
        DB::table('cd_diagnosis_assertions')
            ->whereNull('recorded_patient_id')
            ->whereNotIn('patient_id', DB::table('cd_patient_reassignments')->select('canonical_patient_id'))
            ->update(['recorded_patient_id' => DB::raw('patient_id')]);
    }

    public function down(): void
    {
        Schema::table('cd_diagnosis_assertions', function (Blueprint $table): void {
            $table->dropColumn(['recorded_patient_id', 'clinical_role', 'clinical_rank']);
        });
    }
};
