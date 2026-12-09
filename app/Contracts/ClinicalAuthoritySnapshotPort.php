<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Contracts;

/** This module's port onto `hospitalcore.clinical-authority-snapshot`. Null is a refusal, never permission. */
interface ClinicalAuthoritySnapshotPort
{
    /** @return array<string, mixed>|null */
    public function snapshotFor(string $accountId, string $ability): ?array;
}
