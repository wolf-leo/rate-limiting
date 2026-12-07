<?php

declare(strict_types = 1);

namespace Wolfcode\RateLimiting\Tests\Fixtures;

use Wolfcode\RateLimiting\Contracts\Store;

final class FakeStore implements Store
{
    /** @var string[] */
    public array $hits = [];

    /** @var array<string, int> */
    private array $counters = [];

    public bool $fail = false;

    /**
     * @return array{count: int, ttl: int, allowed: bool}
     */
    public function hit(string $key, int $seconds, int $limit): array
    {
        if ($this->fail) {
            throw new \RuntimeException('redis is down');
        }

        $this->hits[] = $key;

        $count   = $this->counters[$key] ?? 0;
        $allowed = $count < $limit;

        if ($allowed) {
            $count++;
            $this->counters[$key] = $count;
        }

        return ['count' => $count, 'ttl' => $seconds, 'allowed' => $allowed];
    }
}
