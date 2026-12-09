<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\ClinicalDocumentation\Contracts\ClaimCodingEvidenceContract;
use Tests\TestCase;

/** Provider evidence for `clinicaldocumentation.claim-coding-evidence`: signed through the coding route, read through the capability. */
class ClaimCodingEvidenceContractTest extends TestCase
{
    use RefreshDatabase;

    private User $clinician;

    private User $coder;

    private User $claimsOperator;

    private string $registrationId;

    private string $patientId;

    private string $visitId;

    private ActiveClinicalRecordContract $records;

    protected function setUp(): void
    {
        parent::setUp();

        $this->records = app(ActiveClinicalRecordContract::class);
        $this->clinician = User::factory()->create();
        $this->coder = User::factory()->create(['name' => 'Coder One']);
        $this->coder->givePermissionTo('clinicaldocumentation.coding.record');
        $this->claimsOperator = User::factory()->create();
        $this->claimsOperator->givePermissionTo('clinicaldocumentation.coding.read');
        $this->registrationId = (string) Str::uuid();
        $this->patientId = (string) Str::uuid();
        $this->visitId = (string) Str::uuid();
    }

    public function test_the_module_declares_the_capability_with_its_contract_document(): void
    {
        $manifest = json_decode((string) file_get_contents(base_path('Modules/ClinicalDocumentation/module.json')), true, 512, JSON_THROW_ON_ERROR);
        $provider = collect($manifest['capabilities']['provides'])->firstWhere('id', 'clinicaldocumentation.claim-coding-evidence');

        $this->assertNotNull($provider);
        $this->assertSame('1.0.0', $provider['version']);
        $this->assertSame(['sync'], $provider['modes']);
        $this->assertSame(ClaimCodingEvidenceContract::class, $provider['binding']);
        $this->assertTrue(app()->bound($provider['binding']));
        $this->assertFileExists(base_path('Modules/ClinicalDocumentation/'.$provider['contracts']['sync']));
    }

    public function test_the_signed_coding_of_the_specified_episode_is_read_with_its_exact_evidence(): void
    {
        $document = $this->signedDocument(['assessment' => 'Pneumonia']);
        $assertion = $this->diagnose($document, 'J18.9', 'Pneumonia', 'initial');

        $this->sign($this->coding($document, [$this->principal('J18.9', 'Pneumonia', $assertion)]))->assertSessionHasNoErrors();
        $answer = $this->readCoding();

        $this->assertSame('ready', $answer['status']);
        $this->assertNull($answer['reason']);
        $this->assertSame(1, $answer['current_revision']);
        $abstract = $answer['abstract'];
        $this->assertSame(1, $abstract['revision']);
        $this->assertTrue($abstract['is_current']);
        $this->assertSame('signed', $abstract['review_state']);
        $this->assertNotNull($abstract['effective_at']);
        $this->assertSame($this->patientId, $abstract['patient_id']);
        $this->assertSame('Coder One', $abstract['coder']['name']);
        $this->assertSame('clinicaldocumentation.coding.record', $abstract['coder']['ability']);
        $this->assertSame($document, $abstract['clinical_summary']['document_id']);
        $this->assertSame(1, $abstract['clinical_summary']['revision']);
        $this->assertSame(['assessment' => 'Pneumonia'], $abstract['clinical_summary']['payload']);
        $this->assertSame(
            [['sequence' => 1, 'role' => 'principal', 'coding_system' => 'ICD-10', 'edition' => '2010', 'code' => 'J18.9', 'display' => 'Pneumonia', 'evidence' => [['type' => 'diagnosis_assertion', 'id' => $assertion]]]],
            $abstract['diagnoses'],
        );
        $this->assertSame([], $abstract['procedures']);
        $evidence = collect($abstract['evidence'])->keyBy('type');
        $this->assertSame($assertion, $evidence['diagnosis_assertion']['id']);
        $this->assertSame(1, $evidence['diagnosis_assertion']['revision']);
        $this->assertSame($document, $evidence['clinical_document']['id']);
        $this->assertDatabaseHas('cd_clinical_audit_events', ['action' => 'claim_coding_evidence_read', 'actor_id' => $this->claimsOperator->id]);
    }

