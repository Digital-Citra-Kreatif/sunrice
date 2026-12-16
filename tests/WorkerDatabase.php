<?php

declare(strict_types=1);

namespace Sunrice\Tests;

use Illuminate\Foundation\Application;
use PDO;
use RuntimeException;

/**
 * Under `pest --parallel`, give each worker its own MySQL or PostgreSQL
 * database (`{database}_test_{token}`) so workers do not collide on
 * `migrate:fresh`, transactions or FULLTEXT truncates. SQLite `:memory:`
 * is already per-process; single-process runs keep the configured database.
 */
trait WorkerDatabase
{
    /** @var array<string, true> */
    private static array $preparedWorkerDatabases = [];

    /**
     * @param  Application  $app
     */
    protected function useWorkerDatabase($app): void
    {
        $token = $_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN');
        if (! is_scalar($token) || (string) $token === '') {
            return;
        }

        $safeToken = preg_replace('/[^a-zA-Z0-9_]/', '_', (string) $token);
        if (! is_string($safeToken) || $safeToken === '') {
            return;
        }

        $default = $app['config']->get('database.default');
        if (! is_string($default) || $default === '') {
            return;
        }

        $connection = $app['config']->get("database.connections.{$default}");
        if (! is_array($connection)) {
            return;
        }

        $driver = $connection['driver'] ?? null;
        $database = $connection['database'] ?? null;
        if (! is_string($driver) || ! is_string($database) || $database === '' || $database === ':memory:') {
            return;
        }

        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }

        $workerDatabase = "{$database}_test_{$safeToken}";
        $cacheKey = "{$driver}:{$workerDatabase}";

        if (! isset(self::$preparedWorkerDatabases[$cacheKey])) {
            self::ensureWorkerDatabaseExists($driver, $connection, $database, $workerDatabase);
            self::$preparedWorkerDatabases[$cacheKey] = true;
        }

        $app['config']->set("database.connections.{$default}.database", $workerDatabase);
    }

    /**
     * @param  array<string, mixed>  $connection
     */
    private static function ensureWorkerDatabaseExists(
        string $driver,
        array $connection,
        string $baseDatabase,
        string $workerDatabase,
    ): void {
        if (! preg_match('/^[a-zA-Z0-9_]+$/', $workerDatabase)) {
            throw new RuntimeException("Unsafe worker database name: {$workerDatabase}");
        }

        $rawHost = $connection['host'] ?? '127.0.0.1';
        $host = is_array($rawHost) ? (string) ($rawHost[0] ?? '127.0.0.1') : (is_scalar($rawHost) ? (string) $rawHost : '127.0.0.1');
        $port = is_scalar($connection['port'] ?? null) ? (string) $connection['port'] : ($driver === 'pgsql' ? '5432' : '3306');
        $username = is_scalar($connection['username'] ?? null) ? (string) $connection['username'] : '';
        $password = is_scalar($connection['password'] ?? null) ? (string) $connection['password'] : '';

        if ($driver === 'pgsql') {
            $dsn = "pgsql:host={$host};port={$port};dbname={$baseDatabase}";
            $pdo = new PDO($dsn, $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $stmt = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
            $stmt->execute([$workerDatabase]);
            if ($stmt->fetchColumn() === false) {
                $pdo->exec('CREATE DATABASE "'.$workerDatabase.'"');
            }

            return;
        }

        $dsn = "mysql:host={$host};port={$port}";
        $pdo = new PDO($dsn, $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE DATABASE IF NOT EXISTS `'.$workerDatabase.'`');
    }
}
