# Nette Rate Limiter Extension

[![.github/workflows/ci.yml](https://github.com/raneomik/nette-rate-limiter/actions/workflows/ci.yml/badge.svg?style=flat-square)](https://github.com/raneomik/nette-rate-limiter/actions/workflows/ci.yml)
[![.github/workflows/coverage.yml](https://github.com/raneomik/nette-rate-limiter/actions/workflows/coverage.yml/badge.svg?style=flat-square)](https://github.com/raneomik/nette-rate-limiter/actions/workflows/coverage.yml)
[![codecov](https://codecov.io/gh/raneomik/nette-rate-limiter/graph/badge.svg?token=Bc23JJTFL0&style=flat-square)](https://codecov.io/gh/raneomik/nette-rate-limiter)
[![Mutation Testing](https://github.com/raneomik/nette-rate-limiter/actions/workflows/mutation-test.yml/badge.svg)](https://github.com/raneomik/nette-rate-limiter/actions/workflows/mutation-test.yml)
[![Mutation testing badge](https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Franeomik%2Fnette-rate-limiter%2Fmain)](https://dashboard.stryker-mutator.io/reports/github.com/raneomik/nette-rate-limiter/main)

_Work In Progress_

🚦 Rate limiting for [Nette](https://nette.org), on top of [symfony/rate-limiter](https://github.com/symfony/rate-limiter).

- Limits are declared in neon; code only refers to them by name.
- `#[RateLimit('name')]` on presenter methods, or `RateLimiter::enforce('name')` / `attempt('name')`.
- Fixed window, sliding window, token bucket.
- APCu storage by default (files where APCu is inactive), any shared storage otherwise.
- Fails open: a broken storage never blocks requests.

## Requirements

- PHP 8.3+, `nette/application`, `nette/di`, `nette/http`
- `symfony/rate-limiter` and `symfony/lock` 7.4 or 8.x
- Optional: `ext-apcu` (default storage, faster than its file fallback), `ext-sysvsem` (default lock), `nette/security` (`key: user`), `tracy/tracy` (panel)

## Usage

```bash
composer require raneomik/nette-rate-limiter
```

```neon
extensions:
	rateLimiter: Raneomik\NetteRateLimiter\Bridge\DI\RateLimiterExtension

rateLimiter:
	limiters:
		search:      {policy: sliding_window, limit: 60, interval: 1 minute}
		search-slow: {extends: search, limit: 10}
		login:       {policy: fixed_window, limit: 5, interval: 10 minutes}
		signup-all:  {policy: fixed_window, limit: 100, interval: 1 hour, key: global}
		api:         {policy: token_bucket, limit: 20, rate: {interval: 1 minute, amount: 10}, key: user}
```

```php
#[RateLimit('login')]
public function handleLogin(): void { /* ... */ }

// elsewhere (a hook, a conditional limit):
$this->rateLimiter->enforce('api');

// a form: an error instead of the 429 page, and a fresh counter once logged in
if (! $this->rateLimiter->attempt('login')) {
	$form->addError('Too many attempts, retry later.');
	return;
}
$this->getUser()->login($values->email, $values->password);
$this->rateLimiter->reset('login');
```

## Limiters

| Option | Values |
|--------|--------|
| `policy` | `fixed_window`, `sliding_window`, `token_bucket` |
| `limit` | int ≥ 1 (bucket size for `token_bucket`) |
| `interval` | `10 seconds`, `1 minute`… (windows) |
| `rate` | `{interval: …, amount: 1}` (`token_bucket`) |
| `key` | `client` (default: IP, IPv6 per /64), `user` (falls back to `client`), `global` |
| `extends` | another limiter: copied, then overridden; it keeps its own counter |

An invalid configuration fails at container compilation, naming the limiter.

### Counters

| Where | Counter |
|-------|---------|
| `#[RateLimit]` | limiter + presenter + key |
| `enforce()`, `attempt()` | limiter + key (`reset()` forgets it) |

- The attribute is repeatable and works on `action*`, `render*` and `handle*`; a request counts once per limiter.
- On a component's signal, the component's class is read from the return type of its `createComponent<Name>()`
  factory, without creating it. Declare that return type; components added with `addComponent()` are not seen,
  use `enforce()` in their `handle*` method.
- An undeclared name throws `UnknownLimiterException`, in every environment.

## Limit exceeded

A `TooManyRequestsException` (429, `Retry-After` set) is thrown and rendered by the error presenter.

To answer otherwise from an attribute, point `onExceeded` to a presenter method:

```php
#[RateLimit('login', onExceeded: 'loginLimited')]
public function handleLogin(): void { /* ... */ }

public function loginLimited(TooManyRequestsException $exception): void
{
	$this->flashMessage(sprintf('Retry in %d s.', $exception->getRetryAfter()), 'error');
	if ($this->isAjax()) {
		$this->redrawControl('flashes');
		$this->sendTemplate();
	}
	$this->redirect('this');
}
```

- It runs at presenter startup, before the action, the signal and `beforeRender()`.
- It must end the request; if it returns, the 429 is thrown anyway.
- Keep it public or protected; a missing method fails on the first request.

Outside an attribute, `attempt()` returns `false` instead of throwing (no `Retry-After` header).

## Storage and lock

| Option | Default | Otherwise |
|--------|---------|-----------|
| `storage` | `apcu`, files in `%tempDir%` where APCu is inactive: one machine | `@service`: a Symfony `StorageInterface` or a PSR-6 pool |
| `lock` | `semaphore` (files in `%tempDir%` without `ext-sysvsem`): one machine | `@service`: a Symfony `LockFactory`; `false`: none |

Several instances need a shared storage and a shared lock, e.g. with `symfony/cache` and Redis:

```neon
services:
	rateLimiterPool: Symfony\Component\Cache\Adapter\RedisAdapter(@redis)
	rateLimiterLock: Symfony\Component\Lock\LockFactory(Symfony\Component\Lock\Store\RedisStore(@redis))

rateLimiter:
	storage: @rateLimiterPool
	lock: @rateLimiterLock
```

The Tracy panel shows which storage counts, APCu or its file fallback.

If the storage or the lock throws, the request goes through and the exception is logged.

## Tracy panel

With `debugger: true` (default `%debugMode%`): limiters hit by the request, their state, the backends in use.

## Development

```bash
composer ci        # rector, ecs, phpstan, tests (APCu tests need apc.enable_cli=1)
composer complete  # + mutation testing
```
