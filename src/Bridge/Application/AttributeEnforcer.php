<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Bridge\Application;

use Nette\Application\Application;
use Nette\Application\IPresenter;
use Nette\Application\UI\Component;
use Nette\Application\UI\Presenter;
use Nette\ComponentModel\Container;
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

    /**
     * The class of the component receiving the signal, without creating it: this runs before the presenter's
     * startup(), which component factories may depend on. An existing component is taken as is; otherwise the
     * return type of its createComponent<Name>() factory, level by level.
     *
     * @return class-string|null null = unknown (no factory or no class return type): the signal is not limited
     */
    private function componentClass(Presenter $presenter, string $path): ?string
    {
        $component = $presenter;
        $class = $presenter::class;

        foreach (explode(Component::NameSeparator, $path) as $name) {
            $component = $component instanceof Container ? ($component->getComponents()[$name] ?? null) : null;
            if (null !== $component) {
                $class = $component::class;

                continue;
            }

            $factory = 'createComponent' . ucfirst($name);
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
