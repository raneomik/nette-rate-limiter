<?php

declare(strict_types=1);

namespace Tests\Integration\Raneomik\NetteRateLimiter\Application;

require \dirname(__DIR__, 2) . '/bootstrap.php';

use Nette\Application\Application;
use Nette\Application\Request;
use Nette\Application\Response;
use Nette\Application\Responses\JsonResponse;
use Nette\Application\Responses\RedirectResponse;
use Raneomik\NetteRateLimiter\Exception\TooManyRequestsException;
use Tester\Assert;
use Tester\TestCase;
use Tests\Fixtures\ContainerFactory;

/**
 * @testCase
 */
final class OnExceededTest extends TestCase
{
    private Application $application;

    private ?Response $response = null;

    public function testRedirectsInsteadOf429(): void
    {
        $this->boot();
        $this->request([
            'action' => 'default',
            'do' => 'dispatch',
        ]);

        $this->request([
            'action' => 'default',
            'do' => 'dispatch',
        ]);

        Assert::type(RedirectResponse::class, $this->response);
    }

    public function testAjaxSendsTheToastSnippet(): void
    {
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $this->boot();
        $this->request([
            'action' => 'default',
            'do' => 'dispatch',
        ]);

        $this->request([
            'action' => 'default',
            'do' => 'dispatch',
        ]);

        Assert::type(JsonResponse::class, $this->response);
        \assert($this->response instanceof JsonResponse);
        $payload = (array) $this->response->getPayload();
        Assert::match('<div class="toast error">Slow down: retry in %d% s (cap).</div>', ((array) $payload['snippets'])['snippet--toasts'] ?? '');
    }

    public function testHandlerThatDoesNotEndTheRequestStillThrows429(): void
    {
        $this->boot();
        $this->request([
            'action' => 'leaky',
        ]);

        Assert::exception(fn () => $this->request([
            'action' => 'leaky',
        ]), TooManyRequestsException::class);
    }

    public function testUnknownHandlerFailsOnTheFirstRequest(): void
    {
        $this->boot();

        Assert::exception(
            fn () => $this->request([
                'action' => 'typo',
            ]),
            \LogicException::class,
            '#[RateLimit(\'cap\', onExceeded: \'missing\')]: Tests\Fixtures\Dummies\Presenters\ToastPresenter has no method missing().',
        );
    }

    private function boot(): void
    {
        $this->application = ContainerFactory::create(<<<'NEON'
            services:
            	memory: Symfony\Component\RateLimiter\Storage\InMemoryStorage

            rateLimiter:
            	storage: @memory
            	limiters:
            		cap: {policy: fixed_window, limit: 1, interval: 1 minute}
            NEON)->getByType(Application::class);
        $this->application->onResponse[] = function (Application $application, Response $response): void {
            $this->response = $response;
        };
    }

    /**
     * @param array<string, string> $parameters
     */
    private function request(array $parameters): void
    {
        $this->response = null;
        $this->application->processRequest(new Request('Toast', 'GET', $parameters));
    }
}

(new OnExceededTest())->run();
