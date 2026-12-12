<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter;

use Nette\Http\IResponse;
use Raneomik\NetteRateLimiter\Exception\TooManyRequestsException;
use Raneomik\NetteRateLimiter\Exception\UnknownLimiterException;
use Tracy\Debugger;
use Tracy\ILogger;

final class RateLimiter
{
    /**
     * @var array<callable(Hit): void>
     */
    public array $onConsume = [];

    /**
     * @param array<string, LimiterDefinition> $limiters
     */
    public function __construct(
        private readonly array $limiters,
        private readonly KeyResolver $keyResolver,
        private readonly IResponse $response,
    ) {
    }

    /**
     * One counter per limiter and key (client, user or global), shared wherever this limiter is enforced
     *
     * @throws TooManyRequestsException
     * @throws UnknownLimiterException
     */
    public function enforce(string $name): void
    {
        $this->refuse($name, $this->consume($name, null));
    }

    /**
     * enforce() without the exception: false when refused, e.g. to show a form error instead of the 429 page
     *
     * @throws UnknownLimiterException
     */
    public function attempt(string $name): bool
    {
        return null === $this->consume($name, null);
    }

    /**
     * Forgets the counter of enforce() / attempt() for the current key, e.g. "login" once logged in.
     * Counters of #[RateLimit] are per presenter: not reset here.
     *
     * @throws UnknownLimiterException
     */
    public function reset(string $name): void
    {
        $definition = $this->limiters[$name] ?? throw UnknownLimiterException::named($name);

        try {
            $definition->factory->create($this->keyResolver->resolve($definition->key))->reset();
        } catch (\Throwable $throwable) { // same fail-open as consume()
            $this->log($throwable);
        }
    }

    /**
     * One counter per limiter, presenter and key
     *
     * @internal used by the #[RateLimit] attribute hook
     *
     * @throws TooManyRequestsException
     * @throws UnknownLimiterException
     */
    public function enforceInPresenter(string $name, string $presenter): void
    {
        $this->refuse($name, $this->consume($name, $presenter));
    }

    /**
     * @return array<string, LimiterDefinition>
     */
    public function limiters(): array
    {
        return $this->limiters;
    }

    /**
     * @return null|int null when accepted, else the seconds to wait (at least 1)
     */
    private function consume(string $name, ?string $presenter): ?int
    {
        $definition = $this->limiters[$name] ?? throw UnknownLimiterException::named($name);
        $counter = (null === $presenter ? '' : $presenter . '|') . $this->keyResolver->resolve($definition->key);

        try {
            $rateLimit = $definition->factory->create($counter)->consume();
        } catch (\Throwable $throwable) { // storage or lock down: a limiter must not take the application down
            $this->log($throwable);

            $this->emit(new Hit($name, $presenter, $counter, $definition->policy, null, $throwable));

            return null;
        }

        $this->emit(new Hit($name, $presenter, $counter, $definition->policy, $rateLimit));

        return $rateLimit->isAccepted()
            ? null
            : max(1, $rateLimit->getRetryAfter()->getTimestamp() - time());
    }

    private function refuse(string $name, ?int $retryAfter): void
    {
        if (null === $retryAfter) {
            return;
        }

        $this->response->setHeader('Retry-After', (string) $retryAfter);

        throw new TooManyRequestsException($name, $retryAfter);
    }

    private function log(\Throwable $throwable): void
    {
        try {
            Debugger::log($throwable, ILogger::EXCEPTION);
        } catch (\Throwable) { // no Tracy, or no log directory: logging must not undo the fail-open
        }
    }

    private function emit(Hit $hit): void
    {
        foreach ($this->onConsume as $listener) {
            $listener($hit);
        }
    }
}
