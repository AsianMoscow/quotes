<?php

declare(strict_types=1);

namespace Quotes;

use RuntimeException;

final class Config
{
    /** @var array<string, string> */
    private array $values;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values)
    {
        $defaults = self::defaults();
        $merged = [];
        foreach ($defaults as $key => $default) {
            $merged[$key] = $default;
        }
        foreach ($values as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            $merged[(string) $key] = trim((string) $value);
        }
        $this->values = $merged;

        foreach (['APP_KEY', 'GUEST_HASH_KEY'] as $secretKey) {
            if ($this->secret($secretKey) === '') {
                throw new RuntimeException($secretKey . ' не задан. Укажите секрет в env-файле.');
            }
        }

        $dbPath = $this->get('DB_PATH');
        if ($dbPath === '') {
            throw new RuntimeException('DB_PATH не задан.');
        }
        if (!str_starts_with($dbPath, '/')) {
            $this->values['DB_PATH'] = QUOTES_ROOT . '/' . $dbPath;
        }
        $sessionPath = $this->get('SESSION_PATH');
        if ($sessionPath !== '' && !str_starts_with($sessionPath, '/')) {
            $this->values['SESSION_PATH'] = QUOTES_ROOT . '/' . $sessionPath;
        }
    }

    /**
     * @return array<string, string>
     */
    private static function defaults(): array
    {
        return [
            'APP_ENV' => 'production',
            'APP_URL' => 'http://localhost',
            'APP_KEY' => '',
            'GUEST_HASH_KEY' => '',
            'DB_PATH' => 'storage/quotes.sqlite',
            'SESSION_PATH' => 'storage/sessions',
            'SESSION_NAME' => 'quotes_sid',
            'COOKIE_SECURE' => 'auto',
            'TRUSTED_PROXIES' => '127.0.0.1,::1',
            'RATE_WINDOW' => '600',
            'RATE_PUBLISH' => '3',
            'RATE_REPORT' => '20',
            'RATE_LIKE' => '100',
            'RATE_IP_PUBLISH' => '10',
            'RATE_IP_REPORT' => '60',
            'RATE_IP_LIKE' => '300',
            'LOGIN_RATE_LIMIT' => '10',
            'LOGIN_RATE_WINDOW' => '900',
            'ADMIN_LIST_LIMIT' => '100',
            'FEED_MAX_PAGE' => '50',
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function load(?string $envFile = null, array $overrides = []): self
    {
        $fileValues = [];
        if ($envFile !== null && is_file($envFile)) {
            $parsed = parse_ini_file($envFile, false, INI_SCANNER_RAW);
            if ($parsed === false) {
                throw new RuntimeException('Не удалось прочитать env-файл: ' . $envFile);
            }
            foreach ($parsed as $key => $value) {
                $fileValues[(string) $key] = (string) $value;
            }
        }

        $envValues = [];
        foreach (array_keys(self::defaults()) as $key) {
            $fromEnv = getenv($key);
            if ($fromEnv !== false && $fromEnv !== '') {
                $envValues[$key] = $fromEnv;
            }
        }

        return new self(array_merge($fileValues, $envValues, $overrides));
    }

    public function get(string $key, string $default = ''): string
    {
        return $this->values[$key] ?? $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->values[$key] ?? null;
        if ($value === null || $value === '' || !is_numeric($value)) {
            return $default;
        }
        return (int) $value;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->values[$key] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @return list<string>
     */
    public function list(string $key): array
    {
        $raw = $this->get($key);
        if ($raw === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));
    }

    public function env(): string
    {
        return strtolower($this->get('APP_ENV', 'production'));
    }

    public function isProduction(): bool
    {
        return $this->env() === 'production';
    }

    /**
     * Возвращает сырое значение секрета; префикс base64: декодируется.
     */
    public function secret(string $key): string
    {
        $value = $this->values[$key] ?? '';
        if ($value === '') {
            return '';
        }
        if (str_starts_with($value, 'base64:')) {
            $decoded = base64_decode(substr($value, 7), true);
            return $decoded === false ? '' : $decoded;
        }
        return $value;
    }

    public function url(string $path = '/'): string
    {
        return rtrim($this->get('APP_URL', 'http://localhost'), '/') . '/' . ltrim($path, '/');
    }
}
