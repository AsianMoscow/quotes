<?php

declare(strict_types=1);

namespace Quotes;

final class Response
{
    /** @var list<string> */
    private array $cookies = [];

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public string $body = '',
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public static function html(string $html, int $status = 200, array $headers = []): self
    {
        return new self($status, array_merge(['Content-Type' => 'text/html; charset=utf-8'], $headers), $html);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public static function json(array $data, int $status = 200, array $headers = []): self
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return new self(
            $status,
            array_merge(['Content-Type' => 'application/json; charset=utf-8'], $headers),
            $json === false ? '{"code":"server_error","message":"Ошибка кодирования ответа."}' : $json,
        );
    }

    /**
     * @param array<string, string> $headers
     */
    public static function redirect(string $location, int $status = 303, array $headers = []): self
    {
        return new self($status, array_merge(['Location' => $location], $headers), '');
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function withCookie(
        string $name,
        string $value,
        int $expires,
        int $maxAge,
        bool $secure,
        string $path = '/',
        string $sameSite = 'Lax',
        bool $httpOnly = true,
    ): self {
        $parts = [
            rawurlencode($name) . '=' . rawurlencode($value),
            'Expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT',
            'Max-Age=' . $maxAge,
            'Path=' . $path,
        ];
        if ($secure) {
            $parts[] = 'Secure';
        }
        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }
        if ($sameSite !== '') {
            $parts[] = 'SameSite=' . $sameSite;
        }
        $this->cookies[] = implode('; ', $parts);
        return $this;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        foreach ($this->cookies as $cookie) {
            header('Set-Cookie: ' . $cookie, false);
        }
        echo $this->body;
    }
}
