<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dummies;

use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * A storage that is down (Redis unreachable…)
 */
final class FailingStorage implements StorageInterface
{
    public function save(LimiterStateInterface $limiterState): void
    {
        throw new \RuntimeException('storage down');
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        throw new \RuntimeException('storage down');
    }

    public function delete(string $limiterStateId): void
    {
        throw new \RuntimeException('storage down');
    }
}
