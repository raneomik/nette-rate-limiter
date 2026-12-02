<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dummies;

use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * A storage whose backend is down when the service is created (a Redis client connecting in its constructor)
 */
final class UnreachableStorage implements StorageInterface
{
    public function __construct()
    {
        throw new \RuntimeException('connection refused');
    }

    public function save(LimiterStateInterface $limiterState): void
    {
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        return null;
    }

    public function delete(string $limiterStateId): void
    {
    }
}
