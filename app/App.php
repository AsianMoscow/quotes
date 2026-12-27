<?php

declare(strict_types=1);

namespace Quotes;

final class App
{
    public readonly Config $config;
    public readonly Database $database;
    public readonly \PDO $pdo;
    public readonly Clock $clock;
    public readonly GuestIdentity $guest;
    public readonly RateLimiter $limiter;
    public readonly QuoteService $quotes;
    public readonly ModerationService $moderation;
    public readonly AuthService $auth;
    public readonly View $view;
    public readonly Kernel $kernel;

    private function __construct(Config $config, ?Clock $clock = null)
    {
        $this->config = $config;
        $this->database = new Database($config->get('DB_PATH'));
        $this->pdo = $this->database->pdo;
        $this->clock = $clock ?? new Clock();
        $this->guest = new GuestIdentity($config->secret('APP_KEY'), $config->secret('GUEST_HASH_KEY'));
        $this->limiter = new RateLimiter($this->pdo);
        $this->quotes = new QuoteService($this->pdo, $this->limiter, $this->clock, $config, $this->guest);
        $this->moderation = new ModerationService($this->pdo, $this->clock, $config);
        $this->auth = new AuthService($this->pdo, $this->limiter, $this->clock, $config, $this->guest);
        $this->view = new View(QUOTES_ROOT . '/templates');
        $this->kernel = new Kernel($this);
    }

    public static function boot(Config $config, ?Clock $clock = null): self
    {
        return new self($config, $clock);
    }

    /**
     * IP клиента с учётом X-Forwarded-For только от доверенных прокси.
     */
    public function clientIp(Request $request): string
    {
        $remote = (string) ($request->server['REMOTE_ADDR'] ?? '0.0.0.0');
        $trusted = $this->config->list('TRUSTED_PROXIES');

        if (in_array($remote, $trusted, true)) {
            $forwarded = (string) ($request->header('X-Forwarded-For') ?? '');
            if ($forwarded !== '') {
                $parts = array_reverse(array_map('trim', explode(',', $forwarded)));
                foreach ($parts as $part) {
                    if ($part === '' || in_array($part, $trusted, true)) {
                        continue;
                    }
                    if (filter_var($part, FILTER_VALIDATE_IP) !== false) {
                        return $part;
                    }
                }
            }
        }

        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
    }
}
