<?php

declare(strict_types=1);

// run with -d apc.enable_cli=0: the panel must say that nothing is limited
require __DIR__ . '/../../vendor/autoload.php';

use Raneomik\NetteRateLimiter\Bridge\Tracy\RateLimiterPanel;
use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

echo (new RateLimiterPanel([], ApcuStorage::class, null))->getPanel(),
    '---',
    (new RateLimiterPanel([], InMemoryStorage::class, null))->getPanel();
