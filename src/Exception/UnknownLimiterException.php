<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Exception;

/**
 * Thrown in production too: a typo must never switch a limit off
 */
final class UnknownLimiterException extends \InvalidArgumentException
{
    public static function named(string $name): self
    {
        return new self(\sprintf('Rate limiter "%s" is not declared in the rateLimiter.limiters configuration.', $name));
    }
}
