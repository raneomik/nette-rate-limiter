<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter;

use Nette\Http\IRequest;
use Nette\Security\User;

final readonly class KeyResolver
{
    private const string Ipv4MappedPrefix = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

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

        if (false === $packed || 16 !== \strlen($packed)) {
            return 'client:' . $ip;
        }

        // IPv4-mapped (::ffff:a.b.c.d, from dual-stack sockets): the IPv4 client, not one /64 for all of them
        return str_starts_with($packed, self::Ipv4MappedPrefix)
            ? 'client:' . inet_ntop(substr($packed, 12))
            : 'client:' . bin2hex(substr($packed, 0, 8)) . '::/64';
    }
}
