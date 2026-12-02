<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dummies\Presenters;

use Nette\Application\UI\Presenter;
use Raneomik\NetteRateLimiter\Attribute\RateLimit;
use Tests\Fixtures\Dummies\Controls\DummyControl;

final class GameAPresenter extends Presenter
{
    #[RateLimit('play')]
    public function actionMove(): void
    {
        $this->terminate();
    }

    #[RateLimit('play')]
    public function renderMove(): void
    {
    }

    #[RateLimit('play')]
    public function handleMove(): void
    {
    }

    #[RateLimit('play')]
    #[RateLimit('cap')]
    public function actionDouble(): void
    {
        $this->terminate();
    }

    public function actionFree(): void
    {
        $this->terminate();
    }

    #[RateLimit('nope')]
    public function actionUnknown(): void
    {
        $this->terminate();
    }

    protected function createComponentDummy(): DummyControl
    {
        return new DummyControl();
    }
}
