<?php

declare(strict_types=1);

namespace Quotes;

final class Clock
{
    /** @var (callable(): int)|null */
    private $provider;

    /**
     * @param (callable(): int)|null $provider
     */
    public function __construct(?callable $provider = null)
    {
        $this->provider = $provider;
    }

    public function now(): int
    {
        return $this->provider !== null ? (int) ($this->provider)() : time();
    }

    public function utc(?int $timestamp = null): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp ?? $this->now());
    }
}
