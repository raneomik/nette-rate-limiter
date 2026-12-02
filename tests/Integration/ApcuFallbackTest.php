<?php

declare(strict_types=1);

namespace Tests\Integration\Raneomik\NetteRateLimiter;

require __DIR__ . '/../bootstrap.php';

use Raneomik\NetteRateLimiter\Bridge\Tracy\RateLimiterPanel;
use Raneomik\NetteRateLimiter\Exception\TooManyRequestsException;
use Raneomik\NetteRateLimiter\RateLimiter;
use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
use Symfony\Component\RateLimiter\Policy\Window;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Tester\Assert;
use Tester\TestCase;
use Tests\Fixtures\ContainerFactory;

/**
 * Where APCu is inactive, the default storage keeps limiting, in files
 *
 * @testCase
 * @phpIni apc.enable_cli=0
 */
final class ApcuFallbackTest extends TestCase
{
    public function testStorageDelegatesToItsFallback(): void
    {
        Assert::false(ApcuStorage::isActive());
        $fallback = new InMemoryStorage();
        $storage = new ApcuStorage($fallback);
        $window = new Window('a', 10, 3);

        $storage->save($window);
        Assert::equal($window, $fallback->fetch('a'));
        Assert::equal($window, $storage->fetch('a'));

        $storage->delete('a');
        Assert::null($fallback->fetch('a'));
    }

    public function testDefaultContainerCountsInTempDir(): void
    {
        $container = ContainerFactory::create(<<<'NEON'
            rateLimiter:
            	limiters:
            		play: {policy: fixed_window, limit: 1, interval: 1 minute}
            NEON);
        $rateLimiter = $container->getByType(RateLimiter::class);

        $rateLimiter->enforce('play');

        Assert::exception(static fn () => $rateLimiter->enforce('play'), TooManyRequestsException::class);
        Assert::count(1, glob($container->getParameters()['tempDir'] . '/rate-limiter/*.state') ?: []);
    }

    public function testPanelShowsTheFileFallback(): void
    {
        Assert::contains('<td>FileStorage (APCu inactive)</td>', (new RateLimiterPanel([], ApcuStorage::class, null))->getPanel());
        Assert::contains('<td>InMemoryStorage</td>', (new RateLimiterPanel([], InMemoryStorage::class, null))->getPanel());
    }
}

(new ApcuFallbackTest())->run();