    public function test_a_wrong_scope_an_unauthorized_actor_and_another_purpose_receive_no_coding(): void
    {
        $document = $this->signedDocument();
        $this->sign($this->coding($document, [$this->principal('J18.9', 'Pneumonia', $document, 'clinical_document')]));

        foreach ([
            'episode_not_found' => [['registration_id' => (string) Str::uuid()], ['episode_reference_id' => (string) Str::uuid()], ['care_context' => 'emergency']],
            'not_authorized' => [['actor_id' => (string) $this->coder->id], ['actor_id' => (string) Str::uuid()], ['actor_id' => 'nobody']],
            'purpose_not_permitted' => [['purpose' => 'curiosity']],
            'invalid_query' => [['registration_id' => 'x'], ['care_context' => 'pharmacy'], ['episode_reference_id' => null], ['revision' => 'latest']],
        ] as $reason => $variants) {
            foreach ($variants as $variant) {
                $answer = $this->readCoding($variant);
                $this->assertSame(['refused', $reason, null], [$answer['status'], $answer['reason'], $answer['abstract']], json_encode($variant));
                $this->assertNotNull($answer['action']);
            }
        }
    }

    public function test_an_episode_nobody_coded_is_held_for_the_coding_owner(): void
    {
        $this->signedDocument();

        $answer = $this->readCoding();

        $this->assertSame(['held', 'coding_missing', 'sign_episode_coding', 'clinicaldocumentation'], [$answer['status'], $answer['reason'], $answer['action'], $answer['action_owner']]);
        $this->assertNull($answer['abstract']);
    }

    public function test_coding_without_its_required_signed_evidence_is_never_signed(): void
    {
        $document = $this->signedDocument();
        $draft = $this->draft();
        $otherEpisode = $this->signedDocument(registrationId: (string) Str::uuid());
        $good = $this->coding($document, [$this->principal('J18.9', 'Pneumonia', $document, 'clinical_document')]);

        foreach ([
            'summary_document_id' => ['summary_document_id' => $draft],
            'diagnoses' => ['diagnoses' => []],
            'diagnoses.0.evidence' => ['diagnoses' => [['evidence' => []] + $good['diagnoses'][0]]],
            'diagnoses.0.evidence.0' => ['diagnoses' => [$this->principal('J18.9', 'Pneumonia', $otherEpisode, 'clinical_document')]],
            'diagnoses.0.role' => ['diagnoses' => [['role' => 'comorbidity'] + $good['diagnoses'][0]]],
            'diagnoses.0.code' => ['diagnoses' => [['code' => 'pneumonia'] + $good['diagnoses'][0]]],
            'diagnoses.0.edition' => ['diagnoses' => [['edition' => ''] + $good['diagnoses'][0]]],
            'procedures' => ['procedures' => null],
        ] as $field => $change) {
            $this->sign($change + $good)->assertSessionHasErrors($field);
        }
        $this->sign(['summary_document_id' => $otherEpisode] + $good)->assertSessionHasErrors('summary_document_id');
        // Secondary diagnoses alone leave the coding system without its principal.
        $this->sign(['diagnoses' => [['role' => 'secondary'] + $good['diagnoses'][0]]] + $good)->assertSessionHasErrors('diagnoses');

        $this->assertSame('coding_missing', $this->readCoding()['reason']);
    }

