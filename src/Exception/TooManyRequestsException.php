<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Exception;

use Nette\Application\BadRequestException;
use Nette\Http\IResponse;

/**
 * 429, rendered by the application's 4xx error presenter (the Retry-After header is already set)
 */
final class TooManyRequestsException extends BadRequestException
{
    protected $code = IResponse::S429_TooManyRequests;

    public function __construct(
        private readonly string $limiter,
        private readonly int $retryAfter,
    ) {
        parent::__construct(\sprintf('Rate limiter "%s" refused the request, retry after %d s.', $limiter, $retryAfter));
    }

    public function getLimiter(): string
    {
        return $this->limiter;
    }

    /**
     * @return int seconds, at least 1
     */
    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }
}
