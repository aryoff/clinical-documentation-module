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
use Modules\ClinicalDocumentation\Contracts\PrimaryCareFactsContract;
use Modules\ClinicalDocumentation\Models\PrimaryCareVersion;
use Modules\ClinicalDocumentation\Tests\Support\CredentialsClinicalActors;
use Tests\TestCase;

/** Provider evidence for `clinicaldocumentation.primary-care-facts`: signed through the outpatient routes, read through the capability. */
class PrimaryCareFactsContractTest extends TestCase
{
    use CredentialsClinicalActors;
    use RefreshDatabase;

    private const TEMPLATE = 'outpatient-primary-care-record';

    private User $clinician;

    private User $integration;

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
        $this->integration = User::factory()->create();
        $this->integration->givePermissionTo('clinicaldocumentation.primary-care.export');
        $this->registrationId = (string) Str::uuid();
        $this->patientId = (string) Str::uuid();
        $this->visitId = (string) Str::uuid();
        $this->handoffId = $this->handoff('outpatient', $this->visitId);
    }

    public function test_the_module_declares_the_capability_with_its_contract_document(): void
    {
        $manifest = json_decode((string) file_get_contents(base_path('Modules/ClinicalDocumentation/module.json')), true, 512, JSON_THROW_ON_ERROR);
        $provider = collect($manifest['capabilities']['provides'])->firstWhere('id', 'clinicaldocumentation.primary-care-facts');

        $this->assertNotNull($provider);
        $this->assertSame('1.0.0', $provider['version']);
        $this->assertSame(['sync'], $provider['modes']);
        $this->assertSame(PrimaryCareFactsContract::class, $provider['binding']);
        $this->assertTrue(app()->bound($provider['binding']));
        $this->assertSame('tests/Contract/PrimaryCareFactsContractTest.php', $provider['providerContractTest']);
        $this->assertFileExists(base_path('Modules/ClinicalDocumentation/'.$provider['contracts']['sync']));
    }

    public function test_a_signed_visit_is_read_with_attribution_times_units_and_diagnosis_references(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-05T10:00:00+00:00'));
        $record = $this->draft([
            'concern' => ['value' => 'Fever for three days'],
            'history' => ['value' => 'Fever, no cough'],
            'body_temperature' => ['value' => 38.4, 'unit' => 'Cel', 'observed_at' => '2026-03-05T16:45:00+07:00'],
            'systolic_blood_pressure' => ['value' => 120, 'unit' => 'mm[Hg]'],
            'consciousness' => ['value' => 'compos_mentis'],
            'waist_circumference' => ['applicability' => 'inapplicable'],
            'procedures' => ['value' => [['coding_system' => 'ICD-9-CM', 'code' => '89.7', 'display' => 'General examination']]],
        ], '2026-03-05T09:30:00+00:00');
        $this->sign($record)->assertSessionHasNoErrors();
        $diagnosis = $this->diagnose($record, 'J02.9', 'Acute pharyngitis');

        $answer = $this->current();

        $this->assertSame(['ready', null, null, null, 1], [$answer['status'], $answer['reason'], $answer['action'], $answer['action_owner'], $answer['current_version']]);
        $exported = $answer['record'];
        $this->assertEquals([
            'document_id' => $record, 'version' => 1, 'record_type' => self::TEMPLATE, 'care_context' => 'outpatient',
            'registration_id' => $this->registrationId, 'episode_reference_id' => $this->visitId, 'patient_id' => $this->patientId,
            'clinical_time' => '2026-03-05T09:30:00+00:00', 'signed_at' => '2026-03-05T10:00:00+00:00',
            'author' => ['id' => (string) $this->clinician->id, 'name' => 'Dr. Attending'],
        ], array_intersect_key($exported, array_flip(['document_id', 'version', 'record_type', 'care_context', 'registration_id', 'episode_reference_id', 'patient_id', 'clinical_time', 'signed_at', 'author'])));
        $this->assertSame([(string) $this->clinician->id, 'Dr. Attending', null], [$exported['versions'][0]['signed_by'], $exported['versions'][0]['signed_by_name'], $exported['versions'][0]['addendum_id']]);
        $facts = collect($exported['facts'])->keyBy('fact');
        $this->assertSame(['provided', 38.4, 'Cel', '2026-03-05T09:45:00+00:00', 1], array_values($this->only($facts['body_temperature'], ['evidence', 'value', 'unit', 'effective_at', 'stated_in_version'])));
        // A fact with no time of its own happened at the record's clinical time.
        $this->assertSame([120, 'mm[Hg]', '2026-03-05T09:30:00+00:00'], [$facts['systolic_blood_pressure']['value'], $facts['systolic_blood_pressure']['unit'], $facts['systolic_blood_pressure']['effective_at']]);
        $this->assertSame(['applicable', 'missing', null, 'kg', null, null], array_values($this->only($facts['body_weight'], ['applicability', 'evidence', 'value', 'unit', 'effective_at', 'stated_in_version'])));
        $this->assertSame(['inapplicable', null, null], array_values($this->only($facts['waist_circumference'], ['applicability', 'evidence', 'value'])));
        $this->assertContains('body_weight', $exported['missing_facts']);
        $this->assertContains('referral', $exported['missing_facts']);
        $this->assertNotContains('waist_circumference', $exported['missing_facts']);
        $line = $facts['procedures']['value'][0];
        $this->assertTrue(Str::isUuid($line['line_id']));
        $this->assertSame(['89.7', '2026-03-05T09:30:00+00:00', null], [$line['code'], $line['performed_at'], $line['result']]);
        $this->assertSame([['assertion_id' => $diagnosis, 'revision' => 1, 'superseded_by_assertion_id' => null]], array_map(
            fn (array $reference): array => $this->only($reference, ['assertion_id', 'revision', 'superseded_by_assertion_id']), $answer['diagnosis_references']));
        $this->assertDatabaseHas('cd_clinical_audit_events', ['action' => 'primary_care_facts_read', 'actor_id' => $this->integration->id, 'document_id' => $record, 'reason' => 'primary-care-reporting']);
    }

    public function test_a_signed_correction_is_the_next_revision_and_the_earlier_one_never_changes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-05T10:00:00+00:00'));
        $record = $this->draft([
            'concern' => ['value' => 'Fever'], 'history' => ['value' => 'Three days'],
            'body_weight' => ['value' => 65, 'unit' => 'kg'],
            'procedures' => ['value' => [['coding_system' => 'ICD-9-CM', 'code' => '89.7', 'display' => 'General examination']]],
        ]);
        $this->sign($record)->assertSessionHasNoErrors();
        $first = $this->export($record, 1);
        $line = collect($first['record']['facts'])->firstWhere('fact', 'procedures')['value'][0];

        $this->travelTo(CarbonImmutable::parse('2026-03-06T08:00:00+00:00'));
        $this->amend($record, ['facts' => [
            'body_weight' => ['value' => 56, 'unit' => 'kg'],
            'referral' => ['value' => [
                'category' => 'specialist', 'service' => ['display' => 'Internal medicine'], 'planned_from' => '2026-03-07',
                'planned_until' => '2026-03-14', 'reason' => 'Persistent fever', 'destination' => ['constraints' => 'Same district'],
            ]],
        ]])->assertSessionHasNoErrors();

        $second = $this->export($record, 2);
        $this->assertSame(['ready', 2, 2], [$second['status'], $second['record']['version'], $second['current_version']]);
        $facts = collect($second['record']['facts'])->keyBy('fact');
        // The correction restates the value, not when the patient was weighed.
        $this->assertSame([56, '2026-03-05T10:00:00+00:00', 2], [$facts['body_weight']['value'], $facts['body_weight']['effective_at'], $facts['body_weight']['stated_in_version']]);
        $this->assertSame(['provided', 'specialist', 'Internal medicine', 2], [$facts['referral']['evidence'], $facts['referral']['value']['category'], $facts['referral']['value']['service']['display'], $facts['referral']['stated_in_version']]);
        $this->assertSame([1, $line], [$facts['procedures']['stated_in_version'], $facts['procedures']['value'][0]]);
        $this->assertSame([2, 'Correction', '2026-03-06T08:00:00+00:00', (string) $this->clinician->id], array_values($this->only($second['record']['versions'][1], ['version', 'reason', 'signed_at', 'signed_by'])));

        $again = $this->export($record, 1);
        $this->assertSame($first['record'], $again['record']);
        $this->assertSame(2, $again['current_version']);
        $this->assertSame($second['record'], $this->current()['record']);

        // Withdrawing the decision is a further revision that states no referral applies.
        $this->amend($record, ['facts' => ['referral' => ['applicability' => 'inapplicable']]])->assertSessionHasNoErrors();
        $referral = collect($this->current()['record']['facts'])->firstWhere('fact', 'referral');
        $this->assertSame(['inapplicable', null, null, 3], [$referral['applicability'], $referral['evidence'], $referral['value'], $referral['stated_in_version']]);
    }

    public function test_a_correction_that_states_no_time_keeps_when_a_fact_was_observed_and_a_procedure_performed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-05T10:00:00+00:00'));
        $line = ['coding_system' => 'ICD-9-CM', 'code' => '89.7', 'display' => 'General examination'];
        $record = $this->draft([
            'body_temperature' => ['value' => 38.4, 'unit' => 'Cel', 'observed_at' => '2026-03-05T09:45:00+00:00'],
            'procedures' => ['value' => [$line + ['performed_at' => '2026-03-05T09:50:00+00:00']]],
        ], '2026-03-05T09:30:00+00:00');
        $this->sign($record)->assertSessionHasNoErrors();
        $lineId = collect($this->export($record, 1)['record']['facts'])->firstWhere('fact', 'procedures')['value'][0]['line_id'];

        $this->amend($record, ['facts' => [
            'body_temperature' => ['value' => 37.4, 'unit' => 'Cel'],
            'procedures' => ['value' => [['line_id' => $lineId, 'display' => 'Physical examination'] + $line]],
        ]])->assertSessionHasNoErrors();

        $facts = collect($this->export($record, 2)['record']['facts'])->keyBy('fact');
        $this->assertSame([37.4, '2026-03-05T09:45:00+00:00', 2], [$facts['body_temperature']['value'], $facts['body_temperature']['effective_at'], $facts['body_temperature']['stated_in_version']]);
        $this->assertSame(['Physical examination', '2026-03-05T09:50:00+00:00'], [$facts['procedures']['value'][0]['display'], $facts['procedures']['value'][0]['performed_at']]);
    }

    public function test_a_missing_entry_states_nothing_against_a_signed_fact(): void
    {
        $record = $this->draft([
            'concern' => ['value' => 'Fever'],
            'body_weight' => ['value' => 65, 'unit' => 'kg'],
            'procedures' => ['value' => [['coding_system' => 'ICD-9-CM', 'code' => '89.7', 'display' => 'General examination']]],
            'referral' => ['value' => ['category' => 'specialist', 'service' => ['display' => 'ENT'], 'planned_from' => '2026-03-07', 'reason' => 'Review']],
            // What the editor saves for an untouched fact.
            'heart_rate' => ['applicability' => 'applicable', 'value' => null, 'unit' => '/min', 'note' => null],
        ]);
        $this->sign($record)->assertSessionHasNoErrors();
        $before = collect($this->export($record, 1)['record']['facts'])->keyBy('fact');
        $this->assertNull($before['heart_rate']['stated_in_version']);
        $nothing = [
            'concern' => ['value' => ''],
            'procedures' => ['applicability' => 'applicable', 'value' => []],
            'referral' => ['applicability' => 'applicable', 'value' => null, 'note' => null],
        ];

        $this->amend($record, ['facts' => $nothing])->assertSessionHasErrors('payload');
        $this->assertDatabaseCount('cd_clinical_addenda', 0);
        $this->amend($record, ['facts' => $nothing + ['body_weight' => ['value' => 56, 'unit' => 'kg']]])->assertSessionHasNoErrors();

        $after = collect($this->current()['record']['facts'])->keyBy('fact');
        foreach (array_keys($nothing) as $fact) {
            $this->assertSame($before[$fact], $after[$fact], $fact);
        }
        $this->assertSame([56, 2], [$after['body_weight']['value'], $after['body_weight']['stated_in_version']]);
    }

    public function test_a_valueless_entry_never_revives_what_was_withdrawn(): void
    {
        $record = $this->draft([
            'concern' => ['value' => 'Fever'],
            'waist_circumference' => ['applicability' => 'inapplicable'],
            'procedures' => ['value' => [['coding_system' => 'ICD-9-CM', 'code' => '89.7', 'display' => 'General examination']]],
            'referral' => ['value' => ['category' => 'specialist', 'service' => ['display' => 'ENT'], 'planned_from' => '2026-03-07', 'reason' => 'Review']],
        ]);
        $this->sign($record)->assertSessionHasNoErrors();
        $this->amend($record, ['facts' => [
            'procedures' => ['applicability' => 'inapplicable'],
            'referral' => ['applicability' => 'inapplicable'],
        ]])->assertSessionHasNoErrors();
        $withdrawn = collect($this->current()['record']['facts'])->keyBy('fact');
        $nothing = [
            'waist_circumference' => ['applicability' => 'applicable', 'value' => null, 'unit' => 'cm', 'note' => 'Tape found'],
            'procedures' => ['applicability' => 'applicable', 'value' => [], 'note' => null],
            'referral' => ['applicability' => 'applicable', 'value' => null, 'note' => 'Reconsidering'],
        ];

        foreach ($nothing as $fact => $entry) {
            $this->amend($record, ['facts' => [$fact => $entry]])->assertSessionHasErrors('payload');
        }
        $this->assertDatabaseCount('cd_clinical_addenda', 1);
        $this->amend($record, ['facts' => $nothing + ['body_weight' => ['value' => 56, 'unit' => 'kg']]])->assertSessionHasNoErrors();

        $after = collect($this->current()['record']['facts'])->keyBy('fact');
        foreach (array_keys($nothing) as $fact) {
            $this->assertSame('inapplicable', $after[$fact]['applicability'], $fact);
            $this->assertSame($withdrawn[$fact], $after[$fact], $fact);
        }
    }

    public function test_a_note_only_addendum_entry_is_not_credited_to_a_missing_fact(): void
    {
        $record = $this->draft([
            'concern' => ['value' => 'Fever'],
            // A note the signed document itself gives a missing fact is part of version 1.
            'body_height' => ['value' => null, 'unit' => 'cm', 'note' => 'No stadiometer'],
        ]);
        $this->sign($record)->assertSessionHasNoErrors();
        $before = collect($this->export($record, 1)['record']['facts'])->keyBy('fact');
        $this->assertSame(['No stadiometer', 1], [$before['body_height']['note'], $before['body_height']['stated_in_version']]);
        $nothing = [
            'body_height' => ['applicability' => 'applicable', 'value' => null, 'note' => null],
            'body_weight' => ['note' => 'Scale broken'],
        ];

        $this->amend($record, ['facts' => $nothing])->assertSessionHasErrors('payload');
        $this->assertDatabaseCount('cd_clinical_addenda', 0);
        $this->amend($record, ['facts' => $nothing + ['history' => ['value' => 'Three days']]])->assertSessionHasNoErrors();

        $after = collect($this->current()['record']['facts'])->keyBy('fact');
        foreach (array_keys($nothing) as $fact) {
            $this->assertSame($before[$fact], $after[$fact], $fact);
        }
    }

    public function test_the_wrong_scope_and_a_denied_purpose_disclose_nothing(): void
    {
        $record = $this->draft([]);
        $this->assertSame(['held', 'record_missing', 'sign_primary_care_record', 'clinicaldocumentation'], array_values($this->only($this->current(), ['status', 'reason', 'action', 'action_owner'])));
        $this->assertSame('record_not_found', $this->export($record, 1)['reason']);
        $this->sign($record)->assertSessionHasNoErrors();
        $otherVisit = (string) Str::uuid();
        $this->handoff('outpatient', $otherVisit);

        $this->assertSame('record_missing', $this->current(['episode_reference_id' => $otherVisit])['reason']);
        $wrong = $this->export($record, 1, ['episode_reference_id' => $otherVisit]);
        $this->assertSame(['refused', 'record_not_in_scope', null, null], [$wrong['status'], $wrong['reason'], $wrong['record'], $wrong['current_version']]);
        $unknown = $this->current(['registration_id' => (string) Str::uuid()]);
        $this->assertSame(['refused', 'episode_not_found', null, []], [$unknown['status'], $unknown['reason'], $unknown['record'], $unknown['diagnosis_references']]);
        $this->assertSame('care_context_not_supported', $this->current(['care_context' => 'emergency'])['reason']);
        $this->assertSame('version_not_found', $this->export($record, 2)['reason']);
        $this->assertSame('invalid_query', $this->export($record, 0)['reason']);
        $this->assertSame('invalid_query', $this->current(['episode_reference_id' => 'x'])['reason']);
        foreach (['purpose_not_permitted' => ['purpose' => 'marketing'], 'not_authorized' => ['actor_id' => (string) $this->clinician->id]] as $reason => $override) {
            foreach ([$this->current($override), $this->export($record, 1, $override)] as $answer) {
                $this->assertSame(['refused', $reason, null], [$answer['status'], $answer['reason'], $answer['record']]);
            }
        }
        $this->assertDatabaseHas('cd_clinical_audit_events', ['action' => 'primary_care_facts_refused', 'actor_id' => $this->clinician->id]);
    }

    public function test_signing_refuses_malformed_facts_and_leaves_the_draft_unsigned(): void
    {
        $referral = ['category' => 'specialist', 'service' => ['display' => 'ENT'], 'planned_from' => '2026-03-07', 'reason' => 'Review'];
        foreach ([
            'an unknown fact' => ['horoscope' => ['value' => 'x']],
            'an unknown field' => ['concern' => ['valeu' => 'x']],
            'another unit' => ['body_temperature' => ['value' => 101, 'unit' => '[degF]']],
            'no unit' => ['body_weight' => ['value' => 65]],
            'a quantity written as text' => ['body_weight' => ['value' => '65', 'unit' => 'kg']],
            'an unknown option' => ['consciousness' => ['value' => 'sleepy']],
            'a required fact declared inapplicable' => ['concern' => ['applicability' => 'inapplicable']],
            'an inapplicable fact with a value' => ['prognosis' => ['applicability' => 'inapplicable', 'value' => 'bonam']],
            'an observation in the future' => ['body_weight' => ['value' => 65, 'unit' => 'kg', 'observed_at' => now()->addDay()->toAtomString()]],
            'a procedure without a code' => ['procedures' => ['value' => [['coding_system' => 'ICD-9-CM', 'display' => 'x']]]],
            'a measured result without a unit' => ['procedures' => ['value' => [['coding_system' => 'ICD-9-CM', 'code' => '89.7', 'display' => 'x', 'result' => ['value' => 5]]]]],
            'a referral without a reason' => ['referral' => ['value' => ['reason' => ''] + $referral]],
            'a referral window that ends first' => ['referral' => ['value' => ['planned_until' => '2026-03-01'] + $referral]],
        ] as $case => $facts) {
            $record = $this->draft($facts);
            $this->sign($record)->assertSessionHasErrors('payload');
            $this->assertSame('draft', DB::table('cd_clinical_documents')->where('id', $record)->value('status'), $case);
        }
        $this->assertDatabaseCount('cd_primary_care_versions', 0);
    }

    public function test_a_visit_has_one_record_corrected_only_by_restating_facts(): void
    {
        $first = $this->draft([]);
        $this->sign($first)->assertSessionHasNoErrors();
        $this->sign($this->draft([]))->assertSessionHasErrors('payload');
        $this->sign($this->draft([], handoffId: $this->handoff('emergency', (string) Str::uuid())))->assertSessionHasErrors('payload');

        foreach ([['correction' => 'Spelling'], ['facts' => []], ['facts' => ['horoscope' => []]]] as $payload) {
            $this->amend($first, $payload)->assertSessionHasErrors('payload');
        }
        $this->assertDatabaseCount('cd_clinical_addenda', 0);
        $this->assertSame(1, $this->current()['current_version']);
    }

    public function test_a_signed_version_cannot_be_rewritten_and_keeps_its_identity_after_reconciliation(): void
    {
        $record = $this->draft(['concern' => ['value' => 'Fever']]);
        $this->sign($record)->assertSessionHasNoErrors();
        $before = $this->export($record, 1)['record'];

        event('hospitalcore.patient-identity-reconciled', [[
            'canonical_patient_id' => (string) Str::uuid(), 'superseded_patient_id' => $this->patientId,
            'reconciled_by' => (string) Str::uuid(), 'reason' => 'Same person', 'reconciled_at' => now()->toAtomString(),
        ]]);

        $this->assertSame($before, $this->export($record, 1)['record']);
        $this->expectException(\LogicException::class);
        PrimaryCareVersion::query()->firstOrFail()->delete();
    }

    public function test_the_authoring_pages_offer_the_record_and_its_typed_facts(): void
    {
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.create', ['handoff_id' => $this->handoffId]))
            ->assertInertia(fn ($page) => $page->where('primaryCareTemplate', self::TEMPLATE));
        $record = $this->draft([]);
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.edit', $record))->assertInertia(fn ($page) => $page
            ->has('primaryCareEditor.facts', 17)
            ->where('primaryCareEditor.facts.0.fact', 'concern')
            ->where('primaryCareEditor.facts.0.required', true)
            ->where('summaryEditor', null));
        $this->sign($record)->assertSessionHasNoErrors();
        $this->clinician->givePermissionTo('clinicaldocumentation.records.read');

        // The page hides the free-form addendum panel on the strength of this.
        $this->actingAs($this->clinician)->get(route('clinicaldocumentation.show', $record))
            ->assertInertia(fn ($page) => $page->where('isPrimaryCareRecord', true)->has('primaryCareEditor.facts', 17));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keys
     * @return array<string, mixed> those keys, in the order asked for
     */
    private function only(array $values, array $keys): array
    {
        return array_combine($keys, array_map(fn (string $key): mixed => $values[$key], $keys));
    }

    private function handoff(string $context, string $reference): string
    {
        $actor = (string) $this->clinician->id;

        return app(ActiveClinicalRecordContract::class)->acceptHandoff([
            'registration_id' => $this->registrationId, 'patient_id' => $this->patientId, 'source_owner' => $context,
            'source_reference_id' => $reference, 'recipient_id' => $actor, 'accepted_by' => $actor,
        ])['handoff_id'];
    }

    /** @param array<string, mixed> $facts */
    private function draft(array $facts, ?string $encounteredAt = null, ?string $handoffId = null): string
    {
        $response = $this->actingAs($this->clinician)->post(route('clinicaldocumentation.store'), [
            'handoff_id' => $handoffId ?? $this->handoffId, 'template' => self::TEMPLATE, 'template_version' => '1.0.0',
            'encountered_at' => $encounteredAt ?? now()->toAtomString(), 'payload' => ['facts' => $facts],
        ])->assertSessionHasNoErrors();

        return basename(dirname((string) $response->headers->get('Location')));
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
            'reason' => 'Correction', 'payload' => $payload, 'encountered_at' => now()->toAtomString(),
        ]);
    }

    private function diagnose(string $documentId, string $code, string $display): string
    {
        $this->actingAs($this->clinician)->post(route('clinicaldocumentation.diagnoses.assert', $documentId), [
            'coding_system' => 'ICD-10', 'code' => $code, 'display' => $display, 'assertion_type' => 'initial',
        ])->assertSessionHasNoErrors();

        return (string) DB::table('cd_diagnosis_assertions')->where('document_id', $documentId)->value('id');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function current(array $overrides = []): array
    {
        return app(PrimaryCareFactsContract::class)->currentFacts($overrides + [
            'registration_id' => $this->registrationId, 'care_context' => 'outpatient', 'episode_reference_id' => $this->visitId,
            'actor_id' => (string) $this->integration->id, 'purpose' => 'primary-care-reporting',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function export(string $documentId, int $version, array $overrides = []): array
    {
        return app(PrimaryCareFactsContract::class)->exportFacts($overrides + [
            'registration_id' => $this->registrationId, 'care_context' => 'outpatient', 'episode_reference_id' => $this->visitId,
            'document_id' => $documentId, 'version' => $version,
            'actor_id' => (string) $this->integration->id, 'purpose' => 'primary-care-reporting',
        ]);
    }
}
