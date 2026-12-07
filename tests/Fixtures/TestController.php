<?php

declare(strict_types = 1);

namespace Wolfcode\RateLimiting\Tests\Fixtures;

use Wolfcode\RateLimiting\Attributes\RateLimitingMiddleware;

final class TestController
{
    #[RateLimitingMiddleware(key: 'fixed', seconds: 60, limit: 2)]
    public function limited(): void {}

    #[RateLimitingMiddleware(key: 'shared', seconds: 60, limit: 1)]
    public function sharedA(): void {}

    #[RateLimitingMiddleware(key: 'shared', seconds: 60, limit: 1)]
    public function sharedB(): void {}

    #[RateLimitingMiddleware(key: [self::class, 'ipKey'], seconds: 60, limit: 1, args: ['1.2.3.4'])]
    public function dynamic(): void {}

    #[RateLimitingMiddleware(key: '', seconds: 60, limit: 1)]
    public function emptyKey(): void {}

    #[RateLimitingMiddleware(key: "a\nb", seconds: 60, limit: 1)]
    public function controlCharKey(): void {}

    #[RateLimitingMiddleware(key: 'invalid', seconds: 0, limit: 1)]
    public function invalidSeconds(): void {}

    public function unrestricted(): void {}

    public static function ipKey(string $ip): string
    {
        return 'ip:' . $ip;
    }
}
