<?php

namespace Tests\Feature\Profiles;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Two real PHP processes write interleaved revisions to the same SQLite file
 * at the same time. A single PHPUnit process cannot show this.
 */
#[Group('concurrency')]
class ConcurrentWritesTest extends TestCase
{
    private string $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = storage_path('framework/testing/concurrency-'.bin2hex(random_bytes(4)).'.sqlite');
        @mkdir(dirname($this->database), 0755, true);
        touch($this->database);
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->database.$suffix);
        }

        parent::tearDown();
    }

    public function test_two_processes_writing_revisions_at_once_end_on_the_newest(): void
    {
        $result = $this->race('safe');

        $this->assertSame(['likes' => 200000, 'revision' => 200, 'profiles' => 1], $result['final'],
            'the newest revision wins, with its own likes value');

        [$a, $b] = $result['writers'];
        $this->assertTrue($a['started_at'] < $b['finished_at'] && $b['started_at'] < $a['finished_at'],
            'the two writers ran at the same time');

        foreach ([$a, $b] as $writer) {
            $this->assertSame(95, array_sum($writer['outcomes']), 'every write produced an outcome');
            $this->assertArrayNotHasKey('revision_conflict', $writer['outcomes']);
        }
        $this->assertGreaterThan(0, ($a['outcomes']['stale'] ?? 0) + ($b['outcomes']['stale'] ?? 0),
            'older answers arrived after newer ones and were rejected');
    }

    /**
     * @return array{final: array, writers: list<array{started_at: float, finished_at: float, outcomes: array<string, int>}>}
     */
    private function race(string $handler): array
    {
        $this->runHelper(['setup']);

        $startAt = sprintf('%.3f', microtime(true) + 1.5);
        $odd = implode(',', range(11, 199, 2));   // 95 revisions
        $even = implode(',', range(12, 200, 2));  // 95 revisions

        $a = $this->helper(['write', $handler, $startAt, '1', $odd]);
        $b = $this->helper(['write', $handler, $startAt, '2', $even]);
        $a->start();
        $b->start();
        $a->wait();
        $b->wait();

        foreach ([$a, $b] as $process) {
            $this->assertTrue($process->isSuccessful(), 'writer failed: '.$process->getErrorOutput());
        }

        return [
            'final' => json_decode($this->runHelper(['show']), true),
            'writers' => [
                json_decode($a->getOutput(), true),
                json_decode($b->getOutput(), true),
            ],
        ];
    }

    private function helper(array $args): Process
    {
        return new Process(
            [PHP_BINARY, base_path('tests/Concurrency/writer.php'), ...$args],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $this->database,
                'CACHE_STORE' => 'array',
                'QUEUE_CONNECTION' => 'sync',
                'FANSAPI_KEY' => '',
            ],
            null,
            60,
        );
    }

    private function runHelper(array $args): string
    {
        $process = $this->helper($args);
        $process->mustRun();

        return $process->getOutput();
    }
}
