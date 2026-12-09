<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Support;

/** A controlled `bpjs-integration.external-care-history` provider: it records what it was asked and answers what the test set. */
final class ControlledCareHistoryViewer
{
    public const URL = 'https://icare.example.test/history?token=ephemeral-secret-token';

    /** @var list<array<string, mixed>> */
    public array $requests = [];

    public string $outcome = 'ready';

    public ?string $url = self::URL;

    /** Runs while the provider is "answering", to change the world underneath a launch. */
    public ?\Closure $meanwhile = null;

    public ?\Throwable $failure = null;

    /** @return array<string, mixed> */
    public function launchViewer(array $request): array
    {
        $this->requests[] = $request;
        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $answer = ['outcome' => $this->outcome, 'evidence_reference' => 'provider-attempt-'.count($this->requests), 'observed_at' => now()->toAtomString(), 'reason' => null];

        return $this->outcome === 'ready' ? $answer + ['url' => $this->url, 'expires_at' => null] : $answer;
    }
}
