<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dummies\Controls;

use Nette\Application\UI\Control;
use Raneomik\NetteRateLimiter\Attribute\RateLimit;

final class DummyControl extends Control
{
    #[RateLimit('play')]
    public function handlePing(): void
    {
    }
}
