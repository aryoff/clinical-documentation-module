<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Contract;

use Dotenv\Dotenv;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\ModuleUnderTest;

/** Real two-connection Postgres contention proofs for Diagnostic Result Evidence projection, isolated in a disposable database. */
#[Group('postgres-required')]
final class DiagnosticResultEvidenceConcurrencyTest extends TestCase
{
    public function test_independent_connections_serialize_duplicate_deliveries_conflicting_attributions_and_forked_corrections(): void
    {
        if (! ModuleUnderTest::isEnabled('ClinicalDocumentation')) {
            $this->markTestSkipped('ClinicalDocumentation is disabled.');
        }
        if (! is_file(dirname(__DIR__, 4).'/Modules/Diagnostics/module.json')) {
            $this->markTestSkipped('Diagnostics manifest is required to register diagnostic specialties.');
        }
        if (getenv('FORCE_SQLITE_MEMORY') === '1' || ! function_exists('pcntl_fork') || ! function_exists('posix_setsid')) {
            $this->markTestSkipped('Real Postgres, pcntl and POSIX sessions are required.');
        }

        $root = dirname(__DIR__, 4);
        $token = 'cd_evidence_'.bin2hex(random_bytes(10));
        $database = 'testing_test_'.$token;

        $environment = [];
        foreach (array_keys(Dotenv::createArrayBacked($root)->safeLoad()) as $name) {
            if ($name !== 'APP_KEY') {
                $environment[$name] = false;
            }
        }
        $testing = Dotenv::createArrayBacked($root, '.env.testing')->load();
        foreach (['DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD'] as $name) {
            $this->assertArrayHasKey($name, $testing);
            $environment[$name] = $testing[$name];
        }

        $environment = array_replace($environment, [
            'APP_ENV' => 'testing',
            'FORCE_SQLITE_MEMORY' => '0',
            'XDEBUG_MODE' => 'off',
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => $database,
            'DB_URL' => false,
            'DATABASE_URL' => false,
            'CD_EVIDENCE_CONCURRENCY_OWNER' => $token,
            'TEST_TOKEN' => $token,
            'LARAVEL_PARALLEL_TESTING' => false,
            'JOURNEY_COMPOSITION' => false,
            'MODULE_STATUSES_FILE' => getenv('MODULE_STATUSES_FILE') ?: $root.'/modules_statuses.json',
        ]);

        $maintenance = new PDO(
            'pgsql:host='.$testing['DB_HOST'].';port='.$testing['DB_PORT'].';dbname=postgres',
            $testing['DB_USERNAME'],
            $testing['DB_PASSWORD'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $maintenance->exec("SET lock_timeout = '5s'");
        $maintenance->exec("SET statement_timeout = '10s'");
        $maintenance->exec('CREATE DATABASE "'.$database.'"');

        $child = null;
        $process_id = null;

        try {
            $maintenance->exec('COMMENT ON DATABASE "'.$database.'" IS '.$maintenance->quote($token));
            $child = new Process([
                PHP_BINARY,
                '-r',
                'if (posix_setsid() === -1) { throw new RuntimeException("Could not isolate concurrency process group."); } pcntl_exec(PHP_BINARY, array_slice($argv, 1));',
                'vendor/bin/pest',
                'Modules/ClinicalDocumentation/tests/Support/DiagnosticResultEvidenceConcurrencyScenario.php',
                '--compact',
            ], $root, $environment, timeout: 120);
            $child->start();
            $process_id = $child->getPid();
            $child->wait();

            $this->assertSame(0, $child->getExitCode(), $child->getOutput().$child->getErrorOutput());
            $this->assertStringContainsString('3 passed', $child->getOutput());
        } finally {
            if ($process_id !== null) {
                posix_kill(-$process_id, SIGKILL);
            }
            if ($child?->isRunning()) {
                $child->stop(1, SIGKILL);
            }
            $ownership = $maintenance->prepare("SELECT shobj_description(oid, 'pg_database') FROM pg_database WHERE datname = ?");
            $ownership->execute([$database]);
            $this->assertSame($token, $ownership->fetchColumn(), 'Refusing to drop a database without this driver\'s ownership marker.');
            $maintenance->exec('DROP DATABASE "'.$database.'" WITH (FORCE)');
        }
    }
}
