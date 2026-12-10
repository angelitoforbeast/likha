<?php

namespace Tests\Feature\SiteRead;

/**
 * Starts several app processes at the same instant against one temporary sqlite file (database + "database" cache
 * store), so atomic add(), increment() and the wanted lock are tested across processes, as two web servers would be.
 */
trait RunsRaceChildren
{
    private ?string $raceDb = null;

    protected function raceSetup(string $actors): void
    {
        $this->raceDb = tempnam(sys_get_temp_dir(), 'site357') . '.sqlite';
        touch($this->raceDb);
        $this->runChild('setup', ['actors' => $actors]);
    }

    protected function tearDown(): void
    {
        if ($this->raceDb !== null) {
            foreach ([$this->raceDb, $this->raceDb . '-wal', $this->raceDb . '-shm'] as $f) @unlink($f);
        }
        parent::tearDown();
    }

    /** One child, waited for. */
    protected function runChild(string $mode, array $payload): mixed
    {
        return $this->race($mode, [$payload])[0];
    }

    /**
     * One child per payload, all released at the same moment; returns each child's decoded output, in order.
     * @return array<int, mixed>
     */
    protected function race(string $mode, array $payloads): array
    {
        $php = PHP_BINARY;
        $start = (string) (microtime(true) + 2.5 + 0.4 * count($payloads));
        $procs = [];
        foreach ($payloads as $i => $payload) {
            $cmd = [$php, '-d', 'memory_limit=512M', base_path('tests/Feature/SiteRead/Fixtures/race_child.php'), base_path(), $this->raceDb, $start, $mode, json_encode($payload)];
            $env = ['APP_ENV' => 'testing', 'APP_KEY' => 'base64:VVvUiS3qw3zt5eRUlZFUn/3twiQXv9WDMBv373TmXjg=', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->raceDb, 'APP_COMPANY' => 'likha',
                'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array', 'TELESCOPE_ENABLED' => 'false', 'PULSE_ENABLED' => 'false',
                'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows', 'TEMP' => sys_get_temp_dir(), 'TMP' => sys_get_temp_dir(), 'PATH' => getenv('PATH'), 'RACE_LOG' => 'stderr'];
            // stderr goes to a file: a child writing a long error to a full stderr pipe would wait forever while this
            // process waits for its stdout.
            $errFile = tempnam(sys_get_temp_dir(), 'site357err');
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($p);
            $procs[$i] = [$p, $pipes, $errFile];
        }
        $out = [];
        foreach ($procs as $i => [$p, $pipes, $errFile]) {
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($p);
            $stderr = (string) @file_get_contents($errFile);
            @unlink($errFile);
            $lines = array_values(array_filter(explode("\n", trim($stdout))));
            $decoded = $lines ? json_decode(end($lines), true) : null;
            $this->assertNotNull($decoded, "child $i: " . mb_substr($stdout . $stderr, 0, 2000));
            $out[$i] = $decoded;
            if (getenv('RACE_DEBUG')) fwrite(STDERR, "child $i: " . $stderr . "\n");
        }

        return $out;
    }
}
