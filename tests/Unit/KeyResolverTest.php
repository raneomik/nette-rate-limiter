<?php

declare(strict_types=1);

namespace Tests\Unit\Raneomik\NetteRateLimiter;

require __DIR__ . '/../bootstrap.php';

use Nette\Http\Request;
use Nette\Http\UrlScript;
use Nette\Security\SimpleIdentity;
use Nette\Security\User;
use Raneomik\NetteRateLimiter\KeyResolver;
use Raneomik\NetteRateLimiter\KeyType;
use Tester\Assert;
use Tester\Attributes\DataProvider;
use Tester\TestCase;
use Tests\Fixtures\Dummies\ArrayUserStorage;

/**
 * @testCase
 */
final class KeyResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{KeyType, ?string, ?User, string}>
     */
    public function provideKeys(): iterable
    {
        $loggedIn = new User(new ArrayUserStorage(new SimpleIdentity(42)));
        $anonymous = new User(new ArrayUserStorage());

        yield 'ipv4 client' => [KeyType::Client, '203.0.113.7', null, 'client:203.0.113.7'];
        yield 'ipv6 client, first address of a /64' => [KeyType::Client, '2001:db8:1:2:aaaa::1', null, 'client:20010db800010002::/64'];
        yield 'ipv6 client, other address of the same /64' => [KeyType::Client, '2001:db8:1:2:ffff::9', null, 'client:20010db800010002::/64'];
        yield 'ipv4-mapped ipv6 client (dual-stack socket) is its ipv4' => [KeyType::Client, '::ffff:203.0.113.7', null, 'client:203.0.113.7'];
        yield 'no remote address' => [KeyType::Client, null, null, 'client:unknown'];
        yield 'global' => [KeyType::Global, '203.0.113.7', $loggedIn, 'global'];
        yield 'logged-in user' => [KeyType::User, '203.0.113.7', $loggedIn, 'user:42'];
        yield 'anonymous user falls back to the client' => [KeyType::User, '203.0.113.7', $anonymous, 'client:203.0.113.7'];
        yield 'no user service falls back to the client' => [KeyType::User, '203.0.113.7', null, 'client:203.0.113.7'];
    }

    #[DataProvider('provideKeys')]
    public function testResolve(KeyType $type, ?string $remoteAddress, ?User $user, string $expected): void
    {
        $request = new Request(new UrlScript('http://localhost/'), remoteAddress: $remoteAddress);

        Assert::same($expected, (new KeyResolver($request, $user))->resolve($type));
    }
}

(new KeyResolverTest())->run();
