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

    public function test_an_account_with_no_authority_gets_nothing_with_or_without_the_provider(): void
    {
        $this->assertNull(app(ClinicalAuthoritySnapshotPort::class)->snapshotFor((string) Str::uuid(), 'clinicaldocumentation.documents.author'));
    }

    public function test_the_port_forwards_to_a_composed_provider(): void
    {
        $bindings = app(CapabilityRegistry::class)->providerBindings('hospitalcore.clinical-authority-snapshot');
        if ($bindings === []) {
            $this->assertNull(app(ClinicalAuthoritySnapshotPort::class)->snapshotFor((string) Str::uuid(), 'x'));

            return;
        }

        $this->app->instance($bindings[0], new class
        {
            /** @return array<string, mixed> */
            public function snapshotFor(string $accountId, string $ability): array
            {
                return ['ability' => $ability, 'practitioner_id' => 'practitioner-1'];
            }
        });

        $this->assertSame('practitioner-1', app(ClinicalAuthoritySnapshotPort::class)->snapshotFor('a', 'b')['practitioner_id']);
    }
}
