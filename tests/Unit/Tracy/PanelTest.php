<?php

declare(strict_types=1);

namespace Tests\Unit\Raneomik\NetteRateLimiter\Tracy;

require \dirname(__DIR__, 2) . '/bootstrap.php';

use Nette\Http\Request;
use Nette\Http\UrlScript;
use Raneomik\NetteRateLimiter\Bridge\Tracy\RateLimiterPanel;
use Raneomik\NetteRateLimiter\Exception\TooManyRequestsException;
use Raneomik\NetteRateLimiter\KeyResolver;
use Raneomik\NetteRateLimiter\KeyType;
use Raneomik\NetteRateLimiter\LimiterDefinition;
use Raneomik\NetteRateLimiter\RateLimiter;
use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\RateLimiter\Storage\StorageInterface;
use Tester\Assert;
use Tester\Environment;
use Tester\TestCase;
use Tests\Fixtures\Dummies\DummyResponse;
use Tests\Fixtures\Dummies\FailingStorage;

/**
 * @testCase
 */
final class PanelTest extends TestCase
{
    public function testTabCountsHits(): void
    {
        [$rateLimiter, $panel] = $this->panel();
        $rateLimiter->enforce('play');
        $rateLimiter->enforceInPresenter('play', 'Game:TicTacToe');
        $rateLimiter->enforce('play');
        Assert::exception(static fn () => $rateLimiter->enforce('play'), TooManyRequestsException::class);

        $tab = $panel->getTab();
        Assert::contains('4', $tab);
        Assert::contains('1 blocked', $tab);
        Assert::notContains('failed', $tab);
    }

    public function testPanelListsHits(): void
    {
        [$rateLimiter, $panel] = $this->panel();
        $rateLimiter->enforceInPresenter('play', 'Game:TicTacToe');
        $rateLimiter->enforce('play');
        $rateLimiter->enforce('play');
        Assert::exception(static fn () => $rateLimiter->enforce('play'), TooManyRequestsException::class);

        $html = $panel->getPanel();
        Assert::contains('Game:TicTacToe', $html);
        Assert::contains('Game:TicTacToe|client:203.0.113.7', $html);
        Assert::contains('fixed_window', $html);
        Assert::contains('1 / 2', $html);
        Assert::contains('0 / 2', $html);
        Assert::contains('blocked', $html);
    }

    public function testPanelListsDefinitionsAndBackends(): void
    {
        [, $panel] = $this->panel();

        $html = $panel->getPanel();
        Assert::contains('play', $html);
        Assert::contains('other', $html);
        Assert::contains('InMemoryStorage', $html);
        Assert::contains('SemaphoreStore', $html);

        [, $panel] = $this->panel(lock: null);
        Assert::contains('none', $panel->getPanel());
    }

    public function testPanelShowsFailure(): void
    {
        [$rateLimiter, $panel] = $this->panel(new FailingStorage());
        $rateLimiter->enforce('play');

        // Tracy renders the tab before the panel, which empties the hits
        Assert::contains('1 failed', $panel->getTab());
        Assert::contains('storage down', $panel->getPanel());
    }

    public function testPanelWarnsWhenApcuInactive(): void
    {
        $output = shell_exec(\sprintf(
            '%s -d apc.enable_cli=0 %s',
            escapeshellarg(\PHP_BINARY),
            escapeshellarg(\dirname(__DIR__, 2) . '/fixtures/panel_apcu_disabled.php'),
        ));

        [$apcuPanel, $memoryPanel] = explode('---', (string) $output);
        Assert::contains('APCu is not active: nothing is limited', $apcuPanel);
        Assert::notContains('APCu is not active', $memoryPanel); // another storage does not need APCu
    }

    public function testNoWarningWhenApcuActive(): void
    {
        if (! ApcuStorage::isActive()) {
            Environment::skip('APCu is not active in this PHP (apc.enable_cli=1 needed).');
        }

        Assert::notContains('APCu is not active', (new RateLimiterPanel([], ApcuStorage::class, null))->getPanel());
    }

    /**
     * @return array{RateLimiter, RateLimiterPanel}
     */
    private function panel(StorageInterface $storage = new InMemoryStorage(), ?string $lock = 'SemaphoreStore'): array
    {
        $definition = static fn (string $name): LimiterDefinition => new LimiterDefinition($name, 'fixed_window', KeyType::Client, new RateLimiterFactory([
            'id' => $name,
            'policy' => 'fixed_window',
            'limit' => 2,
            'interval' => '1 minute',
        ], $storage));

        $rateLimiter = new RateLimiter(
            [
                'play' => $definition('play'),
                'other' => $definition('other'),
            ],
            new KeyResolver(new Request(new UrlScript('http://localhost/'), remoteAddress: '203.0.113.7')),
            new DummyResponse(),
        );
        $panel = new RateLimiterPanel($rateLimiter->limiters(), $storage::class, $lock);
        $rateLimiter->onConsume[] = $panel->record(...);

        return [$rateLimiter, $panel];
    }
}

(new PanelTest())->run();
