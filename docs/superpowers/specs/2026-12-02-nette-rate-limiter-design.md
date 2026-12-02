# raneomik/nette-rate-limiter — design

Date : 2026-12-02 · Statut : en attente d'approbation

## Intention

Extraire le rate limiter écrit dans `nette-frankenphp` (`app/Model/Service/RateLimiter.php`,
`app/Core/Security/PushSubscribeThrottle.php`) en une extension Nette publique, sur le modèle de
`raneomik/nette-mercure` : un wrapper DI autour d'un composant Symfony existant
(`symfony/rate-limiter`), avec nos ajouts (stockage APCu par défaut, clé IP /64, 429 + `Retry-After`,
attribut sur les actions, panneau Tracy).

Pourquoi : réutiliser le limiteur dans d'autres projets Nette ; aucune extension Nette autour de
`symfony/rate-limiter` n'existe sur Packagist (seul voisin : `domm98cz/request-limiter`, marginal).

## Objectifs

- Config first, transparente : **tous les chiffres vivent dans le neon**. Le code ne cite que des noms.
- Trois politiques Symfony : `fixed_window`, `sliding_window`, `token_bucket`.
- Fonctionne sans rien configurer sur une instance unique (APCu), branchable sur un stockage partagé
  (Redis…) dès la v1.
- Remplacer le `RateLimiter` maison de nette-frankenphp sans perte de comportement.

## Non-objectifs (v1)

- Limite au niveau de la classe presenter (toutes ses actions) — à ajouter si un cas réel le demande.
- Option `scope:` dans le neon : la portée du compteur se déduit de la façon d'appeler (voir plus bas).
- Méthode non bloquante (`consume()` qui renvoie un `RateLimit`) : `enforce()` dans un try/catch suffit.
- Chemin rapide APCu sans verrou (notre ancien `apcu_inc`) : possible plus tard derrière la même
  interface si un coût est mesuré.
- Migration de nette-frankenphp : faite ensuite, dans ce projet-là, pas dans le paquet.

## Anti-objectifs

- Une limite qui se désactive en silence (faute de frappe dans un nom, limiteur inconnu).
- Des chiffres de limite dispersés dans le code (surcharge dans l'attribut, paramètres d'`enforce`).
- Un limiteur qui fait tomber l'appli : panne de stockage ⇒ on laisse passer (et on le signale).
- Le partage accidentel d'un compteur entre presenters (bug actuel : TicTacToe et RockPaperScissors
  partagent `play`).

## Contraintes

- `symfony/rate-limiter` `^7.4 || ^8.0` (8.x exige PHP ≥ 8.4.1 ; 7.4 garde PHP 8.3 comme nette-mercure).
  `RateLimiterFactory(array $config, StorageInterface $storage, ?LockFactory $lockFactory)` ;
  l'id d'un limiteur créé vaut `"{config.id}-{key}"`, et le verrou est créé sur cet id.
- `symfony/lock` requis (verrou par défaut).
- Tooling identique à nette-mercure (nette/tester, phpstan, ecs, rector, infection).
- Dépendances : `nette/di`, `nette/schema`, `nette/http`, `nette/application` (exception 429, attribut) ;
  `nette/security` et `tracy/tracy` optionnels (détectés à la compilation, comme nette-mercure le fait
  pour Latte/Tracy).

## Approches considérées

| | Approche | Compromis |
|---|---|---|
| A | Hybride : nos limiteurs APCu sans verrou pour fixed/sliding, Symfony pour token_bucket et les autres stockages | Le plus rapide sur APCu, mais deux moteurs par politique dont il faut prouver l'équivalence en continu |
| **B** | **Tout Symfony : APCu n'est qu'un `StorageInterface` + un verrou par défaut** | **Un seul chemin, même comportement sur tous les stockages ; coût : un verrou par hit (µs)** |
| C | Tout maison, Symfony seulement pour `RateLimit` | Réécrit token bucket, sliding window et chaque stockage : contraire à l'idée de wrapper |

**Choisi : B.** Dès que le stockage est branchable, le gain du sans-verrou ne vaut plus deux moteurs.

## Ce qui a été décidé

### Configuration neon

```neon
extensions:
	rateLimiter: Raneomik\NetteRateLimiter\Bridge\DI\RateLimiterExtension(%debugMode%)

rateLimiter:
	storage: apcu          # défaut ; ou @service (voir Stockage)
	lock: semaphore        # défaut ; ou @service LockFactory, ou false
	debugger: %debugMode%  # panneau Tracy
	limiters:
		play:          {policy: sliding_window, limit: 60, interval: 1 minute}
		play-blitz:    {extends: play, limit: 20}
		new-room:      {policy: fixed_window, limit: 10, interval: 10 minutes}
		dispatch:      {policy: fixed_window, limit: 5, interval: 10 seconds}
		dispatch-all:  {policy: fixed_window, limit: 30, interval: 10 seconds, key: global}
		api:           {policy: token_bucket, limit: 20, rate: {interval: 1 minute, amount: 10}, key: user}
```

Par limiteur :

- `policy` : `fixed_window` | `sliding_window` | `token_bucket`. Requis (sauf hérité via `extends`).
- `limit` : int ≥ 1. Requis.
- `interval` : chaîne relative (`"10 seconds"`, `"1 minute"`) — requis pour les fenêtres.
- `rate: {interval, amount = 1}` — requis pour `token_bucket`.
- `key` : `client` (défaut) | `user` | `global`.
  - `client` : IP du client (`IRequest::getRemoteAddress()`, donc les proxys de confiance de nette/http) ;
    IPv6 réduite à son /64 (repris tel quel de nette-frankenphp).
  - `user` : `Nette\Security\User::getId()` si connecté ; sinon repli sur `client`.
    Sans `nette/security` enregistré : repli sur `client`.
  - `global` : un seul compteur pour tous les visiteurs.
