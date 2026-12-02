<?php

declare(strict_types=1);

namespace Tests\Unit\Raneomik\NetteRateLimiter\Storage;

require \dirname(__DIR__, 2) . '/bootstrap.php';

use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
use Symfony\Component\RateLimiter\Policy\Window;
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
        if (! ApcuStorage::isActive()) {
            Environment::skip('APCu is not active in this PHP (apc.enable_cli=1 needed).');
        }

        apcu_clear_cache();
    }

    public function testRoundTrip(): void
    {
        $storage = new ApcuStorage();
        $window = new Window('a', 10, 3);

        $storage->save($window);
        Assert::equal($window, $storage->fetch('a'));

        $storage->delete('a');
        Assert::null($storage->fetch('a'));
    }

    public function testUnknownIdIsNull(): void
    {
        Assert::null((new ApcuStorage())->fetch('nope'));
    }

    public function testExpiration(): void
    {
        (new ApcuStorage())->save(new Window('b', 30, 1));

        $entries = array_values(array_filter(
            apcu_cache_info()['cache_list'],
            static fn (array $entry): bool => str_starts_with((string) $entry['info'], 'apcu-rate-limiter:'),
        ));

        Assert::count(1, $entries);
        Assert::same(30, $entries[0]['ttl']);
    }

    public function testDisabledApcuNeverLimits(): void
    {
        $output = shell_exec(\sprintf(
            '%s -d apc.enable_cli=0 %s',
            escapeshellarg(\PHP_BINARY),
            escapeshellarg(\dirname(__DIR__, 2) . '/fixtures/apcu_disabled.php'),
        ));

        Assert::same('{"accepted":5,"active":false}', trim((string) $output));
    }
}

(new ApcuStorageTest())->run();
