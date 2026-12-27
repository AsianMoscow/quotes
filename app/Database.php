<?php

declare(strict_types=1);

namespace Quotes;

use PDO;
use RuntimeException;
use Throwable;

final class Database
{
    public readonly PDO $pdo;

    public function __construct(string $path)
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Не удалось создать каталог базы данных: ' . $dir);
        }

        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = 3000');
    }

    public static function enableWal(PDO $pdo): string
    {
        $mode = $pdo->query('PRAGMA journal_mode = WAL')->fetchColumn();
        return is_string($mode) ? strtolower($mode) : '';
    }

    /**
     * Применяет миграции по возрастанию номера. Повторный запуск безопасен.
     *
     * @return array{applied: list<int>, skipped: list<int>, wal: string}
     */
    public function migrate(string $migrationsDir, ?int $targetVersion = null): array
    {
        $wal = self::enableWal($this->pdo);
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            version INTEGER PRIMARY KEY,
            applied_at TEXT NOT NULL
        )');

        $applied = array_map('intval', $this->pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
        $files = glob(rtrim($migrationsDir, '/') . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        $done = [];
        $skipped = [];

        foreach ($files as $file) {
            $base = basename($file);
            if (!preg_match('/^(\d+)_.+\.sql$/', $base, $m)) {
                throw new RuntimeException('Некорректное имя миграции: ' . $base);
            }
            $version = (int) $m[1];
            if ($targetVersion !== null && $version > $targetVersion) {
                continue;
            }
            if (in_array($version, $applied, true)) {
                $skipped[] = $version;
                continue;
            }

            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException('Не удалось прочитать миграцию: ' . $file);
            }

            $this->pdo->exec('BEGIN IMMEDIATE');
            try {
                $this->pdo->exec($sql);
                $stmt = $this->pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)');
                $stmt->execute([$version, gmdate('Y-m-d H:i:s')]);
                $this->pdo->exec('COMMIT');
                $done[] = $version;
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->exec('ROLLBACK');
                }
                throw new RuntimeException('Ошибка миграции ' . $base . ': ' . $e->getMessage(), 0, $e);
            }
        }

        return ['applied' => $done, 'skipped' => $skipped, 'wal' => $wal];
    }
}
