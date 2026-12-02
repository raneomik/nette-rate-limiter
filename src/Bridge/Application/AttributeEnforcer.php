<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Bridge\Application;

use Nette\Application\Application;
use Nette\Application\IPresenter;
use Nette\Application\UI\Component;
use Nette\Application\UI\Presenter;
use Raneomik\NetteRateLimiter\Attribute\RateLimit;
use Raneomik\NetteRateLimiter\Exception\TooManyRequestsException;
use Raneomik\NetteRateLimiter\RateLimiter;

/**
 * Application::onPresenter hook: reads #[RateLimit] at presenter startup, before the action and the signal run
 */
final readonly class AttributeEnforcer
{
    public function __construct(
        private RateLimiter $rateLimiter,
    ) {
    }

    public function __invoke(Application $application, IPresenter $presenter): void
    {
        if ($presenter instanceof Presenter) {
            $presenter->onStartup[] = $this->enforce(...);
        }
    }

    private function enforce(Presenter $presenter): void
    {
        $methods = [
            [$presenter::class, Presenter::formatActionMethod($presenter->getAction())],
            // the view as it is at startup: one changed by setView() in the action is not seen
            [$presenter::class, Presenter::formatRenderMethod($presenter->getView())],
        ];

        $signal = $presenter->getSignal();
        if (null !== $signal) {
            [$path, $name] = $signal;
            $receiver = '' === $path ? $presenter::class : $this->componentClass($presenter, $path);
            if (null !== $receiver) {
                $methods[] = [$receiver, Component::formatSignalMethod($name)];
            }
        }

        foreach ($this->limiters($methods, $presenter) as $limiter => $onExceeded) {
            try {
                $this->rateLimiter->enforceInPresenter((string) $limiter, (string) $presenter->getName());
            } catch (TooManyRequestsException $exception) {
                if (null !== $onExceeded) {
                    // ends the request by throwing Nette's AbortException; may be private (PHPStan then reports it unused)
                    (new \ReflectionMethod($presenter, $onExceeded))->invoke($presenter, $exception);
                }

                throw $exception;
            }
        }
    }

    /**
     * @param array<int, array<class-string|string|int, string>> $methods
     * @return iterable<string, ?string> limiter's name => onExceeded method
     */
    private function limiters(array $methods, Presenter $presenter): iterable
    {
        $limiters = [];
        foreach ($methods as [$class, $method]) {
            if (! method_exists($class, $method)) {
                continue;
            }

            $rateLimitAttributes = (new \ReflectionMethod($class, $method))->getAttributes(RateLimit::class);
            foreach ($rateLimitAttributes as $attribute) {
                $rateLimit = $attribute->newInstance();
                if (null !== $rateLimit->onExceeded && ! method_exists($presenter, $rateLimit->onExceeded)) {
                    throw new \LogicException(\sprintf(
                        '#[RateLimit(\'%1$s\', onExceeded: \'%2$s\')]: %3$s has no method %2$s().',
                        $rateLimit->name,
                        $rateLimit->onExceeded,
                        $presenter::class,
                    ));
                }

                $limiters[$rateLimit->name] ??= $rateLimit->onExceeded;
            }
        }

        return $limiters;
    }

    /**
     * The class of the component receiving the signal, without creating it: this runs before the presenter's
     * startup(), which component factories may depend on. Read from the return type of the createComponent<Name>()
     * factories, level by level.
     *
     * @return class-string|null null = unknown (no factory or no class return type): the signal is not limited
     */
    private function componentClass(Presenter $presenter, string $path): ?string
    {
        $class = $presenter::class;

        foreach (explode(Component::NameSeparator, $path) as $name) {
            $factory = 'createComponent' . $name; // method names are case-insensitive
            $type = method_exists($class, $factory) ? (new \ReflectionMethod($class, $factory))->getReturnType() : null;
            if (! $type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                return null;
            }

            /** @var class-string $class */
            $class = $type->getName();
        }

        return $class;
    }
}
