<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Contracts;

/** `clinicaldocumentation.primary-care-facts` v1. See contracts/clinicaldocumentation.primary-care-facts/v1/contract.md. */
interface PrimaryCareFactsContract
{
    public const PURPOSES = ['primary-care-reporting'];

    /**
     * The current signed version of an episode's primary-care record, with the episode's diagnosis references.
     *
     * @param  array<string, mixed>  $query  registration_id, care_context, episode_reference_id, actor_id, purpose
     * @return array<string, mixed> status, reason, action, action_owner, observed_at, record, current_version, diagnosis_references
     */
    public function currentFacts(array $query): array;

    /**
     * One exact signed version of the record, within the episode it was signed for.
     *
     * @param  array<string, mixed>  $query  registration_id, care_context, episode_reference_id, document_id, version, actor_id, purpose
     * @return array<string, mixed> status, reason, action, action_owner, observed_at, record, current_version
     */
    public function exportFacts(array $query): array;
}
