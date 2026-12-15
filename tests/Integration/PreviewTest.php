<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Config\DatabaseConfig;
use App\Database\ConnectionFactory;
use App\Database\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class PreviewTest extends TestCase
{
    private PDO $db;
    private string $schema;
    private string $dir;
    private string $url;
    private mixed $server;

    protected function setUp(): void
    {
        $this->db = (new ConnectionFactory(DatabaseConfig::fromArray(getenv())))->connect();
        $this->schema = 'preview_' . bin2hex(random_bytes(8));
        $this->db->exec("CREATE SCHEMA $this->schema; SET search_path TO $this->schema");
        (new SchemaManager($this->db))->createSchema();
        $this->dir = sys_get_temp_dir() . '/' . $this->schema;
        mkdir($this->dir, 0700);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->url = "http://$address/api/previews";
        $this->server = proc_open(
            [PHP_BINARY, '-S', $address, '-t', 'public', 'public/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', "$this->dir/log", 'w']],
            $pipes,
            dirname(__DIR__, 2),
            ['PGOPTIONS' => "-c search_path=$this->schema", 'PREVIEW_DIR' => $this->dir] + getenv()
        );
        // Retry startup only. A 503 from apply must reach the caller without an automatic retry.
        $deadline = microtime(true) + 5;
        do {
            $probe = @stream_socket_client("tcp://$address", timeout: 0.2);
            if ($probe) {
                fclose($probe);
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        self::fail(file_get_contents("$this->dir/log"));
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        foreach (glob("$this->dir/*") as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        $this->db->exec("DROP SCHEMA $this->schema CASCADE");
    }

    private function request(string $path, int $status = 200, array $options = []): array
    {
        $child = proc_open(
            ['curl', '-sS', '-w', '%{http_code}',
                '-o', "$this->dir/body", ...$options, $this->url . $path],
            [1 => ['pipe', 'w'], 2 => ['file', "$this->dir/log", 'a']],
            $pipes
        );
        $code = stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($child), file_get_contents("$this->dir/log"));
        $body = file_get_contents("$this->dir/body");
        self::assertSame($status, (int) $code, substr($body, 0, 400));
        if (str_ends_with($path, '.csv') && $status === 200) {
            $csv = fopen("$this->dir/body", 'rb');
            $rows = [];
            while ($row = fgetcsv($csv, escape: '')) {
                $rows[] = $row;
            }
            return $rows;
        }
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    private function upload(int $status = 201): array
    {
        return $this->request('', $status, ['-F', "file=@$this->dir/input"]);
    }

    public function testSamplePagesAndExpiry(): void
    {
        copy(__DIR__ . '/../../sample/enrolments_sample.csv', "$this->dir/input");
        $result = $this->upload();
        $id = $result['preview_id'];
        self::assertSame(36, $result['total']);
        $counts = ['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2];
        self::assertSame($counts, $result['summary']);
        $page = $this->request("/$id?action=conflict&page=2&page_size=1");
        self::assertSame(2, $page['matched']);
        self::assertSame([16], array_column($page['rows'], 'line'));
        self::assertSame('user15@example.com', $page['rows'][0]['normalized']['email']);
        self::assertSame([5], array_column($this->request("/$id?reason=invalid_email")['rows'], 'line'));
        self::assertSame(0, $this->request("/$id?action=create&reason=invalid_email")['matched']);
        $this->request("/$id?page_size=101", 400);
        $this->request("/$id?action=bogus", 400);
        $this->request('/unknown', 404);
        $rejects = $this->request("/$id/rejects.csv");
        self::assertSame(['5', '10', '15', '16'], array_column(array_slice($rejects, 1), 10));
        self::assertSame(0, $this->db->query('SELECT count(*) FROM enrolments')->fetchColumn());
        $expired = '1000000000-' . bin2hex(random_bytes(16));
        rename("$this->dir/$id.sqlite", "$this->dir/$expired.sqlite");
        $this->request("/$expired", 410);
        self::assertFileDoesNotExist("$this->dir/$expired.sqlite");
        $this->request("/$expired/rejects.csv", 410);
        $this->post($expired, 'apply', 410);
        $this->post($expired, 'refresh', 410);
    }

    private function post(string $id, string $operation, int $status = 200): array
    {
        return $this->request("/$id/$operation", $status, ['-X', 'POST']);
    }

    private function seed(string $email): void
    {
        $this->db->prepare("INSERT INTO enrolments
            (email,course_code,first_name,last_name,role,status,starts_at,ends_at,source_updated_at)
            VALUES (?, 'PHY210','Stored','Name','teacher','active',now(),now(),'2025-01-01')")->execute([$email]);
    }

    public function testRefreshCannotReplaceAnotherTabsSnapshot(): void
    {
        $this->seed('user1@example.com');
        copy(__DIR__ . '/../../sample/enrolments_sample.csv', "$this->dir/input");
        $a = $this->upload()['preview_id'];
        unlink("$this->dir/input");
        $this->db->exec("UPDATE enrolments SET first_name = 'Changed'");
        $b = $this->post($a, 'refresh', 201)['preview_id'];
        self::assertNotSame($a, $b);
        foreach ([[$a, 'Stored'], [$b, 'Changed']] as [$id, $name]) {
            $first = $this->request("/$id")['rows'][0];
            $actual = [$first['action'], $first['reason'], $first['before']['first_name']];
            self::assertSame(['update', 'ok', $name], $actual);
        }
        $this->post($a, 'apply', 409);
        $stored = $this->db->query('SELECT first_name FROM enrolments')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['Changed'], $stored);
        $this->seed('outside@example.com');
        $result = $this->post($b, 'apply');
        self::assertSame($b, $result['preview_id']);
        self::assertSame(31, $result['summary']['create']);
        self::assertSame(1, $result['summary']['update']);
        $names = $this->db->query('SELECT email, first_name FROM enrolments')->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertCount(33, $names);
        self::assertSame('Linh', $names['user1@example.com']);
        self::assertSame('Stored', $names['outside@example.com']);
        $this->post($b, 'apply', 409);
        $fresh = $this->post($b, 'refresh', 201);
        self::assertSame(32, $fresh['summary']['unchanged']);
        self::assertSame($fresh, $this->post($fresh['preview_id'], 'apply'));
    }

    public function testNewKeyInSecondBatchRollsBackFirstBatch(): void
    {
        [$header, $row] = file(__DIR__ . '/../../sample/enrolments_sample.csv');
        $csv = $header;
        for ($i = 1; $i <= 501; $i++) {
            $csv .= str_replace('user1@', "user$i@", $row);
        }
        file_put_contents("$this->dir/input", $csv);
        $id = $this->upload()['preview_id'];
        $this->seed('user501@example.com');
        $this->post($id, 'apply', 409);
        $rows = $this->db->query('SELECT email, first_name FROM enrolments')->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame(['user501@example.com' => 'Stored'], $rows);
    }

    public function testApplyTimeoutAndExplicitRetry(): void
    {
        copy(__DIR__ . '/../../sample/enrolments_sample.csv', "$this->dir/input");
        $result = $this->upload();
        $this->db->beginTransaction();
        try {
            $this->db->exec("SELECT pg_advisory_xact_lock(hashtext('enrolments.import'))");
            $this->post($result['preview_id'], 'apply', 503);
            self::assertSame(0, $this->db->query('SELECT count(*) FROM enrolments')->fetchColumn());
        } finally {
            $this->db->rollBack();
        }
        self::assertSame($result, $this->post($result['preview_id'], 'apply'));
        self::assertSame(32, $this->db->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    public function testFrozenSnapshotAndOriginalRejectFields(): void
    {
        [$header, $first] = file(__DIR__ . '/../../sample/enrolments_sample.csv');
        $this->db->exec("INSERT INTO enrolments
            (email,course_code,first_name,last_name,role,status,starts_at,ends_at,source_updated_at)
            VALUES ('user1@example.com','PHY210','Stored','Name','student','active',now(),now(),'2027-01-01')");
        $row = rtrim($first) . "\"one,\ntwo\",x,y,z,w\n";
        $csv = trim($header) . ",Line,action,reason,detail\n" . $row . str_replace('2026-02', '2026-01', $row);
        file_put_contents("$this->dir/input", $csv);
        $id = $this->upload()['preview_id'];
        $this->db->exec("UPDATE enrolments SET first_name = 'Changed'");
        $page = $this->request("/$id?reason=stale_source");
        self::assertSame('Stored', $page['rows'][0]['before']['first_name']);
        self::assertSame(2, $page['matched']);
        [$head, $a, $b] = $this->request("/$id/rejects.csv");
        self::assertCount(18, array_unique(array_map('strtolower', $head)));
        self::assertSame(str_getcsv(trim($row), escape: ''), array_slice($a, 0, 14));
        self::assertStringContainsString('stored', $a[17]);
        self::assertStringContainsString('file', $b[17]);
        $this->post($id, 'apply', 409);
        $next = $this->post($id, 'refresh', 201);
        $this->db->exec('DELETE FROM enrolments');
        $this->post($next['preview_id'], 'apply', 409);
        self::assertSame(0, $this->db->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    public function testFileErrors(): void
    {
        $this->request('', 400, ['-X', 'POST']);
        file_put_contents("$this->dir/input", "wrong,header\n");
        $this->upload(422);
        file_put_contents("$this->dir/input", str_repeat('x', 1048577));
        self::assertStringContainsString('1 MiB', $this->upload(422)['error']);
        self::assertSame([], glob("$this->dir/*.sqlite*"));
    }

    public function testRealUploadLimitsAndLargePreview(): void
    {
        if (!getenv('HTTP_LOAD_TEST')) {
            self::markTestSkipped('Set HTTP_LOAD_TEST=1 to exercise large uploads.');
            return;
        }
        foreach ([101, 106] as $size) {
            $file = fopen("$this->dir/input", 'wb');
            ftruncate($file, $size * 1024 * 1024);
            fclose($file);
            $this->upload(413);
        }
        [$header, $row] = file(__DIR__ . '/../../sample/enrolments_sample.csv');
        $file = fopen("$this->dir/input", 'wb');
        fwrite($file, $header);
        for ($i = 1; $i < 200000; $i++) {
            fwrite($file, str_replace('user1@', "user$i@", $row));
        }
        fwrite($file, str_replace('student', 'teacher', $row));
        fclose($file);
        $result = $this->upload();
        $id = $result['preview_id'];
        self::assertSame(200000, $result['total']);
        self::assertSame(199998, $result['summary']['create']);
        $last = $this->request("/$id?page_size=100&page=2000");
        self::assertSame(range(199901, 200000), array_column($last['rows'], 'line'));
        self::assertSame([1, 200000], array_column($this->request("/$id?action=conflict")['rows'], 'line'));
        self::assertCount(3, $this->request("/$id/rejects.csv"));
        self::assertSame(0, $this->db->query('SELECT count(*) FROM enrolments')->fetchColumn());
        $fresh = $this->post($id, 'refresh', 201);
        self::assertSame($result['summary'], $fresh['summary']);
        self::assertSame($fresh, $this->post($fresh['preview_id'], 'apply'));
        self::assertSame(199998, $this->db->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }
}
