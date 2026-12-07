<?php

declare(strict_types = 1);

namespace Wolfcode\RateLimiting\Exception;

/**
 * The request was rate limited.
 */
final class RateLimitingException extends \RuntimeException
{
    /**
     * @param string $message Human-readable message
     * @param int $retryAfter Seconds until the window resets, suitable for the Retry-After header
     * @param \Throwable|null $previous Previous exception
     */
    public function __construct(
        string $message = 'Too many requests',
        public readonly int $retryAfter = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 429, $previous);
    }
}
