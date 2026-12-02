<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Storage;

use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * Limiter states in APCu: shared by every thread/worker of one PHP instance, not between servers.
 * Without APCu (extension missing, CLI without apc.enable_cli), in the fallback storage: decided on each call,
 * since the container may be compiled where APCu is not the same as where it runs.
 */
final readonly class ApcuStorage implements StorageInterface
{
    private const string Prefix = 'apcu-rate-limiter:';

    public function __construct(
        private StorageInterface $fallback,
    ) {
    }

    public static function isActive(): bool
    {
        return \function_exists('apcu_enabled') && apcu_enabled();
    }

    public function save(LimiterStateInterface $limiterState): void
    {
        if (self::isActive()) {
            apcu_store($this->key($limiterState->getId()), $limiterState, $limiterState->getExpirationTime() ?? 0);
        } else {
            $this->fallback->save($limiterState);
        }
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        if (! self::isActive()) {
            return $this->fallback->fetch($limiterStateId);
        }

        $state = apcu_fetch($this->key($limiterStateId));

        return $state instanceof LimiterStateInterface ? $state : null;
    }

    public function delete(string $limiterStateId): void
    {
        if (self::isActive()) {
            apcu_delete($this->key($limiterStateId));
        } else {
            $this->fallback->delete($limiterStateId);
        }
    }

    private function key(string $limiterStateId): string
    {
        return self::Prefix . hash('xxh3', $limiterStateId);
    }
}
