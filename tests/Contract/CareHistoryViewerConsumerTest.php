<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Contract;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\ClinicalDocumentation\Contracts\CareHistoryViewerPort;
use Modules\ClinicalDocumentation\Tests\Support\ComposesCareHistory;
use Modules\ClinicalDocumentation\Tests\Support\ControlledCareHistoryViewer;
use Tests\TestCase;

/** Consumer contract test for the optional `bpjs-integration.external-care-history` `^1.0`. */
class CareHistoryViewerConsumerTest extends TestCase
{
    use ComposesCareHistory;
    use RefreshDatabase;

    public function test_the_module_declares_this_optional_consumption(): void
    {
        $manifest = json_decode((string) file_get_contents(base_path('Modules/ClinicalDocumentation/module.json')), true, 512, JSON_THROW_ON_ERROR);
        $consumer = collect($manifest['capabilities']['consumes'])->firstWhere('id', self::VIEWER_CAPABILITY);

        $this->assertSame('^1.0', $consumer['version']);
        $this->assertSame('sync', $consumer['mode']);
        $this->assertFalse($consumer['required']);
    }

    public function test_without_a_provider_the_viewer_is_unavailable(): void
    {
        $this->composeCareHistory(null);
        $port = app(CareHistoryViewerPort::class);

        $this->assertFalse($port->available());
        $this->assertNull($port->launchViewer(['authorization_id' => 'x']));
    }

    public function test_the_port_forwards_the_scoped_request_to_a_composed_provider(): void
    {
        $viewer = new ControlledCareHistoryViewer;
        $this->composeCareHistory($viewer);
        $port = app(CareHistoryViewerPort::class);

        $this->assertTrue($port->available());
        $this->assertSame('ready', $port->launchViewer(['authorization_id' => 'x'])['outcome']);
        $this->assertSame([['authorization_id' => 'x']], $viewer->requests);
    }
}
