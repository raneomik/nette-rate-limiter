<?php

declare(strict_types=1);

namespace Tests\Unit\Raneomik\NetteRateLimiter;

require __DIR__ . '/../bootstrap.php';

use Nette\Http\Request;
use Nette\Http\UrlScript;
use Raneomik\NetteRateLimiter\Exception\TooManyRequestsException;
use Raneomik\NetteRateLimiter\Exception\UnknownLimiterException;
use Raneomik\NetteRateLimiter\Hit;
use Raneomik\NetteRateLimiter\KeyResolver;
use Raneomik\NetteRateLimiter\KeyType;
use Raneomik\NetteRateLimiter\LimiterDefinition;
use Raneomik\NetteRateLimiter\RateLimiter;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\RateLimiter\Storage\StorageInterface;
use Tester\Assert;
use Tester\TestCase;
use Tests\Fixtures\Dummies\DummyResponse;
use Tests\Fixtures\Dummies\FailingStorage;
use Tracy\Debugger;

/**
 * @testCase
 */
final class RateLimiterTest extends TestCase
{
    private DummyResponse $response;

    protected function setUp(): void
    {
        $this->response = new DummyResponse();
    }

    public function testAllowsUpToLimit(): void
    {
        $rateLimiter = $this->rateLimiter(2);
        $rateLimiter->enforce('a');
        $rateLimiter->enforce('a');

        $exception = Assert::exception(static fn () => $rateLimiter->enforce('a'), TooManyRequestsException::class);
        \assert($exception instanceof TooManyRequestsException);
        Assert::same(429, $exception->getCode());
        Assert::same('a', $exception->getLimiter());
        Assert::match('Rate limiter "a" refused the request, retry after %d% s.', $exception->getMessage());
        // Symfony rounds the end of the window up: 61 s at most for a 1-minute window
        Assert::true(1 <= $exception->getRetryAfter() && 61 >= $exception->getRetryAfter());
    }

    public function testSetsRetryAfterHeader(): void
    {
        $rateLimiter = $this->rateLimiter(1);
        $rateLimiter->enforce('a');

        try {
            $rateLimiter->enforce('a');
            Assert::fail('The second hit must be refused.');
        } catch (TooManyRequestsException $tooManyRequestsException) {
            Assert::same((string) $tooManyRequestsException->getRetryAfter(), $this->response->getHeader('Retry-After'));
        }
    }

    public function testUnknownName(): void
    {
        $rateLimiter = $this->rateLimiter(1);

        Assert::exception(static fn () => $rateLimiter->enforce('missing'), UnknownLimiterException::class, 'Rate limiter "missing" is not declared in the rateLimiter.limiters configuration.');
        Assert::exception(static fn () => $rateLimiter->enforceInPresenter('missing', 'Home'), UnknownLimiterException::class);
    }

    public function testPresenterScopesCounter(): void
    {
        $rateLimiter = $this->rateLimiter(1);
        $rateLimiter->enforceInPresenter('a', 'Game:TicTacToe');
        $rateLimiter->enforceInPresenter('a', 'Game:RockPaperScissors');

        Assert::exception(static fn () => $rateLimiter->enforceInPresenter('a', 'Game:TicTacToe'), TooManyRequestsException::class);
    }

    public function testEnforceSharesByName(): void
    {
        $rateLimiter = $this->rateLimiter(1);
        $rateLimiter->enforce('a');

        Assert::exception(static fn () => $rateLimiter->enforce('a'), TooManyRequestsException::class);
    }

    public function testStorageFailureLetsThrough(): void
    {
        $rateLimiter = $this->rateLimiter(1, new FailingStorage());
        $hits = [];
        $rateLimiter->onConsume[] = static function (Hit $hit) use (&$hits): void {
            $hits[] = $hit;
        };

        $rateLimiter->enforce('a');
        $rateLimiter->enforce('a');
        $rateLimiter->enforce('a');

        Assert::count(3, $hits);
        foreach ($hits as $hit) {
            Assert::type(\RuntimeException::class, $hit->failure);
            Assert::null($hit->rateLimit);
            Assert::true($hit->accepted());
        }
    }

