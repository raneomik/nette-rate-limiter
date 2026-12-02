<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter;

use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * One limiter of the rateLimiter.limiters configuration, compiled by the extension
 */
final readonly class LimiterDefinition
{
    public function __construct(
        public string $name,
        public string $policy,
        public KeyType $key,
        public RateLimiterFactoryInterface $factory,
    ) {
    }
}
