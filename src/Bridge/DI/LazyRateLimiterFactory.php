<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Bridge\DI;

use Nette\DI\Container;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Builds the Symfony factory, with its storage and lock services, on the first hit (the container keeps it):
 * inside RateLimiter's fail-open path, and not on requests that enforce no limit
 */
final readonly class LazyRateLimiterFactory implements RateLimiterFactoryInterface
{
    public function __construct(
        private Container $container,
        private string $service,
    ) {
    }

    public function create(?string $key = null): LimiterInterface
    {
        $factory = $this->container->getService($this->service);
        \assert($factory instanceof RateLimiterFactoryInterface);

        return $factory->create($key);
    }
}
