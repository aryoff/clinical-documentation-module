<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\ClinicalDocumentation\Contracts\CareHistoryAuthorizationContract;
use Modules\ClinicalDocumentation\Contracts\CareHistoryViewerPort;
use Modules\ClinicalDocumentation\Exceptions\CareHistoryRefused;
use Modules\ClinicalDocumentation\Models\CareHistoryConsent;
use Modules\ClinicalDocumentation\Models\CareHistorySession;
use Modules\ClinicalDocumentation\Models\ClinicalAuditEvent;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;

/**
 * The clinical side of a care-history launch: open and close the session, record and withdraw consent, and launch.
 *
 * The viewer URL passes through {@see launch()} to the clinician's browser and is never stored, audited or logged.
 */
final class CareHistorySessions
{
    public function __construct(
        private readonly CareHistoryEligibility $eligibility,
        private readonly CareHistoryAuthorization $authorization,
        private readonly CareHistoryViewerPort $viewer,
    ) {}

    /** The clinician's open session for this handoff, opening one when there is none that is still current. */
    public function open(string $handoffId, string $actorId): CareHistorySession
    {
        $handoff = ClinicalHandoff::query()->findOrFail($handoffId);
        if ($handoff->recipient_id !== $actorId) {
            throw new AuthorizationException;
        }
        $assessment = $this->eligibility->assess($handoff, $actorId);
        if ($assessment['reason'] !== null) {
            throw new CareHistoryRefused($assessment['reason']);
        }

        return $this->current($handoffId, $actorId, $assessment['identity_revision']) ?? DB::transaction(function () use ($handoff, $actorId, $assessment): CareHistorySession {
            $session = CareHistorySession::create([
                'handoff_id' => $handoff->id,
                'patient_id' => $handoff->patient_id,
                'registration_id' => $handoff->registration_id,
                'episode_owner' => $handoff->source_owner,
                'episode_reference_id' => $handoff->source_reference_id,
                'practitioner_account_id' => $actorId,
                'practitioner_name' => User::query()->find($actorId)?->name,
                'identity_revision' => $assessment['identity_revision'],
                'opened_at' => now(),
                'expires_at' => now()->addMinutes((int) config('clinicaldocumentation.care_history.session_minutes')),
            ]);
            $this->audit('care_history_session_opened', $actorId, $session->patient_id, ['session_id' => $session->id]);

            return $session;
        });
    }

    public function current(string $handoffId, string $actorId, ?string $identityRevision = null): ?CareHistorySession
    {
        return CareHistorySession::query()
            ->where('handoff_id', $handoffId)
            ->where('practitioner_account_id', $actorId)
            ->whereNull('closed_at')
            ->where('expires_at', '>', now())
            ->when($identityRevision !== null, fn ($query) => $query->where('identity_revision', $identityRevision))
            ->latest('opened_at')
            ->first();
    }

    /** The session, only for the clinician who holds it. */
    public function owned(string $sessionId, string $actorId): CareHistorySession
    {
        $session = CareHistorySession::query()->findOrFail($sessionId);
        if ($session->practitioner_account_id !== $actorId) {
            throw new AuthorizationException;
        }

        return $session;
    }

    public function recordConsent(string $sessionId, string $actorId, string $givenBy, string $evidenceReference): CareHistoryConsent
    {
        $session = $this->owned($sessionId, $actorId);
        // Consent is taken in a live session for a live episode; whether there is already consent is irrelevant here.
        $reason = $this->authorization->evaluate($session)['reason'];
        if ($reason !== null && ! in_array($reason, ['consent_missing', 'consent_withdrawn'], true)) {
            throw new CareHistoryRefused($reason);
        }

        return DB::transaction(function () use ($session, $actorId, $givenBy, $evidenceReference): CareHistoryConsent {
            $consent = CareHistoryConsent::create([
                'patient_id' => $session->patient_id,
                'registration_id' => $session->registration_id,
                'episode_owner' => $session->episode_owner,
                'episode_reference_id' => $session->episode_reference_id,
                'purpose' => CareHistoryAuthorizationContract::PURPOSE,
                'given_by' => $givenBy,
                'evidence_reference' => $evidenceReference,
                'recorded_by' => $actorId,
                'recorded_by_name' => User::query()->find($actorId)?->name,
                'recorded_at' => now(),
            ]);
            $this->audit('care_history_consent_recorded', $actorId, $session->patient_id, ['consent_id' => $consent->id]);

            return $consent;
        });
    }

