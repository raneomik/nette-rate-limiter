<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Nette\Bootstrap\Configurator;
use Nette\DI\Container;

/**
 * A real container (Configurator and its default extensions) with the rateLimiter extension and the given neon
 */
final class ContainerFactory
{
    private const string BaseConfig = <<<'NEON'
        extensions:
        	rateLimiter: Raneomik\NetteRateLimiter\Bridge\DI\RateLimiterExtension(%debugMode%)

        application:
        	catchExceptions: false
        	mapping:
        		*: Tests\Fixtures\Dummies\Presenters\*Presenter

        NEON;

    public static function create(string $neon, bool $debugMode = false): Container
    {
        $dir = __DIR__ . '/../../var/containers/' . uniqid('', true); // outside the analysed paths
        @mkdir($dir, recursive: true);
        file_put_contents($dir . '/config.neon', self::BaseConfig . "\n" . $neon);

        $configurator = new Configurator();
        $configurator->setDebugMode($debugMode);
        $configurator->setTempDirectory($dir);
        $configurator->addConfig($dir . '/config.neon');

        return $configurator->createContainer();
    }
}
