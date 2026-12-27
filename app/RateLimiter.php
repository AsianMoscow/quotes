<?php

declare(strict_types=1);

namespace Quotes;

use PDO;

final class RateLimiter
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Атомарно увеличивает счётчик фиксированного окна и сообщает, разрешено ли действие.
     * Должен вызываться внутри транзакции BEGIN IMMEDIATE, если решение влияет на запись.
     *
     * @return array{allowed: bool, retry_after: int, count: int}
     */
    public function consume(string $bucket, string $action, int $limit, int $window, int $now): array
    {
        $limit = max(1, $limit);
        $window = max(1, $window);
        $cutoff = $now - $window;

        // Удаляем только истёкшие окна этого действия, не затрагивая окна с другим периодом.
        $cleanup = $this->pdo->prepare('DELETE FROM rate_limits WHERE action = ? AND window_start <= ?');
        $cleanup->execute([$action, $cutoff]);

        $stmt = $this->pdo->prepare(
            'INSERT INTO rate_limits (bucket, action, window_start, count)
             VALUES (:bucket, :action, :now1, 1)
             ON CONFLICT(bucket, action) DO UPDATE SET
                count = CASE WHEN rate_limits.window_start <= :cutoff THEN 1 ELSE rate_limits.count + 1 END,
                window_start = CASE WHEN rate_limits.window_start <= :cutoff THEN :now2 ELSE rate_limits.window_start END
             RETURNING window_start, count'
        );
        $stmt->execute([
            ':bucket' => $bucket,
            ':action' => $action,
            ':now1' => $now,
            ':cutoff' => $cutoff,
            ':now2' => $now,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $count = (int) ($row['count'] ?? 1);
        $start = (int) ($row['window_start'] ?? $now);

        return [
            'allowed' => $count <= $limit,
            'retry_after' => max(1, $start + $window - $now),
            'count' => $count,
        ];
    }
}
