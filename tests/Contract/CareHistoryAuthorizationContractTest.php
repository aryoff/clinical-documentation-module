<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Contract;

use App\Support\CapabilityRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\CareHistoryAuthorizationContract;
use Modules\ClinicalDocumentation\Services\CareHistorySessions;
use Modules\ClinicalDocumentation\Tests\Support\ComposesCareHistory;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Provider contract test for `clinicaldocumentation.care-history-authorization` v1. */
class CareHistoryAuthorizationContractTest extends TestCase
{
    use ComposesCareHistory;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_the_manifest_publishes_the_binding(): void
    {
        $manifest = json_decode((string) file_get_contents(base_path('Modules/ClinicalDocumentation/module.json')), true, 512, JSON_THROW_ON_ERROR);
        $provider = collect($manifest['capabilities']['provides'])->firstWhere('id', 'clinicaldocumentation.care-history-authorization');

        $this->assertSame('1.0.0', $provider['version']);
        $this->assertSame(CareHistoryAuthorizationContract::class, $provider['binding']);
        $this->assertFileExists(base_path('Modules/ClinicalDocumentation/'.$provider['contracts']['sync']));
        $this->assertContains(CareHistoryAuthorizationContract::class, app(CapabilityRegistry::class)->providerBindings('clinicaldocumentation.care-history-authorization'));
    }

    public function test_it_answers_with_scoped_session_authority_and_consent_evidence(): void
    {
        $this->composeCareHistory(null);
        $doctor = $this->treatingDoctor();
        $episode = $this->outpatientEpisode($doctor);
        $sessions = app(CareHistorySessions::class);
        $session = $sessions->open($episode['handoff_id'], (string) $doctor->id);
        $consent = $sessions->recordConsent($session->id, (string) $doctor->id, 'patient', 'signed-form-1');
        $authority = app(CareHistoryAuthorizationContract::class);

        $answer = $authority->authorize($session->id, (string) $doctor->id, $episode['registration_id'], $episode['episode_reference_id'], 'external-care-history');

        $this->assertTrue($answer['authorized']);
        $this->assertNull($answer['reason']);
        $this->assertSame($session->id, $answer['session_id']);
        $this->assertSame($episode['patient_id'], $answer['patient_id']);
        $this->assertSame($episode['registration_id'], $answer['registration_id']);
        $this->assertSame('outpatient', $answer['episode_owner']);
        $this->assertSame($episode['episode_reference_id'], $answer['episode_reference_id']);
        $this->assertSame((string) $doctor->id, $answer['practitioner_account_id']);
        $this->assertNotEmpty($answer['practitioner_id']);
        $this->assertNotEmpty($answer['authority_determination_id']);
        $this->assertSame($consent->id, $answer['consent_reference']);
        $this->assertSame($session->expires_at->toAtomString(), $answer['valid_until']);
        $this->assertSame($answer, $authority->recheck($answer['authorization_id']));
        $this->assertDatabaseCount('cd_care_history_decisions', 1);
    }

    public function test_absent_evidence_is_never_permission(): void
    {
        $authority = app(CareHistoryAuthorizationContract::class);

        $this->assertSame('unknown_session', $authority->authorize((string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), 'external-care-history')['reason']);
        $this->assertSame('unknown_authorization', $authority->recheck('not-an-id')['reason']);
        $this->assertFalse($authority->recheck((string) Str::uuid())['authorized']);
    }

    public function test_an_undeclared_purpose_is_refused(): void
    {
        $this->composeCareHistory(null);
        $doctor = $this->treatingDoctor();
        $episode = $this->outpatientEpisode($doctor);
        $session = app(CareHistorySessions::class)->open($episode['handoff_id'], (string) $doctor->id);

        $answer = app(CareHistoryAuthorizationContract::class)->authorize($session->id, (string) $doctor->id, $episode['registration_id'], $episode['episode_reference_id'], 'research');

        $this->assertSame('purpose_not_supported', $answer['reason']);
        $this->assertNull($answer['authorization_id']);
    }

    public function test_every_refusal_holds_with_the_optional_provider_absent(): void
    {
        $this->composeCareHistory(null);
        $doctor = $this->treatingDoctor();
        $episode = $this->outpatientEpisode($doctor);
        $sessions = app(CareHistorySessions::class);
        $authority = app(CareHistoryAuthorizationContract::class);
        $session = $sessions->open($episode['handoff_id'], (string) $doctor->id);
        $ask = fn (?string $registration = null, ?string $reference = null): array => $authority->authorize(
            $session->id, (string) $doctor->id, $registration ?? $episode['registration_id'], $reference ?? $episode['episode_reference_id'], 'external-care-history',
        );

        $this->assertSame('episode_mismatch', $ask((string) Str::uuid())['reason']);
        $this->assertSame('consent_missing', $ask()['reason']);

        $consent = $sessions->recordConsent($session->id, (string) $doctor->id, 'patient', 'signed-form-1');
        $granted = $ask();
        $this->assertTrue($granted['authorized']);

        $sessions->withdrawConsent($consent->id, (string) $doctor->id, 'changed their mind');
        $this->assertSame('consent_withdrawn', $ask()['reason']);
        $this->assertSame('consent_withdrawn', $authority->recheck($granted['authorization_id'])['reason']);

        $this->travel(2)->days();
        $this->assertSame('session_expired', $ask()['reason']);
    }
}
