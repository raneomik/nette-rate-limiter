<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Storage;

use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * Limiter states in APCu: shared by every thread/worker of one PHP instance, not between servers.
 * Without APCu (CLI without apc.enable_cli, extension missing) nothing is stored, so nothing is limited:
 * a limiter must not take the application down.
 */
final class ApcuStorage implements StorageInterface
{
    private const string Prefix = 'nette-rate-limiter:';

    public static function isActive(): bool
    {
        return \function_exists('apcu_enabled') && apcu_enabled();
    }

    public function save(LimiterStateInterface $limiterState): void
    {
        if (self::isActive()) {
            apcu_store($this->key($limiterState->getId()), $limiterState, $limiterState->getExpirationTime() ?? 0);
        }
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        $state = self::isActive() ? apcu_fetch($this->key($limiterStateId)) : null;

        return $state instanceof LimiterStateInterface ? $state : null;
    }

    public function delete(string $limiterStateId): void
    {
        if (self::isActive()) {
            apcu_delete($this->key($limiterStateId));
        }
    }

    private function key(string $limiterStateId): string
    {
        return self::Prefix . hash('xxh3', $limiterStateId);
    }
}
