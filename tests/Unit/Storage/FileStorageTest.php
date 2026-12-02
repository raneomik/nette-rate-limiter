<?php

declare(strict_types=1);

namespace Tests\Unit\Raneomik\NetteRateLimiter\Storage;

require \dirname(__DIR__, 2) . '/bootstrap.php';

use Raneomik\NetteRateLimiter\Storage\FileStorage;
use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Policy\Rate;
use Symfony\Component\RateLimiter\Policy\SlidingWindow;
use Symfony\Component\RateLimiter\Policy\TokenBucket;
use Symfony\Component\RateLimiter\Policy\Window;
use Tester\Assert;
use Tester\TestCase;

/**
 * @testCase
 */
final class FileStorageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \dirname(__DIR__, 3) . '/var/file-storage/' . uniqid('', true);
    }

    public function testRoundTripOfEveryPolicyState(): void
    {
        $storage = new FileStorage($this->dir);

        foreach ([new Window('a', 10, 3), new SlidingWindow('b', 10), new TokenBucket('c', 5, Rate::perMinute(2))] as $state) {
            $storage->save($state);
            Assert::equal($state, $storage->fetch($state->getId()));

            $storage->delete($state->getId());
            Assert::null($storage->fetch($state->getId()));
        }
    }

    public function testUnknownIdIsNull(): void
    {
        Assert::null((new FileStorage($this->dir))->fetch('nope'));
    }

    public function testExpirationIsTheFileMtime(): void
    {
        (new FileStorage($this->dir))->save(new Window('a', 10, 3));

        Assert::same(time() + 10, filemtime($this->file()));
    }

    public function testPruneDeletesOnlyExpiredStates(): void
    {
        $storage = new FileStorage($this->dir);
        $storage->save(new Window('old', 10, 3));
        touch($this->file(), time() - 1);
        $storage->save(new Window('new', 10, 3));

        $storage->prune();

        Assert::count(1, glob($this->dir . '/*') ?: []);
        Assert::type(Window::class, $storage->fetch('new'));
    }

    public function testForgedStateOfAnotherClassIsRefused(): void
    {
        $storage = new FileStorage($this->dir);
        $storage->save(new Window('a', 10, 3));
        file_put_contents($this->file(), serialize(new ForgedState()));

        Assert::null($storage->fetch('a'));
    }

    private function file(): string
    {
        $files = glob($this->dir . '/*') ?: [];
        Assert::count(1, $files);

        return $files[0];
    }
}

final class ForgedState implements LimiterStateInterface
{
    public function getId(): string
    {
        return 'a';
    }

    public function getExpirationTime(): int
    {
        return 10;
    }
}

(new FileStorageTest())->run();
