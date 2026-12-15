<?php

declare(strict_types=1);

use App\Config\DatabaseConfig;
use App\Database\ConnectionFactory;
use App\Database\SchemaManager;

require dirname(__DIR__) . '/vendor/autoload.php';

require __DIR__ . '/BenchmarkFunctions.php';

$db = (new ConnectionFactory(DatabaseConfig::fromArray(getenv())))->connect();
$schema = 'bench_' . bin2hex(random_bytes(8));
$dir = sys_get_temp_dir() . "/$schema";
mkdir("$dir/tmp", 0700, true);
$db->exec("CREATE SCHEMA $schema; SET search_path TO $schema");
try {
    (new SchemaManager($db))->createSchema();
    $env = ['PGOPTIONS' => "-c search_path=$schema", 'TMPDIR' => "$dir/tmp", 'SQLITE_TMPDIR' => "$dir/tmp"] + getenv();
    file_put_contents("$dir/probe.php", <<<'PHP'
        <?php
        register_shutdown_function(fn() => file_put_contents(__DIR__ . '/peak', memory_get_peak_usage(true)));
        PHP);
    $csv = fopen("$dir/input.csv", 'wb');
    [$header, $row] = file(__DIR__ . '/../sample/enrolments_sample.csv');
    fwrite($csv, $header);
    for ($i = 1; $i < 200000; $i++) {
        fwrite($csv, str_replace('user1@', "user$i@", $row));
    }
    fwrite($csv, str_replace('student', 'teacher', $row));
    fclose($csv);
    $version = $db->getAttribute(PDO::ATTR_SERVER_VERSION);
    printf("PHP %s PostgreSQL %s input %d bytes\n", PHP_VERSION, $version, filesize("$dir/input.csv"));
    measureImport($dir, $env, true);
    checkBenchmark((int) $db->query('SELECT count(*) FROM enrolments')->fetchColumn() === 0, 'Dry run wrote rows');
    measureImport($dir, $env, false);
    $count = $db->query("SELECT count(*) FROM enrolments WHERE email <> 'user1@example.com'")->fetchColumn();
    $total = $db->query('SELECT count(*) FROM enrolments')->fetchColumn();
    checkBenchmark($count === 199998 && $total === 199998, 'Wrong final state');
} finally {
    $db->exec("DROP SCHEMA $schema CASCADE");
    foreach (glob("$dir/*") as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir("$dir/tmp");
    rmdir($dir);
}
