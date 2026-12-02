# Nette Rate Limiter Extension

[![.github/workflows/ci.yml](https://github.com/raneomik/nette-rate-limiter/actions/workflows/ci.yml/badge.svg?style=flat-square)](https://github.com/raneomik/nette-rate-limiter/actions/workflows/ci.yml)

_Work In Progress_

🚦 Nette Rate Limiter Extension: wrapper for [symfony/rate-limiter](https://github.com/symfony/rate-limiter)
to rate limit [Nette](https://nette.org) presenters and services, with APCu as the default storage.

- Every number lives in the neon configuration: the code only names a limiter.
- `#[RateLimit('name')]` on actions, views and signals, or `RateLimiter::enforce('name')`.
- 429 with a `Retry-After` header, rendered by your 4xx error presenter.
- Fixed window, sliding window and token bucket, on APCu or any shared storage (Redis…).
- A limiter never takes the application down: a failing storage lets requests through.
- Tracy panel.

## Requirements

- PHP 8.3 or newer
- `nette/application` 3.2, `nette/di` 3.2, `nette/http` 3.3 or newer
- `symfony/rate-limiter` and `symfony/lock` 7.4 or 8.x (8.x needs PHP 8.4.1)
- Optional:

| Package / extension | For |
|---------|-----|
| `ext-apcu` | the default storage (`apc.enable_cli=1` to limit in CLI too) |
| `ext-sysvsem` | the default lock; without it, lock files in `%tempDir%/rate-limiter` |
| `nette/security` | `key: user` |
| `tracy/tracy` | debug panel |

## Getting started

```bash
composer require raneomik/nette-rate-limiter
```

Register the extension and declare the limiters:

```neon
extensions:
	rateLimiter: Raneomik\NetteRateLimiter\Bridge\DI\RateLimiterExtension(%debugMode%)

rateLimiter:
	limiters:
		play:          {policy: sliding_window, limit: 60, interval: 1 minute}
		play-blitz:    {extends: play, limit: 20}
		new-room:      {policy: fixed_window, limit: 10, interval: 10 minutes}
		dispatch:      {policy: fixed_window, limit: 5, interval: 10 seconds}
		dispatch-all:  {policy: fixed_window, limit: 30, interval: 10 seconds, key: global}
		api:           {policy: token_bucket, limit: 20, rate: {interval: 1 minute, amount: 10}, key: user}
```

Limit presenter methods:

```php
use Raneomik\NetteRateLimiter\Attribute\RateLimit;

final class TicTacToePresenter extends Nette\Application\UI\Presenter
{
	#[RateLimit('play')]
	public function handleMove(int $cell): void
	{
		// ...
	}
}
```

Or enforce a limiter where an attribute cannot go (an `Application::onRequest` hook, a conditional limit):

```php
use Raneomik\NetteRateLimiter\RateLimiter;

public function __construct(
	private RateLimiter $rateLimiter,
) {
}

// ...
$this->rateLimiter->enforce('new-room');
```

## Limiters

| Option | Values | |
|--------|--------|---|
| `policy` | `fixed_window`, `sliding_window`, `token_bucket` | required, unless inherited |
| `limit` | int ≥ 1 | required, unless inherited; the bucket size for `token_bucket` |
| `interval` | `10 seconds`, `1 minute`, `1 hour`… | required by the windows |
| `rate` | `{interval: 1 minute, amount: 10}` (`amount` defaults to 1) | required by `token_bucket` |
| `key` | `client` (default), `user`, `global` | what one counter is shared by |
| `extends` | another limiter's name | copies it, then applies the options given here |

- `client`: the client's IP address, as `nette/http` sees it behind its trusted proxies (`http: proxy:`). An IPv6
  address counts for its whole /64, what one subscriber usually gets.
- `user`: the logged-in user's id (`Nette\Security\User::getId()`). Anonymous visitors, or apps without
  `nette/security`, fall back to `client`.
- `global`: one counter for everyone. Useful for a shared cap on top of a per-client limit.
- A limiter made with `extends` has its own counter: `play-blitz` above does not consume `play`.

A broken configuration (unknown policy, missing interval, unparsable interval, `extends` cycle…) fails at container
compilation, with the limiter's name in the message.

### Which hits share a counter

| Where | Counter |
|-------|---------|
| `#[RateLimit('play')]` | limiter + presenter + key |
| `enforce('play')` | limiter + key |

Two presenters with `#[RateLimit('play')]` count separately. The methods of one presenter that carry the same limiter
share its counter, and a request counts once even if its action, view and signal all carry it. The attribute is
repeatable: `#[RateLimit('dispatch')] #[RateLimit('dispatch-all')]`.

On a component's signal (`handle*` of a control), the attribute is found without creating the component: the check
runs before the presenter's `startup()`, which component factories may depend on. The component's class is read from
the return type of its `createComponent<Name>()` factory, level by level for nested components. So:

- declare that return type (`protected function createComponentGrid(): Grid`);
- a component added with `addComponent()` (in a constructor…) rather than through a factory has no type to read: the
  attributes on its signals are ignored. Use `enforce()` in its `handle*` method instead.

A name that is not declared throws `UnknownLimiterException`, in production too: a typo must never switch a limit off.

## Limit exceeded

`TooManyRequestsException` (a `Nette\Application\BadRequestException`, code 429) is thrown, after the `Retry-After`
header has been set. Your error presenter renders it like any 4xx.

To answer otherwise on an attribute (a toast rather than the 429 page), name a presenter method with `onExceeded`:

```php
#[RateLimit('dispatch', onExceeded: 'dispatchLimited')]
#[RateLimit('dispatch-all', onExceeded: 'dispatchLimited')]
public function handleDispatch(): void
{
	// ...
}

public function dispatchLimited(TooManyRequestsException $exception): void
{
	$this->flashMessage(sprintf('Slow down: retry in %d s.', $exception->getRetryAfter()), 'error');

	if ($this->isAjax()) {
		$this->redrawControl('toasts');
		$this->sendTemplate(); // only the invalidated snippets
	}

	$this->redirect('this');
}
```

- The method runs instead of the action and the signal, at presenter startup: `beforeRender()` has not run, so the
  snippets it sends must not depend on it.
- It must end the request (`redirect()`, `sendTemplate()`, `sendPayload()`, `terminate()`…). If it returns, the 429 is
  thrown anyway: a handler can never let a refused request through.
- It is a method of the presenter, also for an attribute on a component's signal. A method that does not exist fails on
  the first request, not when the limit is hit. Make it public or protected: PHPStan reports a private one as unused.
- `$exception->getLimiter()` tells which limit refused the request.

With `enforce()`, catch the exception where you call it:

```php
try {
	$this->rateLimiter->enforce('new-room');
} catch (TooManyRequestsException $exception) {
	$this->flashMessage(sprintf('Slow down: retry in %d s.', $exception->getRetryAfter()), 'warning');
	$this->redirect('this');
}
```

## Storage

By default the counters live in APCu: shared by every worker or thread of one PHP instance, not between servers.
On one instance that is all you need; during a zero-downtime deployment (`docker rollout`…), the old and the new
container count separately for the few seconds both run. Without APCu nothing is limited, and the Tracy panel says so.

Across several instances, use a shared storage: a service implementing
`Symfony\Component\RateLimiter\Storage\StorageInterface`, or any PSR-6 `Psr\Cache\CacheItemPoolInterface`:

```neon
services:
	rateLimiterPool: Symfony\Component\Cache\Adapter\RedisAdapter(@redis)
	rateLimiterLock: Symfony\Component\Lock\LockFactory(Symfony\Component\Lock\Store\RedisStore(@redis))

rateLimiter:
	storage: @rateLimiterPool
	lock: @rateLimiterLock
```

### Lock

Symfony's limiters read and write their state under a lock, so that concurrent requests do not lose hits.

| `lock:` | |
|---------|---|
| `semaphore` (default) | `SemaphoreStore` (`ext-sysvsem`), or `FlockStore` in `%tempDir%/rate-limiter`: one machine |
| `@service` | a `Symfony\Component\Lock\LockFactory`: a shared one (Redis…) with a shared storage |
| `false` | no lock: concurrent hits may be undercounted |

## Failures

If the storage or the lock throws (Redis unreachable…), the request is let through, the exception is logged with
`Tracy\Debugger::log()` and shown in the panel.

## Tracy panel

With `debugger: true` (default: `%debugMode%`), the bar shows the limiters hit by the request (counter, remaining
tokens, blocked or failed), the declared limiters and the storage and lock in use.

## Migrating from a hand-written limiter

1. Declare each limit in `rateLimiter.limiters`, with the numbers from the code.
2. Replace the calls with `#[RateLimit('name')]` on the method, or `enforce('name')` where no attribute fits.
3. A limit that was global (one counter for all clients) gets `key: global`.
4. Remove the old limiter and its exception. Where you showed a message instead of an error page, use `onExceeded` on
   the attribute, or catch `TooManyRequestsException` around `enforce()`.

## Development

```bash
composer ci        # rector, ecs, phpstan, tests
composer complete  # + mutation testing
```

The tests need APCu in CLI for the storage tests (they are skipped without it): `composer test` passes
`-d apc.enable_cli=1`.
