<?php

declare(strict_types=1);

namespace Quotes;

use PDO;
use Throwable;

final class QuoteService
{
    public const BODY_MAX = 3000;
    public const SOURCE_MAX = 120;
    public const CATEGORY_MAX = 40;
    public const PAGE_SIZE = 20;
    public const REPORT_THRESHOLD = 5;
    public const REPORT_REASONS = ['spam', 'private', 'abuse', 'other'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly RateLimiter $limiter,
        private readonly Clock $clock,
        private readonly Config $config,
        private readonly GuestIdentity $guest,
    ) {
    }

    private function trimUnicode(string $value): string
    {
        $result = preg_replace('/^\s+|\s+$/u', '', $value);
        return $result === null ? trim($value) : $result;
    }

    private function collapseSpaces(string $value): string
    {
        $result = preg_replace('/\s+/u', ' ', $value);
        return $result === null ? $value : $result;
    }

    /**
     * @return array{0: string, 1: string} [отображаемое значение, fold для поиска/фильтра]
     */
    public function normalizeCategory(string $raw): array
    {
        $category = $this->collapseSpaces($this->trimUnicode($raw));
        return [$category, mb_strtolower($category, 'UTF-8')];
    }

    public function foldCategoryParam(string $raw): string
    {
        return $this->normalizeCategory($raw)[1];
    }

    public function foldSearchQuery(string $raw): string
    {
        return mb_strtolower($this->trimUnicode(str_replace(["\r\n", "\r"], "\n", $raw)), 'UTF-8');
    }

    /**
     * @param array<string, mixed> $input
     * @return array{body: string, body_fold: string, source: string, source_fold: string, category: string, category_fold: string, submission_id: string}
     */
    private function validateQuoteInput(array $input): array
    {
        $fields = [];

        $bodyRaw = $input['body'] ?? null;
        if (!is_string($bodyRaw) || !mb_check_encoding($bodyRaw, 'UTF-8')) {
            $fields['body'] = 'Введите текст цитаты.';
            $body = '';
        } else {
            $body = $this->trimUnicode(str_replace(["\r\n", "\r"], "\n", $bodyRaw));
            if ($body === '') {
                $fields['body'] = 'Введите текст цитаты.';
            } elseif (mb_strlen($body, 'UTF-8') > self::BODY_MAX) {
                $fields['body'] = 'Текст не должен быть длиннее ' . self::BODY_MAX . ' символов.';
            }
        }

        $sourceRaw = $input['source'] ?? '';
        if ($sourceRaw === null) {
            $sourceRaw = '';
        }
        if (!is_string($sourceRaw) || !mb_check_encoding($sourceRaw, 'UTF-8')) {
            $fields['source'] = 'Источник должен быть строкой.';
            $source = '';
        } else {
            $source = $this->trimUnicode(str_replace(["\r\n", "\r"], "\n", $sourceRaw));
            if (mb_strlen($source, 'UTF-8') > self::SOURCE_MAX) {
                $fields['source'] = 'Источник не должен быть длиннее ' . self::SOURCE_MAX . ' символов.';
            }
        }

        $categoryRaw = $input['category'] ?? '';
        if ($categoryRaw === null) {
            $categoryRaw = '';
        }
        if (!is_string($categoryRaw) || !mb_check_encoding($categoryRaw, 'UTF-8')) {
            $fields['category'] = 'Категория должна быть строкой.';
            $category = '';
            $categoryFold = '';
        } else {
            [$category, $categoryFold] = $this->normalizeCategory($categoryRaw);
            if (mb_strlen($category, 'UTF-8') > self::CATEGORY_MAX) {
                $fields['category'] = 'Категория не должна быть длиннее ' . self::CATEGORY_MAX . ' символов.';
            }
        }

        $submissionRaw = $input['submission_id'] ?? null;
        $submissionId = '';
        if (!is_string($submissionRaw) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $submissionRaw)) {
            $fields['submission_id'] = 'Некорректный идентификатор отправки.';
        } else {
            $submissionId = strtolower($submissionRaw);
        }

        if ($fields !== []) {
            throw new ValidationException($fields);
        }