    public function test_a_signed_correction_replaces_the_current_coding_and_keeps_the_history(): void
    {
        $document = $this->signedDocument();
        $first = $this->diagnose($document, 'J06.9', 'Upper respiratory infection', 'initial');
        $this->sign($this->coding($document, [$this->principal('J06.9', 'Upper respiratory infection', $first)]));
        $second = $this->diagnose($document, 'J18.9', 'Pneumonia', 'supersession', $first);

        $held = $this->readCoding();
        $this->assertSame(['held', 'evidence_changed', 'review_and_sign_coding'], [$held['status'], $held['reason'], $held['action']]);
        $this->assertSame('review_required', $held['abstract']['review_state']);
        $this->assertContains(['type' => 'diagnosis_assertion', 'id' => $first, 'change' => 'superseded'], $held['changes']);

        $correction = $this->coding($document, [$this->principal('J18.9', 'Pneumonia', $second)], ['expected_revision' => 1]);
        $this->sign($correction)->assertSessionHasErrors('correction_reason');
        $this->sign(['correction_reason' => 'Diagnosis revised'] + $correction)->assertSessionHasNoErrors();

        $current = $this->readCoding(['revision' => 2]);
        $this->assertSame('ready', $current['status']);
        $this->assertSame('J18.9', $current['abstract']['diagnoses'][0]['code']);
        $this->assertSame('Diagnosis revised', $current['abstract']['correction_reason']);

        $stale = $this->readCoding(['revision' => 1]);
        $this->assertSame(['held', 'revision_stale', 'read_current_revision', 2], [$stale['status'], $stale['reason'], $stale['action'], $stale['current_revision']]);
        $this->assertSame('superseded', $stale['abstract']['review_state']);
        $this->assertFalse($stale['abstract']['is_current']);
        $this->assertSame('J06.9', $stale['abstract']['diagnoses'][0]['code']);
        $this->assertSame($current['abstract']['coding_reference'], $stale['abstract']['coding_reference']);

        $this->assertSame('revision_unknown', $this->readCoding(['revision' => 3])['reason']);
        // A second correction made against the revision already replaced does not overwrite it.
        $this->sign(['correction_reason' => 'Late'] + $correction)->assertSessionHasErrors('expected_revision');
    }

    public function test_the_asserting_authority_name_and_lineage_are_preserved_and_the_old_revision_keeps_its_own(): void
    {
        $document = $this->signedDocument();
        $snapshot = ['credential' => 'MD-1', 'role' => 'physician'];
        $first = $this->records->assertDiagnosis([
            'document_id' => $document, 'coding_system' => 'ICD-10', 'code' => 'J06.9', 'display' => 'Upper respiratory infection',
            'assertion_type' => 'initial', 'clinical_authority_snapshot' => $snapshot,
        ], (string) $this->clinician->id)['assertion_id'];
        $this->sign($this->coding($document, [$this->principal('J06.9', 'Upper respiratory infection', $first)]))->assertSessionHasNoErrors();

        $evidence = collect($this->readCoding()['abstract']['evidence'])->firstWhere('type', 'diagnosis_assertion');
        $this->assertSame($snapshot, $evidence['clinical_authority_snapshot']);
        $this->assertSame($this->clinician->name, $evidence['asserted_by_name']);
        $this->assertSame($first, $evidence['lineage_id']);

        $newSnapshot = ['credential' => 'MD-2', 'role' => 'consultant'];
        $second = $this->records->assertDiagnosis([
            'document_id' => $document, 'coding_system' => 'ICD-10', 'code' => 'J18.9', 'display' => 'Pneumonia',
            'assertion_type' => 'supersession', 'supersedes_assertion_id' => $first, 'clinical_authority_snapshot' => $newSnapshot,
        ], (string) $this->clinician->id)['assertion_id'];
        $this->sign(['expected_revision' => 1, 'correction_reason' => 'Revised'] + $this->coding($document, [$this->principal('J18.9', 'Pneumonia', $second)]))->assertSessionHasNoErrors();

        $current = collect($this->readCoding()['abstract']['evidence'])->firstWhere('type', 'diagnosis_assertion');
        $this->assertSame($newSnapshot, $current['clinical_authority_snapshot']);
        $this->assertSame($first, $current['lineage_id']);

        $stale = $this->readCoding(['revision' => 1]);
        $this->assertSame('revision_stale', $stale['reason']);
        $old = collect($stale['abstract']['evidence'])->firstWhere('type', 'diagnosis_assertion');
        $this->assertSame($first, $old['id']);
        $this->assertSame($snapshot, $old['clinical_authority_snapshot']);
        $this->assertSame($this->clinician->name, $old['asserted_by_name']);
    }

