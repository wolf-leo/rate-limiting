<?php

declare(strict_types = 1);

namespace Wolfcode\RateLimiting\Tests;

use PHPUnit\Framework\TestCase;
use Wolfcode\RateLimiting\Attributes\RateLimitingMiddleware;
use Wolfcode\RateLimiting\Bootstrap;
use Wolfcode\RateLimiting\Contracts\Store;
use Wolfcode\RateLimiting\Exception\RateLimitingException;
use Wolfcode\RateLimiting\Exception\RateLimitStorageException;
use Wolfcode\RateLimiting\Tests\Fixtures\FakeStore;
use Wolfcode\RateLimiting\Tests\Fixtures\TestController;

final class BootstrapTest extends TestCase
{
    public function testMethodWithoutAttributeDoesNotTouchStore(): void
    {
        $store = new FakeStore();

        Bootstrap::init(TestController::class, 'unrestricted', ['store' => $store]);

        self::assertSame([], $store->hits);
    }

    public function testAllowsUpToLimitThenThrows(): void
    {
        $store = new FakeStore();
        $options = ['store' => $store, 'prefix' => 'pfx'];

        Bootstrap::init(TestController::class, 'limited', $options);
        Bootstrap::init(TestController::class, 'limited', $options);

        try {
            Bootstrap::init(TestController::class, 'limited', $options);
            self::fail('Expected RateLimitingException.');
        } catch (RateLimitingException $e) {
            self::assertSame(60, $e->retryAfter);
            self::assertSame(429, $e->getCode());
        }
    }

    public function testKeyContainsPrefixAndMethodNamespace(): void
    {
        $store = new FakeStore();

        Bootstrap::init(TestController::class, 'limited', ['store' => $store, 'prefix' => 'pfx']);

        self::assertSame(
            ['pfx:' . TestController::class . '::limited:fixed'],
            $store->hits
        );
    }

    public function testSameKeyInDifferentMethodsDoesNotCollide(): void
    {
        $store = new FakeStore();
        $options = ['store' => $store, 'prefix' => 'pfx'];

        Bootstrap::init(TestController::class, 'sharedA', $options);
        Bootstrap::init(TestController::class, 'sharedB', $options);

        self::assertCount(2, $store->hits);
        self::assertNotSame($store->hits[0], $store->hits[1]);
    }

    public function testDynamicKeyReceivesAttributeArgs(): void
    {
        $store = new FakeStore();

        Bootstrap::init(TestController::class, 'dynamic', ['store' => $store, 'prefix' => 'pfx']);

        self::assertStringEndsWith('::dynamic:ip:1.2.3.4', $store->hits[0]);
    }

    public function testEmptyKeyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Bootstrap::init(TestController::class, 'emptyKey', ['store' => new FakeStore()]);
    }

    public function testInvalidSecondsIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Bootstrap::init(TestController::class, 'invalidSeconds', ['store' => new FakeStore()]);
    }

    public function testMissingMethodIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Bootstrap::init(TestController::class, 'notExists', ['store' => new FakeStore()]);
    }

    public function testStorageFailureIsFailClosedByDefault(): void
    {
        $store = new FakeStore();
        $store->fail = true;

        $this->expectException(RateLimitStorageException::class);

        Bootstrap::init(TestController::class, 'limited', ['store' => $store]);
    }

    public function testStorageFailureCanFailOpen(): void
    {
        $store = new FakeStore();
        $store->fail = true;

        Bootstrap::init(TestController::class, 'limited', ['store' => $store, 'fail_open' => true]);

        self::assertSame([], $store->hits);
    }

    public function testListenerReceivesHitResult(): void
    {
        $store = new FakeStore();
        $calls = [];

        Bootstrap::init(TestController::class, 'limited', [
            'store'    => $store,
            'listener' => static function (string $key, array $result, RateLimitingMiddleware $attribute) use (&$calls): void {
                $calls[] = [$key, $result, $attribute->limit];
            },
        ]);

        self::assertCount(1, $calls);
        self::assertTrue($calls[0][1]['allowed']);
        self::assertSame(2, $calls[0][2]);
    }

    public function testAttributeRejectsInvalidConfiguration(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RateLimitingMiddleware(key: 'x', seconds: 1, limit: 0);
    }

    public function testFailOpenStringFalseIsParsedAsFalse(): void
    {
        $store = new FakeStore();
        $store->fail = true;

        $this->expectException(RateLimitStorageException::class);

        Bootstrap::init(TestController::class, 'limited', ['store' => $store, 'fail_open' => 'false']);
    }

    public function testFailOpenStringTrueAllowsRequest(): void
    {
        $store = new FakeStore();
        $store->fail = true;

        Bootstrap::init(TestController::class, 'limited', ['store' => $store, 'fail_open' => 'true']);

        self::assertSame([], $store->hits);
    }

    public function testListenerExceptionDoesNotBreakRequest(): void
    {
        $store = new FakeStore();

        Bootstrap::init(TestController::class, 'limited', [
            'store'    => $store,
            'listener' => static function (): void {
                throw new \RuntimeException('boom');
            },
        ]);

        self::assertCount(1, $store->hits);
    }

    public function testInvalidStoreResultIsTreatedAsStorageFailure(): void
    {
        $store = new class implements Store {
            public function hit(string $key, int $seconds, int $limit): array
            {
                return [];
            }
        };

        $this->expectException(RateLimitStorageException::class);

        Bootstrap::init(TestController::class, 'limited', ['store' => $store]);
    }

    public function testRetryAfterFallsBackToOneSecond(): void
    {
        $store = new class implements Store {
            public function hit(string $key, int $seconds, int $limit): array
            {
                return ['count' => $limit, 'ttl' => 0, 'allowed' => false];
            }
        };

        try {
            Bootstrap::init(TestController::class, 'limited', ['store' => $store]);
            self::fail('Expected RateLimitingException.');
        } catch (RateLimitingException $e) {
            self::assertSame(1, $e->retryAfter);
        }
    }

    public function testControlCharactersAreRemovedFromKey(): void
    {
        $store = new FakeStore();

        Bootstrap::init(TestController::class, 'controlCharKey', ['store' => $store]);

        self::assertStringEndsWith('::controlCharKey:ab', $store->hits[0]);
    }
}
