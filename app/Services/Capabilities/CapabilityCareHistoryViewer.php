<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services\Capabilities;

use App\Support\CapabilityRegistry;
use Modules\ClinicalDocumentation\Contracts\CareHistoryViewerPort;
use Modules\ClinicalDocumentation\Support\CapabilityGateway;

/** Optional external care-history viewer, reached by capability ID. */
final class CapabilityCareHistoryViewer implements CareHistoryViewerPort
{
    public const CAPABILITY_ID = 'bpjs-integration.external-care-history';

    public function __construct(
        private readonly CapabilityGateway $gateway,
        private readonly CapabilityRegistry $registry,
    ) {}

    public function available(): bool
    {
        return $this->registry->isResolved(self::CAPABILITY_ID) && $this->gateway->provides(self::CAPABILITY_ID);
    }

    /** {@inheritDoc} */
    public function launchViewer(array $request): ?array
    {
        if (! $this->available()) {
            return null;
        }

        $answer = $this->gateway->callIfAvailable(self::CAPABILITY_ID, 'launchViewer', [$request]);

        return is_array($answer) ? $answer : null;
    }
}
