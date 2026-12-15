<?php

declare(strict_types=1);

namespace App\Database;

use App\Config\DatabaseConfig;
use PDO;

/**
 * Creates configured PostgreSQL PDO connections normalized to UTC.
 */
final readonly class ConnectionFactory
{
    public function __construct(
        private DatabaseConfig $config,
    ) {
    }

    public function connect(): PDO
    {
        $pdo = new PDO(
            $this->config->toPdoDsn(),
            $this->config->username,
            $this->config->password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );

        $pdo->exec("SET TIME ZONE 'UTC'");

        return $pdo;
    }
}
