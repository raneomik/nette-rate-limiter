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
        $this->consume($name, null);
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
        $this->consume($name, $presenter);
    }

    /**
     * @return array<string, LimiterDefinition>
     */
    public function limiters(): array
    {
        return $this->limiters;
    }

    private function consume(string $name, ?string $presenter): void
    {
        $definition = $this->limiters[$name] ?? throw UnknownLimiterException::named($name);
        $counter = (null === $presenter ? '' : $presenter . '|') . $this->keyResolver->resolve($definition->key);

        try {
            $rateLimit = $definition->factory->create($counter)->consume();
        } catch (\Throwable $throwable) { // storage or lock down: a limiter must not take the application down
            $this->log($throwable);

            $this->emit(new Hit($name, $presenter, $counter, $definition->policy, null, $throwable));

            return;
        }

        $this->emit(new Hit($name, $presenter, $counter, $definition->policy, $rateLimit));

        if ($rateLimit->isAccepted()) {
            return;
        }

        $retryAfter = max(1, $rateLimit->getRetryAfter()->getTimestamp() - time());
        $this->response->setHeader('Retry-After', (string) $retryAfter);

        throw new TooManyRequestsException($name, $retryAfter);
    }

    private function log(\Throwable $throwable): void
    {
        if (! class_exists(Debugger::class)) {
            return;
        }

        try {
            Debugger::log($throwable, ILogger::EXCEPTION);
        } catch (\Throwable) { // no log directory: logging must not undo the fail-open
        }
    }

    private function emit(Hit $hit): void
    {
        foreach ($this->onConsume as $listener) {
            $listener($hit);
        }
    }
}