    /** Withdrawal only ever lowers access, so it does not depend on a session. It ends every consent for the episode. */
    public function withdrawConsent(string $consentId, string $actorId, string $reason): void
    {
        DB::transaction(function () use ($consentId, $actorId, $reason): void {
            $consent = CareHistoryConsent::query()->findOrFail($consentId);
            $open = CareHistoryConsent::query()
                ->where('registration_id', $consent->registration_id)
                ->where('episode_reference_id', $consent->episode_reference_id)
                ->whereNull('withdrawn_at')
                ->lockForUpdate()
                ->get();
            foreach ($open as $each) {
                $each->update([
                    'withdrawn_at' => now(),
                    'withdrawn_by' => $actorId,
                    'withdrawn_by_name' => User::query()->find($actorId)?->name,
                    'withdrawal_reason' => $reason,
                    'updated_at' => now(),
                ]);
                $this->audit('care_history_consent_withdrawn', $actorId, $each->patient_id, ['consent_id' => $each->id]);
            }
        });
    }

    public function close(string $sessionId, string $actorId): void
    {
        $this->end($this->owned($sessionId, $actorId), 'closed_by_clinician');
    }

    /** Signing out ends every care-history session the account holds. */
    public function closeAllFor(string $actorId): void
    {
        CareHistorySession::query()
            ->where('practitioner_account_id', $actorId)
            ->whereNull('closed_at')
            ->get()
            ->each(fn (CareHistorySession $session) => $this->end($session, 'signed_out'));
    }

    /** @return array{viewer_permitted: bool, reason: string|null} */
    public function state(string $sessionId, string $actorId): array
    {
        $reason = $this->authorization->evaluate($this->owned($sessionId, $actorId))['reason'];

        return ['viewer_permitted' => $reason === null, 'reason' => $reason];
    }

    /**
     * Authorize, ask the provider, and authorize again before handing the link over.
     *
     * @return array{outcome: string, reason?: string, url?: string, expires_at?: string|null}
     */
    public function launch(string $sessionId, string $actorId, string $registrationId, string $episodeReferenceId): array
    {
        $session = $this->owned($sessionId, $actorId);
        $authorization = $this->authorization->authorize($session->id, $actorId, $registrationId, $episodeReferenceId, CareHistoryAuthorizationContract::PURPOSE);
        if (! $authorization['authorized']) {
            return ['outcome' => 'denied', 'reason' => (string) $authorization['reason']];
        }

        try {
            $answer = $this->viewer->launchViewer(array_diff_key($authorization, array_flip(['authorized', 'reason'])));
        } catch (\Throwable $failure) {
            // The class only: a provider's message can carry the link or what it was asked about.
            Log::warning('Care history viewer provider failed.', ['exception' => $failure::class, 'authorization_id' => $authorization['authorization_id']]);
            $answer = null;
        }

        $url = $answer['url'] ?? null;
        $outcome = $answer['outcome'] ?? 'unavailable';
        if (! in_array($outcome, ['ready', 'denied', 'unavailable', 'expired'], true)
            || ($outcome === 'ready' && (! is_string($url) || ! str_starts_with($url, 'https://')))) {
            $outcome = 'unavailable';
        }

        $result = $outcome === 'ready'
            ? ['outcome' => 'ready', 'url' => $url, 'expires_at' => $answer['expires_at'] ?? null]
            : ['outcome' => $outcome, 'reason' => 'provider_'.$outcome];

        if ($outcome === 'ready') {
            $current = $this->authorization->recheck((string) $authorization['authorization_id']);
            if (! $current['authorized']) {
                $result = ['outcome' => 'denied', 'reason' => (string) $current['reason']];
            }
        }

        $this->audit('care_history_launch', $actorId, $session->patient_id, [
            'session_id' => $session->id,
            'authorization_id' => $authorization['authorization_id'],
            'outcome' => $result['outcome'],
            'provider_evidence_reference' => $answer['evidence_reference'] ?? null,
        ]);

        return $result;
    }

    private function end(CareHistorySession $session, string $reason): void
    {
        // Closed once: the first reason stands.
        if (CareHistorySession::query()->whereKey($session->id)->whereNull('closed_at')->update(['closed_at' => now(), 'close_reason' => $reason, 'updated_at' => now()]) === 1) {
            $this->audit('care_history_session_closed', $session->practitioner_account_id, $session->patient_id, ['session_id' => $session->id, 'reason' => $reason]);
        }
    }

    /** @param array<string, mixed> $metadata */
    private function audit(string $action, string $actorId, string $patientId, array $metadata): void
    {
        ClinicalAuditEvent::create([
            'patient_id' => $patientId,
            'subject_type' => 'clinical_record',
            'subject_id' => $patientId,
            'action' => $action,
            'actor_id' => $actorId,
            'causer_id' => $actorId,
            'actor_name' => User::query()->find($actorId)?->name ?? 'Unknown actor',
            'metadata' => $metadata,
            'occurred_at' => now(),
        ]);
    }
}
