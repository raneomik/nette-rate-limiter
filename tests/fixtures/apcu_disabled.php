<?php

declare(strict_types=1);

// run with -d apc.enable_cli=0: ApcuStorage must let every hit through
require __DIR__ . '/../../vendor/autoload.php';

use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
use Symfony\Component\RateLimiter\RateLimiterFactory;

$factory = new RateLimiterFactory([
    'id' => 'x',
    'policy' => 'fixed_window',
    'limit' => 1,
    'interval' => '1 minute',
], new ApcuStorage());

$accepted = 0;
for ($i = 0; 5 > $i; ++$i) {
    $accepted += (int) $factory->create('k')->consume()->isAccepted();
}

echo json_encode([
    'accepted' => $accepted,
    'active' => ApcuStorage::isActive(),
]);
