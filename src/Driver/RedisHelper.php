<?php

declare(strict_types = 1);

namespace Wolfcode\RateLimiting\Driver;

use Wolfcode\RateLimiting\Contracts\Store;

final class RedisHelper implements Store
{
    /**
     * Atomically: read the current counter -> increment if below the limit ->
     * set the TTL on first increment.
     *
     * Returns {count, ttl, allowed}. Once the limit is reached the counter is no
     * longer incremented, so it cannot grow without bound. Also repairs legacy
     * keys that have no TTL (ttl < 0).
     */
    private const HIT_SCRIPT = <<<LUA
local limit = tonumber(ARGV[2])
local current = tonumber(redis.call('GET', KEYS[1]) or '0') or 0

if current >= limit then
    local ttl = redis.call('TTL', KEYS[1])
    if ttl < 0 then
        ttl = tonumber(ARGV[1])
        redis.call('EXPIRE', KEYS[1], ttl)
    end
    return {current, ttl, 0}
end

current = redis.call('INCR', KEYS[1])
local ttl = redis.call('TTL', KEYS[1])
if ttl < 0 then
    ttl = tonumber(ARGV[1])
    redis.call('EXPIRE', KEYS[1], ttl)
end

return {current, ttl, 1}
LUA;

    /** @var array<string, self> */
    private static array $instances = [];

    private \Redis $redis;

    private bool $persistent = false;

    /**
     * @param array{
     *     host?: string,
     *     port?: int,
     *     password?: string|null,
     *     database?: int|null,
     *     timeout?: float,
     *     read_timeout?: float,
     *     persistent?: bool,
     *     persistent_id?: string
     * }|null $config
     */
    public function __construct(?array $config = null)
    {
        $config ??= [];

        $host         = (string) ($config['host'] ?? '');
        $port         = (int) ($config['port'] ?? 0);
        $host         = $host !== '' ? $host : '127.0.0.1';
        $isSocket     = str_starts_with($host, '/');
        $port         = $isSocket ? 0 : ($port > 0 ? $port : 6379);
        $password     = $config['password'] ?? null;
        $database     = isset($config['database']) ? (int) $config['database'] : null;
        $timeout      = (float) ($config['timeout'] ?? 1.0);
        $readTimeout  = (float) ($config['read_timeout'] ?? $timeout);
        $persistent       = filter_var($config['persistent'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $this->persistent = $persistent;
        $persistentId     = $config['persistent_id'] ?? null;
        if ($persistentId === null || $persistentId === '') {
            // Different databases must use different persistent connection ids,
            // otherwise their SELECT state would leak into each other.
            $persistentId = 'wolfcode-rate-limiting:' . $host . ':' . $port . ':' . ($database ?? 0);
        } else {
            $persistentId = (string) $persistentId;
        }

        try {
            $this->redis = new \Redis();
            if ($persistent) {
                $this->redis->pconnect($host, $port, $timeout, $persistentId, 0, $readTimeout);
            } else {
                $this->redis->connect($host, $port, $timeout, null, 0, $readTimeout);
            }
            if ($password !== null && $password !== '') {
                $this->redis->auth($password);
            }
            if ($database !== null) {
                $this->redis->select($database);
            }
        } catch (\RedisException $e) {
            error_log('Redis connection error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Reuse the Redis connection for the same configuration instead of opening
     * a new connection for every rate limit check.
     */
    public static function instance(?array $config = null): self
    {
        $config ??= [];

        $host        = (string) ($config['host'] ?? '');
        $host        = $host !== '' ? $host : '127.0.0.1';
        $port        = (int) ($config['port'] ?? 0);
        $port        = str_starts_with($host, '/') ? 0 : ($port > 0 ? $port : 6379);
        $timeout     = (float) ($config['timeout'] ?? 1.0);
        $readTimeout = (float) ($config['read_timeout'] ?? $timeout);

        $identity = md5(serialize([
            $host,
            $port,
            $config['password'] ?? null,
            isset($config['database']) ? (int) $config['database'] : null,
            $timeout,
            $readTimeout,
            filter_var($config['persistent'] ?? false, FILTER_VALIDATE_BOOLEAN),
            $config['persistent_id'] ?? null,
        ]));

        return self::$instances[$identity] ??= new self($config);
    }

    /**
     * Clear the in-process connection cache (mainly for tests).
     */
    public static function flushInstances(): void
    {
        self::$instances = [];
    }

    public function __destruct()
    {
        // Persistent connections are managed by the PHP process. Closing one
        // explicitly could affect other instances sharing the same connection.
        if (isset($this->redis) && !$this->persistent) {
            $this->redis->close();
        }
    }

    /**
     * @return array{count: int, ttl: int, allowed: bool}
     */
    public function hit(string $key, int $seconds, int $limit): array
    {
        $result = $this->evalScript(self::HIT_SCRIPT, [$key, $seconds, $limit]);

        return [
            'count'   => (int) ($result[0] ?? 0),
            'ttl'     => (int) ($result[1] ?? 0),
            'allowed' => (int) ($result[2] ?? 0) === 1,
        ];
    }

    /**
     * Set a key/value pair.
     * @param string $key Key
     * @param mixed $value Value
     * @param int|null $expire TTL in seconds; null means no expiration
     * @return bool
     */
    public function set(string $key, mixed $value, ?int $expire = null): bool
    {
        if ($expire === null) {
            return (bool) $this->redis->set($key, $value);
        }
        if ($expire < 1) {
            throw new \InvalidArgumentException('Expire time must be greater than or equal to 1.');
        }

        return (bool) $this->redis->setex($key, $expire, $value);
    }

    /**
     * Get the value of a key.
     * @param string $key Key
     * @return mixed
     */
    public function get(string $key)
    {
        return $this->redis->get($key);
    }

    /**
     * Delete the given key(s).
     * @param string|array $keys A single key or an array of keys
     * @return int Number of deleted keys
     */
    public function delete(string|array $keys): int
    {
        return (int) $this->redis->del($keys);
    }

    /**
     * Check whether a key exists.
     * @param string $key Key
     * @return bool
     */
    public function exists(string $key): bool
    {
        return (bool) $this->redis->exists($key);
    }

    /**
     * Set the TTL of a key.
     * @param string $key Key
     * @param int $expire TTL in seconds
     * @return bool
     */
    public function expire(string $key, int $expire): bool
    {
        return (bool) $this->redis->expire($key, $expire);
    }

    /**
     * Increment the value of a key.
     * @param string $key Key
     * @return int Value after increment
     */
    public function incr(string $key): int
    {
        return (int) $this->redis->incr($key);
    }

    /**
     * @param array<int, int|string> $args
     * @return array<int, int>
     */
    private function evalScript(string $script, array $args): array
    {
        static $shas = [];

        $sha = $shas[$script] ??= sha1($script);
        $result = false;

        try {
            $result = $this->redis->evalSha($sha, $args, 1);
        } catch (\RedisException $e) {
            if (!str_contains($e->getMessage(), 'NOSCRIPT')) {
                throw $e;
            }
        }

        if ($result === false) {
            $result = $this->redis->eval($script, $args, 1);
        }

        if (!is_array($result)) {
            throw new \RedisException('Unexpected response from rate limiting script.');
        }

        return $result;
    }
}
