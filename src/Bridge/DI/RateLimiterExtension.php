<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Bridge\DI;

use Nette;
use Nette\Application\Application;
use Nette\DI\Attributes\Hook;
use Nette\DI\ContainerBuilder;
use Nette\DI\Definitions\ServiceDefinition;
use Nette\DI\Definitions\Statement;
use Nette\DI\InvalidConfigurationException;
use Nette\DI\Phase;
use Nette\Schema\Expect;
use Psr\Cache\CacheItemPoolInterface;
use Raneomik\NetteRateLimiter\Bridge\Application\AttributeEnforcer;
use Raneomik\NetteRateLimiter\Bridge\Tracy\RateLimiterPanel;
use Raneomik\NetteRateLimiter\KeyResolver;
use Raneomik\NetteRateLimiter\KeyType;
use Raneomik\NetteRateLimiter\LimiterDefinition;
use Raneomik\NetteRateLimiter\RateLimiter;
use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
use Raneomik\NetteRateLimiter\Storage\FileStorage;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\SemaphoreStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\RateLimiter\Storage\StorageInterface;
use Tracy\Bar;

/**
 * @phpstan-type LimiterConfig array{extends?: ?string, policy?: ?string, limit?: ?int, interval?: ?string, rate?: ?array<string, mixed>, key?: ?string}
 * @phpstan-type Config array{storage: string, lock: false|string, debugger: bool, limiters: array<string, LimiterConfig>}
 * @phpstan-type SymfonyConfig array{id: string, policy: string, limit: int, interval?: string, rate?: array<string, mixed>}
 */
final class RateLimiterExtension extends Nette\DI\CompilerExtension
{
    private const array Policies = ['fixed_window', 'sliding_window', 'token_bucket'];

    private const array SymfonyOptions = ['policy', 'limit', 'interval', 'rate'];

    /**
     * What the Tracy panel shows as backends
     */
    private string $storageClass = ApcuStorage::class;

    private ?string $lockLabel = null;

    /**
     * @var array<string, Statement>
     */
    private array $limiters = [];

    public function __construct(
        private readonly bool $debugMode = false,
    ) {
    }

    #[\Override]
    public function getConfigSchema(): Nette\Schema\Schema
    {
        return Expect::structure([
            // 'apcu' (files in %tempDir% where APCu is inactive) or '@service': a Symfony StorageInterface or a PSR-6 pool
            'storage' => Expect::string('apcu'),
            // 'semaphore' (files in %tempDir% without ext-sysvsem), false, or '@service': a Symfony LockFactory
            'lock' => Expect::anyOf(false, Expect::string())->default('semaphore'),
            'debugger' => Expect::bool($this->debugMode),
            // null = not set here, inherited through extends
            'limiters' => Expect::arrayOf(
                Expect::structure([
                    'extends' => Expect::string()->nullable(),
                    'policy' => Expect::anyOf(...self::Policies)->nullable(),
                    'limit' => Expect::int()->min(1)->nullable(), // Symfony's token bucket only checks it on consume()
                    'interval' => Expect::string()->nullable(),
                    'rate' => Expect::type('array')->nullable(),
                    'key' => Expect::anyOf(...array_column(KeyType::cases(), 'value'))->nullable(),
                ])->castTo('array'),
                'string',
            ),
        ])->castTo('array');
    }

    #[Hook(Phase::Register)]
    public function register(ContainerBuilder $builder): void
    {
        /** @var Config $config */
        $config = $this->config;

        $directory = $builder->parameters['tempDir'] . '/rate-limiter'; // %tempDir% is not expanded in arguments
        if ('apcu' === $config['storage']) {
            $builder->addDefinition($this->prefix('storage'))
                ->setFactory(ApcuStorage::class, [new Statement(FileStorage::class, [$directory])])
                ->setAutowired(false);
        }

        if ('semaphore' === $config['lock']) {
            [$this->lockLabel, $arguments] = SemaphoreStore::isSupported()
                ? [SemaphoreStore::class, []]
                : [FlockStore::class, [$directory]];
            $builder->addDefinition($this->prefix('lockFactory'))
                ->setFactory(LockFactory::class, [new Statement($this->lockLabel, $arguments)])
                ->setAutowired(false);
        }

        foreach (array_keys($config['limiters']) as $name) {
            $name = (string) $name;
            $limiter = $this->resolve($name, $config['limiters']);
            // built on the first hit by LazyRateLimiterFactory: inside the fail-open path, not on every request
            $factory = $builder->addDefinition($this->prefix('limiterFactory.' . \count($this->limiters)))
                ->setFactory(RateLimiterFactory::class, [
                    $symfonyConfig = $this->symfonyConfig($name, $limiter),
                    '@' . $this->prefix('storage'),
                    false === $config['lock'] ? null : '@' . $this->prefix('lockFactory'),
                ])
                ->setAutowired(false);

            $this->limiters[$name] = new Statement(LimiterDefinition::class, [
                $name,
                $symfonyConfig['policy'],
                new Statement([KeyType::class, 'from'], [$limiter['key'] ?? KeyType::Client->value]),
                new Statement(LazyRateLimiterFactory::class, ['@container', $factory->getName()]),
            ]);
        }

        $builder->addDefinition($this->prefix('rateLimiter'))
            ->setFactory(RateLimiter::class, [
                'limiters' => $this->limiters,
                'keyResolver' => new Statement(KeyResolver::class),
            ]);
    }

