<?php

declare(strict_types=1);

use App\Config\DatabaseConfig;
use App\Database\ConnectionFactory;
use App\Import\Importer;
use App\Preview\PreviewStore;

require dirname(__DIR__) . '/vendor/autoload.php';

header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

try {
    $store = new PreviewStore(getenv('PREVIEW_DIR') ?: sys_get_temp_dir() . '/enrolment-previews');
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'POST' && $path === '/api/previews') {
        $file = $_FILES['file'] ?? [];
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (
            (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > ini_parse_quantity(ini_get('post_max_size'))
            || in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
        ) {
            throw new RuntimeException('Upload exceeds size limit', 413);
        }
        if (in_array($error, [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION], true)) {
            throw new RuntimeException('Upload storage failed');
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new RuntimeException('Expected a complete multipart file named file', 400);
        }
        $input = fopen($file['tmp_name'], 'rb');
        if (!$input) {
            throw new RuntimeException('Cannot read upload');
        }
        try {
            $db = (new ConnectionFactory(DatabaseConfig::fromArray(getenv())))->connect();
            $preview = $store->create($input, new Importer($db));
        } finally {
            fclose($input);
        }
        http_response_code(201);
        echo json_encode($preview->summary(), JSON_THROW_ON_ERROR);
    } elseif ($method === 'POST' && preg_match('#^/api/previews/([^/]+)/(apply|refresh)$#D', $path, $match)) {
        $preview = $store->open($match[1]);
        $importer = new Importer((new ConnectionFactory(DatabaseConfig::fromArray(getenv())))->connect());
        if ($match[2] === 'refresh') {
            $result = $store->refresh($preview, $importer)->summary();
            http_response_code(201);
        } else {
            try {
                $result = $preview->apply($importer);
            } catch (PDOException $error) {
                if ($error->getCode() !== '55P03') {
                    throw $error;
                }
                throw new RuntimeException('Import lock timed out. Retry this preview.', 503, $error);
            }
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } elseif ($method === 'GET' && preg_match('#^/api/previews/([^/]+)(/rejects\.csv)?$#D', $path, $match)) {
        $preview = $store->open($match[1]);
        if (isset($match[2])) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="rejects.csv"');
            $out = fopen('php://output', 'wb');
            foreach ($preview->rejects() as $fields) {
                fputcsv($out, $fields, escape: '', eol: "\r\n");
            }
        } else {
            $page = $preview->page($_GET);
            $rows = $page['rows'];
            unset($page['rows']);
            echo substr(json_encode($page, JSON_THROW_ON_ERROR), 0, -1), ',"rows":[';
            foreach ($rows as $index => $row) {
                echo $index ? ',' : '', json_encode($row, JSON_THROW_ON_ERROR);
            }
            echo ']}';
        }
    } else {
        throw new RuntimeException('Route not found', 404);
    }
} catch (Throwable $error) {
    if (headers_sent()) {
        error_log('Preview response interrupted');
        return;
    }
    $status = $error instanceof UnexpectedValueException ? 422 : $error->getCode();
    if (!in_array($status, [400, 404, 409, 410, 413, 422, 503], true)) {
        $status = 500;
        error_log('Preview failure: ' . $error::class . ' ' . $error->getCode());
    }
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($status);
    echo json_encode(['error' => $status === 500 ? 'Preview unavailable' : $error->getMessage()]);
}
