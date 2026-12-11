<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Contract;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\ClinicalDocumentation\Contracts\HospitalRegistrationPort;
use Modules\ClinicalDocumentation\Contracts\SignedSummaryContract;
use Modules\ClinicalDocumentation\Models\AdministrationProjection;
use Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence;
use Modules\ClinicalDocumentation\Models\SignedSummaryVersion;
use Modules\ClinicalDocumentation\Services\ClinicalRecordDestruction;
use Modules\ClinicalDocumentation\Tests\Support\CredentialsClinicalActors;
use Tests\TestCase;

/** Provider evidence for `clinicaldocumentation.signed-summary`: signed through the outpatient routes, read through the capability. */
class SignedSummaryContractTest extends TestCase
{
    use CredentialsClinicalActors;
    use RefreshDatabase;

    private const TEMPLATE = 'outpatient-resume-medis';

    private User $clinician;

    private User $reporter;

    private string $registrationId;

    private string $patientId;

    private string $visitId;

    private string $handoffId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clinician = User::factory()->create(['name' => 'Dr. Attending']);
        foreach (['author', 'sign', 'amend'] as $ability) {
            $this->grantClinicalAbility($this->clinician, "clinicaldocumentation.documents.{$ability}");
        }
        $this->reporter = User::factory()->create();
        $this->reporter->givePermissionTo('clinicaldocumentation.summary.export');
        $this->registrationId = (string) Str::uuid();
        $this->patientId = (string) Str::uuid();
        $this->visitId = (string) Str::uuid();
        $this->handoffId = $this->handoff('outpatient', $this->visitId);
    }

    public function test_the_module_declares_the_capability_with_its_contract_document(): void
    {
        $manifest = json_decode((string) file_get_contents(base_path('Modules/ClinicalDocumentation/module.json')), true, 512, JSON_THROW_ON_ERROR);
        $provider = collect($manifest['capabilities']['provides'])->firstWhere('id', 'clinicaldocumentation.signed-summary');

        $this->assertNotNull($provider);
        $this->assertSame('1.0.0', $provider['version']);
        $this->assertSame(['sync'], $provider['modes']);
        $this->assertSame(SignedSummaryContract::class, $provider['binding']);
        $this->assertTrue(app()->bound($provider['binding']));
        $this->assertSame('tests/Contract/SignedSummaryContractTest.php', $provider['providerContractTest']);
        $this->assertFileExists(base_path('Modules/ClinicalDocumentation/'.$provider['contracts']['sync']));
    }

    public function test_the_signed_version_is_exported_with_author_attestation_times_and_exact_section_evidence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-05T10:00:00+00:00'));
        $soap = $this->signedSoap(['assessment' => 'Acute pharyngitis']);
        $diagnosis = $this->diagnose($soap, 'J02.9', 'Acute pharyngitis');
        $summary = $this->draft($this->completeSections($soap, $diagnosis), '2026-03-05T09:30:00+00:00');
        $this->travelTo(CarbonImmutable::parse('2026-03-05T11:00:00+00:00'));
        $this->sign($summary)->assertSessionHasNoErrors();

        $answer = $this->export($summary, 1);

        $this->assertSame(['ready', null, null, null, 1], [$answer['status'], $answer['reason'], $answer['action'], $answer['action_owner'], $answer['current_version']]);
        $exported = $answer['summary'];
        $this->assertEquals([
            'document_id' => $summary, 'version' => 1, 'summary_type' => self::TEMPLATE, 'care_context' => 'outpatient',
            'registration_id' => $this->registrationId, 'episode_reference_id' => $this->visitId, 'patient_id' => $this->patientId,
            'template_version' => '1.0.0', 'clinical_time' => '2026-03-05T09:30:00+00:00', 'signed_at' => '2026-03-05T11:00:00+00:00',
            'author' => ['id' => (string) $this->clinician->id, 'name' => 'Dr. Attending'],
        ], array_intersect_key($exported, array_flip(['document_id', 'version', 'summary_type', 'care_context', 'registration_id', 'episode_reference_id', 'patient_id', 'template_version', 'clinical_time', 'signed_at', 'author'])));
        $this->assertSame('author-attests-summary-v1', $exported['attestation']['statement']);
        $this->assertSame([(string) $this->clinician->id, 'Dr. Attending', '2026-03-05T11:00:00+00:00'], [$exported['attestation']['attested_by'], $exported['attestation']['attested_by_name'], $exported['attestation']['signed_at']]);
        $this->assertSame([], $exported['addenda']);
        $this->assertSame([], $exported['missing_sections']);
        $sections = collect($exported['sections'])->keyBy('section');
        $this->assertSame(['anamnesis', 'physical_examination', 'supporting_examinations', 'diagnoses', 'procedures', 'medications', 'allergies', 'care_plan', 'follow_up'], $sections->keys()->all());
        $this->assertSame(['applicable', 'provided'], [$sections['anamnesis']['applicability'], $sections['anamnesis']['evidence']]);
        $this->assertSame(['clinical_document', $soap, ['assessment' => 'Acute pharyngitis']], [$sections['anamnesis']['references'][0]['kind'], $sections['anamnesis']['references'][0]['id'], $sections['anamnesis']['references'][0]['content']['payload']]);
        $this->assertSame(['diagnosis_assertion', $diagnosis, 'J02.9', 1], [$sections['diagnoses']['references'][0]['kind'], $sections['diagnoses']['references'][0]['id'], $sections['diagnoses']['references'][0]['content']['code'], $sections['diagnoses']['references'][0]['content']['revision']]);
        $this->assertSame(['inapplicable', null, []], [$sections['procedures']['applicability'], $sections['procedures']['evidence'], $sections['procedures']['references']]);
        $this->assertDatabaseHas('cd_clinical_audit_events', ['action' => 'signed_summary_exported', 'actor_id' => $this->reporter->id, 'document_id' => $summary, 'reason' => 'regulatory-reporting']);
    }

    public function test_applicable_missing_evidence_is_held_and_told_apart_from_inapplicable_sections(): void
    {
        $soap = $this->signedSoap();
        // Anamnesis declared with nothing behind it; care plan and others never stated: all applicable and missing.
        $summary = $this->draft([
            'anamnesis' => ['applicability' => 'applicable', 'references' => []],
            'physical_examination' => ['references' => [$this->ref('clinical_document', $soap)]],
            'procedures' => ['applicability' => 'inapplicable'],
        ]);
        $this->sign($summary)->assertSessionHasNoErrors();

        $answer = $this->export($summary, 1);

        $this->assertSame(['held', 'section_evidence_missing', 'supply_section_evidence_by_addendum', 'clinicaldocumentation'], [$answer['status'], $answer['reason'], $answer['action'], $answer['action_owner']]);
        $this->assertSame(['anamnesis', 'supporting_examinations', 'diagnoses', 'medications', 'allergies', 'care_plan', 'follow_up'], $answer['summary']['missing_sections']);
        $sections = collect($answer['summary']['sections'])->keyBy('section');
        $this->assertSame(['applicable', 'missing'], [$sections['anamnesis']['applicability'], $sections['anamnesis']['evidence']]);
        $this->assertSame(['inapplicable', null], [$sections['procedures']['applicability'], $sections['procedures']['evidence']]);
    }

    public function test_a_late_signature_and_a_linked_addendum_keep_their_own_times_and_earlier_versions_never_change(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-05T10:00:00+00:00'));
        $soap = $this->signedSoap();
        $diagnosis = $this->diagnose($soap, 'J02.9', 'Acute pharyngitis');
        $sections = $this->completeSections($soap, $diagnosis);
        unset($sections['follow_up']);
        // Signed twelve days after the visit it describes.
        $this->travelTo(CarbonImmutable::parse('2026-03-17T16:00:00+00:00'));
        $summary = $this->draft($sections, '2026-03-05T17:00:00+07:00');
        $this->sign($summary)->assertSessionHasNoErrors();
        $first = $this->export($summary, 1);
        $this->assertSame(['2026-03-05T10:00:00+00:00', '2026-03-17T16:00:00+00:00'], [$first['summary']['clinical_time'], $first['summary']['signed_at']]);
        $this->assertSame(['follow_up'], $first['summary']['missing_sections']);

        $this->travelTo(CarbonImmutable::parse('2026-03-20T08:00:00+00:00'));
        $note = $this->signedSoap(['plan' => 'Return in a week']);
        $this->amend($summary, ['sections' => ['follow_up' => ['references' => [$this->ref('clinical_document', $note)]]]])->assertSessionHasNoErrors();

        $second = $this->export($summary, 2);
        $this->assertSame(['ready', 2, 2, []], [$second['status'], $second['summary']['version'], $second['current_version'], $second['summary']['missing_sections']]);
        $this->assertSame(['2026-03-05T10:00:00+00:00', '2026-03-20T08:00:00+00:00'], [$second['summary']['clinical_time'], $second['summary']['signed_at']]);
        $addendum = $second['summary']['addenda'][0];
        $this->assertSame([2, 'Follow-up added', '2026-03-20T08:00:00+00:00', '2026-03-20T08:00:00+00:00'], [$addendum['version'], $addendum['reason'], $addendum['clinical_time'], $addendum['signed_at']]);

        $again = $this->export($summary, 1);
        $this->assertSame(2, $again['current_version']);
        $this->assertSame($first['summary'], $again['summary']);
        $this->assertSame('held', $again['status']);
    }

    public function test_the_export_is_refused_without_authority_purpose_or_an_exact_signed_version(): void
    {
        $soap = $this->signedSoap();
        $summary = $this->draft([]);

        $draft = $this->export($summary, 1);
        $this->assertSame(['refused', 'summary_not_found', null, null], [$draft['status'], $draft['reason'], $draft['summary'], $draft['current_version']]);
        $this->assertSame('summary_not_found', $this->export($soap, 1)['reason']);
        $this->sign($summary)->assertSessionHasNoErrors();

        $this->assertSame('version_not_found', $this->export($summary, 2)['reason']);
        $this->assertSame('invalid_query', $this->export($summary, 0)['reason']);
        $this->assertSame('invalid_query', $this->export('not-an-id', 1)['reason']);
        $this->assertSame('purpose_not_permitted', $this->export($summary, 1, ['purpose' => 'marketing'])['reason']);
        $unauthorized = $this->export($summary, 1, ['actor_id' => (string) $this->clinician->id]);
        $this->assertSame(['refused', 'not_authorized', null], [$unauthorized['status'], $unauthorized['reason'], $unauthorized['summary']]);
        $this->assertDatabaseHas('cd_clinical_audit_events', ['action' => 'signed_summary_export_refused', 'actor_id' => $this->clinician->id]);
    }

    public function test_the_episode_lists_its_summary_and_every_signed_version(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-05T10:00:00+00:00'));
        $summary = $this->draft([]);
        $this->assertSame([], $this->episode()['summaries']);
        $this->sign($summary)->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::parse('2026-03-06T10:00:00+00:00'));
        $this->amend($summary, ['sections' => ['follow_up' => ['note' => 'Spelling']]])->assertSessionHasNoErrors();

        $answer = $this->episode();

        $this->assertSame(['ready', null], [$answer['status'], $answer['reason']]);
        $this->assertSame([[
            'document_id' => $summary, 'summary_type' => self::TEMPLATE, 'current_version' => 2,
            'versions' => [['version' => 1, 'signed_at' => '2026-03-05T10:00:00+00:00'], ['version' => 2, 'signed_at' => '2026-03-06T10:00:00+00:00']],
        ]], $answer['summaries']);
        $this->assertSame('care_context_not_supported', $this->episode(['care_context' => 'emergency'])['reason']);
        $this->assertSame('purpose_not_permitted', $this->episode(['purpose' => 'marketing'])['reason']);
        $this->assertSame('not_authorized', $this->episode(['actor_id' => (string) $this->clinician->id])['reason']);
        $this->assertSame('invalid_query', $this->episode(['episode_reference_id' => 'x'])['reason']);
    }

    public function test_signing_refuses_sections_that_do_not_cite_this_episodes_exact_signed_evidence(): void
    {
        $soap = $this->signedSoap();
        $otherEpisode = $this->signedSoap(['assessment' => 'Other visit'], $this->handoff('outpatient', (string) Str::uuid()));
        $unsigned = $this->draftDocument('soap', ['assessment' => 'Draft'], $this->handoffId);

        foreach ([
            'another episode' => ['anamnesis' => ['references' => [$this->ref('clinical_document', $otherEpisode)]]],
            'an unsigned source' => ['anamnesis' => ['references' => [$this->ref('clinical_document', $unsigned)]]],
            'a kind the section does not take' => ['diagnoses' => ['references' => [$this->ref('clinical_document', $soap)]]],
            'an unknown section' => ['horoscope' => ['references' => []]],
            'a required section declared inapplicable' => ['diagnoses' => ['applicability' => 'inapplicable']],
            'an inapplicable section with evidence' => ['procedures' => ['applicability' => 'inapplicable', 'references' => [$this->ref('clinical_document', $soap)]]],
            'a malformed reference' => ['anamnesis' => ['references' => ['soap']]],
        ] as $case => $sections) {
            $summary = $this->draft($sections);
            $this->sign($summary)->assertSessionHasErrors('payload');
            $this->assertSame('draft', DB::table('cd_clinical_documents')->where('id', $summary)->value('status'), $case);
        }
    }

    public function test_an_episode_has_one_resume_which_is_corrected_by_addendum_and_never_from_another_care_setting(): void
    {
        $first = $this->draft([]);
        $this->sign($first)->assertSessionHasNoErrors();
        $second = $this->draft([]);
        $this->sign($second)->assertSessionHasErrors('payload');

        $emergency = $this->draftDocument(self::TEMPLATE, ['sections' => []], $this->handoff('emergency', (string) Str::uuid()));
        $this->sign($emergency)->assertSessionHasErrors('payload');

        $future = $this->draft([], now()->addDay()->toAtomString(), $this->handoff('outpatient', (string) Str::uuid()));
        $this->sign($future)->assertSessionHasErrors('payload');

        // A refused addendum leaves no half-written correction behind.
        $this->amend($first, ['sections' => ['horoscope' => []]])->assertSessionHasErrors('payload');
        $this->assertDatabaseCount('cd_clinical_addenda', 0);
    }

    public function test_a_summary_addendum_that_restates_no_section_is_refused_and_adds_no_version(): void
    {
        $summary = $this->draft([]);
        $this->sign($summary)->assertSessionHasNoErrors();

        foreach ([['correction' => 'Spelling'], ['sections' => []], ['sections' => 'follow_up']] as $payload) {
            $this->amend($summary, $payload)->assertSessionHasErrors('payload');
        }

        $this->assertDatabaseCount('cd_clinical_addenda', 0);
        $this->assertSame(1, $this->export($summary, 1)['current_version']);
    }

    public function test_the_signed_summary_page_says_it_is_corrected_by_section(): void
    {
        $soap = $this->signedSoap();
        $summary = $this->draft([]);
        $this->sign($summary)->assertSessionHasNoErrors();
        $this->clinician->givePermissionTo('clinicaldocumentation.records.read');

        // The page hides the free-form addendum panel on the strength of this.
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.show', $summary))
            ->assertInertia(fn ($page) => $page->where('isSummary', true));
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.show', $soap))
            ->assertInertia(fn ($page) => $page->where('isSummary', false));
    }

    public function test_a_version_keeps_its_attribution_and_every_evidence_kind_after_identity_reconciliation(): void
    {
        $records = app(ActiveClinicalRecordContract::class);
        $actor = (string) $this->clinician->id;
        $soap = $this->signedSoap();
        $theatre = $this->signedSoap(['procedure' => 'Wound suture'], $this->handoff('operating-room', (string) Str::uuid()));
        $allergy = $records->assertAllergy([
            'document_id' => $soap, 'substance' => 'Penicillin', 'reaction' => 'Rash', 'severity' => 'mild',
            'verification_status' => 'verified', 'active' => true,
        ], $actor)['assertion_id'];
        $result = DiagnosticResultEvidence::query()->create([
            'id' => (string) Str::uuid(), 'patient_id' => $this->patientId, 'registration_id' => $this->registrationId, 'source_owner' => 'laboratory',
            'result_reference_id' => (string) Str::uuid(), 'source_version' => 1, 'coding_system' => 'LOINC', 'code' => '2823-3', 'display' => 'Potassium',
            'summary' => '7.1', 'observed_at' => now(), 'released_by' => $actor, 'released_by_name' => 'Dr. Attending', 'recorded_at' => now(),
        ])->id;
        $summary = $this->draft([
            'procedures' => ['references' => [$this->ref('clinical_document', $theatre)]],
            'allergies' => ['references' => [$this->ref('allergy_assertion', $allergy)]],
            'supporting_examinations' => ['references' => [$this->ref('diagnostic_result_evidence', $result)], 'note' => 'Potassium raised.'],
        ]);
        $this->sign($summary)->assertSessionHasNoErrors();
        $before = $this->export($summary, 1)['summary'];

        event('hospitalcore.patient-identity-reconciled', [[
            'canonical_patient_id' => (string) Str::uuid(), 'superseded_patient_id' => $this->patientId,
            'reconciled_by' => (string) Str::uuid(), 'reason' => 'Same person', 'reconciled_at' => now()->toAtomString(),
        ]]);

        // The signed summary still cites the result, so retention destruction must not take it.
        $blockers = new \ReflectionMethod(ClinicalRecordDestruction::class, 'dependencyBlockers');
        $canonical = DiagnosticResultEvidence::query()->findOrFail($result)->patient_id;
        $this->assertContains('cited_by_retained_record', $blockers->invoke(app(ClinicalRecordDestruction::class), $canonical, [$result], true, []));

        $after = $this->export($summary, 1)['summary'];
        $this->assertSame($before, $after);
        $this->assertSame($this->patientId, $after['patient_id']);
        $sections = collect($after['sections'])->keyBy('section');
        $this->assertSame('Potassium raised.', $sections['supporting_examinations']['note']);
        $this->assertSame('2823-3', $sections['supporting_examinations']['references'][0]['content']['code']);
        $this->assertArrayNotHasKey('summary', $sections['supporting_examinations']['references'][0]['content']);
        $this->assertSame('Penicillin', $sections['allergies']['references'][0]['content']['substance']);
        $this->assertSame(['procedure' => 'Wound suture'], $sections['procedures']['references'][0]['content']['payload']);
    }

    public function test_a_cited_source_that_is_no_longer_held_holds_the_version(): void
    {
        $soap = $this->signedSoap();
        $summary = $this->draft(['anamnesis' => ['references' => [$this->ref('clinical_document', $soap)]]]);
        $this->sign($summary)->assertSessionHasNoErrors();

        // A restore or a defect lost the source: nothing in the application removes one.
        DB::table('cd_clinical_documents')->where('id', $soap)->delete();

        $answer = $this->export($summary, 1);
        $this->assertSame(['held', 'evidence_unavailable'], [$answer['status'], $answer['reason']]);
    }

    public function test_the_authoring_pages_offer_the_summary_and_only_this_episodes_evidence(): void
    {
        $soap = $this->signedSoap();
        $diagnosis = $this->diagnose($soap, 'J02.9', 'Acute pharyngitis');
        $this->signedSoap(['assessment' => 'Other visit'], $this->handoff('outpatient', (string) Str::uuid()));

        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.create', ['handoff_id' => $this->handoffId]))
            ->assertInertia(fn ($page) => $page->where('resumeMedisTemplate', self::TEMPLATE));
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.create', ['handoff_id' => $this->handoff('emergency', (string) Str::uuid())]))
            ->assertInertia(fn ($page) => $page->where('resumeMedisTemplate', null));

        $summary = $this->draft([]);
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.edit', $summary))->assertInertia(fn ($page) => $page
            ->has('summaryEditor.sections', 9)
            ->where('summaryEditor.sections.0.section', 'anamnesis')
            ->where('summaryEditor.sections.0.required', true)
            ->where('summaryEditor.sections.0.options.0.id', $soap)
            ->has('summaryEditor.sections.0.options', 1)
            ->where('summaryEditor.sections.3.options.0.id', $diagnosis));
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.edit', $soap))
            ->assertRedirect(route('clinicaldocumentation.show', $soap));
    }

    public function test_results_doses_and_theatre_notes_are_citable_only_where_the_registration_has_one_care_episode(): void
    {
        [$result, $dose] = $this->resultAndDose();
        $theatre = $this->signedSoap(['procedure' => 'Wound suture'], $this->handoff('operating-room', (string) Str::uuid()));
        $unattributable = [
            'supporting_examinations' => $this->ref('diagnostic_result_evidence', $result),
            'medications' => $this->ref('medication_administration', $dose),
            'procedures' => $this->ref('clinical_document', $theatre),
        ];
        $summary = $this->draft([]);
        $this->assertSame([$result, $dose, $theatre], $this->offered($summary, [$result, $dose, $theatre]));

        // The same registration goes on to an inpatient stay: nothing says which episode these facts came from.
        $this->handoff('inpatient', (string) Str::uuid());

        $this->assertSame([], $this->offered($summary, [$result, $dose, $theatre]));
        foreach ($unattributable as $section => $reference) {
            $draft = $this->draft([$section => ['references' => [$reference]]]);
            $this->sign($draft)->assertSessionHasErrors('payload');
            $this->assertSame('draft', DB::table('cd_clinical_documents')->where('id', $draft)->value('status'), $section);
        }
    }

    public function test_a_reference_that_stops_being_citable_is_listed_for_removal_without_its_content(): void
    {
        [$result, $dose] = $this->resultAndDose();
        $reference = $this->ref('diagnostic_result_evidence', $result);
        $summary = $this->draft(['supporting_examinations' => ['references' => [$reference]]]);
        $this->assertSame([[], false], $this->supporting($summary));

        // A second episode arrives after the draft cited the result.
        $this->handoff('inpatient', (string) Str::uuid());

        $this->assertSame([[$reference], true], $this->supporting($summary));
        $this->sign($summary)->assertSessionHasErrors('payload');
        $this->actingAs($this->clinician)->put(route('clinicaldocumentation.update', $summary), ['payload' => ['sections' => ['supporting_examinations' => ['references' => []]]]])
            ->assertSessionHasNoErrors();
        $this->sign($summary)->assertSessionHasNoErrors();
    }

    public function test_listing_the_citable_sources_is_an_audited_read(): void
    {
        $summary = $this->draft([]);

        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.edit', $summary))->assertOk();

        $this->assertDatabaseHas('cd_clinical_audit_events', [
            'action' => 'summary_sources_read', 'actor_id' => $this->clinician->id, 'document_id' => $summary, 'patient_id' => $this->patientId,
        ]);
    }

    public function test_a_journey_transferred_to_another_care_context_has_more_than_one_episode_before_its_next_handoff(): void
    {
        [$result] = $this->resultAndDose();
        $this->app->instance(HospitalRegistrationPort::class, new class implements HospitalRegistrationPort
        {
            public function describe(string $registrationId): ?array
            {
                return ['registration_id' => $registrationId, 'current_owner' => 'inpatient'];
            }

            public function assertActive(string $registrationId): ?array
            {
                return $this->describe($registrationId);
            }
        });

        $summary = $this->draft(['supporting_examinations' => ['references' => [$this->ref('diagnostic_result_evidence', $result)]]]);
        $this->sign($summary)->assertSessionHasErrors('payload');
    }

    public function test_a_first_signature_that_loses_the_race_for_the_episode_is_refused_not_failed(): void
    {
        $summary = $this->draft([]);
        // Another summary of the same episode is sealed between this signature's check and its insert.
        SignedSummaryVersion::creating(function (SignedSummaryVersion $version): void {
            DB::table('cd_signed_summary_versions')->insert([
                'id' => (string) Str::uuid(), 'document_id' => (string) Str::uuid(), 'version' => 1,
                'signed_by_name' => 'Other', 'signed_by' => (string) Str::uuid(), 'signed_at' => now(),
            ] + $version->only(['registration_id', 'care_context', 'episode_reference_id', 'patient_id']));
        });

        $this->sign($summary)->assertSessionHasErrors('payload');
        $this->assertSame('draft', DB::table('cd_clinical_documents')->where('id', $summary)->value('status'));
    }

    public function test_a_malformed_handoff_reference_offers_no_summary_instead_of_failing(): void
    {
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.create', ['handoff_id' => 'not-an-id']))
            ->assertOk()->assertInertia(fn ($page) => $page->where('resumeMedisTemplate', null));
    }

    /** @return array{0: list<array<string, string>>, 1: bool} the stale references of supporting examinations, and whether facts are withheld */
    private function supporting(string $summary): array
    {
        $section = [];
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.edit', $summary))->assertInertia(function ($page) use (&$section): void {
            $section = collect($page->toArray()['props']['summaryEditor']['sections'])->firstWhere('section', 'supporting_examinations');
        });

        return [$section['stale'], $section['withheld']];
    }

    /** @return array{0: string, 1: string} a diagnostic result and a medication dose recorded under the registration */
    private function resultAndDose(): array
    {
        $result = DiagnosticResultEvidence::query()->create([
            'patient_id' => $this->patientId, 'registration_id' => $this->registrationId, 'source_owner' => 'laboratory',
            'result_reference_id' => (string) Str::uuid(), 'source_version' => 1, 'coding_system' => 'LOINC', 'code' => '2823-3', 'display' => 'Potassium',
            'observed_at' => now(), 'released_by' => (string) $this->clinician->id, 'released_by_name' => 'Dr. Attending', 'recorded_at' => now(),
        ])->id;
        $dose = (string) Str::uuid();
        AdministrationProjection::query()->create([
            'id' => $dose, 'patient_id' => $this->patientId, 'registration_id' => $this->registrationId,
            'source_reference' => 'eprescription.medication-administration:'.$dose, 'type' => 'recorded',
            'fact' => ['medicine' => ['product_name' => 'Paracetamol']], 'occurred_at' => now(),
        ]);

        return [$result, $dose];
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> those of these sources the section editor offers
     */
    private function offered(string $summary, array $ids): array
    {
        $offered = [];
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.edit', $summary))->assertInertia(function ($page) use (&$offered): void {
            $offered = collect($page->toArray()['props']['summaryEditor']['sections'])->flatMap(fn (array $section): array => array_column($section['options'], 'id'))->all();
        });

        return array_values(array_intersect($ids, $offered));
    }

    private function handoff(string $context, string $reference): string
    {
        $actor = (string) $this->clinician->id;

        return app(ActiveClinicalRecordContract::class)->acceptHandoff([
            'registration_id' => $this->registrationId, 'patient_id' => $this->patientId, 'source_owner' => $context,
            'source_reference_id' => $reference, 'recipient_id' => $actor, 'accepted_by' => $actor,
        ])['handoff_id'];
    }

    /** @param array<string, mixed> $payload */
    private function draftDocument(string $template, array $payload, string $handoffId, ?string $encounteredAt = null): string
    {
        $response = $this->actingAs($this->clinician)->post(route('clinicaldocumentation.store'), [
            'handoff_id' => $handoffId, 'template' => $template, 'template_version' => '1.0.0',
            'encountered_at' => $encounteredAt ?? now()->toAtomString(), 'payload' => $payload,
        ])->assertSessionHasNoErrors();

        return basename(dirname((string) $response->headers->get('Location')));
    }

    /** @param array<string, mixed> $sections */
    private function draft(array $sections, ?string $encounteredAt = null, ?string $handoffId = null): string
    {
        return $this->draftDocument(self::TEMPLATE, ['sections' => $sections], $handoffId ?? $this->handoffId, $encounteredAt);
    }

    private function sign(string $documentId): TestResponse
    {
        $this->app['session']->forget('errors');

        return $this->actingAs($this->clinician)->post(route('clinicaldocumentation.submit', $documentId));
    }

    /** @param array<string, mixed> $payload */
    private function amend(string $documentId, array $payload): TestResponse
    {
        $this->app['session']->forget('errors');

        return $this->actingAs($this->clinician)->post(route('clinicaldocumentation.amend', $documentId), [
            'reason' => 'Follow-up added', 'payload' => $payload, 'encountered_at' => now()->toAtomString(),
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function signedSoap(array $payload = ['assessment' => 'Seen'], ?string $handoffId = null): string
    {
        $id = $this->draftDocument('soap', $payload, $handoffId ?? $this->handoffId);
        $this->sign($id)->assertSessionHasNoErrors();

        return $id;
    }

    private function diagnose(string $documentId, string $code, string $display): string
    {
        $this->actingAs($this->clinician)->post(route('clinicaldocumentation.diagnoses.assert', $documentId), [
            'coding_system' => 'ICD-10', 'code' => $code, 'display' => $display, 'assertion_type' => 'initial',
        ])->assertSessionHasNoErrors();

        return (string) DB::table('cd_diagnosis_assertions')->where('document_id', $documentId)->value('id');
    }

    /** @return array{kind: string, id: string} */
    private function ref(string $kind, string $id): array
    {
        return ['kind' => $kind, 'id' => $id];
    }

    /** @return array<string, mixed> */
    private function completeSections(string $soap, string $diagnosis): array
    {
        $note = ['references' => [$this->ref('clinical_document', $soap)]];
        $none = ['applicability' => 'inapplicable'];

        return [
            'anamnesis' => $note, 'physical_examination' => $note, 'supporting_examinations' => $none,
            'diagnoses' => ['references' => [$this->ref('diagnosis_assertion', $diagnosis)]],
            'procedures' => $none, 'medications' => $none, 'allergies' => $none, 'care_plan' => $note, 'follow_up' => $note,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function export(string $documentId, int $version, array $overrides = []): array
    {
        return app(SignedSummaryContract::class)->exportSummary($overrides + [
            'document_id' => $documentId, 'version' => $version,
            'actor_id' => (string) $this->reporter->id, 'purpose' => 'regulatory-reporting',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function episode(array $overrides = []): array
    {
        return app(SignedSummaryContract::class)->episodeSummaries($overrides + [
            'registration_id' => $this->registrationId, 'care_context' => 'outpatient', 'episode_reference_id' => $this->visitId,
            'actor_id' => (string) $this->reporter->id, 'purpose' => 'regulatory-reporting',
        ]);
    }
}
