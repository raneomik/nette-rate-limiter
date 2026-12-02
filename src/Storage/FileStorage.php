<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Storage;

use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Policy\SlidingWindow;
use Symfony\Component\RateLimiter\Policy\TokenBucket;
use Symfony\Component\RateLimiter\Policy\Window;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * Limiter states in files, one per counter, the expiration time as the file's mtime: shared by the PHP processes
 * of one machine. Concurrent hits are kept apart by the limiter's lock.
 */
final readonly class FileStorage implements StorageInterface
{
    private const array StateClasses = [Window::class, SlidingWindow::class, TokenBucket::class]; // a bucket serializes its Rate as a string

    private const int NoExpiration = 31_536_000; // a year: the policies always give one, the interface allows none

    public function __construct(
        private string $directory,
    ) {
    }

    public function save(LimiterStateInterface $limiterState): void
    {
        $file = $this->file($limiterState->getId());
        @mkdir($this->directory, 0o777, true);
        file_put_contents($file, serialize($limiterState), \LOCK_EX);
        touch($file, time() + ($limiterState->getExpirationTime() ?? self::NoExpiration));

        // abandoned counters (a client that never comes back) are never fetched again: sweep now and then, like session GC
        if (1 === random_int(1, 1000)) {
            $this->prune();
        }
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        // an expired state is fine: the limiters reset it themselves, so expiration only matters to prune()
        $state = @unserialize((string) @file_get_contents($this->file($limiterStateId)), [
            'allowed_classes' => self::StateClasses,
        ]);

        return $state instanceof LimiterStateInterface ? $state : null;
    }

    public function delete(string $limiterStateId): void
    {
        @unlink($this->file($limiterStateId));
    }

    /**
     * Deletes the states nobody fetches anymore (save() calls it once in a thousand)
     */
    public function prune(): void
    {
        foreach (glob($this->directory . '/*.state') ?: [] as $file) {
            if (@filemtime($file) <= time()) { // false: deleted meanwhile
                @unlink($file);
            }
        }
    }

    private function file(string $limiterStateId): string
    {
        return $this->directory . '/' . hash('xxh3', $limiterStateId) . '.state';
    }
}
