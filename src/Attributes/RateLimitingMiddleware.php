<?php

declare(strict_types = 1);

namespace Wolfcode\RateLimiting\Attributes;

use Attribute;

#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_METHOD)]
final class RateLimitingMiddleware
{
    /**
     * RateLimiter constructor.
     * @param mixed $key Key: a string or a callable array (e.g. [Some::class, 'getIp'])
     * @param int $seconds Window length in seconds, must be >= 1
     * @param int $limit Maximum requests per window, must be >= 1
     * @param string $message Message returned when the limit is exceeded
     * @param array $args Extra arguments passed to the key callback
     */
    public function __construct(
        public mixed $key,
        public int $seconds = 1,
        public int $limit = 1,
        public string $message = 'Too many requests',
        public array $args = []
    ) {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('Rate limit seconds must be greater than or equal to 1.');
        }
        if ($limit < 1) {
            throw new \InvalidArgumentException('Rate limit limit must be greater than or equal to 1.');
        }
        if ($key === '' || $key === []) {
            throw new \InvalidArgumentException('Rate limit key cannot be empty.');
        }
    }
}
