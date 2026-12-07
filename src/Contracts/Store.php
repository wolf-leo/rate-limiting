<?php

declare(strict_types = 1);

namespace Wolfcode\RateLimiting\Contracts;

interface Store
{
    /**
     * Record one request and return the counter result for the current window.
     *
     * Implementations must make "read counter + increment + set TTL" atomic;
     * otherwise concurrent requests may miscount or leave a key without a TTL.
     *
     * @return array{count: int, ttl: int, allowed: bool}
     */
    public function hit(string $key, int $seconds, int $limit): array;
}