    public function testStorageFailureIsLogged(): void
    {
        $logDirectory = __DIR__ . '/../output/' . uniqid('log-', true);
        @mkdir($logDirectory, recursive: true);
        Debugger::$logDirectory = $logDirectory;

        $this->rateLimiter(1, new FailingStorage())->enforce('a');

        Assert::contains('storage down', (string) file_get_contents($logDirectory . '/exception.log'));
    }

    public function testOnConsumeReceivesHits(): void
    {
        $rateLimiter = $this->rateLimiter(2);
        $hits = [];
        $rateLimiter->onConsume[] = static function (Hit $hit) use (&$hits): void {
            $hits[] = $hit;
        };

        $rateLimiter->enforce('a');
        $rateLimiter->enforceInPresenter('a', 'Home');

        Assert::count(2, $hits);
        Assert::same('a', $hits[0]->limiter);
        Assert::null($hits[0]->presenter);
        Assert::same('client:203.0.113.7', $hits[0]->counter);
        Assert::same('fixed_window', $hits[0]->policy);
        Assert::same(1, $hits[0]->rateLimit?->getRemainingTokens());
        Assert::null($hits[0]->failure);
        Assert::true($hits[0]->accepted());

        Assert::same('Home', $hits[1]->presenter);
        Assert::same('Home|client:203.0.113.7', $hits[1]->counter);
    }

    public function testAttemptReturnsInsteadOfThrowing(): void
    {
        $rateLimiter = $this->rateLimiter(1);

        Assert::true($rateLimiter->attempt('a'));
        Assert::false($rateLimiter->attempt('a'));
        Assert::null($this->response->getHeader('Retry-After'), 'no 429: the page answers itself');
        Assert::exception(static fn () => $rateLimiter->enforce('a'), TooManyRequestsException::class);
        Assert::exception(static fn (): bool => $rateLimiter->attempt('missing'), UnknownLimiterException::class);
    }

    public function testStorageFailureLetsAttemptThrough(): void
    {
        Assert::true($this->rateLimiter(1, new FailingStorage())->attempt('a'));
    }

    public function testResetForgetsTheCounter(): void
    {
        $rateLimiter = $this->rateLimiter(1);
        $rateLimiter->enforce('a');
        $rateLimiter->enforceInPresenter('a', 'Home');

        $rateLimiter->reset('a');

        Assert::true($rateLimiter->attempt('a'));
        Assert::exception(static fn () => $rateLimiter->enforceInPresenter('a', 'Home'), TooManyRequestsException::class);
        Assert::exception(static fn () => $rateLimiter->reset('missing'), UnknownLimiterException::class);
    }

    public function testResetFailureIsSwallowed(): void
    {
        Debugger::$logDirectory = __DIR__ . '/../output/' . uniqid('log-', true);
        @mkdir(Debugger::$logDirectory, recursive: true);

        $this->rateLimiter(1, new FailingStorage())->reset('a');

        Assert::contains('storage down', (string) file_get_contents(Debugger::$logDirectory . '/exception.log'));
    }

    public function testLimitersAreListed(): void
    {
        Assert::same(['a'], array_keys($this->rateLimiter(1)->limiters()));
    }

    private function rateLimiter(int $limit, StorageInterface $storage = new InMemoryStorage()): RateLimiter
    {
        $factory = new RateLimiterFactory([
            'id' => 'a',
            'policy' => 'fixed_window',
            'limit' => $limit,
            'interval' => '1 minute',
        ], $storage);

        return new RateLimiter(
            [
                'a' => new LimiterDefinition('a', 'fixed_window', KeyType::Client, $factory),
            ],
            new KeyResolver(new Request(new UrlScript('http://localhost/'), remoteAddress: '203.0.113.7')),
            $this->response,
        );
    }
}

(new RateLimiterTest())->run();
