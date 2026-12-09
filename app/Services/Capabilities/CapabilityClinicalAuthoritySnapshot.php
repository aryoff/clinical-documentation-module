<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services\Capabilities;

use Modules\ClinicalDocumentation\Contracts\ClinicalAuthoritySnapshotPort;
use Modules\ClinicalDocumentation\Support\CapabilityGateway;

/** Optional Clinical Authority snapshot, reached by capability ID. */
final class CapabilityClinicalAuthoritySnapshot implements ClinicalAuthoritySnapshotPort
{
    public const CAPABILITY_ID = 'hospitalcore.clinical-authority-snapshot';

    public function __construct(private readonly CapabilityGateway $gateway) {}

    /** {@inheritDoc} */
    public function snapshotFor(string $accountId, string $ability): ?array
    {
        $snapshot = $this->gateway->callIfAvailable(self::CAPABILITY_ID, 'snapshotFor', [$accountId, $ability]);

        return is_array($snapshot) ? $snapshot : null;
    }
}
