<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Bridge\DI;

use Nette;
use Nette\Application\Application;
use Nette\DI\Definitions\ServiceDefinition;
use Nette\DI\Definitions\Statement;
use Nette\DI\InvalidConfigurationException;
use Nette\Schema\Expect;
use Psr\Cache\CacheItemPoolInterface;
use Raneomik\NetteRateLimiter\Bridge\Application\AttributeEnforcer;
use Raneomik\NetteRateLimiter\Bridge\Tracy\RateLimiterPanel;
use Raneomik\NetteRateLimiter\KeyResolver;
use Raneomik\NetteRateLimiter\KeyType;
use Raneomik\NetteRateLimiter\LimiterDefinition;
use Raneomik\NetteRateLimiter\RateLimiter;
use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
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
 */
final class RateLimiterExtension extends Nette\DI\CompilerExtension
{
    private const array Policies = ['fixed_window', 'sliding_window', 'token_bucket'];

    /**
     * What the Tracy panel shows as backends
     */
    private string $storageClass = ApcuStorage::class;

    private ?string $lockLabel = null;

    /**
     * @var array<string, ServiceDefinition>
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
            // 'apcu' or '@service': a Symfony StorageInterface or a PSR-6 pool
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

    #[\Override]
    public function loadConfiguration(): void
    {
        $builder = $this->getContainerBuilder();
        /** @var Config $config */
        $config = $this->config;

        if ('apcu' === $config['storage']) {
            $builder->addDefinition($this->prefix('storage'))
                ->setFactory(ApcuStorage::class)
                ->setAutowired(false);
        }

        if ('semaphore' === $config['lock']) {
            $store = SemaphoreStore::isSupported()
                ? new Statement(SemaphoreStore::class)
                : new Statement(FlockStore::class, [($builder->parameters['tempDir'] ?? sys_get_temp_dir()) . '/rate-limiter']);
            $this->lockLabel = SemaphoreStore::isSupported() ? 'SemaphoreStore' : 'FlockStore';
            $builder->addDefinition($this->prefix('lockFactory'))
                ->setFactory(LockFactory::class, [$store])
                ->setAutowired(false);
        }

        $limiters = [];
        foreach (array_keys($config['limiters']) as $name) {
            // service names are alphanumeric: "play-blitz" → limiter.play_blitz, numbered if that is taken
            $suffix = preg_replace('~\W~', '_', (string) $name);
            $suffix = $builder->hasDefinition($this->prefix('limiter.' . $suffix)) ? $suffix . '_' . \count($limiters) : $suffix;
            $limiters[$name] = $builder->addDefinition($this->prefix('limiter.' . $suffix))
                ->setFactory(LimiterDefinition::class, $this->limiterArguments((string) $name, $config, $this->prefix('limiterFactory.' . $suffix)))
                ->setAutowired(false);
        }

        $builder->addDefinition($this->prefix('keyResolver'))
            ->setFactory(KeyResolver::class)
            ->setAutowired(false);

