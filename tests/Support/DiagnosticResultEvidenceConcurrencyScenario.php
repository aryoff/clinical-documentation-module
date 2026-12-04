<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Support;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/** Explicit child entry point, deliberately outside PHPUnit's *Test.php discovery. */
final class DiagnosticResultEvidenceConcurrencyScenarioTest extends TestCase
{
    use RegistersDiagnosticSpecialties;

    private string $patient;

    private string $actor;

    protected function setUpTraits()
    {
        $owner = getenv('CD_EVIDENCE_CONCURRENCY_OWNER');
        $expected = 'testing_test_'.$owner;
        $this->assertMatchesRegularExpression('/^cd_evidence_[a-f0-9]{20}$/', (string) $owner, 'Run through DiagnosticResultEvidenceConcurrencyTest.');
        $this->assertSame('testing', app()->environment());
        $this->assertSame('pgsql', config('database.default'));
        $configuration = config('database.connections.pgsql');
        $this->assertEmpty($configuration['url'] ?? null, 'A URL must not override the owned database.');
        $this->assertSame($expected, $configuration['database'], 'Refusing migrations outside the exact owned database.');
        $ownership = DB::selectOne("select current_database() as name, shobj_description(oid, 'pg_database') as owner from pg_database where datname = current_database()");
        $this->assertSame($expected, $ownership->name);
        $this->assertSame($owner, $ownership->owner, 'The outer driver must own this database before any migration.');

        $this->migrateDatabases();
        $this->app[Kernel::class]->setArtisan(null);
        RefreshDatabaseState::$migrated = true;

        return parent::setUpTraits();
    }

    public function beginDatabaseTransaction(): void
    {
        // Committed fixtures must be visible across independent Postgres connections.
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->patient = (string) Str::uuid();
        $this->actor = (string) User::factory()->create()->id;
        $this->registerSpecialties(['waveform']);
    }

    /** @return array<string, mixed> */
    private function command(string $reference, array $overrides = []): array
    {
        return array_merge([
            'patient_id' => $this->patient,
            'registration_id' => (string) Str::uuid(),
            'source_owner' => 'waveform',
            'result_reference_id' => $reference,
            'source_version' => 1,
            'coding_system' => 'LOINC',
            'code' => '11524-6',
            'display' => 'ECG study',
            'summary' => 'Sinus rhythm.',
            'observed_at' => now()->subMinute()->toIso8601String(),
        ], $overrides);
    }

    public function test_two_connections_racing_on_the_same_source_version_produce_one_projection_and_return_the_winner(): void
    {
        $command = $this->command((string) Str::uuid());

        [$winner, $contender, $waited] = $this->runContendingPair(
            fn (): array => app(ActiveClinicalRecordContract::class)->recordDiagnosticResultEvidence($command, $this->actor),
            fn (): array => app(ActiveClinicalRecordContract::class)->recordDiagnosticResultEvidence($command, $this->actor),
        );

        $this->assertTrue($waited, 'The second Postgres connection was never observed waiting on the first transaction.');
        $this->assertTrue($winner['ok']);
        $this->assertTrue($winner['result']['recorded']);
        $this->assertTrue($contender['ok']);
        $this->assertFalse($contender['result']['recorded']);
        $this->assertSame($winner['result']['evidence_id'], $contender['result']['evidence_id']);
        $this->assertSame(1, DiagnosticResultEvidence::query()->count());
    }

