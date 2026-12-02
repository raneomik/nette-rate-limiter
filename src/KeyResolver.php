<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter;

use Nette\Http\IRequest;
use Nette\Security\User;

final readonly class KeyResolver
{
    public function __construct(
        private IRequest $request,
        private ?User $user = null,
    ) {
    }

    public function resolve(KeyType $type): string
    {
        return match ($type) {
            KeyType::Global => 'global',
            KeyType::User => $this->user?->isLoggedIn()
                ? 'user:' . $this->user->getId()
                : $this->client(),
            KeyType::Client => $this->client(),
        };
    }

    /**
     * IPv6: its /64, what one subscriber usually gets. The address honours nette/http's trusted proxies.
     */
    private function client(): string
    {
        $ip = $this->request->getRemoteAddress() ?? 'unknown';

        $packed = str_contains($ip, ':') ? @inet_pton($ip) : false;

        return 'client:' . (false !== $packed && 16 === \strlen($packed)
            ? bin2hex(substr($packed, 0, 8)) . '::/64'
            : $ip);
    }
}
