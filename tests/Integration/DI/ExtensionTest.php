<?php

declare(strict_types=1);

namespace Tests\Integration\Raneomik\NetteRateLimiter\DI;

require \dirname(__DIR__, 2) . '/bootstrap.php';

use Nette\DI\InvalidConfigurationException;
use Raneomik\NetteRateLimiter\Exception\TooManyRequestsException;
use Raneomik\NetteRateLimiter\KeyType;
use Raneomik\NetteRateLimiter\RateLimiter;
use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Tester\Assert;
use Tester\TestCase;
use Tests\Fixtures\ContainerFactory;

/**
 * @testCase
 */
final class ExtensionTest extends TestCase
{
    private const string MemoryStorage = <<<'NEON'
        services:
        	memory: Symfony\Component\RateLimiter\Storage\InMemoryStorage

        NEON;

    public function testDefinitionsCompiled(): void
    {
        $limiters = ContainerFactory::create(self::MemoryStorage . <<<'NEON'
            rateLimiter:
            	storage: @memory
            	limiters:
            		play: {policy: sliding_window, limit: 60, interval: 1 minute}
            		play-blitz: {extends: play, limit: 20}
            		new-room: {policy: fixed_window, limit: 10, interval: 10 minutes}
            		dispatch: {policy: fixed_window, limit: 5, interval: 10 seconds}
            		dispatch-all: {policy: fixed_window, limit: 30, interval: 10 seconds, key: global}
            		api: {policy: token_bucket, limit: 20, rate: {interval: 1 minute, amount: 10}, key: user}
            NEON)->getByType(RateLimiter::class)->limiters();

        Assert::same(['play', 'play-blitz', 'new-room', 'dispatch', 'dispatch-all', 'api'], array_keys($limiters));

        Assert::same('sliding_window', $limiters['play-blitz']->policy);
        Assert::same(KeyType::Client, $limiters['play-blitz']->key);
        $blitz = $limiters['play-blitz']->factory->create('k');
        for ($i = 0; 20 > $i; ++$i) {
            Assert::true($blitz->consume()->isAccepted());
        }

        Assert::false($blitz->consume()->isAccepted());

        Assert::same(KeyType::Global, $limiters['dispatch-all']->key);
        Assert::same('token_bucket', $limiters['api']->policy);
        Assert::same(KeyType::User, $limiters['api']->key);
    }

    public function testExtendsHasOwnCounter(): void
    {
        $rateLimiter = ContainerFactory::create(self::MemoryStorage . <<<'NEON'
            rateLimiter:
            	storage: @memory
            	limiters:
            		play: {policy: fixed_window, limit: 1, interval: 1 minute}
            		play-blitz: {extends: play}
            NEON)->getByType(RateLimiter::class);

        $rateLimiter->enforce('play');
        $rateLimiter->enforce('play-blitz');

        Assert::exception(static fn () => $rateLimiter->enforce('play'), TooManyRequestsException::class);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public function provideInvalidConfigurations(): iterable
    {
        yield 'extends cycle' => ["broken: {extends: other}\n\t\tother: {extends: broken}", '%A%broken%a%cycle%A%'];
        yield 'extends unknown parent' => ['broken: {extends: nope}', '%A%broken%a%nope%A%'];
        yield 'window without interval' => ['broken: {policy: fixed_window, limit: 5}', '%A%broken%a%interval%A%'];
        yield 'token bucket without rate' => ['broken: {policy: token_bucket, limit: 5}', '%A%broken%a%rate%A%'];
        yield 'limit 0' => ['broken: {policy: fixed_window, limit: 0, interval: 1 minute}', '%A%broken%A%'];
        yield 'unparsable interval' => ['broken: {policy: fixed_window, limit: 5, interval: soon}', '%A%broken%a%soon%A%'];
        yield 'no policy' => ['broken: {limit: 5, interval: 1 minute}', '%A%broken%a%policy%A%'];
        yield 'no limit' => ['broken: {policy: fixed_window, interval: 1 minute}', '%A%broken%a%limit%A%'];
        yield 'unknown policy' => ['broken: {policy: leaky, limit: 5, interval: 1 minute}', '%A%broken%a%policy%A%'];
        yield 'unknown key' => ['broken: {policy: fixed_window, limit: 5, interval: 1 minute, key: ip}', '%A%broken%a%key%A%'];
    }

    /**
     * @dataProvider provideInvalidConfigurations
     */
    public function testInvalidConfigurations(string $limiters, string $message): void
    {
        Assert::exception(
            static fn (): \Nette\DI\Container => ContainerFactory::create("rateLimiter:\n\tlimiters:\n\t\t" . $limiters),
            InvalidConfigurationException::class,
            $message,
        );
    }

    public function testDefaultStorageIsApcu(): void
    {
        Assert::type(ApcuStorage::class, ContainerFactory::create('')->getService('rateLimiter.storage'));
    }

    public function testStorageServiceVariants(): void
    {
        $container = ContainerFactory::create(self::MemoryStorage . "rateLimiter:\n\tstorage: @memory");
        Assert::same($container->getService('memory'), $container->getService('rateLimiter.storage'));

        $container = ContainerFactory::create("services:\n\tpool: Tests\\Fixtures\\Dummies\\ArrayCachePool\nrateLimiter:\n\tstorage: @pool");
        Assert::type(CacheStorage::class, $container->getService('rateLimiter.storage'));

        Assert::exception(
            static fn (): \Nette\DI\Container => ContainerFactory::create("services:\n\tsomethingElse: stdClass\nrateLimiter:\n\tstorage: @somethingElse"),
            InvalidConfigurationException::class,
            'rateLimiter.storage%a%somethingElse%a%',
        );
    }

    public function testLockVariants(): void
    {
        Assert::type(LockFactory::class, ContainerFactory::create('')->getService('rateLimiter.lockFactory'));

        Assert::false(ContainerFactory::create("rateLimiter:\n\tlock: false")->hasService('rateLimiter.lockFactory'));

        $container = ContainerFactory::create("services:\n\tmyLock: Symfony\\Component\\Lock\\LockFactory(Symfony\\Component\\Lock\\Store\\InMemoryStore())\nrateLimiter:\n\tlock: @myLock");
        Assert::same($container->getService('myLock'), $container->getService('rateLimiter.lockFactory'));

        Assert::exception(
            static fn (): \Nette\DI\Container => ContainerFactory::create("services:\n\tsomethingElse: stdClass\nrateLimiter:\n\tlock: @somethingElse"),
            InvalidConfigurationException::class,
            'rateLimiter.lock%a%somethingElse%a%',
        );
    }
}

(new ExtensionTest())->run();