    public function test_a_competing_connection_with_conflicting_attribution_is_refused_after_the_winner_commits(): void
    {
        $reference = (string) Str::uuid();
        $first = $this->command($reference);
        $conflicting = array_merge($first, ['patient_id' => (string) Str::uuid()]);

        [$winner, $contender, $waited] = $this->runContendingPair(
            fn (): array => app(ActiveClinicalRecordContract::class)->recordDiagnosticResultEvidence($first, $this->actor),
            fn (): array => app(ActiveClinicalRecordContract::class)->recordDiagnosticResultEvidence($conflicting, $this->actor),
        );

        $this->assertTrue($waited, 'The conflicting connection was never observed waiting on the winner transaction.');
        $this->assertTrue($winner['ok']);
        $this->assertTrue($winner['result']['recorded']);
        $this->assertFalse($contender['ok']);
        $this->assertSame(InvalidArgumentException::class, $contender['exception']);
        $this->assertSame(1, DiagnosticResultEvidence::query()->count());
        $this->assertSame($this->patient, DiagnosticResultEvidence::query()->sole()->patient_id);
    }

    public function test_two_connections_racing_to_supersede_the_same_predecessor_keep_a_single_unforked_lineage(): void
    {
        $v1 = (string) Str::uuid();
        app(ActiveClinicalRecordContract::class)->recordDiagnosticResultEvidence($this->command($v1), $this->actor);

        $v2 = $this->command((string) Str::uuid(), ['source_version' => 2, 'supersedes_result_reference_id' => $v1]);
        $v3 = $this->command((string) Str::uuid(), ['source_version' => 2, 'supersedes_result_reference_id' => $v1]);

        [$winner, $contender, $waited] = $this->runContendingPair(
            fn (): array => app(ActiveClinicalRecordContract::class)->recordDiagnosticResultEvidence($v2, $this->actor),
            fn (): array => app(ActiveClinicalRecordContract::class)->recordDiagnosticResultEvidence($v3, $this->actor),
        );

        $this->assertTrue($waited, 'The competing correction was never observed waiting on the unique predecessor index.');
        $this->assertTrue($winner['ok']);
        $this->assertTrue($winner['result']['recorded']);
        $this->assertFalse($contender['ok']);
        $this->assertSame(InvalidArgumentException::class, $contender['exception']);
        $this->assertSame(2, DiagnosticResultEvidence::query()->count());
        $this->assertSame(1, DiagnosticResultEvidence::query()->where('supersedes_result_reference_id', $v1)->count());
    }

    /**
     * Runs `$holder` inside an open transaction on connection A, starts `$contender` on connection B,
     * waits until Postgres `pg_stat_activity` observes connection B blocked on a transaction/tuple lock,
     * then commits connection A and collects both outcomes.
     *
     * @param  callable(): array<string, mixed>  $holder
     * @param  callable(): array<string, mixed>  $contender
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool}
     */
    private function runContendingPair(callable $holder, callable $contender): array
    {
        $child_a = $this->spawn(function ($socket) use ($holder): void {
            DB::beginTransaction();
            $result = $holder();
            $this->send($socket, ['held' => true]);
            $go = $this->receive($socket);
            if (($go['commit'] ?? false) !== true) {
                DB::rollBack();

                throw new RuntimeException('Expected commit signal.');
            }
            DB::commit();
            $this->send($socket, ['ok' => true, 'result' => $result]);
        });

        $child_b = null;
        try {
            $ready = $this->receive($child_a['socket']);
            $this->assertTrue($ready['held'] ?? false, 'Holder did not reach uncommitted insert state.');

            $child_b = $this->spawn(function ($socket) use ($contender): void {
                $backend_pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
                $this->send($socket, ['backend_pid' => $backend_pid]);
                try {
                    $result = $contender();
                    $this->send($socket, ['ok' => true, 'result' => $result]);
                } catch (Throwable $exception) {
                    $this->send($socket, ['ok' => false, 'exception' => get_class($exception), 'message' => $exception->getMessage()]);
                }
            });

            $contender_info = $this->receive($child_b['socket']);
            $contender_backend_pid = (int) ($contender_info['backend_pid'] ?? 0);
            $this->assertGreaterThan(0, $contender_backend_pid);

            $waited = false;
            $deadline = microtime(true) + 10.0;
            while (microtime(true) < $deadline) {
                DB::select('select pg_stat_clear_snapshot()');
                $waited = DB::table('pg_stat_activity')
                    ->where('pid', $contender_backend_pid)
                    ->where('wait_event_type', 'Lock')
                    ->whereIn('wait_event', ['transactionid', 'tuple'])
                    ->exists();
                if ($waited) {
                    break;
                }
                usleep(25_000);
            }

            $this->send($child_a['socket'], ['commit' => true]);
            $winner_outcome = $this->receive($child_a['socket']);
            $contender_outcome = $this->receive($child_b['socket']);

            $this->reap($child_a);
            $this->reap($child_b);

            return [$winner_outcome, $contender_outcome, $waited];
        } finally {
            $this->stop($child_a);
            if ($child_b !== null) {
                $this->stop($child_b);
            }
        }
    }

