<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Bridge\Application;

use Nette\Application\Application;
use Nette\Application\IPresenter;
use Nette\Application\UI\Component;
use Nette\Application\UI\Presenter;
use Raneomik\NetteRateLimiter\Attribute\RateLimit;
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
            [$presenter, Presenter::formatActionMethod($presenter->getAction())],
            // the view as it is at startup: one changed by setView() in the action is not seen
            [$presenter, Presenter::formatRenderMethod($presenter->getView())],
        ];

        $signal = $presenter->getSignal();
        if (null !== $signal) {
            [$path, $name] = $signal;
            $component = '' === $path ? $presenter : $presenter->getComponent($path, false);
            if ($component instanceof Component) {
                $methods[] = [$component, Component::formatSignalMethod($name)];
            }
        }

        $limiters = [];
        foreach ($methods as [$object, $method]) {
            if (! method_exists($object, $method)) {
                continue;
            }

            foreach ((new \ReflectionMethod($object, $method))->getAttributes(RateLimit::class) as $attribute) {
                $limiters[$attribute->newInstance()->name] = true;
            }
        }

        foreach (array_keys($limiters) as $limiter) {
            $this->rateLimiter->enforceInPresenter((string) $limiter, (string) $presenter->getName());
        }
    }
}
