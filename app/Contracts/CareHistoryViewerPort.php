<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Contracts;

/** This module's port onto the optional `bpjs-integration.external-care-history` capability. */
interface CareHistoryViewerPort
{
    public function available(): bool;

    /**
     * @param  array<string, mixed>  $request  the scoped launch authorization
     * @return array{outcome: string, evidence_reference?: string|null, observed_at?: string, reason?: string|null, url?: string|null, expires_at?: string|null}|null null when no provider is composed
     */
    public function launchViewer(array $request): ?array;
}