- `extends: <nom>` : copie la définition du parent puis applique les clés données. **Le dérivé a son
  propre compteur** (son id est son propre nom). Chaînes autorisées ; cycle ou parent inconnu ⇒ erreur
  de compilation.

Validation à la compilation (erreur de container, pas d'exception en prod) : politique connue, champs
requis selon la politique, interval analysable, `extends` résolu.

### Déclarer une limite dans le code

**Attribut** (répétable) sur `action*`, `render*` et `handle*` :

```php
#[RateLimit('play')]
#[RateLimit('dispatch-all')]
public function handleDispatch(): void
```

**Appel explicite**, pour ce que l'attribut ne couvre pas (hook `onRequest`, limite conditionnelle) :

```php
$this->rateLimiter->enforce('push-subscribe');
```

`enforce()` ne prend qu'un nom. Pas de chiffres, pas de clé libre.

Une requête ne compte qu'un hit par limiteur et par compteur, même si `actionX` et `renderX` portent
tous deux `#[RateLimit('play')]` (*choix de Claude* : sinon une limite de 60 devient 30 sans que la
config le dise).

### Portée des compteurs

| Où | Compteur (= clé Symfony passée à `create()`) |
|---|---|
| Attribut | presenter + clé (`client`/`user`/`global`) |
| `enforce()` | clé seule |

L'id Symfony du limiteur étant son nom, un compteur est donc identifié par
`nom + [presenter] + clé`. Deux presenters qui citent `play` comptent séparément ; les actions/signaux
d'un même presenter qui citent `play` partagent un compteur.

### Limite dépassée

- `TooManyRequestsException` (étend `Nette\Application\BadRequestException`, code 429), avec
  `getRetryAfter(): int` (secondes, ≥ 1, depuis `RateLimit::getRetryAfter()`).
- En-tête `Retry-After` posé sur `IResponse` avant de lever.
- Rendu par l'error presenter 4xx de l'appli. Pour un flash (cas `HomePresenter`), l'appli entoure
  `enforce()` d'un try/catch.

### Nom inconnu

Attribut ou `enforce()` citant un limiteur non déclaré : exception (`InvalidArgumentException`) en dev
**et** en prod. Pour les attributs, vérifiable à la compilation si le builder trouve un moyen simple de
scanner les presenters ; sinon à l'exécution.

### Stockage

- `apcu` (défaut) : `ApcuStorage implements StorageInterface` maison (fetch/save/delete sur
  `apcu_fetch`/`apcu_store`/`apcu_delete`, préfixe de clé propre au paquet, TTL =
  `LimiterStateInterface::getExpirationTime()`). APCu absent/désactivé ⇒ fetch renvoie null et save
  ne fait rien : **rien n'est limité** (comportement actuel de nette-frankenphp), signalé dans Tracy.
- `@service` : un `Symfony\Component\RateLimiter\Storage\StorageInterface`, ou un
  `Psr\Cache\CacheItemPoolInterface` (enveloppé dans `CacheStorage` de Symfony).
- Documentation : APCu = une seule instance (pendant un `docker rollout`, deux instances comptent
  séparément quelques secondes, ce qui est accepté).

### Verrou

- `semaphore` (défaut) : `LockFactory(new SemaphoreStore())` si `SemaphoreStore::isSupported()`
  (ext-sysvsem), sinon `FlockStore` dans `%tempDir%/rate-limiter`.
- `@service` : une `LockFactory` (ex. `RedisStore` pour un stockage partagé : un sémaphore ne protège
  qu'une machine — à documenter).
- *À vérifier par le builder* : que `SemaphoreStore` exclut bien entre eux les threads d'un même worker
  FrankenPHP (même processus, ZTS). Un test de concurrence le prouve ; sinon, défaut sur `FlockStore`.
- `false` : aucun verrou (Symfony l'accepte ; des hits concurrents peuvent être sous-comptés).

### Panne

Exception levée par le stockage ou le verrou pendant `enforce()` : on laisse passer, on la log via
`Tracy\Debugger::log()` si Tracy est présent, et on la montre dans le panneau.

### Panneau Tracy

Actif si `debugger` (défaut `%debugMode%`), comme nette-mercure. Montre, pour la requête : chaque
limiteur touché (nom, presenter éventuel, clé, politique, restant/limite, accepté/bloqué,
retry-after), les limiteurs déclarés, le stockage et le verrou utilisés, et un avertissement si APCu
est inactif.

### Paquet

- `raneomik/nette-rate-limiter`, namespace `Raneomik\NetteRateLimiter`, extension `rateLimiter:`.
- Service public injectable : `Raneomik\NetteRateLimiter\RateLimiter` (`enforce(string $name): void`).

## Laissé au builder

- Branchement de l'attribut : hook `Application::onPresenter` → `$presenter->onStartup[]`, ou autre,
  tant qu'il s'exécute avant l'action/le signal et ne demande rien à l'appli hors config.
- Structure interne (Definers comme nette-mercure, ou plus simple).
- Préfixe et format exact des clés APCu, hachage des clés.
- Détail de la validation des intervalles à la compilation.
- Contenu exact et style du panneau Tracy.
- README sur le modèle de nette-mercure (installation, config, attribut, stockage partagé, migration
  depuis un limiteur maison).
