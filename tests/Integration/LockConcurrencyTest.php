<?php

declare(strict_types=1);

namespace Tests\Integration\Raneomik\NetteRateLimiter;

require __DIR__ . '/../bootstrap.php';

use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\SemaphoreStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Tester\Assert;
use Tester\Environment;
use Tester\TestCase;

/**
 * The default backends (APCu + semaphore) must not lose hits when several workers consume at once.
 * Processes here, not FrankenPHP threads: those are to be checked in a real worker.
 *
 * @testCase
 */
final class LockConcurrencyTest extends TestCase
{
    private const int Workers = 8;

    private const int HitsPerWorker = 50;

    public function testDefaultLockSerializesProcesses(): void
    {
        if (! \function_exists('pcntl_fork') || ! \function_exists('posix_kill') || ! SemaphoreStore::isSupported() || ! ApcuStorage::isActive()) {
            Environment::skip('Needs pcntl, posix, sysvsem and APCu.');
        }

        apcu_clear_cache();
        $factory = new RateLimiterFactory([
            'id' => 'concurrency',
            'policy' => 'fixed_window',
            'limit' => 1000,
            'interval' => '1 hour',
        ], new ApcuStorage(new InMemoryStorage()), new LockFactory(new SemaphoreStore()));

        $children = [];
        for ($worker = 0; self::Workers > $worker; ++$worker) {
            $pid = pcntl_fork();
            if (0 === $pid) {
                for ($hit = 0; self::HitsPerWorker > $hit; ++$hit) {
                    $factory->create('k')->consume();
                }

                posix_kill((int) getmypid(), \SIGKILL); // no shutdown handlers: Tester's would report for the child
            }

            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        Assert::same(1000 - self::Workers * self::HitsPerWorker, $factory->create('k')->consume(0)->getRemainingTokens());
    }
}

(new LockConcurrencyTest())->run();
