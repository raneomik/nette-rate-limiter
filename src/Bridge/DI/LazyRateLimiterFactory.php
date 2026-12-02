<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Bridge\DI;

use Nette\DI\Container;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Builds the Symfony factory, with its storage and lock services, on the first hit:
 * inside RateLimiter's fail-open path, and not on requests that enforce no limit
 */
final class LazyRateLimiterFactory implements RateLimiterFactoryInterface
{
    private ?RateLimiterFactoryInterface $factory = null;

    public function __construct(
        private readonly Container $container,
        private readonly string $service,
    ) {
    }

    public function create(?string $key = null): LimiterInterface
    {
        return ($this->factory ??= $this->factory())->create($key);
    }

    private function factory(): RateLimiterFactoryInterface
    {
        $factory = $this->container->getService($this->service);
        if (! $factory instanceof RateLimiterFactoryInterface) {
            throw new \LogicException(\sprintf('Service "%s" is not a %s.', $this->service, RateLimiterFactoryInterface::class));
        }

        return $factory;
    }
}
