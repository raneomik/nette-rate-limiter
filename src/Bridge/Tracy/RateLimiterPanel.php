<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter\Bridge\Tracy;

use Raneomik\NetteRateLimiter\Hit;
use Raneomik\NetteRateLimiter\LimiterDefinition;
use Raneomik\NetteRateLimiter\Storage\ApcuStorage;
use Raneomik\NetteRateLimiter\Storage\FileStorage;
use Tracy\Helpers;
use Tracy\IBarPanel;

final class RateLimiterPanel implements IBarPanel
{
    /**
     * Hits of this request (worker mode: of the requests without a bar before it too)
     *
     * @var list<Hit>
     */
    private array $hits = [];

    /**
     * @param array<string, LimiterDefinition> $limiters the RateLimiter's (not the service: it feeds this panel)
     * @param string $storage storage class
     * @param string|null $lock lock store or service, null = no lock
     */
    public function __construct(
        private readonly array $limiters,
        private readonly string $storage,
        private readonly ?string $lock,
    ) {
    }

    public function record(Hit $hit): void
    {
        $this->hits[] = $hit;
    }

    public function getTab(): string
    {
        return Helpers::capture(function (): void {
            $icon = $this->icon();
            $hits = \count($this->hits);
            $blocked = \count(array_filter($this->hits, static fn (Hit $hit): bool => ! $hit->accepted()));
            $failed = \count(array_filter($this->hits, static fn (Hit $hit): bool => $hit->failure instanceof \Throwable));

            require __DIR__ . '/dist/tab.phtml';
        });
    }

    public function getPanel(): string
    {
        return Helpers::capture(function (): void {
            $icon = $this->icon();
            $hits = $this->hits;
            $this->hits = [];
            $limiters = $this->limiters;
            $storage = ApcuStorage::class === $this->storage && ! ApcuStorage::isActive()
                ? FileStorage::class . ' (APCu inactive)'
                : $this->storage;
            $lock = $this->lock ?? 'none';

            require __DIR__ . '/dist/panel.phtml';
        });
    }

    private function icon(): string
    {
        return file_get_contents(__DIR__ . '/dist/icon.svg') ?: '';
    }
}