    public function test_a_signed_addendum_holds_the_coding_until_it_is_signed_again_and_the_old_revision_keeps_its_own_text(): void
    {
        $document = $this->signedDocument(['assessment' => 'Cough']);
        $coding = $this->coding($document, [$this->principal('J18.9', 'Pneumonia', $document, 'clinical_document')]);
        $this->sign($coding);

        $addendum = $this->records->createAddendum(['document_id' => $document, 'reason' => 'Film read', 'payload' => ['assessment' => 'Consolidation']], (string) $this->clinician->id);
        $this->assertSame('ready', $this->readCoding()['status'], 'An unsigned addendum is not evidence.');
        $this->records->signAddendum($addendum['addendum_id'], (string) $this->clinician->id);

        $held = $this->readCoding();
        $this->assertSame('evidence_changed', $held['reason']);
        $this->assertSame([['type' => 'clinical_addendum', 'id' => $addendum['addendum_id'], 'change' => 'added']], $held['changes']);
        $this->assertSame([], $held['abstract']['clinical_summary']['addenda']);

        $this->sign(['expected_revision' => 1, 'correction_reason' => 'Addendum reviewed'] + $coding)->assertSessionHasNoErrors();
        $ready = $this->readCoding();
        $this->assertSame('ready', $ready['status']);
        $this->assertSame(2, $ready['abstract']['clinical_summary']['revision']);
        $this->assertSame('Film read', $ready['abstract']['clinical_summary']['addenda'][0]['reason']);
        $this->assertSame(1, $this->readCoding(['revision' => 1])['abstract']['clinical_summary']['revision']);
    }

    public function test_an_inpatient_stay_is_one_episode_across_its_ward_handoffs_and_may_cite_the_emergency_record(): void
    {
        $emergency = $this->signedDocument(context: 'emergency', reference: (string) Str::uuid());
        $ward = $this->signedDocument(context: 'inpatient', reference: (string) Str::uuid());
        $this->signedDocument(context: 'inpatient', reference: (string) Str::uuid());
        $coding = $this->coding($ward, [$this->principal('J18.9', 'Pneumonia', $emergency, 'clinical_document')], [
            'care_context' => 'inpatient', 'episode_reference_id' => null,
            'procedures' => [['role' => 'principal', 'coding_system' => 'ICD-9-CM', 'edition' => '2010', 'code' => '87.44', 'display' => 'Chest x-ray', 'evidence' => [['type' => 'clinical_document', 'id' => $ward]]]],
        ]);

        $this->sign($coding)->assertSessionHasNoErrors();

        $answer = $this->readCoding(['care_context' => 'inpatient', 'episode_reference_id' => null]);
        $this->assertSame('ready', $answer['status']);
        $this->assertSame('87.44', $answer['abstract']['procedures'][0]['code']);
        $this->assertSame('coding_missing', $this->readCoding(['care_context' => 'emergency', 'episode_reference_id' => $this->referenceOf($emergency)])['reason']);
    }

    public function test_a_cited_result_that_is_no_longer_held_holds_the_coding_as_evidence_unavailable(): void
    {
        $document = $this->signedDocument();
        $result = $this->releasedResult();
        $this->sign($this->coding($document, [$this->principal('E87.5', 'Hyperkalaemia', $result->id, 'diagnostic_result_evidence')]))->assertSessionHasNoErrors();
        $this->assertSame('ready', $this->readCoding()['status']);

        \Modules\ClinicalDocumentation\Support\RetentionDestruction::run(fn () => $result->update(['summary' => null, 'destroyed_at' => now()]));

        $held = $this->readCoding();
        $this->assertSame(['held', 'evidence_unavailable', 'review_and_sign_coding', 'clinicaldocumentation'], [$held['status'], $held['reason'], $held['action'], $held['action_owner']]);
        $this->assertSame('review_required', $held['abstract']['review_state']);
        $this->assertSame([['type' => 'diagnostic_result_evidence', 'id' => $result->id, 'change' => 'unavailable']], $held['changes']);
    }

    public function test_a_cited_result_that_was_superseded_holds_the_coding_as_evidence_changed(): void
    {
        $document = $this->signedDocument();
        $result = $this->releasedResult();
        $this->sign($this->coding($document, [$this->principal('E87.5', 'Hyperkalaemia', $result->id, 'diagnostic_result_evidence')]))->assertSessionHasNoErrors();

        $this->releasedResult(['supersedes_result_reference_id' => $result->result_reference_id, 'source_version' => 2]);

        $held = $this->readCoding();
        $this->assertSame(['held', 'evidence_changed', 'review_and_sign_coding', 'clinicaldocumentation'], [$held['status'], $held['reason'], $held['action'], $held['action_owner']]);
        $this->assertSame([['type' => 'diagnostic_result_evidence', 'id' => $result->id, 'change' => 'superseded']], $held['changes']);
    }

