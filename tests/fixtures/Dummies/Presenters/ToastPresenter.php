<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dummies\Presenters;

use Nette\Application\UI\Presenter;
use Raneomik\NetteRateLimiter\Attribute\RateLimit;
use Raneomik\NetteRateLimiter\Exception\TooManyRequestsException;

/**
 * nette-frankenphp's HomePresenter::handleDispatch: a toast instead of the 429 page
 */
final class ToastPresenter extends Presenter
{
    #[RateLimit('cap', onExceeded: 'capExceeded')]
    public function handleDispatch(): void
    {
        $this->terminate();
    }

    #[RateLimit('cap', onExceeded: 'returnsOnly')]
    public function actionLeaky(): void
    {
        $this->terminate();
    }

    #[RateLimit('cap', onExceeded: 'missing')]
    public function actionTypo(): void
    {
        $this->terminate();
    }

    public function capExceeded(TooManyRequestsException $exception): void
    {
        $this->flashMessage(\sprintf('Slow down: retry in %d s (%s).', $exception->getRetryAfter(), $exception->getLimiter()), 'error');

        if ($this->isAjax()) {
            $this->redrawControl('toasts');
            $this->sendTemplate();
        }

        $this->redirect('this');
    }

    public function returnsOnly(): void
    {
        // forgets to end the request: the 429 must still be thrown
    }
}
