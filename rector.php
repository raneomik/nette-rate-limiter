<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Php80\Rector\Class_\AnnotationToAttributeRector;
use Rector\Php80\ValueObject\AnnotationToAttribute;
use Tester\Attributes\DataProvider;
use Tester\Attributes\Throws;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/rector.php',
        __DIR__ . '/ecs.php',
    ])

    ->withSkip(['*/output/*'])

    ->withPhpSets(php83: true)

    ->withImportNames(importShortClasses: false)

    // Nette Tester 2.7 attributes
    ->withConfiguredRule(AnnotationToAttributeRector::class, [
        new AnnotationToAttribute('dataProvider', DataProvider::class, useValueAsAttributeArgument: true),
        new AnnotationToAttribute('throws', Throws::class, useValueAsAttributeArgument: true),
    ])

    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        symfonyCodeQuality: true,
    )
;
