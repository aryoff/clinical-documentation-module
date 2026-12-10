<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills `recorded_patient_id` for assertions committed before the column existed. A separate step rather than part of the
 * migration, because it rewrites rows. It writes the insert-only `cd_diagnosis_assertions` table deliberately, past the model's
 * immutability guard, and only ever where the column is still empty, so running it again changes nothing.
 */
final class BackfillDiagnosisAttribution extends Command
{
    protected $signature = 'clinicaldocumentation:backfill-diagnosis-attribution';

    protected $description = 'Record the original patient of diagnosis assertions committed before it was stored.';

    public function handle(): int
    {
        $recovered = 0;
        // The assertion's own audit event was never refiled, so it still names the original identity.
        foreach (DB::table('cd_clinical_audit_events')->where('action', 'diagnosis_asserted')->whereNotNull('patient_id')->orderBy('id')->cursor() as $event) {
            $assertionId = json_decode((string) $event->metadata, true)['assertion_id'] ?? null;
            if (is_string($assertionId)) {
                $recovered += DB::table('cd_diagnosis_assertions')->where('id', $assertionId)->whereNull('recorded_patient_id')->update(['recorded_patient_id' => $event->patient_id]);
            }
        }
        // Without that event the filed identity is the original only if it never absorbed another one. Otherwise it stays unknown.
        $recovered += DB::table('cd_diagnosis_assertions')
            ->whereNull('recorded_patient_id')
            ->whereNotIn('patient_id', DB::table('cd_patient_reassignments')->select('canonical_patient_id'))
            ->update(['recorded_patient_id' => DB::raw('patient_id')]);

        $unknown = DB::table('cd_diagnosis_assertions')->whereNull('recorded_patient_id')->count();
        $this->info("Recorded the original patient of {$recovered} assertions; {$unknown} remain unknown.");

        return self::SUCCESS;
    }
}