    /** @param array<string, mixed> $override */
    private function releasedResult(array $override = []): \Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence
    {
        return \Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence::query()->create($override + [
            'patient_id' => $this->patientId, 'registration_id' => $this->registrationId, 'source_owner' => 'laboratory', 'result_reference_id' => (string) Str::uuid(),
            'source_version' => 1, 'coding_system' => 'x', 'code' => 'K', 'display' => 'Potassium', 'summary' => '7.1', 'observed_at' => now(),
            'released_by' => (string) Str::uuid(), 'released_by_name' => 'Releaser',
        ]);
    }

    private function referenceOf(string $documentId): string
    {
        return (string) \Illuminate\Support\Facades\DB::table('cd_clinical_documents')
            ->join('cd_clinical_handoffs', 'cd_clinical_handoffs.id', '=', 'cd_clinical_documents.handoff_id')
            ->where('cd_clinical_documents.id', $documentId)
            ->value('source_reference_id');
    }

    /** @param array<string, mixed> $payload */
    private function draft(array $payload = ['assessment' => 'Seen'], string $context = 'outpatient', ?string $reference = null, ?string $registrationId = null): string
    {
        $actor = (string) $this->clinician->id;
        $handoff = $this->records->acceptHandoff([
            'registration_id' => $registrationId ?? $this->registrationId,
            'patient_id' => $this->patientId,
            'source_owner' => $context,
            'source_reference_id' => $reference ?? $this->visitId,
            'recipient_id' => $actor,
            'accepted_by' => $actor,
        ]);

        return $this->records->createDraft(['handoff_id' => $handoff['handoff_id'], 'template' => 'soap', 'template_version' => '1.0', 'payload' => $payload], $actor)['document_id'];
    }

    /** @param array<string, mixed> $payload */
    private function signedDocument(array $payload = ['assessment' => 'Seen'], string $context = 'outpatient', ?string $reference = null, ?string $registrationId = null): string
    {
        $document = $this->draft($payload, $context, $reference, $registrationId);
        $this->records->signDocument($document, (string) $this->clinician->id);

        return $document;
    }

    private function diagnose(string $documentId, string $code, string $display, string $type, ?string $supersedes = null): string
    {
        return $this->records->assertDiagnosis([
            'document_id' => $documentId, 'coding_system' => 'ICD-10', 'code' => $code, 'display' => $display,
            'assertion_type' => $type, 'supersedes_assertion_id' => $supersedes,
        ], (string) $this->clinician->id)['assertion_id'];
    }

    /** @return array<string, mixed> */
    private function principal(string $code, string $display, string $evidenceId, string $type = 'diagnosis_assertion'): array
    {
        return ['role' => 'principal', 'coding_system' => 'ICD-10', 'edition' => '2010', 'code' => $code, 'display' => $display, 'evidence' => [['type' => $type, 'id' => $evidenceId]]];
    }

    /**
     * @param  list<array<string, mixed>>  $diagnoses
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function coding(string $summaryDocumentId, array $diagnoses, array $overrides = []): array
    {
        return $overrides + [
            'registration_id' => $this->registrationId,
            'care_context' => 'outpatient',
            'episode_reference_id' => $this->visitId,
            'summary_document_id' => $summaryDocumentId,
            'diagnoses' => $diagnoses,
            'procedures' => [],
            'expected_revision' => 0,
        ];
    }

    /** @param array<string, mixed> $coding */
    private function sign(array $coding): \Illuminate\Testing\TestResponse
    {
        $this->flushSession();

        return $this->actingAs($this->coder)->from('/')->post(route('clinicaldocumentation.coding.store'), $coding);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function readCoding(array $overrides = []): array
    {
        return app(ClaimCodingEvidenceContract::class)->readCodingEvidence($overrides + [
            'registration_id' => $this->registrationId,
            'care_context' => 'outpatient',
            'episode_reference_id' => $this->visitId,
            'actor_id' => (string) $this->claimsOperator->id,
            'purpose' => 'hospital-claim',
        ]);
    }
}
