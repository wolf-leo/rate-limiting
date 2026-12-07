# PHP rate-limiting

基于 Redis 的接口限流器，使用固定窗口计数，并通过 Lua 脚本保证计数与过期时间的原子性。

## 1. Require

> php >= 8.1
>
> ext-redis

## 2. Install

```shell
composer require "wolfcode/rate-limiting"
```

## 3. Usage

给需要限流的方法加上 `RateLimitingMiddleware` 属性：

```php
use Wolfcode\RateLimiting\Attributes\RateLimitingMiddleware;

class Test
{
    // At most 1 request per second
    #[RateLimitingMiddleware(key: 'test', seconds: 1, limit: 1, message: 'Too many requests~')]
    public function index(Request $request): string

    // At most 100 requests per 60 seconds
    #[RateLimitingMiddleware(key: 'test', seconds: 60, limit: 100, message: '你好快啊，我好喜欢~')]
    public function index(Request $request): string

    // The key may be a callable array: at most 10 requests per 3 seconds
    #[RateLimitingMiddleware(key: [Some::class, 'getIp'], seconds: 3, limit: 10, message: '我记住你了~')]
    public function index(Request $request): string

    // Pass arguments to the key callback via args
    #[RateLimitingMiddleware(key: [Some::class, 'customIp'], seconds: 3, limit: 10, args: [__METHOD__])]
    public function index(Request $request): string
}


// Create the Some class yourself and provide the static methods
class Some
{
    public static function getIp(): string
    {
        return request()->ip();
    }

    public static function customIp(string $prefix): string
    {
        return $prefix . ':' . request()->ip();
    }
}
```

`Bootstrap::init()` 会自动把 **类名::方法名** 拼进 Redis key，因此不同接口使用相同的 `key`
不会互相影响。实际 key 形如：

```
php-rate-limiting:app\controller\Test::index:test
```

> 注意：`key` 回调通常取客户端 IP。请只信任可信来源的 IP（例如框架处理过的
> `$request->ip()`），不要直接使用可伪造的 `X-Forwarded-For`，否则攻击者可以通过
> 伪造 IP 绕过限流，并制造大量 Redis key。

## 4. Options

```php
Bootstrap::init($controllerClass, $action, [
    'prefix'   => 'my-app',   // Redis key prefix, defaults to php-rate-limiting
    'fail_open'=> false,      // Allow requests when the store fails; defaults to false (fail-closed); 'false'/'0'/'off' are treated as false
    'store'    => $store,     // Custom Store implementation, defaults to RedisHelper
    'listener' => function (string $key, array $result, RateLimitingMiddleware $attribute) {
        // $result = ['count' => 3, 'ttl' => 57, 'allowed' => true]
    },

    // Redis connection options
    'host'          => '127.0.0.1',
    'port'          => 6379,
    'password'      => null,
    'database'      => 0,
    'timeout'       => 1.0,   // Connection timeout in seconds
    'read_timeout'  => 1.0,   // Read timeout in seconds
    'persistent'    => false, // Whether to use pconnect
    // 'persistent_id' => 'custom-id', // Generated from host:port:database by default
]);
```

行为说明：

- 计数与 `EXPIRE` 在同一个 Lua 脚本中完成，不会出现 key 永不过期。
- 超过 `limit` 后不再自增计数，避免窗口内计数无限增长。
- 被限流时抛出 `RateLimitingException`，其 `retryAfter` 属性可用于 `Retry-After` 响应头。
- 存储层故障时抛出 `RateLimitStorageException`；配置 `fail_open => true` 可降级放行。
- `store` 与 `listener` 便于接入连接池、监控和单元测试。

## 5. Example

### ThinkPHP 8

```php
<?php

namespace app\admin\middleware;

use app\Request;
use Closure;
use Wolfcode\RateLimiting\Bootstrap;
use Wolfcode\RateLimiting\Exception\RateLimitingException;
use Wolfcode\RateLimiting\Exception\RateLimitStorageException;

class RateLimiting
{
    /**
     * Redis must be enabled to use the rate limiter
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (!env('RATE_LIMITING_STATUS', false)) {
            return $next($request);
        }

        $controller      = $request->controller();
        $module          = app('http')->getName();
        $appNamespace    = config('app.app_namespace');
        $controllerClass = "app\\{$module}\\controller\\{$controller}{$appNamespace}";
        $controllerClass = str_replace('.', '\\', $controllerClass);
        $action          = $request->action();

        try {
            Bootstrap::init($controllerClass, $action, [
                'prefix'    => env('REDIS_PREFIX', 'php-rate-limiting'),
                'fail_open' => env('RATE_LIMITING_FAIL_OPEN', false),
                'host'      => env('REDIS_HOST', '127.0.0.1'),
                'port'      => (int) env('REDIS_PORT', 6379),
                'password'  => env('REDIS_PASSWORD', null),
                'database'  => (int) env('REDIS_DATABASE', 0),
                'timeout'   => 1.0,
            ]);
        } catch (RateLimitingException $e) {
            // 429 Too Many Requests
            return json([
                'code'    => 429,
                'message' => $e->getMessage(),
            ], 429, [
                'Retry-After' => (string) $e->retryAfter,
            ]);
        } catch (RateLimitStorageException) {
            // 503 Service Unavailable (unreachable when fail_open is enabled)
            return json([
                'code'    => 503,
                'message' => '服务暂时不可用，请稍后再试',
            ], 503);
        }

        return $next($request);
    }
}
```

## 6. Test

```shell
composer test
```

测试使用内存版 `Store`，不需要启动 Redis。
