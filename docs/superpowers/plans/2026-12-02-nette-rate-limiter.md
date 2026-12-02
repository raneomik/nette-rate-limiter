# raneomik/nette-rate-limiter Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Nette DI extension that wraps `symfony/rate-limiter`: named limiters in neon, `#[RateLimit]` on presenter methods, `RateLimiter::enforce()`, APCu storage by default, pluggable storage/lock, 429 + `Retry-After`, Tracy panel.

**Architecture:** Every policy goes through Symfony's `RateLimiterFactory`. The extension compiles one `LimiterDefinition` (name, policy, key type, factory) per neon limiter and hands them to a `RateLimiter` service. That service resolves the counter key (client/user/global, plus the presenter for attributes), consumes one token, and throws `TooManyRequestsException` when refused. A hook on `Application::onPresenter` reads the attributes at presenter startup. APCu is just a `StorageInterface`, and the lock is a Symfony `LockFactory`.

**Tech Stack:** PHP ≥ 8.3, nette/di, nette/schema, nette/http, nette/application, symfony/rate-limiter + symfony/lock (`^7.4 || ^8.0`), ext-apcu, nette/tester, phpstan, ecs, rector, infection, Tracy (optional).

**Spec:** `docs/superpowers/specs/2026-12-02-nette-rate-limiter-design.md`

## Global Constraints

