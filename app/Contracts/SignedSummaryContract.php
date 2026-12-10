<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Contracts;

/** `clinicaldocumentation.signed-summary` v1. See contracts/clinicaldocumentation.signed-summary/v1/contract.md. */
interface SignedSummaryContract
{
    public const PURPOSES = ['regulatory-reporting'];

    /**
     * The signed summary versions an episode has.
     *
     * @param  array<string, mixed>  $query  registration_id, care_context, episode_reference_id, actor_id, purpose
     * @return array<string, mixed> status, reason, action, action_owner, observed_at, summaries
     */
    public function episodeSummaries(array $query): array;

    /**
     * One exact signed version with its section evidence.
     *
     * @param  array<string, mixed>  $query  document_id, version, actor_id, purpose
     * @return array<string, mixed> status, reason, action, action_owner, observed_at, summary, current_version
     */
    public function exportSummary(array $query): array;
}
