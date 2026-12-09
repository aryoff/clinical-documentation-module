<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Models\CodingAbstract;
use Modules\ClinicalDocumentation\Services\ClinicalRecordDestruction;
use Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence;
use Modules\ClinicalDocumentation\Services\ClinicalRecordRetention;
use Modules\HospitalCore\Contracts\AttendanceEvidenceContract;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** A signed coding abstract's cited results survive destruction. Owns its evidence, so it needs no Laboratory custodian and does not skip when none is composed. */
class CodingAbstractRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_evidence_cited_by_a_signed_coding_abstract_stays_protected(): void
    {
        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['hospitalcore.attendance.reporting_modules' => [], 'hospitalcore.attendance.expected_providers' => ['laboratory'], 'clinicaldocumentation.retention.destruction_enabled' => true]);
        $officer = User::factory()->create();
        $officer->givePermissionTo(['clinicaldocumentation.retention.view', 'clinicaldocumentation.retention.destroy']);
        app(ClinicalRecordRetention::class)->recordSchedule(25, 'Policy', (string) $officer->id);

        $patientId = (string) \Modules\HospitalCore\Models\Patient::factory()->create()->id;
        $attendance = app(AttendanceEvidenceContract::class);
        $attendance->recordAttendanceEnded(['provider' => 'laboratory', 'source_reference' => 'lab-old', 'patient_id' => $patientId, 'kind' => 'diagnostic', 'ended_at' => '2000-01-01 09:00:00']);
        $attendance->reportCoverage(['provider' => 'laboratory', 'covered_through' => CarbonImmutable::now()->subMinute()->toIso8601String()]);

        $evidence = DiagnosticResultEvidence::query()->create([
            'patient_id' => $patientId, 'registration_id' => (string) Str::uuid(), 'source_owner' => 'laboratory', 'result_reference_id' => (string) Str::uuid(),
            'coding_system' => 'x', 'code' => 'K', 'display' => 'Potassium', 'summary' => '7.1', 'observed_at' => now(), 'released_by' => (string) Str::uuid(), 'released_by_name' => 'Releaser',
        ]);
        $id = (string) Str::uuid();
        CodingAbstract::create([
            'coding_reference' => $id, 'revision' => 1, 'scope_key' => $id, 'registration_id' => $id, 'care_context' => 'outpatient',
            'patient_id' => $patientId, 'summary_document_id' => $id, 'diagnoses' => [], 'procedures' => [], 'episode_manifest' => [],
            'evidence_refs' => [['type' => 'diagnostic_result_evidence', 'id' => $evidence->id]],
            'coder_id' => (string) $officer->id, 'coder_name' => 'x', 'signed_at' => now(),
        ]);

        // The citation itself is what blocks: asked directly with the evidence as a live item, so a composition without a custodian cannot mask it.
        $blockers = new \ReflectionMethod(ClinicalRecordDestruction::class, 'dependencyBlockers');
        $this->assertContains('cited_by_retained_record', $blockers->invoke(app(ClinicalRecordDestruction::class), $patientId, [$evidence->id], true, []));
        $this->assertNotContains('cited_by_retained_record', $blockers->invoke(app(ClinicalRecordDestruction::class), $patientId, [(string) Str::uuid()], true, []));

        $this->actingAs($officer)
            ->post(route('clinicaldocumentation.retention.destroy', $patientId), ['reason' => 'Retention period ended', 'dependencies_acknowledged' => true])
            ->assertSessionHasErrors('patient_id');
        $this->assertSame('7.1', $evidence->fresh()->summary);
    }

    public function test_a_signed_coding_abstract_refuses_update_and_delete(): void
    {
        $id = (string) Str::uuid();
        $abstract = CodingAbstract::create([
            'coding_reference' => $id, 'revision' => 1, 'scope_key' => $id, 'registration_id' => $id, 'care_context' => 'outpatient',
            'patient_id' => $id, 'summary_document_id' => $id, 'diagnoses' => [], 'procedures' => [], 'episode_manifest' => [], 'evidence_refs' => [],
            'coder_id' => $id, 'coder_name' => 'x', 'signed_at' => now(),
        ]);

        $this->assertThrows(fn () => $abstract->update(['coder_name' => 'y']), \LogicException::class);
        $this->assertThrows(fn () => $abstract->delete(), \LogicException::class);
    }
}
