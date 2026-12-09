<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\CareHistoryAuthorizationContract;
use Modules\ClinicalDocumentation\Models\CareHistoryConsent;
use Modules\ClinicalDocumentation\Models\CareHistoryDecision;
use Modules\ClinicalDocumentation\Models\CareHistorySession;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;

/** Provider of `clinicaldocumentation.care-history-authorization`: the one session authority every launch is checked by. */
final class CareHistoryAuthorization implements CareHistoryAuthorizationContract
{
    public function __construct(private readonly CareHistoryEligibility $eligibility) {}

    public function authorize(string $sessionId, string $actorId, string $registrationId, string $episodeReferenceId, string $purpose): array
    {
        if ($purpose !== self::PURPOSE) {
            return $this->refused('purpose_not_supported');
        }
        $session = Str::isUuid($sessionId) ? CareHistorySession::query()->find($sessionId) : null;
        if ($session === null) {
            return $this->refused('unknown_session');
        }
        // Nothing is recorded against a session its caller does not hold.
        if ($session->practitioner_account_id !== $actorId) {
            return $this->refused('not_treating_practitioner', $session->id);
        }

        return DB::transaction(function () use ($session, $actorId, $registrationId, $episodeReferenceId): array {
            $verdict = $registrationId === $session->registration_id && $episodeReferenceId === $session->episode_reference_id
                ? $this->evaluate($session)
                : ['reason' => 'episode_mismatch', 'consent' => null, 'authority' => null];

            $decision = CareHistoryDecision::create([
                'session_id' => $session->id,
                'consent_id' => $verdict['consent']?->id,
                'patient_id' => $session->patient_id,
                'registration_id' => $session->registration_id,
                'episode_owner' => $session->episode_owner,
                'episode_reference_id' => $session->episode_reference_id,
                'actor_id' => $actorId,
                'actor_name' => User::query()->find($actorId)?->name,
                'purpose' => self::PURPOSE,
                'identity_revision' => $session->identity_revision,
                'practitioner_id' => $verdict['authority']['practitioner_id'] ?? null,
                'authority_snapshot' => $verdict['authority'],
                'outcome' => $verdict['reason'] === null ? 'granted' : 'refused',
                'reason' => $verdict['reason'],
                'decided_at' => now(),
            ]);

            return $verdict['reason'] === null ? $this->granted($session, $decision) : $this->refused($verdict['reason'], $session->id);
        });
    }

    public function recheck(string $authorizationId): array
    {
        $decision = Str::isUuid($authorizationId) ? CareHistoryDecision::query()->find($authorizationId) : null;
        if ($decision === null || $decision->outcome !== 'granted') {
            return $this->refused('unknown_authorization');
        }
        $session = CareHistorySession::query()->findOrFail($decision->session_id);
        $verdict = $this->evaluate($session);
        // A consent recorded after a withdrawal never revives the decision that relied on the withdrawn one.
        if ($verdict['reason'] === null && CareHistoryConsent::query()->whereKey($decision->consent_id)->whereNotNull('withdrawn_at')->exists()) {
            $verdict['reason'] = 'consent_withdrawn';
        }

        return $verdict['reason'] === null ? $this->granted($session, $decision) : $this->refused($verdict['reason'], $session->id);
    }

    /**
     * What stands between this session and a launch right now.
     *
     * @return array{reason: string|null, consent: CareHistoryConsent|null, authority: array<string, mixed>|null}
     */
    public function evaluate(CareHistorySession $session): array
    {
        $refuse = static fn (string $reason): array => ['reason' => $reason, 'consent' => null, 'authority' => null];

        if ($session->closed_at !== null) {
            return $refuse('session_closed');
        }
        if (! $session->expires_at->isFuture()) {
            return $refuse('session_expired');
        }

        $assessment = $this->eligibility->assess(ClinicalHandoff::query()->findOrFail($session->handoff_id), $session->practitioner_account_id);
        if ($assessment['reason'] !== null) {
            return $refuse($assessment['reason']);
        }
        if ($assessment['identity_revision'] !== $session->identity_revision) {
            return $refuse('identity_changed');
        }

        $consent = $this->latestConsent($session);
        if ($consent === null || $consent->withdrawn_at !== null) {
            return $refuse($consent === null ? 'consent_missing' : 'consent_withdrawn');
        }

        return ['reason' => null, 'consent' => $consent, 'authority' => $assessment['authority']];
    }

    /** The consent that currently governs the session's episode. Locked while a decision is being recorded. */
    public function latestConsent(CareHistorySession $session): ?CareHistoryConsent
    {
        return CareHistoryConsent::query()
            ->where('patient_id', $session->patient_id)
            ->where('registration_id', $session->registration_id)
            ->where('episode_reference_id', $session->episode_reference_id)
            ->where('purpose', self::PURPOSE)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /** @return array<string, mixed> */
    private function granted(CareHistorySession $session, CareHistoryDecision $decision): array
    {
        return [
            'authorized' => true,
            'reason' => null,
            'authorization_id' => $decision->id,
            'session_id' => $session->id,
            'purpose' => $decision->purpose,
            'patient_id' => $decision->patient_id,
            'identity_revision' => $decision->identity_revision,
            'registration_id' => $decision->registration_id,
            'episode_owner' => $decision->episode_owner,
            'episode_reference_id' => $decision->episode_reference_id,
            'practitioner_account_id' => $decision->actor_id,
            'practitioner_id' => $decision->practitioner_id,
            'authority_determination_id' => $decision->authority_snapshot['determination_id'] ?? null,
            'consent_reference' => $decision->consent_id,
            'decided_at' => $decision->decided_at->toAtomString(),
            'valid_until' => $session->expires_at->toAtomString(),
        ];
    }

    /** @return array<string, mixed> */
    private function refused(string $reason, ?string $sessionId = null): array
    {
        return [
            'authorized' => false, 'reason' => $reason, 'authorization_id' => null, 'session_id' => $sessionId, 'purpose' => null,
            'patient_id' => null, 'identity_revision' => null, 'registration_id' => null, 'episode_owner' => null,
            'episode_reference_id' => null, 'practitioner_account_id' => null, 'practitioner_id' => null,
            'authority_determination_id' => null, 'consent_reference' => null, 'decided_at' => null, 'valid_until' => null,
        ];
    }
}
