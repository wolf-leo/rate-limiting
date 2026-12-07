<?php

declare(strict_types = 1);

namespace Wolfcode\RateLimiting;

use ReflectionException;
use Wolfcode\RateLimiting\Attributes\RateLimitingMiddleware;
use Wolfcode\RateLimiting\Common\Constant;
use Wolfcode\RateLimiting\Contracts\Store;
use Wolfcode\RateLimiting\Driver\RedisHelper;
use Wolfcode\RateLimiting\Exception\RateLimitingException;
use Wolfcode\RateLimiting\Exception\RateLimitStorageException;

class Bootstrap
{
    /**
     * Apply all rate limiting attributes declared on the given controller action.
     *
     * @param string $controllerClass Fully qualified controller class name
     * @param string $action Action (method) name
     * @param array{
     *     prefix?: string,
     *     fail_open?: bool,
     *     store?: Store,
     *     listener?: callable(string, array{count: int, ttl: int, allowed: bool}, RateLimitingMiddleware): void,
     *     host?: string,
     *     port?: int,
     *     password?: string|null,
     *     database?: int|null,
     *     timeout?: float,
     *     read_timeout?: float,
     *     persistent?: bool,
     *     persistent_id?: string
     * }|null $options
     *
     * @throws ReflectionException When the controller class does not exist
     * @throws RateLimitingException When the request is throttled
     * @throws RateLimitStorageException When the store is unavailable and fail_open is disabled
     * @throws \InvalidArgumentException When the action does not exist, the attribute is invalid, or the key cannot be resolved
     */
    public static function init(string $controllerClass, string $action, ?array $options = []): void
    {
        $options ??= [];

        $reflection = new \ReflectionClass($controllerClass);
        if (!$reflection->hasMethod($action)) {
            throw new \InvalidArgumentException(sprintf('Method %s::%s() does not exist.', $controllerClass, $action));
        }

        $methodReflection       = $reflection->getMethod($action);
        $rateLimitingAttributes = $methodReflection->getAttributes(RateLimitingMiddleware::class);

        // Return early when there is no rate limiting attribute; do not open a Redis connection.
        if ($rateLimitingAttributes === []) {
            return;
        }

        $prefix    = isset($options['prefix']) && $options['prefix'] !== ''
            ? (string) $options['prefix']
            : Constant::RATE_KEY_PREFIX;
        $namespace = $reflection->getName() . '::' . $methodReflection->getName();
        $listener  = $options['listener'] ?? null;
        $store     = $options['store'] ?? null;
        $failOpen  = self::boolOption($options, 'fail_open');

        if ($store !== null && !$store instanceof Store) {
            throw new \InvalidArgumentException('Option "store" must implement ' . Store::class . '.');
        }
        if ($listener !== null && !is_callable($listener)) {
            throw new \InvalidArgumentException('Option "listener" must be callable.');
        }

        // Instantiate attributes and resolve keys first. Configuration errors must
        // propagate as-is instead of being reported as storage failures.
        $limiters = [];
        foreach ($rateLimitingAttributes as $rateLimitingAttribute) {
            $rateLimiting = $rateLimitingAttribute->newInstance();
            $limiters[]   = [$rateLimiting, self::buildKey($prefix, $namespace, $rateLimiting)];
        }

        try {
            $store ??= RedisHelper::instance($options);
        } catch (\Throwable $e) {
            self::reportStorageFailure($e, $failOpen);
            return;
        }

        foreach ($limiters as [$rateLimiting, $key]) {
            try {
                $result = $store->hit($key, $rateLimiting->seconds, $rateLimiting->limit);
            } catch (\Throwable $e) {
                self::reportStorageFailure($e, $failOpen);
                return;
            }

            if (!is_array($result) || !array_key_exists('allowed', $result)) {
                self::reportStorageFailure(
                    new \UnexpectedValueException('Store::hit() must return an array containing "allowed".'),
                    $failOpen
                );
                return;
            }

            if ($listener !== null) {
                try {
                    $listener($key, $result, $rateLimiting);
                } catch (\Throwable $e) {
                    // The listener is for observability only and must not affect the result.
                    error_log('[rate-limiting] listener error: ' . $e->getMessage());
                }
            }

            if (!$result['allowed']) {
                $retryAfter = (int) ($result['ttl'] ?? 0);
                if ($retryAfter < 1) {
                    $retryAfter = 1;
                }
                throw new RateLimitingException($rateLimiting->message, $retryAfter);
            }
        }
    }

    /**
     * Report a storage failure. Returns when fail_open is enabled (the caller
     * lets the request through); otherwise throws RateLimitStorageException.
     */
    private static function reportStorageFailure(\Throwable $e, bool $failOpen): void
    {
        error_log('[rate-limiting] ' . $e->getMessage());

        if (!$failOpen) {
            throw new RateLimitStorageException('Rate limiting service unavailable.', 0, $e);
        }
    }

    /**
     * Parse values such as 'false' / '0' / 'off' as false.
     *
     * @param array<string, mixed> $options
     */
    private static function boolOption(array $options, string $key): bool
    {
        return filter_var($options[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private static function buildKey(
        string $prefix,
        string $namespace,
        RateLimitingMiddleware $rateLimiting
    ): string {
        $key = $rateLimiting->key;

        if (is_array($key)) {
            if (!is_callable($key)) {
                throw new \InvalidArgumentException('Rate limit key callback is not callable.');
            }
            $key = $key(...$rateLimiting->args);
        }

        if (!is_string($key) && !is_int($key)) {
            throw new \InvalidArgumentException('Rate limit key must resolve to a non-empty string.');
        }

        $key = (string) $key;
        if ($key === '') {
            throw new \InvalidArgumentException('Rate limit key cannot be empty.');
        }

        // Strip control characters to keep Redis keys clean.
        $key = preg_replace('/[\x00-\x1F\x7F]/', '', $key) ?? $key;

        // Hash user-controlled oversized keys to avoid exhausting Redis memory
        // while keeping normal keys readable.
        if (strlen($key) > 200) {
            $key = hash('xxh128', $key);
        }

        return $prefix . ':' . $namespace . ':' . $key;
    }
}
