<?php

declare(strict_types=1);

namespace Tests\Integration\Raneomik\NetteRateLimiter\Application;

require \dirname(__DIR__, 2) . '/bootstrap.php';

use Nette\Application\Application;
use Nette\Application\Request;
use Raneomik\NetteRateLimiter\Exception\TooManyRequestsException;
use Raneomik\NetteRateLimiter\Exception\UnknownLimiterException;
use Tester\Assert;
use Tester\TestCase;
use Tests\Fixtures\ContainerFactory;

/**
 * @testCase
 */
final class AttributeTest extends TestCase
{
    private Application $application;

    protected function setUp(): void
    {
        $this->application = ContainerFactory::create(<<<'NEON'
            services:
            	memory: Symfony\Component\RateLimiter\Storage\InMemoryStorage

            rateLimiter:
            	storage: @memory
            	limiters:
            		play: {policy: fixed_window, limit: 2, interval: 1 minute}
            		cap: {policy: fixed_window, limit: 1, interval: 1 minute, key: global}
            NEON)->getByType(Application::class);
    }

    public function testActionLimited(): void
    {
        $this->request('GameA', 'move');
        $this->request('GameA', 'move');

        Assert::exception(fn () => $this->request('GameA', 'move'), TooManyRequestsException::class);
    }

    public function testOneHitPerRequestAcrossMethods(): void
    {
        // action, view and signal all carry #[RateLimit('play')]: one hit per request, so 2 requests pass
        $this->request('GameA', 'move', 'move');
        $this->request('GameA', 'move', 'move');

        Assert::exception(fn () => $this->request('GameA', 'move', 'move'), TooManyRequestsException::class);
    }

    public function testCounterPerPresenter(): void
    {
        $this->request('GameA', 'move');
        $this->request('GameA', 'move');

        Assert::noError(function (): void {
            $this->request('GameB', 'move');
            $this->request('GameB', 'move');
        });
    }

    public function testRepeatableAttributes(): void
    {
        $this->request('GameA', 'double');

        $exception = Assert::exception(fn () => $this->request('GameA', 'double'), TooManyRequestsException::class);
        \assert($exception instanceof TooManyRequestsException);
        Assert::same('cap', $exception->getLimiter());
    }

    public function testComponentSignal(): void
    {
        $this->request('GameA', 'free', 'dummy-ping');
        $this->request('GameA', 'free', 'dummy-ping');

        Assert::exception(fn () => $this->request('GameA', 'free', 'dummy-ping'), TooManyRequestsException::class);
    }

    public function testNoAttributeNoLimit(): void
    {
        Assert::noError(function (): void {
            for ($i = 0; 10 > $i; ++$i) {
                $this->request('GameA', 'free');
            }
        });
    }

    public function testUnreachableStorageLetsThrough(): void
    {
        // the storage service fails when created: the application must still start, and requests pass
        $application = ContainerFactory::create(<<<'NEON'
            services:
            	unreachable: Tests\Fixtures\Dummies\UnreachableStorage

            rateLimiter:
            	storage: @unreachable
            	limiters:
            		play: {policy: fixed_window, limit: 1, interval: 1 minute}
            		cap: {policy: fixed_window, limit: 1, interval: 1 minute}
            NEON)->getByType(Application::class);

        Assert::noError(static function () use ($application): void {
            for ($i = 0; 3 > $i; ++$i) {
                $application->processRequest(new Request('GameA', 'GET', [
                    'action' => 'move',
                ]));
            }
        });
    }

    public function testSignalOfUnknownComponent(): void
    {
        // left to Nette's own signal handling: the attribute hook must not fail on it first
        Assert::noError(fn () => $this->request('GameA', 'free', 'missing-ping'));
    }

    public function testUnknownNameInAttribute(): void
    {
        Assert::exception(fn () => $this->request('GameA', 'unknown'), UnknownLimiterException::class);
    }

    private function request(string $presenter, string $action, ?string $signal = null): void
    {
        $this->application->processRequest(new Request($presenter, 'GET', array_filter([
            'action' => $action,
            'do' => $signal,
        ])));
    }
}

(new AttributeTest())->run();