- Repo: `/home/marek/Projects/nette-rate-limiter`, package `raneomik/nette-rate-limiter`, namespace `Raneomik\NetteRateLimiter\` → `src/`, extension name `rateLimiter`.
- `"php": ">=8.3"`, `symfony/rate-limiter` and `symfony/lock` `^7.4 || ^8.0` (7.4 accepts only **string** intervals: never pass `\DateInterval` to Symfony).
- All numbers live in neon. `enforce()` and `#[RateLimit]` take a limiter name only.
- Unknown limiter name ⇒ `UnknownLimiterException`, in dev **and** prod.
- A storage/lock failure never blocks a request: let it through, log via `Tracy\Debugger::log()` when Tracy is loaded.
- Services must be stateless across requests (FrankenPHP worker mode), except the Tracy panel's per-request hit list.
- Tooling and layout copied from `/home/marek/Projects/nette-mercure` (composer scripts, `ecs.php`, `rector.php`, `phpstan.neon`, `grumphp.yml`, `infection.json5`, `.github/workflows/ci.yml`, `.gitattributes`, `.gitignore`, `.editorconfig`, `tests/bootstrap.php`, test namespaces `Tests\Unit\Raneomik\NetteRateLimiter\`, `Tests\Integration\Raneomik\NetteRateLimiter\`, `Tests\Fixtures\Dummies\`). Tests use `Tester\TestCase` with `@testCase`, like nette-mercure.
- Tests run with APCu on in CLI: composer script `"test": "vendor/bin/tester tests -s -d apc.enable_cli=1"`. CI: `setup-php` with `extensions: apcu, sysvsem, pcntl` and `ini-values: apc.enable_cli=1`, PHP matrix `[8.3, 8.4, 8.5]`.
- Commit messages end with the `Co-Authored-By` trailer from the session's attribution instructions.

## Review Focus

1. **APCu off** (CLI without `apc.enable_cli`, hosts without the extension): nothing is limited, nothing crashes, Tracy says so. Pinned in Task 1 (`testDisabledApcuNeverLimits`) and Task 6 (`testPanelWarnsWhenApcuInactive`).
2. **IPv6 clients and a missing remote address**: one IPv6 /64 = one client, IPv4 untouched, `null` address = `client:unknown`. Pinned in Task 2.
3. **Storage down** (Redis unreachable, lock timeout): the request passes, the failure is recorded. Pinned in Task 3 (`testStorageFailureLetsThrough`).
4. **The same limiter on action + render + signal** in one request counts once. Pinned in Task 5 (`testOneHitPerRequestAcrossMethods`).
5. **Broken neon** (`extends` cycle or unknown parent, window without `interval`, `token_bucket` without `rate`, unknown policy/key, limit 0): container compilation fails with a message naming the limiter. Pinned in Task 4 (`testInvalidConfigurations`).

---

### Task 1: Repository scaffold + `ApcuStorage`

**Files:**
- Create: `composer.json`, `ecs.php`, `rector.php`, `phpstan.neon`, `grumphp.yml`, `infection.json5`, `.github/workflows/ci.yml`, `.gitattributes`, `.gitignore`, `.editorconfig`, `licence`, `tests/bootstrap.php` (adapted copies from nette-mercure)
- Create: `src/Storage/ApcuStorage.php`
- Test: `tests/Unit/Storage/ApcuStorageTest.php`, `tests/fixtures/apcu_disabled.php`

**Interfaces:**
- Produces: `final class ApcuStorage implements Symfony\Component\RateLimiter\Storage\StorageInterface` with `save()`, `fetch()`, `delete()` and `public static function isActive(): bool`.

- [ ] **Step 1: `git init` (branch `main`), copy and adapt the tooling files.** `composer.json`: require `php`, `nette/application ^3.2`, `nette/di ^3.2`, `nette/http ^3.3`, `nette/schema ^1.3`, `symfony/rate-limiter ^7.4 || ^8.0`, `symfony/lock ^7.4 || ^8.0`. require-dev: nette-mercure's tooling plus `nette/bootstrap`, `nette/security`, `tracy/tracy`, `psr/cache`. suggest: `ext-apcu`, `ext-sysvsem`, `tracy/tracy`, `nette/security`. Add `extra.nette.di-extensions.rateLimiter` = `{class: Raneomik\NetteRateLimiter\Bridge\DI\RateLimiterExtension, args: ["%debugMode%"]}`. Use the test script from Global Constraints. Drop nette-mercure's dist/js entries from `.gitignore`. In `rector.php`, keep `php83: true`.

- [ ] **Step 2: Write the failing tests** in `ApcuStorageTest`:
  - `testRoundTrip`: `save(new Window('a', 10, 3))`, then `fetch('a')` equals it (`Assert::equal`), then `delete('a')` makes `fetch('a')` return `null`.
  - `testUnknownIdIsNull`: `fetch('nope')` is `null`.
  - `testExpiration`: after saving a state whose `getExpirationTime()` is 1, `apcu_key_info()` for the stored key has `ttl === 1`. Assert through `apcu_cache_info()['cache_list']`, keyed by the prefix.
  - `testDisabledApcuNeverLimits`: run `php -d apc.enable_cli=0 tests/fixtures/apcu_disabled.php` with `proc_open`. The script builds a `RateLimiterFactory(['id' => 'x', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new ApcuStorage())`, consumes 5 times and prints `accepted` counts plus `ApcuStorage::isActive()` as JSON. Expect `{"accepted":5,"active":false}`.

- [ ] **Step 3: Run** `composer test` and expect FAIL (class not found).

- [ ] **Step 4: Implement `ApcuStorage`.** Key = `'nette-rate-limiter:' . hash('xxh3', $id)`. `save` uses `apcu_store($key, $state, $state->getExpirationTime() ?? 0)`. `fetch` returns the value when it is a `LimiterStateInterface`, else `null`. `delete` uses `apcu_delete`. Every method is a no-op (fetch ⇒ `null`) when `!self::isActive()`. `isActive()` = `\function_exists('apcu_enabled') && apcu_enabled()`.

- [ ] **Step 5: Run** `composer ci` and expect all green.

- [ ] **Step 6: Commit** the spec, the plan, the scaffold and the storage: `feat: scaffold package and APCu storage`.

---

### Task 2: Counter key resolution

**Files:**
- Create: `src/KeyType.php`, `src/KeyResolver.php`
- Test: `tests/Unit/KeyResolverTest.php`, `tests/fixtures/Dummies/DummyRequest.php` (an `IRequest` returning a given remote address)

**Interfaces:**
- Produces: `enum KeyType: string { case Client = 'client'; case User = 'user'; case Global = 'global'; }`
- Produces: `final readonly class KeyResolver { __construct(Nette\Http\IRequest $request, ?Nette\Security\User $user = null); resolve(KeyType $type): string }`, which returns `'global'`, `'user:<id>'` or `'client:<address>'`.

- [ ] **Step 1: Write the failing tests** (data provider):
  - Client `203.0.113.7` ⇒ `client:203.0.113.7`.
  - Client `2001:db8:1:2:aaaa::1` and `2001:db8:1:2:ffff::9` ⇒ both `client:20010db800010002::/64`.
  - Remote address `null` ⇒ `client:unknown`.
  - `Global` ⇒ `global` for any request.
  - `User`, user logged in with id `42` ⇒ `user:42`. Use a `Nette\Security\User` with a stub `UserStorage` that reports an authenticated `SimpleIdentity(42)`.
  - `User`, logged out ⇒ the client form. `User` with no `User` service (`null`) ⇒ the client form.

- [ ] **Step 2: Run** `composer test` and expect FAIL.

- [ ] **Step 3: Implement `KeyResolver::resolve()`.** Port `client()` verbatim from `/home/marek/Projects/nette-frankenphp/app/Model/Service/RateLimiter.php` (the `inet_pton` /64 logic), prefixed `client:`. User id is cast with `(string)`.

- [ ] **Step 4: Run** `composer ci` and expect green.

- [ ] **Step 5: Commit** `feat: counter key resolution (client /64, user, global)`.

---

### Task 3: `RateLimiter` service and exceptions

**Files:**
- Create: `src/LimiterDefinition.php`, `src/Hit.php`, `src/RateLimiter.php`, `src/Exception/TooManyRequestsException.php`, `src/Exception/UnknownLimiterException.php`
- Test: `tests/Unit/RateLimiterTest.php`, `tests/fixtures/Dummies/DummyResponse.php` (an `IResponse` recording headers), `tests/fixtures/Dummies/FailingStorage.php` (a `StorageInterface` that throws `\RuntimeException` on fetch)

**Interfaces:**
- Consumes: `KeyType`, `KeyResolver` (Task 2).
- Produces: `final readonly class LimiterDefinition { __construct(public string $name, public string $policy, public KeyType $key, public Symfony\Component\RateLimiter\RateLimiterFactoryInterface $factory) }`
- Produces: `final readonly class Hit { __construct(public string $limiter, public ?string $presenter, public string $counter, public string $policy, public ?Symfony\Component\RateLimiter\RateLimit $rateLimit, public ?\Throwable $failure = null); accepted(): bool }`. `accepted()` is true when there is no rateLimit (failure) or when `rateLimit->isAccepted()`.
- Produces: `final class RateLimiter`, using `Nette\SmartObject`:
  - `/** @var array<callable(Hit): void> */ public array $onConsume = []`
  - `__construct(array $limiters /* array<string, LimiterDefinition> */, KeyResolver $keyResolver, Nette\Http\IResponse $response)`
  - `enforce(string $name): void`
  - `/** @internal used by the attribute hook */ enforceInPresenter(string $name, string $presenter): void`
  - `/** @return array<string, LimiterDefinition> */ limiters(): array`
- Produces: `TooManyRequestsException extends Nette\Application\BadRequestException`, code `429`, `__construct(string $limiter, int $retryAfter)`, `getRetryAfter(): int`, `getLimiter(): string`.
- Produces: `UnknownLimiterException extends \InvalidArgumentException`, message `Rate limiter "<name>" is not declared in the rateLimiter.limiters configuration.`

- [ ] **Step 1: Write the failing tests.** Build definitions with `new RateLimiterFactory([...], new InMemoryStorage())`.
  - `testAllowsUpToLimit`: `fixed_window`, limit 2, `1 minute`: two `enforce('a')` pass, and the third throws `TooManyRequestsException` with code 429 and `getRetryAfter()` between 1 and 60.
  - `testSetsRetryAfterHeader`: after the refusal, `DummyResponse` holds `Retry-After` equal to `(string) getRetryAfter()`.
  - `testUnknownName`: `enforce('missing')` throws `UnknownLimiterException`, and so does `enforceInPresenter('missing', 'Home')`.
  - `testPresenterScopesCounter`: limit 1. `enforceInPresenter('a', 'Game:TicTacToe')` and `enforceInPresenter('a', 'Game:RockPaperScissors')` both pass, and a second `enforceInPresenter('a', 'Game:TicTacToe')` throws.
  - `testEnforceSharesByName`: limit 1. `enforce('a')` passes, then `enforce('a')` throws.
  - `testStorageFailureLetsThrough`: factory on `FailingStorage`, limit 1. Three `enforce('a')` calls pass. `onConsume` received 3 `Hit`s, each with `failure instanceof \RuntimeException` and `accepted() === true`.
  - `testOnConsumeReceivesHits`: a listener gets `Hit` with `limiter`, `presenter` (`null` for `enforce`), `counter`, `policy`, and `rateLimit->getRemainingTokens()`.

- [ ] **Step 2: Run** `composer test` and expect FAIL.

- [ ] **Step 3: Implement.** Counter = `$keyResolver->resolve($def->key)`, prefixed `"{$presenter}|"` when a presenter is given. Unknown name ⇒ throw before anything else. Wrap only `$def->factory->create($counter)->consume()` in `try/catch (\Throwable)`. On failure: `Tracy\Debugger::log($e, Tracy\ILogger::EXCEPTION)` if `class_exists(Tracy\Debugger::class)`, emit a `Hit` with the failure, return. Otherwise emit the `Hit`. When refused: `retryAfter = max(1, $rateLimit->getRetryAfter()->getTimestamp() - time())`, `$response->setHeader('Retry-After', (string) $retryAfter)`, throw.

- [ ] **Step 4: Run** `composer ci` and expect green.

- [ ] **Step 5: Commit** `feat: RateLimiter service, 429 exception, fail-open`.

---

### Task 4: DI extension (config, extends, validation, storage, lock)

**Files:**
- Create: `src/Bridge/DI/RateLimiterExtension.php`
- Test: `tests/Integration/DI/ExtensionTest.php`, `tests/Integration/LockConcurrencyTest.php`, `tests/fixtures/ContainerFactory.php` (builds a container from a neon string with `Nette\Bootstrap\Configurator`, temp dir under `tests/output/<uniqid>`, with `application: catchExceptions: false` and the extension registered as `rateLimiter: Raneomik\NetteRateLimiter\Bridge\DI\RateLimiterExtension(%debugMode%)`)

**Interfaces:**
- Consumes: `ApcuStorage` (T1), `KeyType`, `KeyResolver` (T2), `LimiterDefinition`, `RateLimiter` (T3).
- Produces: `final class RateLimiterExtension extends Nette\DI\CompilerExtension { __construct(bool $debugMode = false) }`. Services: `rateLimiter.storage`, `rateLimiter.lockFactory` (absent when `lock: false`), `rateLimiter.limiter.<name>` (`LimiterDefinition`, not autowired), `rateLimiter.keyResolver`, `rateLimiter.rateLimiter` (`RateLimiter`, autowired). Task 5 and Task 6 add their setups in `beforeCompile()` of this class.

Config schema (`null` = not set, so inherited through `extends`):

| key | type | default |
|---|---|---|
| `storage` | `'apcu'` or a `@service` reference string | `'apcu'` |
| `lock` | `'semaphore'`, `false`, or a `@service` reference string | `'semaphore'` |
| `debugger` | bool | `$debugMode` |
| `limiters.<name>.extends` | ?string | null |
| `limiters.<name>.policy` | ?`fixed_window\|sliding_window\|token_bucket` | null |
| `limiters.<name>.limit` | ?int | null |
| `limiters.<name>.interval` | ?string | null |
| `limiters.<name>.rate` | ?array{interval: string, amount?: int} | null |
| `limiters.<name>.key` | ?`client\|user\|global` | null → `client` after resolution |

- [ ] **Step 1: Write the failing tests** in `ExtensionTest`:
  - `testDefinitionsCompiled`: neon from the spec's example (play, play-blitz, new-room, dispatch, dispatch-all, api). `RateLimiter::limiters()` has the 6 names. `play-blitz` has policy `sliding_window`, key `Client`, and its factory refuses the 21st `create('k')->consume()`. `dispatch-all` has key `Global`, and `api` has policy `token_bucket` and key `User`.
  - `testExtendsHasOwnCounter`: `play` limit 1 and `play-blitz: {extends: play}`. `enforce('play')` then `enforce('play-blitz')` both pass.
  - `testInvalidConfigurations` (data provider). Each case: `Assert::exception(fn () => ContainerFactory::create($neon), Nette\DI\InvalidConfigurationException::class, '%a%<name>%a%')` for:
    - `a: {extends: b}` with `b: {extends: a}` (cycle)
    - `a: {extends: nope}`
    - `a: {policy: fixed_window, limit: 5}` (no interval)
    - `a: {policy: token_bucket, limit: 5}` (no rate)
    - `a: {policy: fixed_window, limit: 0, interval: 1 minute}`
    - `a: {policy: fixed_window, limit: 5, interval: 'soon'}`
    - `a: {limit: 5, interval: 1 minute}` (no policy)
    - `a: {policy: leaky, ...}` and `a: {..., key: ip}` (schema errors also name the limiter)
  - `testDefaultStorageIsApcu`: the `rateLimiter.storage` service is an `ApcuStorage`.
  - `testStorageServiceVariants`: `storage: @myStorage` with a `StorageInterface` service ⇒ used as is. `storage: @myPool` with a `Symfony\Component\Cache\Adapter\ArrayAdapter`-like PSR-6 pool (write a minimal `CacheItemPoolInterface` fixture rather than requiring symfony/cache) ⇒ the storage service is a `CacheStorage`. `storage: @somethingElse` ⇒ `InvalidConfigurationException`.
  - `testLockVariants`: the default yields a `LockFactory`. `lock: false` ⇒ no `rateLimiter.lockFactory` service. `lock: @myLockFactory` ⇒ that service is passed through.

  In `LockConcurrencyTest`, `testDefaultLockSerializesProcesses`: skip unless `function_exists('pcntl_fork') && SemaphoreStore::isSupported() && ApcuStorage::isActive()`. Build `RateLimiterFactory(['id' => 'c', 'policy' => 'fixed_window', 'limit' => 1000, 'interval' => '1 hour'], new ApcuStorage(), new LockFactory(new SemaphoreStore()))`. Fork 8 children that each run 50 × `create('k')->consume()` and exit. The parent waits for all, then `create('k')->consume(0)->getRemainingTokens()` must be `600`.

- [ ] **Step 2: Run** `composer test` and expect FAIL.

- [ ] **Step 3: Implement the schema and `loadConfiguration()`.**
  - Resolve `extends` recursively: the parent's resolved fields, overlaid by the child's non-null fields. Track the chain to detect cycles.
  - Default `key` to `client`.
  - Build the Symfony config array: `id` = name, `policy`, `limit`, and `interval` for windows or `rate` for `token_bucket`, never null keys.
  - Check that windows have `interval` and `token_bucket` has `rate`.
  - Validate by constructing `new RateLimiterFactory($config, new InMemoryStorage())` and calling `->create('validation')` inside `try/catch (\Throwable)`.
  - Rethrow every error as `InvalidConfigurationException` with the message `rateLimiter.limiters.<name>: <reason>`.
  - Wrap schema errors so they name the limiter too: validate each limiter's structure separately, or catch `Nette\Schema\ValidationException` and keep its path.
  - Define services. `keyResolver` gets `@Nette\Security\User` only when such a service exists (check in `beforeCompile()`), else `null`. `semaphore` compiles to `new LockFactory(new SemaphoreStore())` when `SemaphoreStore::isSupported()` at compile time, else `new LockFactory(new FlockStore('%tempDir%/rate-limiter'))`.

- [ ] **Step 4: Implement storage resolution in `beforeCompile()`.** A `@service` reference whose definition type is a `StorageInterface` is used as is. A `Psr\Cache\CacheItemPoolInterface` is wrapped in `new Statement(CacheStorage::class, [ref])`. Anything else raises `InvalidConfigurationException('rateLimiter.storage: ...')`.

- [ ] **Step 5: Run** `composer ci` and expect green.

- [ ] **Step 6: Commit** `feat: DI extension with extends, validation, pluggable storage and lock`.

---

### Task 5: `#[RateLimit]` attribute and presenter hook

**Files:**
- Create: `src/Attribute/RateLimit.php`, `src/Bridge/Application/AttributeEnforcer.php`
- Modify: `src/Bridge/DI/RateLimiterExtension.php` (register the enforcer and the `Application` setup)
- Test: `tests/Integration/Application/AttributeTest.php`, `tests/fixtures/Dummies/Presenters/GameAPresenter.php`, `GameBPresenter.php`, `tests/fixtures/Dummies/Controls/DummyControl.php`

**Interfaces:**
- Consumes: `RateLimiter::enforceInPresenter()` (T3), the extension (T4).
- Produces: `#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)] final readonly class RateLimit { __construct(public string $name) }`
- Produces: `final readonly class AttributeEnforcer { __construct(RateLimiter $rateLimiter); __invoke(Nette\Application\Application $application, Nette\Application\IPresenter $presenter): void }`, registered as service `rateLimiter.attributeEnforcer` and added with `$onPresenter[]` on the `Application` definition when one exists.

Fixtures: `GameAPresenter` has `#[RateLimit('play')] actionMove()`, `#[RateLimit('play')] renderMove()`, `#[RateLimit('play')] handleMove()`, `#[RateLimit('play')] #[RateLimit('cap')] actionDouble()`, a `dummy` component (`DummyControl` with `#[RateLimit('play')] handlePing()`), and `actionFree()` without an attribute. `GameBPresenter` has `#[RateLimit('play')] actionMove()`. Every action calls `$this->terminate()`. Mapping: `application: mapping: *: Tests\Fixtures\Dummies\Presenters\*Presenter`. Requests go through `$container->getByType(Application::class)->processRequest(new Request('GameA', 'GET', [...]))`.

- [ ] **Step 1: Write the failing tests** (neon: `play: {policy: fixed_window, limit: 2, interval: 1 minute}`, `cap: {policy: fixed_window, limit: 1, interval: 1 minute, key: global}`):
  - `testActionLimited`: 2 × `GameA:move` pass, and the 3rd throws `TooManyRequestsException`.
  - `testOneHitPerRequestAcrossMethods`: 2 × `GameA:move` with `do=move` (action + render + signal all carry `play`) pass, which proves 1 hit per request, and the 3rd throws.
  - `testCounterPerPresenter`: 2 × `GameA:move` then 2 × `GameB:move` all pass.
  - `testRepeatableAttributes`: the first `GameA:double` passes, and the second throws, with `getLimiter() === 'cap'`.
  - `testComponentSignal`: `GameA:free` with `do=dummy-ping` counts on `play` (3rd throws).
  - `testNoAttributeNoLimit`: 10 × `GameA:free` pass.
  - `testUnknownNameInAttribute`: a fixture method with `#[RateLimit('nope')]` throws `UnknownLimiterException`.

- [ ] **Step 2: Run** `composer test` and expect FAIL.

- [ ] **Step 3: Implement.** In `__invoke`, only for `Nette\Application\UI\Presenter`, append a closure to `$presenter->onStartup`. The closure:
  - collects the `RateLimit` attributes from, when the methods exist:
    - `Presenter::formatActionMethod($p->getAction())` and `Presenter::formatRenderMethod($p->getView())` on the presenter;
    - for `$p->getSignal()` (`[$path, $signal]`): `Component::formatSignalMethod($signal)` on `'' === $path ? $p : $p->getComponent($path, false)`;
  - de-duplicates the names;
  - calls `enforceInPresenter($name, $p->getName())` for each one.
  
  No state on the enforcer itself.

- [ ] **Step 4: Run** `composer ci` and expect green.

- [ ] **Step 5: Commit** `feat: #[RateLimit] attribute on actions, views and signals`.

---

### Task 6: Tracy panel + README

**Files:**
- Create: `src/Bridge/Tracy/RateLimiterPanel.php`, `src/Bridge/Tracy/dist/tab.phtml`, `src/Bridge/Tracy/dist/panel.phtml`, `src/Bridge/Tracy/dist/icon.svg`, `README.md`
- Modify: `src/Bridge/DI/RateLimiterExtension.php` (panel service, `addPanel` on `Tracy\Bar`, `$onConsume[]` on the `RateLimiter`, only when `debugger` is true and `Tracy\Bar` exists)
- Test: `tests/Unit/Tracy/PanelTest.php`, plus a case in `ExtensionTest` (`testPanelRegisteredOnlyWithDebugger`)

**Interfaces:**
- Consumes: `Hit`, `RateLimiter::limiters()` (T3).
- Produces: `final class RateLimiterPanel implements Tracy\IBarPanel { __construct(RateLimiter $rateLimiter, string $storage /* class name */, ?string $lock /* store class name or null */); record(Hit $hit): void; getTab(): string; getPanel(): string }`

- [ ] **Step 1: Write the failing tests:**
  - `testTabCountsHits`: after 2 accepted hits and 1 refused, the tab contains `3` and marks a block, using a CSS class or text `blocked`.
  - `testPanelListsHits`: the panel contains the limiter name, the presenter, the counter, the policy, the remaining/limit figures and `blocked` for the refused one.
  - `testPanelListsDefinitionsAndBackends`: it contains every declared limiter name, the storage short class name and the lock store short name (or `none`).
  - `testPanelShowsFailure`: a `Hit` with a failure shows the exception message.
  - `testPanelWarnsWhenApcuInactive`: with storage `ApcuStorage` and APCu off (run in a `-d apc.enable_cli=0` subprocess, as in Task 1), the panel contains `APCu is not active: nothing is limited`.
  - `testPanelRegisteredOnlyWithDebugger`: `debugger: true` registers the panel on `Tracy\Bar`, and `debugger: false` does not.

- [ ] **Step 2: Run** `composer test` and expect FAIL.

- [ ] **Step 3: Implement** the panel on the model of nette-mercure's `MercurePanel` (`Tracy\Helpers::capture` + `require` of the phtml, `Tracy\Helpers::escapeHtml` on every value). Then wire it in the extension.

- [ ] **Step 4: Write `README.md`** on the model of nette-mercure's: installation (composer + automatic extension registration), the full neon example from the spec, attribute vs `enforce()` and counter scope (the spec's table), `key` values, 429 handling and the try/catch-for-flash pattern, storage (APCu = one instance, the rollout note, `@service` with a StorageInterface or PSR-6 pool), lock (semaphore/flock default, Redis `LockFactory` for shared storage, `false`), Tracy panel, and migrating from a hand-written limiter.

- [ ] **Step 5: Run** `composer complete` (ci + infection) and expect green. Look at the surviving mutants and add assertions where one points to a real gap.

- [ ] **Step 6: Commit** `feat: Tracy panel and README`.
