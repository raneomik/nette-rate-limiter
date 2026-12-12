<?php

declare(strict_types=1);

namespace Tests\Unit\Raneomik\NetteRateLimiter\Storage;

require \dirname(__DIR__, 2) . '/bootstrap.php';

use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
use Symfony\Component\RateLimiter\Policy\Window;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Tester\Assert;
use Tester\Environment;
use Tester\TestCase;

/**
 * @testCase
 */
final class ApcuStorageTest extends TestCase
{
    protected function setUp(): void
    {
        if (! \function_exists('apcu_enabled') || ! apcu_enabled()) { // not isActive(): a mutant of it would skip the test instead of failing it
            Environment::skip('APCu is not active in this PHP (apc.enable_cli=1 needed).');
        }

        apcu_clear_cache();
    }

    public function testRoundTrip(): void
    {
        $storage = $this->storage();
        $window = new Window('a', 10, 3);

        $other = new Window('b', 10, 3);

        $storage->save($window);
        $storage->save($other);
        Assert::equal($window, $storage->fetch('a'), 'one key per counter');

        $storage->delete('a');
        Assert::null($storage->fetch('a'));
        Assert::equal($other, $storage->fetch('b'));
    }

    public function testUnknownIdIsNull(): void
    {
        Assert::null($this->storage()->fetch('nope'));
    }

    public function testExpiration(): void
    {
        $this->storage()->save(new Window('b', 30, 1));

        $entries = array_values(array_filter(
            apcu_cache_info()['cache_list'],
            static fn (array $entry): bool => str_starts_with((string) $entry['info'], 'apcu-rate-limiter:'),
        ));

        Assert::count(1, $entries);
        Assert::same(30, $entries[0]['ttl']);
    }

    private function storage(): ApcuStorage
    {
        return new ApcuStorage(new InMemoryStorage()); // never used: APCu is active here
    }
}

(new ApcuStorageTest())->run();
