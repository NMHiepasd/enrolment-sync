<?php

declare(strict_types=1);

function checkBenchmark(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function verifyOutput(string $path): void
{
    $stream = fopen($path, 'rb');
    checkBenchmark(fread($stream, 9) === '{"rows":[', 'Invalid prefix');
    for ($line = 1; $line <= 200000; $line++) {
        $conflict = $line === 1 || $line === 200000;
        $action = $conflict ? 'conflict' : 'create';
        $reason = $conflict ? 'role_conflict_in_file' : 'ok';
        $expected = ($line === 1 ? '' : ',') . json_encode(compact('line', 'action', 'reason'));
        checkBenchmark(fread($stream, strlen($expected)) === $expected, "Mismatch at record $line");
    }
    checkBenchmark(stream_get_contents($stream) === "]}\n", 'Unexpected trailing bytes');
    fclose($stream);
}

function measureImport(string $dir, array $env, bool $dry): void
{
    $cmd = [
        PHP_BINARY, '-d', 'memory_limit=128M', '-d', "auto_prepend_file=$dir/probe.php",
        'bin/sync', 'import', '--file', "$dir/input.csv", '--format=json',
    ];
    if ($dry) {
        $cmd[] = '--dry-run';
    }
    $start = hrtime(true);
    $child = proc_open($cmd, [1 => ['file', "$dir/out", 'w']], $pipes, dirname(__DIR__), $env);
    $peak = 0;
    // SQLite unlinks its temporary files on open. Sample their live descriptors on Linux.
    while (($status = proc_get_status($child))['running']) {
        clearstatcache();
        $bytes = 0;
        foreach (glob("/proc/{$status['pid']}/fd/*") as $fd) {
            if (str_starts_with((string) @readlink($fd), "$dir/tmp/")) {
                $bytes += (int) @filesize($fd);
            }
        }
        $peak = max($peak, $bytes);
        usleep(50000);
    }
    proc_close($child);
    $seconds = (hrtime(true) - $start) / 1e9;
    checkBenchmark($status['exitcode'] === 0, 'CLI failed');
    checkBenchmark(scandir("$dir/tmp") === ['.', '..'], 'Temporary files remain');
    verifyOutput("$dir/out");
    printf(
        "%s %.3fs PHP peak %d bytes sampled temporary peak %d bytes output %d bytes\n",
        $dry ? 'dry' : 'apply',
        $seconds,
        file_get_contents("$dir/peak"),
        $peak,
        filesize("$dir/out")
    );
    unlink("$dir/peak");
}
