<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dummies\Presenters;

use Nette\Application\UI\Presenter;
use Raneomik\NetteRateLimiter\Attribute\RateLimit;

final class GameBPresenter extends Presenter
{
    #[RateLimit('play')]
    public function actionMove(): void
    {
        $this->terminate();
    }
}
