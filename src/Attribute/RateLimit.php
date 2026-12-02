<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Attribute;

/**
 * Enforces a limiter of the rateLimiter.limiters configuration before the action, view or signal runs.
 * One counter per limiter and presenter; one hit per request even if several methods of it carry the limiter.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class RateLimit
{
    /**
     * @param string|null $onExceeded a method of the presenter, called with the TooManyRequestsException instead of
     *                                the 429 page; it must end the request (redirect(), sendTemplate(), sendPayload()…), else the 429 is thrown
     */
    public function __construct(
        public string $name,
        public ?string $onExceeded = null,
    ) {
    }
}
