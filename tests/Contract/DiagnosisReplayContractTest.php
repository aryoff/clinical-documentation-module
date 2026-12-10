<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Contract;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\ClinicalDocumentation\Contracts\DiagnosisFactRepublicationContract;
use Modules\ClinicalDocumentation\Contracts\DiagnosisReplayContract;
use Modules\ClinicalDocumentation\Tests\Support\CredentialsClinicalActors;
use Modules\ClinicalDocumentation\Tests\Support\RegistersDiagnosticSpecialties;
use Tests\TestCase;

/** Provider evidence for `clinicaldocumentation.diagnosis-replay`: asserted through the active record, replayed through the capability. */
class DiagnosisReplayContractTest extends TestCase
{
    use CredentialsClinicalActors;
    use RefreshDatabase;
    use RegistersDiagnosticSpecialties;

    private ActiveClinicalRecordContract $records;

    private User $clinician;

    private User $reporter;

    private string $registrationId;

    private string $patientId;

    private string $visitId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerSpecialties(['laboratory']);
        $this->records = app(ActiveClinicalRecordContract::class);
        $this->clinician = User::factory()->create(['name' => 'Dr. Asserting']);
        $this->reporter = User::factory()->create();
        $this->reporter->givePermissionTo('clinicaldocumentation.diagnosis.replay');
        $this->registrationId = (string) Str::uuid();
        $this->patientId = (string) Str::uuid();
        $this->visitId = (string) Str::uuid();
    }

    public function test_the_module_declares_the_capability_with_its_contract_document(): void
    {
        $manifest = json_decode((string) file_get_contents(base_path('Modules/ClinicalDocumentation/module.json')), true, 512, JSON_THROW_ON_ERROR);
        $provider = collect($manifest['capabilities']['provides'])->firstWhere('id', 'clinicaldocumentation.diagnosis-replay');

        $this->assertNotNull($provider);
        $this->assertSame('1.0.0', $provider['version']);
        $this->assertSame(['sync'], $provider['modes']);
        $this->assertSame(DiagnosisReplayContract::class, $provider['binding']);
        $this->assertTrue(app()->bound($provider['binding']));
        $this->assertSame('tests/Contract/DiagnosisReplayContractTest.php', $provider['providerContractTest']);
        $this->assertFileExists(base_path('Modules/ClinicalDocumentation/'.$provider['contracts']['sync']));
    }

    public function test_the_committed_version_is_replayed_with_its_episode_role_evidence_and_original_attribution(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-05T11:00:00+00:00'));
        $document = $this->signedDocument();
        $evidence = $this->records->recordDiagnosticResultEvidence([
            'patient_id' => $this->patientId, 'registration_id' => $this->registrationId, 'source_owner' => 'laboratory',
            'result_reference_id' => $result = (string) Str::uuid(), 'source_version' => 1, 'coding_system' => 'LOINC', 'code' => '2823-3',
            'display' => 'Potassium', 'summary' => '7.1', 'observed_at' => '2026-03-05T10:00:00+00:00',
        ], (string) $this->clinician->id)['evidence_id'];
        $snapshot = ['credential' => 'MD-1', 'role' => 'physician'];
        $assertionId = $this->diagnose($document, 'E87.5', 'Hyperkalaemia', 'initial', [
            'clinical_role' => 'principal', 'clinical_rank' => 1, 'evidence_ids' => [$evidence], 'clinical_authority_snapshot' => $snapshot, 'note' => 'Confirmed.',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-04-01T08:00:00+00:00'));

        $answer = $this->replay($assertionId);

        $this->assertSame(['ready', null, null, null], [$answer['status'], $answer['reason'], $answer['action'], $answer['action_owner']]);
        $this->assertNull($answer['superseded_by_assertion_id']);
        $this->assertSame([
            'assertion_id' => $assertionId,
            'lineage_id' => $assertionId,
            'revision' => 1,
            'assertion_type' => 'initial',
            'predecessor_assertion_id' => null,
            'clinical_role' => 'principal',
            'clinical_rank' => 1,
            'coding_system' => 'ICD-10',
            'code' => 'E87.5',
            'display' => 'Hyperkalaemia',
            'note' => 'Confirmed.',
            'evidence' => [[
                'evidence_id' => $evidence, 'source_owner' => 'laboratory', 'result_reference_id' => $result, 'source_version' => 1,
                'coding_system' => 'LOINC', 'code' => '2823-3', 'display' => 'Potassium', 'observed_at' => '2026-03-05T10:00:00+00:00',
            ]],
            'patient_id' => $this->patientId,
            'registration_id' => $this->registrationId,
            'care_context' => 'outpatient',
            'episode_reference_id' => $this->visitId,
            'document_id' => $document,
            'asserted_by' => (string) $this->clinician->id,
            'asserted_by_name' => 'Dr. Asserting',
            'clinical_authority_snapshot' => $snapshot,
            'asserted_at' => '2026-03-05T11:00:00+00:00',
        ], $answer['assertion']);
        $this->assertDatabaseHas('cd_clinical_audit_events', ['action' => 'diagnosis_replayed', 'actor_id' => $this->reporter->id, 'subject_id' => $assertionId, 'reason' => 'regulatory-reporting']);
        $this->travelBack();
    }

    public function test_an_independent_assertion_keeps_its_own_lineage_and_designation_is_never_derived_from_it(): void
    {
        $document = $this->signedDocument();
        $initial = $this->diagnose($document, 'J18.9', 'Pneumonia', 'initial', ['clinical_role' => 'principal', 'clinical_rank' => 1]);
        $undesignated = $this->diagnose($document, 'E11.9', 'Diabetes', 'supplement');
        $secondary = $this->diagnose($document, 'I10', 'Hypertension', 'supplement', ['clinical_role' => 'secondary', 'clinical_rank' => 2]);
        $correction = $this->diagnose($document, 'J15.9', 'Bacterial pneumonia', 'supersession', ['supersedes_assertion_id' => $initial]);

        $this->assertSame([$undesignated, null, null], $this->designation($undesignated));
        $this->assertSame([$secondary, 'secondary', 2], $this->designation($secondary));
        // A correction advances the lineage; it does not inherit the principal designation nobody restated.
        $this->assertSame([$initial, null, null], $this->designation($correction));
    }

    public function test_the_clinician_designates_role_and_rank_through_the_diagnosis_form(): void
    {
        $document = $this->signedDocument();
        $this->grantClinicalAbility($this->clinician, 'clinicaldocumentation.documents.author');
        $command = ['coding_system' => 'ICD-10', 'code' => 'J18.9', 'display' => 'Pneumonia', 'assertion_type' => 'initial'];
        $post = fn (array $extra) => $this->actingAs($this->clinician)->from('/')->post(route('clinicaldocumentation.diagnoses.assert', $document), $extra + $command);

        $post(['clinical_rank' => 1])->assertSessionHasErrors('clinical_rank');
        $post(['clinical_role' => 'comorbidity'])->assertSessionHasErrors('clinical_role');
        $post(['clinical_role' => 'principal', 'clinical_rank' => 0])->assertSessionHasErrors('clinical_rank');
        $post(['clinical_role' => 'principal', 'clinical_rank' => '1'])->assertSessionHasNoErrors();

        $assertion = $this->records->diagnosisLineageForPatient($this->patientId, (string) $this->clinician->id, 'review')['lineages'][0]['assertions'][0];
        $this->assertSame(['principal', 1], [$assertion['clinical_role'], $assertion['clinical_rank']]);
        $this->assertSame([$assertion['assertion_id'], 'principal', 1], $this->designation($assertion['assertion_id']));
    }

    public function test_a_superseded_version_replays_unchanged_and_names_its_successor(): void
    {
        $document = $this->signedDocument();
        $initial = $this->diagnose($document, 'J06.9', 'Upper respiratory infection', 'initial', ['clinical_role' => 'principal']);
        $before = $this->replay($initial);
        $successor = $this->diagnose($document, 'J18.9', 'Pneumonia', 'supersession', ['supersedes_assertion_id' => $initial, 'clinical_role' => 'principal']);

        $after = $this->replay($initial);
        $current = $this->replay($successor);

        $this->assertSame('ready', $after['status']);
        $this->assertSame($before['assertion'], $after['assertion']);
        $this->assertSame($successor, $after['superseded_by_assertion_id']);
        $this->assertSame([$initial, $initial, 2, 'supersession'], [
            $current['assertion']['predecessor_assertion_id'], $current['assertion']['lineage_id'],
            $current['assertion']['revision'], $current['assertion']['assertion_type'],
        ]);
    }

    public function test_replay_keeps_the_original_patient_after_reconciliation_while_republication_stays_current(): void
    {
        $document = $this->signedDocument();
        $initial = $this->diagnose($document, 'J06.9', 'Upper respiratory infection', 'initial');
        $canonical = (string) Str::uuid();
        $this->reconcile($this->patientId, $canonical);

        $this->assertSame($this->patientId, $this->replay($initial)['assertion']['patient_id']);

        // A correction committed after the merge belongs to the identity it was committed under; its predecessor keeps its own.
        $successor = $this->diagnose($document, 'J18.9', 'Pneumonia', 'supersession', ['supersedes_assertion_id' => $initial]);
        $this->assertSame($canonical, $this->replay($successor)['assertion']['patient_id']);
        $this->assertSame($this->patientId, $this->replay($initial)['assertion']['patient_id']);

        $this->reconcile($canonical, (string) Str::uuid());
        $this->assertSame($canonical, $this->replay($successor)['assertion']['patient_id']);

        $republished = [];
        $morbidity = app(DiagnosisFactRepublicationContract::class);
        $morbidity->registerConsumer('morbidity', function (array $fact) use (&$republished): void {
            $republished[] = $fact;
        }, fn (): bool => true);
        $morbidity->request($initial, 'morbidity');
        $this->assertNotContains($republished[0]['patient_id'], [$this->patientId, $canonical]);
    }

    public function test_a_stay_is_referenced_by_its_registration_and_a_service_without_an_episode_is_held(): void
    {
        $ward = $this->signedDocument('inpatient');
        $stay = $this->replay($this->diagnose($ward, 'J18.9', 'Pneumonia', 'initial'));
        $this->assertSame(['ready', 'inpatient', null], [$stay['status'], $stay['assertion']['care_context'], $stay['assertion']['episode_reference_id']]);

        $theatre = $this->signedDocument('operating-room');
        $held = $this->replay($this->diagnose($theatre, 'K35.8', 'Appendicitis', 'supplement'));
        $this->assertSame(['held', 'episode_unattributable', 'review_episode_attribution', 'clinicaldocumentation'], [$held['status'], $held['reason'], $held['action'], $held['action_owner']]);
        $this->assertSame([null, null], [$held['assertion']['care_context'], $held['assertion']['episode_reference_id']]);
    }

    public function test_a_supersession_whose_predecessor_is_not_held_is_not_replayed_as_ready(): void
    {
        $document = $this->signedDocument();
        $initial = $this->diagnose($document, 'J06.9', 'Upper respiratory infection', 'initial');
        $successor = $this->diagnose($document, 'J18.9', 'Pneumonia', 'supersession', ['supersedes_assertion_id' => $initial]);
        DB::table('cd_diagnosis_assertions')->where('id', $initial)->delete();

        $answer = $this->replay($successor);

        $this->assertSame(['held', 'predecessor_unavailable', 'restore_diagnosis_lineage', 'clinicaldocumentation'], [$answer['status'], $answer['reason'], $answer['action'], $answer['action_owner']]);
        $this->assertSame($initial, $answer['assertion']['predecessor_assertion_id']);
        $this->assertSame('assertion_not_found', $this->replay($initial)['reason']);
    }

    public function test_missing_cited_evidence_or_original_attribution_holds_the_replay(): void
    {
        $document = $this->signedDocument();
        $assertion = $this->diagnose($document, 'J18.9', 'Pneumonia', 'initial');

        DB::table('cd_diagnosis_assertions')->where('id', $assertion)->update(['evidence_refs' => json_encode([(string) Str::uuid()])]);
        $this->assertSame(['held', 'evidence_unavailable'], [$this->replay($assertion)['status'], $this->replay($assertion)['reason']]);

        DB::table('cd_diagnosis_assertions')->where('id', $assertion)->update(['evidence_refs' => null, 'recorded_patient_id' => null]);
        $answer = $this->replay($assertion);
        $this->assertSame(['held', 'attribution_unavailable', null], [$answer['status'], $answer['reason'], $answer['assertion']['patient_id']]);
    }

    public function test_an_unauthorized_actor_another_purpose_or_a_malformed_query_receives_no_fact(): void
    {
        $assertion = $this->diagnose($this->signedDocument(), 'J18.9', 'Pneumonia', 'initial');

        foreach ([
            'not_authorized' => [['actor_id' => (string) $this->clinician->id], ['actor_id' => (string) Str::uuid()], ['actor_id' => 'nobody'], ['actor_id' => null]],
            'purpose_not_permitted' => [['purpose' => 'curiosity'], ['purpose' => 'hospital-claim'], ['purpose' => null]],
            'invalid_query' => [['assertion_id' => 'x'], ['assertion_id' => null]],
            'assertion_not_found' => [['assertion_id' => (string) Str::uuid()]],
        ] as $reason => $variants) {
            foreach ($variants as $variant) {
                $answer = $this->replay($assertion, $variant);
                $this->assertSame(['refused', $reason, null, null], [$answer['status'], $answer['reason'], $answer['assertion'], $answer['superseded_by_assertion_id']], json_encode($variant));
                $this->assertNotNull($answer['action']);
            }
        }
        $this->assertDatabaseHas('cd_clinical_audit_events', ['action' => 'diagnosis_replay_refused', 'actor_id' => $this->reporter->id]);
        $this->assertDatabaseHas('cd_clinical_audit_events', ['action' => 'diagnosis_replay_refused', 'actor_id' => $this->clinician->id]);
    }

    public function test_the_backfill_command_recovers_original_attribution_for_assertions_committed_before_it_was_stored(): void
    {
        $document = $this->signedDocument();
        $audited = $this->diagnose($document, 'J06.9', 'Upper respiratory infection', 'initial');
        $unaudited = $this->diagnose($document, 'E11.9', 'Diabetes', 'supplement');
        $this->reconcile($this->patientId, $canonical = (string) Str::uuid());
        $untouched = $this->diagnose($document, 'I10', 'Hypertension', 'supplement');
        DB::table('cd_clinical_audit_events')->where('action', 'diagnosis_asserted')->get()
            ->reject(fn ($event): bool => json_decode($event->metadata, true)['assertion_id'] === $audited)
            ->each(fn ($event) => DB::table('cd_clinical_audit_events')->where('id', $event->id)->delete());

        DB::table('cd_diagnosis_assertions')->update(['recorded_patient_id' => null]);
        $this->assertSame('attribution_unavailable', $this->replay($audited)['reason']);

        $this->artisan('clinicaldocumentation:backfill-diagnosis-attribution')->assertSuccessful();
        $this->artisan('clinicaldocumentation:backfill-diagnosis-attribution')->assertSuccessful();

        $this->assertSame($this->patientId, $this->replay($audited)['assertion']['patient_id']);
        // Nothing records what these were filed under, and the identity they carry has absorbed another: unknown, not guessed.
        $this->assertSame('attribution_unavailable', $this->replay($unaudited)['reason']);
        $this->assertSame('attribution_unavailable', $this->replay($untouched)['reason']);
        $this->assertSame($canonical, DB::table('cd_diagnosis_assertions')->where('id', $unaudited)->value('patient_id'));
    }

    /** @return array{0: string, 1: ?string, 2: ?int} the lineage and the designation */
    private function designation(string $assertionId): array
    {
        $assertion = $this->replay($assertionId)['assertion'];

        return [$assertion['lineage_id'], $assertion['clinical_role'], $assertion['clinical_rank']];
    }

    private function reconcile(string $superseded, string $canonical): void
    {
        event('hospitalcore.patient-identity-reconciled', [[
            'canonical_patient_id' => $canonical, 'superseded_patient_id' => $superseded,
            'reconciled_by' => (string) Str::uuid(), 'reason' => 'Same person', 'reconciled_at' => now()->toAtomString(),
        ]]);
    }

    private function signedDocument(string $context = 'outpatient'): string
    {
        $actor = (string) $this->clinician->id;
        $handoff = $this->records->acceptHandoff([
            'registration_id' => $this->registrationId, 'patient_id' => $this->patientId, 'source_owner' => $context,
            'source_reference_id' => $context === 'outpatient' ? $this->visitId : (string) Str::uuid(), 'recipient_id' => $actor, 'accepted_by' => $actor,
        ]);
        $document = $this->records->createDraft(['handoff_id' => $handoff['handoff_id'], 'template' => 'soap', 'template_version' => '1.0', 'payload' => ['assessment' => 'Seen']], $actor)['document_id'];
        $this->records->signDocument($document, $actor);

        return $document;
    }

    /** @param array<string, mixed> $extra */
    private function diagnose(string $documentId, string $code, string $display, string $type, array $extra = []): string
    {
        return $this->records->assertDiagnosis($extra + [
            'document_id' => $documentId, 'coding_system' => 'ICD-10', 'code' => $code, 'display' => $display, 'assertion_type' => $type,
        ], (string) $this->clinician->id)['assertion_id'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function replay(string $assertionId, array $overrides = []): array
    {
        return app(DiagnosisReplayContract::class)->replayDiagnosis($overrides + [
            'assertion_id' => $assertionId,
            'actor_id' => (string) $this->reporter->id,
            'purpose' => 'regulatory-reporting',
        ]);
    }
}
