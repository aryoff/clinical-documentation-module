<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Contracts;

/**
 * `clinicaldocumentation.claim-coding-evidence` v1: the signed coding abstract of one care episode and the exact evidence behind it.
 * Read-only for the consumer; the coding and its correction stay here. Specification:
 * contracts/clinicaldocumentation.claim-coding-evidence/v1/contract.md.
 */
interface ClaimCodingEvidenceContract
{
    public const CAPABILITY_ID = 'clinicaldocumentation.claim-coding-evidence';

    public const PURPOSE = 'hospital-claim';

    /**
     * @param  array{registration_id: string, care_context: string, episode_reference_id?: string|null, actor_id: string, purpose: string, revision?: int|null}  $query
     * @return array{status: string, reason: string|null, action: string|null, action_owner: string|null, observed_at: string, current_revision: int|null, changes: list<array{type: string, id: string, change: string}>, abstract: array<string, mixed>|null}
     */
    public function readCodingEvidence(array $query): array;
}