        return [
            'body' => $body,
            'body_fold' => mb_strtolower($body, 'UTF-8'),
            'source' => $source,
            'source_fold' => mb_strtolower($source, 'UTF-8'),
            'category' => $category,
            'category_fold' => $categoryFold,
            'submission_id' => $submissionId,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{id: int, url: string, status: string, created: bool}
     */
    public function createQuote(string $guestHash, string $ip, array $input): array
    {
        $data = $this->validateQuoteInput($input);
        $now = $this->clock->now();
        $nowUtc = $this->clock->utc($now);

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $find = $this->pdo->prepare('SELECT id, body, source, category, status FROM quotes WHERE submission_id = ?');
            $find->execute([$data['submission_id']]);
            $existing = $find->fetch(PDO::FETCH_ASSOC);
            $find->closeCursor();

            if (is_array($existing)) {
                $same = $existing['body'] === $data['body']
                    && $existing['source'] === $data['source']
                    && $existing['category'] === $data['category'];
                if ($existing['status'] === 'public' && $same) {
                    $this->pdo->exec('COMMIT');
                    $id = (int) $existing['id'];
                    return ['id' => $id, 'url' => $this->config->url('/q/' . $id . '/'), 'status' => 'public', 'created' => false];
                }
                // Скрытый/проверяемый материал не раскрываем; конфликт ключа — тот же ответ.
                throw new ConflictException('submission_conflict', 'Не удалось подтвердить публикацию. Проверьте текст или попробуйте ещё раз.');
            }

            $this->enforceLimits($guestHash, $ip, 'publish', 'publish_ip', $now);

            $insert = $this->pdo->prepare(
                'INSERT INTO quotes (body, body_fold, source, source_fold, category, category_fold, published_at, status, round, submission_id)
                 VALUES (:body, :body_fold, :source, :source_fold, :category, :category_fold, :published_at, :status, 1, :submission_id)'
            );
            $insert->execute([
                ':body' => $data['body'],
                ':body_fold' => $data['body_fold'],
                ':source' => $data['source'],
                ':source_fold' => $data['source_fold'],
                ':category' => $data['category'],
                ':category_fold' => $data['category_fold'],
                ':published_at' => $nowUtc,
                ':status' => 'public',
                ':submission_id' => $data['submission_id'],
            ]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->exec('COMMIT');

            return ['id' => $id, 'url' => $this->config->url('/q/' . $id . '/'), 'status' => 'public', 'created' => true];
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /**
     * Детерминированный UUID для импортируемой публикации (повторный импорт не создаёт дублей).
     */
    public static function importSubmissionId(string $key): string
    {
        if (trim($key) === '') {
            throw new ValidationException(['submission_key' => 'Пустой ключ импорта.']);
        }
        $hash = md5('quotes-import|' . $key);
        $hash[12] = '4';
        $hash[16] = dechex((hexdec($hash[16]) & 0x3) | 0x8);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 12, 4),
            substr($hash, 16, 4),
            substr($hash, 20, 12)
        );
    }

    /**
     * Административный импорт (CLI): без гостевых лимитов, с явной датой публикации.
     * Повторный вызов с тем же submission_id и тем же содержимым не создаёт дубль
     * и не перепубликует скрытую/проверяемую цитату.
     *
     * @param array<string, mixed> $input
     * @return array{id: int, status: string, created: bool}
     */
    public function importQuote(array $input, string $publishedAtUtc): array
    {
        $data = $this->validateQuoteInput($input);

        $published = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $publishedAtUtc, new \DateTimeZone('UTC'));
        if ($published === false || $published->format('Y-m-d H:i:s') !== $publishedAtUtc) {
            throw new ValidationException(['published_at' => 'Дата публикации должна быть в формате Y-m-d H:i:s (UTC).']);
        }

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $find = $this->pdo->prepare('SELECT id, body, source, category, status FROM quotes WHERE submission_id = ?');
            $find->execute([$data['submission_id']]);
            $existing = $find->fetch(PDO::FETCH_ASSOC);
            $find->closeCursor();

            if (is_array($existing)) {
                $same = $existing['body'] === $data['body']
                    && $existing['source'] === $data['source']
                    && $existing['category'] === $data['category'];
                if ($same) {
                    $this->pdo->exec('COMMIT');
                    return ['id' => (int) $existing['id'], 'status' => (string) $existing['status'], 'created' => false];
                }
                throw new ConflictException('submission_conflict', 'Публикация с таким идентификатором уже существует с другим содержимым.');
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO quotes (body, body_fold, source, source_fold, category, category_fold, published_at, status, round, submission_id)
                 VALUES (:body, :body_fold, :source, :source_fold, :category, :category_fold, :published_at, :status, 1, :submission_id)'
            );
            $insert->execute([
                ':body' => $data['body'],
                ':body_fold' => $data['body_fold'],
                ':source' => $data['source'],
                ':source_fold' => $data['source_fold'],
                ':category' => $data['category'],
                ':category_fold' => $data['category_fold'],
                ':published_at' => $publishedAtUtc,
                ':status' => 'public',
                ':submission_id' => $data['submission_id'],
            ]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->exec('COMMIT');

            return ['id' => $id, 'status' => 'public', 'created' => true];
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /**
     * @return array{liked: bool, count: int}
     */
    public function setLike(int $quoteId, string $guestHash, string $ip, mixed $liked): array
    {
        if (!is_bool($liked)) {
            throw new ValidationException(['liked' => 'Поле liked должно быть логическим значением.']);
        }

        $now = $this->clock->now();
        $nowUtc = $this->clock->utc($now);

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $this->assertPublic($quoteId);
            $this->enforceLimits($guestHash, $ip, 'like', 'like_ip', $now);

            if ($liked) {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO likes (quote, guest_hash, created_at) VALUES (?, ?, ?)
                     ON CONFLICT(quote, guest_hash) DO NOTHING'
                );
                $stmt->execute([$quoteId, $guestHash, $nowUtc]);
            } else {
                $stmt = $this->pdo->prepare('DELETE FROM likes WHERE quote = ? AND guest_hash = ?');
                $stmt->execute([$quoteId, $guestHash]);
            }

            $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM likes WHERE quote = ?');
            $countStmt->execute([$quoteId]);
            $count = (int) $countStmt->fetchColumn();
            $this->pdo->exec('COMMIT');

            return ['liked' => $liked, 'count' => $count];
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /**
     * @return array{accepted: bool, hidden: bool}
     */
    public function report(int $quoteId, string $guestHash, string $ip, mixed $reason): array
    {
        if (!is_string($reason) || !in_array($reason, self::REPORT_REASONS, true)) {
            throw new ValidationException(['reason' => 'Укажите причину жалобы.']);
        }

        $now = $this->clock->now();
        $nowUtc = $this->clock->utc($now);

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $quote = $this->readPublicForUpdate($quoteId);
            $this->enforceLimits($guestHash, $ip, 'report', 'report_ip', $now);

            $round = (int) $quote['round'];
            $stmt = $this->pdo->prepare(
                'INSERT INTO reports (quote, round, guest_hash, reason, created_at) VALUES (?, ?, ?, ?, ?)
                 ON CONFLICT(quote, round, guest_hash) DO NOTHING'
            );
            $stmt->execute([$quoteId, $round, $guestHash, $reason, $nowUtc]);
            $accepted = $stmt->rowCount() === 1;

            $countStmt = $this->pdo->prepare('SELECT COUNT(DISTINCT guest_hash) FROM reports WHERE quote = ? AND round = ?');
            $countStmt->execute([$quoteId, $round]);
            $count = (int) $countStmt->fetchColumn();

            $hidden = false;
            if ($count >= self::REPORT_THRESHOLD && $quote['status'] === 'public') {
                $update = $this->pdo->prepare("UPDATE quotes SET status = 'review' WHERE id = ? AND status = 'public' AND round = ?");
                $update->execute([$quoteId, $round]);
                if ($update->rowCount() === 1) {
                    $hidden = true;
                }
            }

            $this->pdo->exec('COMMIT');
            return ['accepted' => $accepted, 'hidden' => $hidden];
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /**
     * @return array{items: list<array<string, mixed>>, has_more: bool}
     */
    public function feed(string $mode, string $categoryFold, string $searchFold, int $limit, int $offset, string $guestHash = ''): array
    {
        $where = ["q.status = 'public'"];
        $params = [':guest' => $guestHash];

        if ($categoryFold !== '') {
            $where[] = 'q.category_fold = :category';
            $params[':category'] = $categoryFold;
        }
        if ($searchFold !== '') {
            $where[] = '(instr(q.body_fold, :search) > 0 OR instr(q.source_fold, :search) > 0)';
            $params[':search'] = $searchFold;
        }

        $order = $mode === 'best'
            ? 'likes_count DESC, q.published_at DESC, q.id DESC'
            : 'q.published_at DESC, q.id DESC';

        $sql = 'SELECT q.*, (SELECT COUNT(*) FROM likes l WHERE l.quote = q.id) AS likes_count,
                       EXISTS(SELECT 1 FROM likes lk WHERE lk.quote = q.id AND lk.guest_hash = :guest) AS liked
                FROM quotes q
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY ' . $order . '
                LIMIT :limit OFFSET :offset';

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit + 1, PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['round'] = (int) $row['round'];
            $row['likes_count'] = (int) $row['likes_count'];
            $row['liked'] = (bool) (int) $row['liked'];
        }
        unset($row);

        return ['items' => $rows, 'has_more' => $hasMore];
    }

    /**
     * @return list<array{fold: string, name: string, count: int}>
     */
    public function categories(): array
    {
        $stmt = $this->pdo->query(
            "SELECT category_fold AS fold, MIN(category) AS name, COUNT(*) AS cnt
             FROM quotes
             WHERE status = 'public' AND category_fold <> ''
             GROUP BY category_fold
             ORDER BY cnt DESC, name ASC"
        );
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = ['fold' => (string) $row['fold'], 'name' => (string) $row['name'], 'count' => (int) $row['cnt']];
        }
        return $rows;
    }

    public function findPublic(int $id, string $guestHash = ''): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT q.*, (SELECT COUNT(*) FROM likes l WHERE l.quote = q.id) AS likes_count,
                    EXISTS(SELECT 1 FROM likes lk WHERE lk.quote = q.id AND lk.guest_hash = :guest) AS liked
             FROM quotes q
             WHERE q.id = :id AND q.status = \'public\''
        );
        $stmt->execute([':id' => $id, ':guest' => $guestHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['round'] = (int) $row['round'];
        $row['likes_count'] = (int) $row['likes_count'];
        $row['liked'] = (bool) (int) $row['liked'];
        return $row;
    }

    public function randomPublicId(string $categoryFold = ''): ?int
    {
        if ($categoryFold !== '') {
            $stmt = $this->pdo->prepare("SELECT id FROM quotes WHERE status = 'public' AND category_fold = ? ORDER BY RANDOM() LIMIT 1");
            $stmt->execute([$categoryFold]);
        } else {
            $stmt = $this->pdo->query("SELECT id FROM quotes WHERE status = 'public' ORDER BY RANDOM() LIMIT 1");
        }
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function readPublicForUpdate(int $quoteId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, status, round FROM quotes WHERE id = ?');
        $stmt->execute([$quoteId]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($quote) || $quote['status'] !== 'public') {
            throw new NotFoundException();
        }
        return $quote;
    }

    private function assertPublic(int $quoteId): void
    {
        $stmt = $this->pdo->prepare('SELECT status FROM quotes WHERE id = ?');
        $stmt->execute([$quoteId]);
        $status = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($status !== 'public') {
            throw new NotFoundException();
        }
    }

    private function enforceLimits(string $guestHash, string $ip, string $guestAction, string $ipAction, int $now): void
    {
        $window = $this->config->int('RATE_WINDOW', 600);
        $base = strtoupper($guestAction);
        $guestLimit = $this->config->int('RATE_' . $base, ['PUBLISH' => 3, 'LIKE' => 100, 'REPORT' => 20][$base] ?? 10);
        $ipLimit = $this->config->int('RATE_IP_' . $base, ['PUBLISH' => 10, 'LIKE' => 300, 'REPORT' => 60][$base] ?? 50);

        $guestResult = $this->limiter->consume('g:' . $guestHash, $guestAction, $guestLimit, $window, $now);
        $ipResult = $this->limiter->consume('i:' . $this->guest->ipHash($ip), $ipAction, $ipLimit, $window, $now);

        if (!$guestResult['allowed'] || !$ipResult['allowed']) {
            $retry = max(
                $guestResult['allowed'] ? 0 : $guestResult['retry_after'],
                $ipResult['allowed'] ? 0 : $ipResult['retry_after'],
            );
            throw new RateLimitException($retry);
        }
    }

    private function rollback(): void
    {
        if ($this->pdo->inTransaction()) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // Соединение уже откатило транзакцию.
            }
        }
    }
}
