<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Contracts;

/**
 * Whether a treating clinician's care-history session may launch an external care-history viewer right now.
 *
 * Every answer is evaluated against the current session, care episode, patient identity, Clinical Authority and explicit
 * consent. Absence of an answer is never permission. No viewer URL or content passes through here.
 *
 * @phpstan-type Answer array{authorized: bool, reason: string|null, authorization_id: string|null, session_id: string|null, purpose: string|null, patient_id: string|null, identity_revision: string|null, registration_id: string|null, episode_owner: string|null, episode_reference_id: string|null, practitioner_account_id: string|null, practitioner_id: string|null, authority_determination_id: string|null, consent_reference: string|null, decided_at: string|null, valid_until: string|null}
 */
interface CareHistoryAuthorizationContract
{
    public const PURPOSE = 'external-care-history';

    /**
     * Decide, and record the decision, for one launch.
     *
     * @return Answer
     */
    public function authorize(string $sessionId, string $actorId, string $registrationId, string $episodeReferenceId, string $purpose): array;

    /**
     * Re-evaluate a granted decision against what is true now. Records nothing.
     *
     * @return Answer
     */
    public function recheck(string $authorizationId): array;
}
