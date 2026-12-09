<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Contract;

use App\Support\CapabilityRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\ClinicalAuthoritySnapshotPort;
use Tests\TestCase;

/** Consumer contract test for the optional `hospitalcore.clinical-authority-snapshot` `^1.0`: no answer is a refusal. */
class ClinicalAuthoritySnapshotConsumerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_module_declares_this_optional_consumption(): void
    {
        $manifest = json_decode((string) file_get_contents(base_path('Modules/ClinicalDocumentation/module.json')), true, 512, JSON_THROW_ON_ERROR);
        $consumer = collect($manifest['capabilities']['consumes'])->firstWhere('id', 'hospitalcore.clinical-authority-snapshot');

        $this->assertSame('^1.0', $consumer['version']);
        $this->assertFalse($consumer['required']);
    }

    public function test_without_a_provider_nothing_is_returned(): void
    {
        $this->useRegistry(null);

        $this->assertNull(app(ClinicalAuthoritySnapshotPort::class)->snapshotFor((string) Str::uuid(), 'clinicaldocumentation.documents.author'));
    }

    public function test_the_port_forwards_to_a_composed_provider(): void
    {
        $this->useRegistry(new class
        {
            /** @return array<string, mixed> */
            public function snapshotFor(string $accountId, string $ability): array
            {
                return ['ability' => $ability, 'practitioner_id' => 'practitioner-1'];
            }
        });

        $this->assertSame('practitioner-1', app(ClinicalAuthoritySnapshotPort::class)->snapshotFor('a', 'b')['practitioner_id']);
    }

    /** Declares the provider the way a real module does, so the answer never depends on what this checkout enables. */
    private function useRegistry(?object $provider): void
    {
        $root = sys_get_temp_dir().'/cd-authority-'.bin2hex(random_bytes(6));
        mkdir("$root/Modules/AuthorityFixture", 0777, true);
        file_put_contents("$root/Modules/AuthorityFixture/composer.json", '{"name": "test/authority-fixture"}');
        file_put_contents("$root/Modules/AuthorityFixture/module.json", json_encode([
            'name' => 'AuthorityFixture',
            'capabilities' => ['provides' => [[
                'id' => 'hospitalcore.clinical-authority-snapshot', 'version' => '1.0.0', 'modes' => ['sync'], 'binding' => 'Fixture\\AuthoritySnapshot',
                'contracts' => ['sync' => 'contract.md'], 'providerContractTest' => 'Test.php',
            ]]],
        ], JSON_THROW_ON_ERROR));
        file_put_contents("$root/statuses.json", json_encode(['AuthorityFixture' => $provider !== null], JSON_THROW_ON_ERROR));
        if ($provider !== null) {
            $this->app->instance('Fixture\\AuthoritySnapshot', $provider);
        }
        $this->app->instance(CapabilityRegistry::class, new CapabilityRegistry("$root/Modules", "$root/statuses.json"));
    }
}
