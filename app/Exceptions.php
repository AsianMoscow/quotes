<?php

declare(strict_types=1);

namespace Quotes;

use RuntimeException;

class HttpException extends RuntimeException
{
    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}

final class ValidationException extends HttpException
{
    /**
     * @param array<string, string> $fields
     */
    public function __construct(array $fields, string $message = 'Проверьте поля формы.')
    {
        parent::__construct(400, 'validation_error', $message, $fields);
    }
}

final class NotFoundException extends HttpException
{
    public function __construct(string $message = 'Цитата не найдена.', string $code = 'not_found')
    {
        parent::__construct(404, $code, $message);
    }
}

final class ConflictException extends HttpException
{
    public function __construct(string $code, string $message)
    {
        parent::__construct(409, $code, $message);
    }
}

final class ForbiddenException extends HttpException
{
    public function __construct(string $code, string $message)
    {
        parent::__construct(403, $code, $message);
    }
}

final class RateLimitException extends HttpException
{
    public function __construct(public readonly int $retryAfter, string $message = 'Слишком много действий. Попробуйте позже.')
    {
        $retryAfter = max(1, $retryAfter);
        parent::__construct(429, 'rate_limited', $message, [], ['Retry-After' => (string) $retryAfter]);
    }
}
