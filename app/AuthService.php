<?php

declare(strict_types=1);

namespace Quotes;

use PDO;
use Throwable;

final class AuthService
{
    public const LOGIN_MIN = 2;
    public const LOGIN_MAX = 50;
    public const PASSWORD_MIN = 8;

    public function __construct(
        private readonly PDO $pdo,
        private readonly RateLimiter $limiter,
        private readonly Clock $clock,
        private readonly Config $config,
        private readonly GuestIdentity $guest,
    ) {
    }

    /**
     * Проверяет логин и пароль. Успешная попытка возвращает запись администратора.
     *
     * @return array<string, mixed>|null
     */
    public function attempt(string $login, string $password, string $ip): ?array
    {
        $login = trim($login);
        $now = $this->clock->now();
        $window = $this->config->int('LOGIN_RATE_WINDOW', 900);
        $limit = $this->config->int('LOGIN_RATE_LIMIT', 10);
        $bucket = 'i:' . $this->guest->ipHash($ip);

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $this->limiter->consume($bucket, 'login', $limit, $window, $now);
            if (!$result['allowed']) {
                throw new RateLimitException($result['retry_after'], 'Слишком много попыток входа. Попробуйте позже.');
            }

            $stmt = $this->pdo->prepare('SELECT id, login, password_hash, active FROM admins WHERE login = ?');
            $stmt->execute([$login]);
            $admin = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            $ok = false;
            if (is_array($admin) && (int) $admin['active'] === 1 && $password !== '' && password_verify($password, (string) $admin['password_hash'])) {
                $ok = true;
                if (password_needs_rehash((string) $admin['password_hash'], PASSWORD_DEFAULT)) {
                    $rehash = $this->pdo->prepare('UPDATE admins SET password_hash = ? WHERE id = ?');
                    $rehash->execute([password_hash($password, PASSWORD_DEFAULT), (int) $admin['id']]);
                }
            }

            $this->pdo->exec('COMMIT');
            if (!$ok) {
                return null;
            }
            unset($admin['password_hash']);
            $admin['id'] = (int) $admin['id'];
            return $admin;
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
     * Проверка прав на каждом запросе: администратор должен существовать и быть активен.
     *
     * @return array<string, mixed>|null
     */
    public function currentAdmin(int $adminId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, login, active FROM admins WHERE id = ? AND active = 1');
        $stmt->execute([$adminId]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($admin)) {
            return null;
        }
        $admin['id'] = (int) $admin['id'];
        return $admin;
    }

    /**
     * @return array{id: int, login: string, created: bool}
     */
    public function createOrUpdateAdmin(string $login, string $password): array
    {
        $login = trim($login);
        if (strlen($login) < self::LOGIN_MIN || strlen($login) > self::LOGIN_MAX || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $login)) {
            throw new ValidationException(['login' => 'Логин: 2–50 символов, латиница, цифры, точка, дефис или подчёркивание.']);
        }
        if (strlen($password) < self::PASSWORD_MIN) {
            throw new ValidationException(['password' => 'Пароль должен быть не короче ' . self::PASSWORD_MIN . ' символов.']);
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $nowUtc = $this->clock->utc();

        $stmt = $this->pdo->prepare('SELECT id FROM admins WHERE login = ?');
        $stmt->execute([$login]);
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();

        if ($id !== false) {
            $update = $this->pdo->prepare('UPDATE admins SET password_hash = ?, active = 1 WHERE id = ?');
            $update->execute([$hash, (int) $id]);
            return ['id' => (int) $id, 'login' => $login, 'created' => false];
        }

        $insert = $this->pdo->prepare('INSERT INTO admins (login, password_hash, active, created_at) VALUES (?, ?, 1, ?)');
        $insert->execute([$login, $hash, $nowUtc]);
        return ['id' => (int) $this->pdo->lastInsertId(), 'login' => $login, 'created' => true];
    }
}