    /**
     * Modify, not Discover: the services section is loaded and types are resolved by then
     */
    #[Hook(Phase::Modify)]
    public function modify(ContainerBuilder $builder): void
    {
        /** @var Config $config */
        $config = $this->config;

        $application = $builder->getByType(Application::class);
        if (null !== $application) {
            $this->serviceDefinition($application)
                ->addSetup('$onPresenter[]', [new Statement(AttributeEnforcer::class)]);
        }

        if ('apcu' !== $config['storage']) {
            [$service, $this->storageClass] = $this->serviceOfType('storage', $config['storage'], StorageInterface::class, CacheItemPoolInterface::class);
            if (is_a($this->storageClass, StorageInterface::class, true)) {
                $builder->addAlias($this->prefix('storage'), $service);
            } else {
                $builder->addDefinition($this->prefix('storage'))
                    ->setFactory(CacheStorage::class, ['@' . $service])
                    ->setAutowired(false);
                $this->storageClass = CacheStorage::class;
            }
        }

        if (\is_string($config['lock']) && 'semaphore' !== $config['lock']) {
            [$service] = $this->serviceOfType('lock', $config['lock'], LockFactory::class);
            $builder->addAlias($this->prefix('lockFactory'), $service);
            $this->lockLabel = $config['lock'];
        }

        if ($config['debugger'] && class_exists(Bar::class) && null !== $bar = $builder->getByType(Bar::class)) {
            $panel = $builder->addDefinition($this->prefix('tracyPanel'))
                ->setFactory(RateLimiterPanel::class, [$this->limiters, $this->storageClass, $this->lockLabel]);
            $this->serviceDefinition($bar)
                ->addSetup('addPanel', [$panel, 'rateLimiter']);
            $this->serviceDefinition($this->prefix('rateLimiter'))
                ->addSetup('$onConsume[]', [[$panel, 'record']]);
        }
    }

    /**
     * The limiter as RateLimiterFactory takes it, checked by Symfony itself at compile time
     *
     * @param LimiterConfig $limiter
     *
     * @return SymfonyConfig
     */
    private function symfonyConfig(string $name, array $limiter): array
    {
        // policy: Symfony requires it; limit and interval/rate: Symfony would only fail with a warning
        foreach (['limit', 'token_bucket' === ($limiter['policy'] ?? null) ? 'rate' : 'interval'] as $option) {
            if (! isset($limiter[$option])) {
                throw $this->invalid($name, $option . ' is missing');
            }
        }

        /** @var SymfonyConfig $config */
        $config = [
            'id' => $name,
        ] + array_intersect_key($limiter, array_flip(self::SymfonyOptions));

        try { // policy, interval syntax, rate options
            (new RateLimiterFactory($config, new InMemoryStorage()))->create('validation');
        } catch (\Throwable $throwable) {
            throw $this->invalid($name, $throwable->getMessage(), $throwable);
        }

        return $config;
    }

    /**
     * The limiter's own settings over its parent's, recursively
     *
     * @param array<string, LimiterConfig> $limiters
     * @param list<string> $chain
     *
     * @return LimiterConfig
     */
    private function resolve(string $name, array $limiters, array $chain = []): array
    {
        $root = $chain[0] ?? $name;
        if (\in_array($name, $chain, true)) {
            throw $this->invalid($root, 'extends cycle ' . implode(' → ', [...$chain, $name]));
        }

        $own = array_filter(
            $limiters[$name] ?? throw $this->invalid($root, \sprintf('extends unknown limiter "%s"', $name)),
            static fn (mixed $value): bool => null !== $value,
        );
        $parent = $own['extends'] ?? null;
        unset($own['extends']);

        return null === $parent ? $own : [...$this->resolve($parent, $limiters, [...$chain, $name]), ...$own];
    }

    /**
     * @return array{string, string} the service name and its type
     */
    private function serviceOfType(string $option, string $reference, string ...$types): array
    {
        $service = ltrim($reference, '@');
        if (! str_starts_with($reference, '@') || ! $this->getContainerBuilder()->hasDefinition($service)) {
            throw new InvalidConfigurationException(\sprintf('rateLimiter.%s: "%s" is not a "@service" reference to an existing service.', $option, $reference));
        }

        $type = (string) $this->getContainerBuilder()->getDefinition($service)->getType();
        foreach ($types as $expected) {
            if (is_a($type, $expected, true)) {
                return [$service, $type];
            }
        }

        throw new InvalidConfigurationException(\sprintf('rateLimiter.%s: service "%s" is a %s, not a %s.', $option, $service, $type ?: 'service of unknown type', implode(' nor a ', $types)));
    }

    private function serviceDefinition(string $name): ServiceDefinition
    {
        $definition = $this->getContainerBuilder()->getDefinition($name);
        \assert($definition instanceof ServiceDefinition);

        return $definition;
    }

    private function invalid(string $limiter, string $reason, ?\Throwable $previous = null): InvalidConfigurationException
    {
        return new InvalidConfigurationException(\sprintf('rateLimiter.limiters.%s: %s', $limiter, $reason), previous: $previous);
    }
}
