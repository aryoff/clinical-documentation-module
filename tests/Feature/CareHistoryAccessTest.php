<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\ClinicalDocumentation\Contracts\CareHistoryAuthorizationContract;
use Modules\ClinicalDocumentation\Tests\Support\ComposesCareHistory;
use Modules\ClinicalDocumentation\Tests\Support\ControlledCareHistoryViewer;
use Modules\HospitalCore\Contracts\HospitalRegistrationContract;
use Modules\HospitalCore\Models\Patient;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** The treating clinician's care-history workflow at the authenticated HTTP boundary. */
class CareHistoryAccessTest extends TestCase
{
    use ComposesCareHistory;
    use RefreshDatabase;

    private ControlledCareHistoryViewer $viewer;

    private User $doctor;

    /** @var array{registration_id: string, patient_id: string, handoff_id: string, episode_reference_id: string} */
    private array $episode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->viewer = new ControlledCareHistoryViewer;
        $this->composeCareHistory($this->viewer);
        $this->doctor = $this->treatingDoctor();
        $this->episode = $this->outpatientEpisode($this->doctor);
        $this->actingAs($this->doctor);
    }

    public function test_a_treating_doctor_launches_the_viewer_under_current_consent(): void
    {
        $session = $this->openSession();
        $this->consent($session);

        $response = $this->launch($session)->assertOk()->assertJson(['outcome' => 'ready', 'url' => ControlledCareHistoryViewer::URL]);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $request = $this->viewer->requests[0];
        $this->assertSame($this->episode['patient_id'], $request['patient_id']);
        $this->assertSame($this->episode['registration_id'], $request['registration_id']);
        $this->assertSame($this->episode['episode_reference_id'], $request['episode_reference_id']);
        $this->assertSame((string) $this->doctor->id, $request['practitioner_account_id']);
        $this->assertSame('external-care-history', $request['purpose']);
        $this->assertNotEmpty($request['authorization_id']);
        $this->assertNotEmpty($request['identity_revision']);
        $this->assertNotEmpty($request['consent_reference']);
        $this->assertDatabaseHas('cd_care_history_decisions', ['id' => $request['authorization_id'], 'outcome' => 'granted', 'actor_id' => $this->doctor->id]);
    }

    public function test_the_viewer_link_is_kept_out_of_durable_history(): void
    {
        $session = $this->openSession();
        $this->consent($session);
        $this->launch($session)->assertJson(['outcome' => 'ready']);

        foreach (['cd_care_history_sessions', 'cd_care_history_consents', 'cd_care_history_decisions', 'cd_clinical_audit_events'] as $table) {
            $this->assertStringNotContainsString('ephemeral-secret-token', DB::table($table)->get()->toJson(), $table);
        }
        $this->assertStringNotContainsString('ephemeral-secret-token', json_encode(session()->all(), JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('cd_clinical_audit_events', ['action' => 'care_history_launch', 'actor_id' => $this->doctor->id]);
    }

    public function test_without_consent_nothing_reaches_the_provider(): void
    {
        $session = $this->openSession();

        $this->launch($session)->assertOk()->assertExactJson(['outcome' => 'denied', 'reason' => 'consent_missing']);

        $this->assertSame([], $this->viewer->requests);
        $this->assertDatabaseHas('cd_care_history_decisions', ['outcome' => 'refused', 'reason' => 'consent_missing']);
    }

    public function test_only_consent_for_this_purpose_can_be_recorded(): void
    {
        $session = $this->openSession();

        $this->post(route('clinicaldocumentation.care-history.consents.store', $session), ['purpose' => 'treatment', 'given_by' => 'patient', 'evidence_reference' => 'form-1'])
            ->assertSessionHasErrors('purpose');
    }

    public function test_care_history_evidence_models_refuse_edits_and_deletes(): void
    {
        $doctor = $this->treatingDoctor();
        $this->episode = $this->outpatientEpisode($doctor);
        $session = \Modules\ClinicalDocumentation\Models\CareHistorySession::query()->create([
            'handoff_id' => $this->episode['handoff_id'], 'patient_id' => $this->episode['patient_id'], 'registration_id' => $this->episode['registration_id'],
            'episode_owner' => 'outpatient', 'episode_reference_id' => $this->episode['episode_reference_id'], 'practitioner_account_id' => $doctor->id,
            'identity_revision' => str_repeat('a', 64), 'expires_at' => now()->addHour(),
        ]);
        $consent = \Modules\ClinicalDocumentation\Models\CareHistoryConsent::query()->create([
            'patient_id' => $this->episode['patient_id'], 'registration_id' => $this->episode['registration_id'], 'episode_owner' => 'outpatient',
            'episode_reference_id' => $this->episode['episode_reference_id'], 'purpose' => 'external-care-history', 'given_by' => 'patient',
            'evidence_reference' => 'form-1', 'recorded_by' => $doctor->id,
        ]);
        $decision = \Modules\ClinicalDocumentation\Models\CareHistoryDecision::query()->create([
            'session_id' => $session->id, 'consent_id' => $consent->id, 'patient_id' => $this->episode['patient_id'], 'registration_id' => $this->episode['registration_id'],
            'episode_owner' => 'outpatient', 'episode_reference_id' => $this->episode['episode_reference_id'], 'actor_id' => $doctor->id,
            'purpose' => 'external-care-history', 'identity_revision' => str_repeat('a', 64), 'outcome' => 'refused', 'reason' => 'consent_missing',
        ]);

        $this->assertThrowsLogicException(fn () => $decision->update(['reason' => 'x']));
        $this->assertThrowsLogicException(fn () => $decision->delete());
        $this->assertThrowsLogicException(fn () => $consent->update(['evidence_reference' => 'edited']));
        $this->assertThrowsLogicException(fn () => $consent->delete());

        $consent->refresh()->update(['withdrawn_at' => now(), 'withdrawn_by' => $doctor->id, 'withdrawal_reason' => 'asked']);
        $this->assertThrowsLogicException(fn () => $consent->refresh()->update(['withdrawal_reason' => 'again', 'withdrawn_at' => now()]));
    }

    private function assertThrowsLogicException(callable $action): void
    {
        try {
            $action();
        } catch (\LogicException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Expected the evidence guard to refuse.');
    }

    public function test_withdrawn_consent_closes_the_viewer_and_refuses_relaunch(): void
    {
        $session = $this->openSession();
        $consent = $this->consent($session);
        $this->launch($session)->assertJson(['outcome' => 'ready']);
        $authorization = $this->viewer->requests[0]['authorization_id'];
        $this->state($session)->assertJson(['viewer_permitted' => true]);

        $updatedAt = fn (): string => (string) DB::table('cd_care_history_consents')->where('id', $consent)->value('updated_at');
        $recordedUpdatedAt = $updatedAt();
        $this->travel(1)->minutes();

        $this->post(route('clinicaldocumentation.care-history.consents.withdraw', $consent), ['reason' => 'Patient withdrew'])->assertSessionHasNoErrors();
        $this->assertGreaterThan($recordedUpdatedAt, $updatedAt());

        $this->state($session)->assertJson(['viewer_permitted' => false, 'reason' => 'consent_withdrawn']);
        $this->launch($session)->assertExactJson(['outcome' => 'denied', 'reason' => 'consent_withdrawn']);
        $this->assertSame('consent_withdrawn', $this->authority()->recheck($authorization)['reason']);
        $this->assertCount(1, $this->viewer->requests);
    }

    public function test_consent_withdrawn_while_the_provider_answers_withholds_the_link(): void
    {
        $session = $this->openSession();
        $consent = $this->consent($session);
        $this->viewer->meanwhile = fn () => DB::table('cd_care_history_consents')->where('id', $consent)->update(['withdrawn_at' => now()]);

        $this->launch($session)->assertExactJson(['outcome' => 'denied', 'reason' => 'consent_withdrawn']);
    }

    public function test_an_expired_session_closes_the_viewer_and_refuses_relaunch(): void
    {
        $session = $this->openSession();
        $this->consent($session);
        $this->launch($session)->assertJson(['outcome' => 'ready']);
        $authorization = $this->viewer->requests[0]['authorization_id'];

        $this->travel((int) config('clinicaldocumentation.care_history.session_minutes') + 1)->minutes();

        $this->state($session)->assertJson(['viewer_permitted' => false, 'reason' => 'session_expired']);
        $this->launch($session)->assertExactJson(['outcome' => 'denied', 'reason' => 'session_expired']);
        $this->assertSame('session_expired', $this->authority()->recheck($authorization)['reason']);

        // Asking again opens a new session; the expired one is never revived.
        $this->assertNotSame($session, $this->openSession());
    }

    public function test_closing_the_session_ends_access(): void
    {
        $session = $this->openSession();
        $this->consent($session);

        $this->post(route('clinicaldocumentation.care-history.sessions.close', $session))->assertRedirect();

        $this->launch($session)->assertExactJson(['outcome' => 'denied', 'reason' => 'session_closed']);
    }

    public function test_signing_out_ends_the_session(): void
    {
        $session = $this->openSession();

        auth()->logout();

        $this->assertDatabaseHas('cd_care_history_sessions', ['id' => $session, 'close_reason' => 'signed_out']);
    }

    public function test_the_launch_must_name_the_episode_the_session_covers(): void
    {
        $session = $this->openSession();
        $this->consent($session);

        $this->launch($session, ['episode_reference_id' => (string) \Illuminate\Support\Str::uuid()])
            ->assertExactJson(['outcome' => 'denied', 'reason' => 'episode_mismatch']);
        $this->assertSame([], $this->viewer->requests);
    }

    public function test_an_ended_episode_refuses_launch_and_a_new_session(): void
    {
        $session = $this->openSession();
        $this->consent($session);
        app(HospitalRegistrationContract::class)->release($this->episode['registration_id'], ['owner' => 'outpatient', 'reason' => 'Done', 'actor_id' => (string) $this->doctor->id]);

        $this->launch($session)->assertExactJson(['outcome' => 'denied', 'reason' => 'episode_not_active']);
        $this->post(route('clinicaldocumentation.care-history.sessions.store'), ['handoff_id' => $this->episode['handoff_id']])
            ->assertSessionHasErrors('care_history');
    }

    public function test_another_clinicians_episode_cannot_be_used(): void
    {
        $other = $this->treatingDoctor();
        $session = $this->openSession();
        $this->actingAs($other);

        $this->post(route('clinicaldocumentation.care-history.sessions.store'), ['handoff_id' => $this->episode['handoff_id']])->assertForbidden();
        $this->launch($session)->assertForbidden();
        $this->state($session)->assertForbidden();
        $this->post(route('clinicaldocumentation.care-history.consents.store', $session), ['purpose' => 'external-care-history', 'given_by' => 'patient', 'evidence_reference' => 'x'])->assertForbidden();
    }

    public function test_a_doctor_without_clinical_authority_is_refused(): void
    {
        $uncredentialed = User::factory()->create();
        $uncredentialed->givePermissionTo('clinicaldocumentation.care-history.access');
        $episode = $this->outpatientEpisode($uncredentialed);

        $this->actingAs($uncredentialed)
            ->post(route('clinicaldocumentation.care-history.sessions.store'), ['handoff_id' => $episode['handoff_id']])
            ->assertSessionHasErrors('care_history');
        $this->assertDatabaseCount('cd_care_history_sessions', 0);
    }

    public function test_a_provisional_identity_cannot_be_used(): void
    {
        $episode = $this->outpatientEpisode($this->doctor, ['identity_status' => 'provisional']);

        $this->post(route('clinicaldocumentation.care-history.sessions.store'), ['handoff_id' => $episode['handoff_id']])
            ->assertSessionHasErrors('care_history');
    }

    public function test_a_corrected_identity_needs_a_new_session(): void
    {
        $session = $this->openSession();
        $this->consent($session);
        Patient::query()->findOrFail($this->episode['patient_id'])->forceFill(['full_name' => 'Corrected Name'])->save();

        $this->launch($session)->assertExactJson(['outcome' => 'denied', 'reason' => 'identity_changed']);
    }

    public function test_provider_outcomes_are_reported_without_a_link(): void
    {
        $session = $this->openSession();
        $this->consent($session);

        foreach (['denied', 'unavailable', 'expired'] as $outcome) {
            $this->viewer->outcome = $outcome;
            $this->launch($session)->assertExactJson(['outcome' => $outcome, 'reason' => 'provider_'.$outcome]);
        }

        $this->viewer->outcome = 'ready';
        $this->viewer->url = 'http://icare.example.test/plain';
        $this->launch($session)->assertExactJson(['outcome' => 'unavailable', 'reason' => 'provider_unavailable']);

        $this->viewer->failure = new \RuntimeException('timeout calling '.ControlledCareHistoryViewer::URL);
        $this->launch($session)->assertExactJson(['outcome' => 'unavailable', 'reason' => 'provider_unavailable']);
    }

    public function test_the_page_shows_the_session_and_offers_entry_from_the_authored_document(): void
    {
        $this->doctor->givePermissionTo('clinicaldocumentation.records.read');
        $document = $this->signedDocument();
        $entry = route('clinicaldocumentation.care-history.show', ['handoff_id' => $this->episode['handoff_id']]);

        $this->get(route('clinicaldocumentation.show', $document))
            ->assertInertia(fn (Assert $page) => $page->where('careHistoryHref', $entry));

        $session = $this->openSession();
        $this->consent($session);
        $this->get($entry)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('ClinicalDocumentation::CareHistory')
            ->where('session.session_id', $session)
            ->where('session.registration_id', $this->episode['registration_id'])
            ->has('consent.consent_id'));
    }

    public function test_without_the_optional_provider_the_workflow_is_gone_and_care_continues(): void
    {
        $this->composeCareHistory(null);
        $this->doctor->givePermissionTo('clinicaldocumentation.records.read');
        $document = $this->signedDocument();

        $this->get(route('clinicaldocumentation.care-history.show', ['handoff_id' => $this->episode['handoff_id']]))->assertNotFound();
        $this->post(route('clinicaldocumentation.care-history.sessions.store'), ['handoff_id' => $this->episode['handoff_id']])->assertNotFound();
        $this->get(route('clinicaldocumentation.show', $document))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('careHistoryHref', null));
        $this->assertNotContains('clinicaldocumentation.care-history.show', array_keys($this->getJson(route('populateSidebar'))->json('ziggy.routes')));
    }

    public function test_the_routes_need_the_care_history_permission(): void
    {
        $session = $this->openSession();
        $this->doctor->revokePermissionTo('clinicaldocumentation.care-history.access');

        $this->get(route('clinicaldocumentation.care-history.show', ['handoff_id' => $this->episode['handoff_id']]))->assertForbidden();
        $this->post(route('clinicaldocumentation.care-history.sessions.store'), ['handoff_id' => $this->episode['handoff_id']])->assertForbidden();
        $this->launch($session)->assertForbidden();
        $this->state($session)->assertForbidden();
    }

    private function openSession(): string
    {
        $this->post(route('clinicaldocumentation.care-history.sessions.store'), ['handoff_id' => $this->episode['handoff_id']])->assertSessionHasNoErrors();

        return (string) DB::table('cd_care_history_sessions')->where('handoff_id', $this->episode['handoff_id'])->whereNull('closed_at')->where('expires_at', '>', now())->value('id');
    }

    private function consent(string $session): string
    {
        $this->post(route('clinicaldocumentation.care-history.consents.store', $session), ['purpose' => 'external-care-history', 'given_by' => 'patient', 'evidence_reference' => 'signed-form-42'])
            ->assertSessionHasNoErrors();

        return (string) DB::table('cd_care_history_consents')->whereNull('withdrawn_at')->value('id');
    }

    /** @param array<string, string> $overrides */
    private function launch(string $session, array $overrides = []): TestResponse
    {
        return $this->postJson(route('clinicaldocumentation.care-history.sessions.launch', $session), $overrides + [
            'registration_id' => $this->episode['registration_id'],
            'episode_reference_id' => $this->episode['episode_reference_id'],
        ]);
    }

    private function state(string $session): TestResponse
    {
        return $this->getJson(route('clinicaldocumentation.care-history.sessions.state', $session));
    }

    private function authority(): CareHistoryAuthorizationContract
    {
        return app(CareHistoryAuthorizationContract::class);
    }

    private function signedDocument(): string
    {
        $records = app(ActiveClinicalRecordContract::class);
        $draft = $records->createDraft(['handoff_id' => $this->episode['handoff_id'], 'template' => 'soap', 'template_version' => '1', 'payload' => ['s' => 'note']], (string) $this->doctor->id);
        $records->signDocument($draft['document_id'], (string) $this->doctor->id);

        return $draft['document_id'];
    }
}