        $this->limiters = $limiters;
        $builder->addDefinition($this->prefix('rateLimiter'))
            ->setFactory(RateLimiter::class, [
                'limiters' => $limiters,
                'keyResolver' => '@' . $this->prefix('keyResolver'),
            ]);
    }

    #[\Override]
    public function beforeCompile(): void
    {
        /** @var Config $config */
        $config = $this->config;

        $builder = $this->getContainerBuilder();
        $application = $builder->getByType(Application::class);
        if (null !== $application) {
            $builder->addDefinition($this->prefix('attributeEnforcer'))
                ->setFactory(AttributeEnforcer::class, ['@' . $this->prefix('rateLimiter')])
                ->setAutowired(false);
            $application = $builder->getDefinition($application);
            \assert($application instanceof ServiceDefinition);
            $application->addSetup('$onPresenter[]', ['@' . $this->prefix('attributeEnforcer')]);
        }

        if ('apcu' !== $config['storage']) {
            $this->defineStorage($config['storage']);
        }

        if (\is_string($config['lock']) && 'semaphore' !== $config['lock']) {
            $this->aliasService('lock', $config['lock'], LockFactory::class, $this->prefix('lockFactory'));
            $this->lockLabel = $config['lock'];
        }

        if ($config['debugger'] && class_exists(Bar::class) && null !== $bar = $builder->getByType(Bar::class)) {
            $panel = $builder->addDefinition($this->prefix('tracyPanel'))
                ->setFactory(RateLimiterPanel::class, [$this->limiters, $this->storageClass, $this->lockLabel])
                ->setAutowired(false);

            $bar = $builder->getDefinition($bar);
            \assert($bar instanceof ServiceDefinition);
            $bar->addSetup('addPanel', [$panel, 'rateLimiter']);

            $rateLimiter = $builder->getDefinition($this->prefix('rateLimiter'));
            \assert($rateLimiter instanceof ServiceDefinition);
            $rateLimiter->addSetup('$onConsume[]', [[$panel, 'record']]);
        }
    }

    /**
     * @param Config $config
     * @param string $factoryService defined here: the Symfony factory, built on first use
     *
     * @return list<mixed>
     */
    private function limiterArguments(string $name, array $config, string $factoryService): array
    {
        $limiter = $this->resolve($name, $config['limiters']);

        $policy = $limiter['policy'] ?? throw $this->invalid($name, 'policy is missing');
        $symfonyConfig = [
            'id' => $name,
            'policy' => $policy,
            'limit' => $limiter['limit'] ?? throw $this->invalid($name, 'limit is missing'),
        ];

        if ('token_bucket' === $policy) {
            $symfonyConfig['rate'] = $limiter['rate'] ?? throw $this->invalid($name, 'rate is missing, a token_bucket needs rate: {interval: ..., amount: ...}');
        } else {
            $symfonyConfig['interval'] = $limiter['interval'] ?? throw $this->invalid($name, \sprintf('interval is missing, a %s needs one', $policy));
        }

        try { // Symfony's own checks (interval syntax, limit >= 1, rate options), at compile time
            (new RateLimiterFactory($symfonyConfig, new InMemoryStorage()))->create('validation');
        } catch (\Throwable $throwable) {
            throw $this->invalid($name, $throwable->getMessage(), $throwable);
        }

        $this->getContainerBuilder()->addDefinition($factoryService)
            ->setFactory(RateLimiterFactory::class, [
                $symfonyConfig,
                '@' . $this->prefix('storage'),
                false === $config['lock'] ? null : '@' . $this->prefix('lockFactory'),
            ])
            ->setAutowired(false);

        return [
            $name,
            $policy,
            new Statement([KeyType::class, 'from'], [$limiter['key'] ?? KeyType::Client->value]),
            new Statement(LazyRateLimiterFactory::class, ['@container', $factoryService]),
        ];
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

    private function defineStorage(string $reference): void
    {
        $service = $this->service('storage', $reference);
        $type = (string) $this->getContainerBuilder()->getDefinition($service)->getType();

        if (interface_exists(CacheItemPoolInterface::class) && is_a($type, CacheItemPoolInterface::class, true)) {
            $this->getContainerBuilder()->addDefinition($this->prefix('storage'))
                ->setFactory(CacheStorage::class, ['@' . $service])
                ->setAutowired(false);
            $this->storageClass = CacheStorage::class;

            return;
        }

        $this->aliasService('storage', $reference, StorageInterface::class, $this->prefix('storage'));
        $this->storageClass = $type;
    }

    /**
     * @param class-string $type
     */
    private function aliasService(string $option, string $reference, string $type, string $alias): void
    {
        $service = $this->service($option, $reference);
        $actual = (string) $this->getContainerBuilder()->getDefinition($service)->getType();

        if (! is_a($actual, $type, true)) {
            throw new InvalidConfigurationException(\sprintf(
                'rateLimiter.%s: service "%s" is a %s, not a %s%s.',
                $option,
                $service,
                '' === $actual ? 'service of unknown type' : $actual,
                $type,
                'storage' === $option ? ' nor a PSR-6 ' . CacheItemPoolInterface::class : '',
            ));
        }

        $this->getContainerBuilder()->addAlias($alias, $service);
    }

    private function service(string $option, string $reference): string
    {
        $service = ltrim($reference, '@');
        if (! str_starts_with($reference, '@') || ! $this->getContainerBuilder()->hasDefinition($service)) {
            throw new InvalidConfigurationException(\sprintf('rateLimiter.%s: "%s" is not a "@service" reference to an existing service.', $option, $reference));
        }

        return $service;
    }

    private function invalid(string $limiter, string $reason, ?\Throwable $previous = null): InvalidConfigurationException
    {
        return new InvalidConfigurationException(\sprintf('rateLimiter.limiters.%s: %s', $limiter, $reason), 0, $previous);
    }
}
