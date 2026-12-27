<?php

declare(strict_types=1);

namespace Quotes;

final class GuestIdentity
{
    public const COOKIE = 'quotes_guest';
    public const TTL = 15552000; // 180 дней

    public function __construct(
        private readonly string $appKey,
        private readonly string $hashKey,
    ) {
    }

    public function newId(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function parse(?string $cookieValue): ?string
    {
        if ($cookieValue === null || $cookieValue === '') {
            return null;
        }
        $parts = explode('.', $cookieValue, 2);
        if (count($parts) !== 2 || !preg_match('/^[a-f0-9]{64}$/', $parts[0])) {
            return null;
        }
        [$id, $signature] = $parts;
        $expected = hash_hmac('sha256', 'guest|' . $id, $this->appKey);
        return hash_equals($expected, $signature) ? $id : null;
    }

    public function cookieValue(string $id): string
    {
        return $id . '.' . hash_hmac('sha256', 'guest|' . $id, $this->appKey);
    }

    /**
     * Идентификатор для хранения в БД: необратимый HMAC с отдельным ключом.
     */
    public function hash(string $guestId): string
    {
        return hash_hmac('sha256', 'guest|' . $guestId, $this->hashKey);
    }

    public function ipHash(string $ip): string
    {
        return hash_hmac('sha256', 'ip|' . $ip, $this->hashKey);
    }
}
