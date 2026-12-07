<?php

declare(strict_types = 1);

namespace Wolfcode\RateLimiting\Exception;

/**
 * The storage layer (Redis, etc.) is unavailable.
 *
 * Kept separate from RateLimitingException (request throttled) so callers can
 * decide between 429 and 503, and whether to fail open.
 */
final class RateLimitStorageException extends \RuntimeException {}
