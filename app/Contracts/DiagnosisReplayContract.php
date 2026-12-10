<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Contracts;

/** `clinicaldocumentation.diagnosis-replay` v1. See contracts/clinicaldocumentation.diagnosis-replay/v1/contract.md. */
interface DiagnosisReplayContract
{
    public const PURPOSE = 'regulatory-reporting';

    /**
     * One committed Diagnosis Assertion with the attribution it was committed under.
     *
     * @param  array<string, mixed>  $query  assertion_id, actor_id, purpose
     * @return array<string, mixed> status, reason, action, action_owner, observed_at, assertion, superseded_by_assertion_id
     */
    public function replayDiagnosis(array $query): array;
}
