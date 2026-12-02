<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter;

use Symfony\Component\RateLimiter\RateLimit;

/**
 * One consumed token, as listeners of RateLimiter::$onConsume (the Tracy panel) see it
 */
final readonly class Hit
{
    public function __construct(
        public string $limiter,
        public ?string $presenter,
        public string $counter,
        public string $policy,
        public ?RateLimit $rateLimit,
        public ?\Throwable $failure = null,
    ) {
    }

    /**
     * A failed storage lets the request through
     */
    public function accepted(): bool
    {
        return ! $this->rateLimit instanceof RateLimit || $this->rateLimit->isAccepted();
    }
}