    /**
     * @param  callable(resource): void  $work
     * @return array{pid: int, socket: resource}
     */
    private function spawn(callable $work): array
    {
        foreach (array_keys(DB::getConnections()) as $name) {
            DB::purge($name);
        }

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($sockets === false) {
            throw new RuntimeException('Could not allocate IPC socket pair.');
        }

        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($sockets[0]);
            fclose($sockets[1]);

            throw new RuntimeException('Could not fork concurrency process.');
        }

        if ($pid === 0) {
            fclose($sockets[0]);
            $status = 0;
            try {
                DB::statement("SET lock_timeout = '15s'");
                DB::statement("SET statement_timeout = '20s'");
                $work($sockets[1]);
            } catch (Throwable $failure) {
                $this->send($sockets[1], ['error' => get_class($failure).': '.$failure->getMessage()]);
                $status = 1;
            }
            DB::disconnect();
            fclose($sockets[1]);
            pcntl_exec('/bin/sh', ['-c', 'exit '.$status]);
            exit(99);
        }

        fclose($sockets[1]);

        return ['pid' => $pid, 'socket' => $sockets[0]];
    }

    /**
     * @param  resource  $socket
     * @param  array<string, mixed>  $message
     */
    private function send($socket, array $message): void
    {
        stream_set_timeout($socket, 5);
        $encoded = json_encode($message, JSON_THROW_ON_ERROR)."\n";
        $offset = 0;
        while ($offset < strlen($encoded)) {
            $written = fwrite($socket, substr($encoded, $offset));
            if ($written === false || $written === 0 || stream_get_meta_data($socket)['timed_out']) {
                throw new RuntimeException('Could not write concurrency IPC message.');
            }
            $offset += $written;
        }
    }

    /**
     * @param  resource  $socket
     * @return array<string, mixed>
     */
    private function receive($socket): array
    {
        $read = [$socket];
        $write = $except = [];
        if (stream_select($read, $write, $except, 20) !== 1) {
            throw new RuntimeException('Timed out waiting for concurrency child.');
        }
        stream_set_timeout($socket, 5);
        $line = fgets($socket, 65_536);
        if ($line === false || ! str_ends_with($line, "\n")) {
            throw new RuntimeException('Concurrency child closed without a complete JSON line.');
        }
        $decoded = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('Invalid concurrency IPC payload.');
        }
        if (isset($decoded['error'])) {
            throw new RuntimeException($decoded['error']);
        }

        return $decoded;
    }

    /** @param array{pid: int, socket: resource} $child */
    private function reap(array $child): void
    {
        $deadline = microtime(true) + 5.0;
        do {
            $waited = pcntl_waitpid($child['pid'], $status, WNOHANG);
            if ($waited === $child['pid']) {
                $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'Concurrency child exited abnormally: '.$status);

                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('Concurrency child did not exit in time.');
    }

    /** @param array{pid: int, socket: resource} $child */
    private function stop(array $child): void
    {
        if (pcntl_waitpid($child['pid'], $status, WNOHANG) === 0) {
            posix_kill($child['pid'], SIGKILL);
            pcntl_waitpid($child['pid'], $status);
        }
        if (is_resource($child['socket'])) {
            fclose($child['socket']);
        }
    }
}
