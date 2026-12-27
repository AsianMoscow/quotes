<?php

declare(strict_types=1);

namespace Quotes;

use PDO;
use Throwable;

final class ModerationService
{
    public const FILTERS = ['review', 'hidden', 'public', 'all'];
    public const ACTIONS = ['restore', 'reject', 'hide'];
    public const STATUSES = ['public', 'review', 'hidden'];
    public const NOTE_MAX = 500;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function decide(int $adminId, int $quoteId, string $expectedStatus, int $expectedRound, string $action, string $note): array
    {
        $note = trim($note);
        if ($note === '') {
            throw new ValidationException(['note' => 'Добавьте заметку к решению.']);
        }
        if (mb_strlen($note, 'UTF-8') > self::NOTE_MAX) {
            throw new ValidationException(['note' => 'Заметка не должна быть длиннее ' . self::NOTE_MAX . ' символов.']);
        }
        if (!in_array($action, self::ACTIONS, true)) {
            throw new ValidationException(['action' => 'Неизвестное действие модерации.']);
        }
        if (!in_array($expectedStatus, self::STATUSES, true)) {
            throw new ValidationException(['expected_status' => 'Некорректный ожидаемый статус.']);
        }
        if ($expectedRound < 1) {
            throw new ValidationException(['expected_round' => 'Некорректный ожидаемый раунд.']);
        }

        $nowUtc = $this->clock->utc();

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $this->pdo->prepare('SELECT id, status, round FROM quotes WHERE id = ?');
            $stmt->execute([$quoteId]);
            $quote = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!is_array($quote)) {
                throw new NotFoundException();
            }

            $currentStatus = (string) $quote['status'];
            $currentRound = (int) $quote['round'];

            if ($currentStatus !== $expectedStatus || $currentRound !== $expectedRound) {
                throw new ConflictException('moderation_conflict', 'Цитата уже изменена другим модератором. Обновите страницу.');
            }

            $newStatus = $currentStatus;
            $newRound = $currentRound;
            if ($action === 'restore') {
                if (!in_array($currentStatus, ['review', 'hidden'], true)) {
                    throw new ConflictException('moderation_conflict', 'Эту цитату сейчас нельзя восстановить. Обновите страницу.');
                }
                $newStatus = 'public';
                $newRound = $currentRound + 1;
            } elseif ($action === 'reject') {
                if ($currentStatus !== 'review') {
                    throw new ConflictException('moderation_conflict', 'Цитата уже не находится на проверке. Обновите страницу.');
                }
                $newStatus = 'hidden';
            } elseif ($action === 'hide') {
                if ($currentStatus !== 'public') {
                    throw new ConflictException('moderation_conflict', 'Скрыть можно только опубликованную цитату. Обновите страницу.');
                }
                $newStatus = 'hidden';
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO decisions (quote, round, actor, timestamp, before_status, after_status, note)
                 VALUES (:quote, :round, :actor, :timestamp, :before, :after, :note)'
            );
            $insert->execute([
                ':quote' => $quoteId,
                ':round' => $currentRound,
                ':actor' => $adminId,
                ':timestamp' => $nowUtc,
                ':before' => $currentStatus,
                ':after' => $newStatus,
                ':note' => $note,
            ]);

            $update = $this->pdo->prepare(
                'UPDATE quotes SET status = :after, round = :new_round
                 WHERE id = :id AND status = :before AND round = :round'
            );
            $update->execute([
                ':after' => $newStatus,
                ':new_round' => $newRound,
                ':id' => $quoteId,
                ':before' => $currentStatus,
                ':round' => $currentRound,
            ]);
            if ($update->rowCount() !== 1) {
                throw new ConflictException('moderation_conflict', 'Цитата уже изменена другим модератором. Обновите страницу.');
            }

            $this->pdo->exec('COMMIT');
            return ['id' => $quoteId, 'status' => $newStatus, 'round' => $newRound, 'before' => $currentStatus, 'after' => $newStatus];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                try {
                    $this->pdo->exec('ROLLBACK');
                } catch (Throwable) {
                }
            }
            throw $e;
        }
    }

    /**
     * @return array{review: int, hidden: int, public: int, all: int}
     */
    public function statusCounts(): array
    {
        $counts = ['review' => 0, 'hidden' => 0, 'public' => 0, 'all' => 0];
        $rows = $this->pdo->query('SELECT status, COUNT(*) AS cnt FROM quotes GROUP BY status')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $status = (string) $row['status'];
            $cnt = (int) $row['cnt'];
            if (array_key_exists($status, $counts)) {
                $counts[$status] = $cnt;
            }
            $counts['all'] += $cnt;
        }
        return $counts;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForModeration(string $filter): array
    {
        if (!in_array($filter, self::FILTERS, true)) {
            $filter = 'review';
        }
        $limit = max(1, min(500, $this->config->int('ADMIN_LIST_LIMIT', 100)));

        if ($filter === 'review') {
            $sql = "SELECT q.id FROM quotes q
                    WHERE q.status = 'review'
                    ORDER BY COALESCE((SELECT MAX(r.created_at) FROM reports r WHERE r.quote = q.id AND r.round = q.round), q.published_at) DESC,
                             q.id DESC
                    LIMIT :limit";
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
        } elseif ($filter === 'all') {
            $stmt = $this->pdo->prepare('SELECT id FROM quotes ORDER BY published_at DESC, id DESC LIMIT :limit');
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = $this->pdo->prepare('SELECT id FROM quotes WHERE status = ? ORDER BY published_at DESC, id DESC LIMIT :limit');
            $stmt->bindValue(1, $filter, PDO::PARAM_STR);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
        }

        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $items = [];
        foreach ($ids as $id) {
            $details = $this->details($id);
            if ($details !== null) {
                $items[] = $details;
            }
        }
        return $items;
    }

    /**
     * Полные данные цитаты для персонала: жалобы всех раундов и история решений.
     *
     * @return array<string, mixed>|null
     */
    public function details(int $quoteId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT q.*, (SELECT COUNT(*) FROM likes l WHERE l.quote = q.id) AS likes_count
             FROM quotes q WHERE q.id = ?'
        );
        $stmt->execute([$quoteId]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($quote)) {
            return null;
        }
        $quote['id'] = (int) $quote['id'];
        $quote['round'] = (int) $quote['round'];
        $quote['likes_count'] = (int) $quote['likes_count'];

        $reports = $this->pdo->prepare(
            'SELECT round, reason, created_at FROM reports WHERE quote = ? ORDER BY round DESC, created_at DESC, id DESC'
        );
        $reports->execute([$quoteId]);
        $quote['reports'] = $reports->fetchAll(PDO::FETCH_ASSOC);

        $decisions = $this->pdo->prepare(
            'SELECT d.round, d.timestamp, d.before_status, d.after_status, d.note, a.login AS actor_login
             FROM decisions d JOIN admins a ON a.id = d.actor
             WHERE d.quote = ? ORDER BY d.timestamp DESC, d.id DESC'
        );
        $decisions->execute([$quoteId]);
        $quote['decisions'] = $decisions->fetchAll(PDO::FETCH_ASSOC);

        return $quote;
    }
}
