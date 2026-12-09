<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use App\Models\User;
use Modules\ClinicalDocumentation\Contracts\ClinicalAuthoritySnapshotPort;
use Modules\ClinicalDocumentation\Contracts\HospitalRegistrationPort;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;

/** What must be true of the clinician, the care episode and the patient identity, with or without consent. */
final class CareHistoryEligibility
{
    public const PERMISSION = 'clinicaldocumentation.care-history.access';

    private const AUTHORITY = 'clinicaldocumentation.documents.author';

    /** Care contexts that own the registration while their episode runs; the others work inside another owner's journey. */
    private const REGISTRATION_OWNERS = ['emergency', 'outpatient', 'inpatient'];

    public function __construct(
        private readonly HospitalRegistrationPort $registrations,
        private readonly ClinicalAuthoritySnapshotPort $authorities,
    ) {}

    /**
     * @return array{reason: string|null, identity_revision: string|null, authority: array<string, mixed>|null}
     */
    public function assess(ClinicalHandoff $handoff, string $actorId): array
    {
        $refuse = static fn (string $reason): array => ['reason' => $reason, 'identity_revision' => null, 'authority' => null];

        if ($handoff->recipient_id !== $actorId) {
            return $refuse('not_treating_practitioner');
        }
        if (User::query()->find($actorId)?->can(self::PERMISSION) !== true) {
            return $refuse('actor_not_permitted');
        }

        $registration = $this->registrations->describe($handoff->registration_id);
        if ($registration === null) {
            return $refuse('registration_unavailable');
        }
        if (($registration['journey_status'] ?? null) !== 'active'
            || (in_array($handoff->source_owner, self::REGISTRATION_OWNERS, true) && ($registration['current_owner'] ?? null) !== $handoff->source_owner)) {
            return $refuse('episode_not_active');
        }

        $identity = $registration['identity_current'] ?? null;
        if (! is_array($identity) || ($identity['identity_status'] ?? null) !== 'canonical' || ($identity['patient_id'] ?? null) !== $handoff->patient_id) {
            return $refuse('identity_not_verified');
        }

        $authority = $this->authorities->snapshotFor($actorId, self::AUTHORITY);
        if ($authority === null || ! in_array($authority['practitioner_type'] ?? null, (array) config('clinicaldocumentation.care_history.practitioner_types'), true)) {
            return $refuse('practitioner_authority_missing');
        }

        ksort($identity);

        return ['reason' => null, 'identity_revision' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)), 'authority' => $authority];
    }
}
