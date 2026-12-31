# AGENTS.md

This file provides guidance to AI agents (Claude Code, Codex, etc.) when working with code in this repository.

## Overview

This is a Symfony bundle (`xm/symfony-bundle`) that provides classes and services for XM Media Symfony projects. It implements Event Sourcing, CQRS (Command Query Responsibility Segregation), and GraphQL patterns using Prooph components.

## Development Commands

### Testing
- Run all tests: `composer test` or `vendor/bin/phpunit`
- Run tests with coverage: `composer test:coverage` (generates HTML coverage in `coverage/`)
- Run a single test: `vendor/bin/phpunit Tests/Path/To/TestFile.php`
- Run a single test method: `vendor/bin/phpunit --filter testMethodName`

### Code Style
- Check code style: `composer cs`
- Fix code style: `composer cs:fix`
- Code style config: `.php-cs-fixer.dist.php` (uses Symfony, PSR-2, and PHP 8.1 migration rules with strict types enabled)

### Static Analysis
- Run PHPStan: `composer static`
- Config: `phpstan.dist.neon` (level 1, with `checkMissingOverrideMethodAttribute`)

### Refactoring
- Analyze with Rector (dry-run): `composer rector`
- Apply Rector changes: `composer rector:fix`
- Config: `rector.php`
- Rector caches its results, so after changing `rector.php` or updating Rector, add `--clear-cache` (eg `composer rector -- --clear-cache`) or it may skip files it already checked

## Architecture

### Event Sourcing & CQRS

This bundle implements event sourcing using Prooph Event Store:

**Aggregate Roots** (`EventSourcing/Aggregate/AggregateRoot.php`):
- Base class for domain models that emit events
- Must be created through static factories (constructor is protected)
- Use `EventProducerTrait` and `EventSourcedTrait`
- Events are stored in event streams and replayed to reconstruct state

**Domain Messages** (`Messaging/DomainMessage.php`):
- Base class for Commands and DomainEvents
- All messages include UUID, message name, timestamp, metadata, and payload
- Commands: Intent to change state (e.g., `AddUser`, `ChangeUser`)
- DomainEvents: Record that state changed (e.g., `UserWasAdded`, `UserWasChanged`)

**Projections** (`EventStore/Projection/`):
- Read models built from event streams
- Doctrine entities used for querying
- Projections listen to domain events and update read models

**Message Flow**:
1. GraphQL Mutation receives input
2. Creates and dispatches Command via Symfony Messenger
3. Command Handler loads Aggregate Root from repository
4. Aggregate Root applies business logic and emits Domain Event
5. Event is persisted to Event Store
6. Projection updates read model (Doctrine entity)
7. GraphQL Query reads from Doctrine entity

**Running projections** (`Infrastructure/Service/ProjectionRunner.php`): the lock (`locked_until`), not the status,
decides who runs a projection. Prooph leaves the status `running` when its process is killed, a handler throws, or one
kept running is stopped, so `run()` runs it when it's `idle` or `running` & retries while another process holds the
lock. It waits on `stopping`/`resetting`/`deleting`, which are for the running process, or for the next
`app:projection:run` when none is (eg after `event-store:projection:stop` on an idle projection, `run()` throws until
then): Prooph acts on them before taking the lock, so the middleware doing it could delete or reset a projection while
another process is running it. `configure()` sets a 20 second lock timeout (`DEFAULT_LOCK_TIMEOUT_MS`), which covers
the middleware & `app:projection:run`, but not Prooph's own `event-store:projection:run`. Prooph's default is 1 second,
& the lock's only renewed after each pass & each persist (every 1,000 events), so a persist block that takes longer
than the timeout loses its lock & a second process runs it at the same time: lower `OPTION_PERSIST_BLOCK_SIZE` for a
slow projection. Keep the timeout shorter than the time `run()` retries for (max attempts × retry delay, 25 seconds),
so a run started while a killed process's lock is still held runs once it expires, instead of throwing. When a run
handles a `stopping` status, Prooph saves the position (renewing the lock) & sets it `idle` without releasing the lock,
so runs wait up to the timeout after it. A projection kept running by another process (`app:projection:run` without
`-o`) always holds the lock, so the middleware's runs of it throw after their retries (the kept running process still
projects the events).

**Failed projection runs** (`EventSourcing/MySqlReadModelProjector.php`): `MySqlProjectionManager` wraps Prooph's
projector (it's final), so this covers the middleware & `app:projection:run`, which doesn't use `run()` on the runner.
When a run fails before its first events are loaded, Prooph's `run()` fails again in its `finally` (an undefined
`$loadedEvents`), so it doesn't release the lock & every run waits for it to expire. The wrapper releases it, only if
it's still the one that run took, & throws the original error.

**No outer transactions around appends**: `MySqlEventStore::appendTo()` throws a `LogicException` if the connection is
already in a transaction it didn't start. Its write lock (`GET_LOCK`) is released straight after the insert, so in an
outer transaction a later append could commit a higher `no` first, & a projection would move past the uncommitted
events & never come back for them. To allow outer transactions, the lock would have to be held until the outer commit
(eg released from a DBAL middleware's `commit()`/`rollBack()`), not just the guard removed.

**Load errors**: `MySqlEventStore::load()` & `loadReverse()` throw `StreamNotFound` only when the stream's table doesn't
exist (`42S02`). Any other SQL error is thrown as Prooph's `RuntimeException` with MySQL's message, as the next batches'
errors already were (`PdoStreamIterator`). Prooph's own store turns every error into `StreamNotFound`, & the aggregate
repository returns `null` for that, so an error such as MySQL 8's "Out of sort memory" (a large event sorted by a
query that has to sort, eg without the `HintedStreamStrategy` index hint) looked like the aggregate didn't exist & was
never logged.

### Directory Structure

- `Model/` - Value Objects (Email, PhoneNumber, Address, etc.) and base classes (Entity, ValueObject, UuidId)
- `EventSourcing/` - Aggregate Root infrastructure and event sourcing components
- `Messaging/` - Command, DomainEvent, and Message base classes
- `EventStore/` - Event store persistence, metadata enrichers, and Messenger plugins
- `Doctrine/` - Custom Doctrine types and query builders
- `Infrastructure/` - Service implementations (GraphQL types, queries, email services, logging)
- `Maker/` - Symfony Maker commands (e.g., `make:model` generates complete CQRS/ES scaffolding)
- `Messenger/` - Symfony Messenger middleware for command/event handling
- `Security/` - Voters and security-related exceptions
- `Command/` - Symfony Console commands
- `DataProvider/` - Data providers for issuer, causation metadata
- `DataFixtures/` - Faker providers for test data
- `Util/` - Utility classes (StringUtil, PasswordStrength)
- `Test/` - helpers for the projects' tests (`BaseTestCase`, `CanCreateEventFromArray`, `FakeAr`, `FakeVo`, `ProjectionWhenArgs`, `AggregateRepositoryFactory`…), under `Xm\SymfonyBundle\Test\`. Shipped in the package. `AggregateRepositoryFactory` gives a repository on the bundle's `EventSourcing\InMemoryEventStore`, which matches `aggregate_type` & `aggregate_id` on the `_aggregate_type`/`_aggregate_id` metadata, as `MySqlEventStore` does on the columns generated from it, so an event appended straight to the store (not saved through the repository, which adds both) without `_aggregate_type`, eg one from `createEventFromArray()`, isn't loaded. `Util/Tests/AggregateRepositoryFactory.php` is a deprecated alias for its old `Util\Tests\` name, like the ones in `Tests/`
- `Tests/` - the bundle's own PHPUnit tests, mirroring the source structure, left out of the package (`.gitattributes`). The `*.php` files directly in it are deprecated aliases for the old `Xm\SymfonyBundle\Tests\` names of the helpers (moved to `Test/` in 2.1): don't add files there. They're only `@deprecated` (for IDEs & PHPStan), without `trigger_deprecation()`, as most projects' PHPUnit configs have `failOnDeprecation`. Add the triggers once the projects use the `Test\` names, then remove the aliases in 3.0

### Key Patterns

**Value Objects**: All value objects extend `ValueObject` interface. Examples include Email, PhoneNumber, PostalCode, Country, Province. They are immutable and contain validation logic.

**UUID Identifiers**: Model IDs extend `UuidId` and implement `UuidInterface`. They auto-generate UUIDs and provide type safety.

**Enums**: Use native backed enums implementing `ValueObjectEnum` with `ValueObjectEnumTrait` (eg `Gender`), which
provide `sameValueAs()`, `values()`, `names()` & `namesToValues()`. `Model\Enum` (built on `marc-mabe/php-enum`)
remains only for the projects' existing enums that extend it — don't use it for new ones, & don't use it within the
bundle.

**Collections**: Use `ValueObjectCollection` for type-safe collections of value objects.

**GraphQL Integration**:
- Queries implement `Overblog\GraphQLBundle\Definition\Resolver\QueryInterface`
- Custom GraphQL types in `Infrastructure/GraphQl/Type/` (DateType, UuidType, GenderType, etc.)
- GraphQL config files generated in `config/graphql/types/`

**Session Expiry** (`Security/SessionExpiry.php`, `EventSubscriber/SessionExpirySubscriber.php`): on by default; disable with `xm_symfony.session_expiry: false`. Signs out users idle for longer than `framework.session.gc_maxlifetime`, since PHP's file session GC doesn't check a session's age when reading it. Every request by a signed in user extends the session, except routes with `_extend_session: false` in their defaults (`SessionExpiry::EXTEND_ATTRIBUTE`), eg an endpoint reporting the time remaining. Sessions with a remember-me cookie don't expire: `SessionExpiryPass` reads the cookie names from each firewall's remember-me config (the options of the `security.remember_me_handler` tagged services SecurityBundle creates — there's no public API for it), so nothing needs configuring. The services are only registered when enabled. It needs sessions & SecurityBundle, which every project using the bundle has.

**GraphQL Error Codes** (`EventSubscriber/GraphQlErrorSubscriber.php`, `Infrastructure/GraphQl/Error/`): Apollo style codes in a GraphQL error's `extensions.code`. Opt in: a project registers the subscriber itself (like `GraphQlContextInitialization`), since it changes what the frontend receives. The subscriber sets `UNAUTHENTICATED`/`FORBIDDEN` on Overblog's "Access denied to this field." (not signed in/signed in) & hides the message of a "Cannot query field" error from users who aren't signed in, except in debug (its "Did you mean …" suggestions reveal the schema). Other codes come from the `CodedUserError` thrown (`NotFoundError`, `LinkExpiredError`, `TooManyRequestsError`, `ForbiddenError` for a resolver that refuses a signed in user itself, `UserInputError`), which implements webonyx's `ProvidesExtensions`; add a code as a subclass returning it from `errorCode()`. The error's `message` is for developers & isn't shown to users. Text written for the user is sent in `extensions.userPresentableMessage`, from `userPresentableMessage()`: null by default (the frontend words the error from its code), so a subclass whose messages are written for the user overrides it to return `$this->getMessage()`. `UserInputError` (`BAD_USER_INPUT`) does: throw it, rather than Overblog's `UserError` (which has no code), when something's refused & the page only has to show why. `TooManyRequestsError` can take `retryAfter` (seconds), sent in `extensions.retryAfter`, so the frontend can say how long to wait in its own words rather than showing the message. `MAINTENANCE` (`MaintenanceGate::ERROR_CODE`, see Maintenance Mode) uses the same shape but isn't a `CodedUserError`: it's sent with a 503 before GraphQL runs, so the frontend receives it as a network error (Apollo's `networkError.result`), not in `graphQLErrors` of a normal response. The frontend's list of codes lives in each project.

**Current Password Checks** (`Security/CurrentPasswordChecker.php`): always on (`xm_symfony.password_check` only sets `limit` & `interval`), as the code that asks for a current password needs it. Login throttling only covers signing in, so anything that asks a signed in user for their current password (changing it, an "is this my password?" query, changing two-factor settings) checks it with `CurrentPasswordChecker::check($user, $password)`, so they all share one limit: about `limit` wrong passwords (default 10) per `interval` (default `15 minutes`) per user (a sliding window, so it's the rate over time, not a hard cap on any one window), then `TooManyRequestsError` (`TOO_MANY_REQUESTS`, with the seconds to wait in `extensions.retryAfter`) until the window's passed, even for the right password. Call `reset($userId)` when the password's changed without the current one (reset by email, or by an admin), or the new password's refused until the window's passed. A try's taken before the password's checked, under the limiter's lock (`lock.factory`, set explicitly: `auto` would be no lock without one), so requests sent at the same time can't all get through, & a right password starts the count again. `framework.lock` must be on: it is by default with `symfony/lock`, which the bundle requires. The user is a `PasswordAuthenticatedUserInterface` that also implements `Model\HasUserIdInterface` (`userId()`, a `Model\UserIdInterface`: the project's `UserIdInterface` extends it), & it's counted on that ID, taken from the user so a caller can't key it on anything else: not the email, which a signed in user may be able to change without their password, & not a value that changes between tries. In tests, `Test\FakeUserId` is one. The extension prepends the `password_check` rate limiter (`sliding_window`) to the framework's config. The counts are in Symfony's `cache.rate_limiter` (on `cache.app`), like login throttling's: from Symfony 7.4 that's in the share dir (`%kernel.share_dir%/pools/app`), so set `APP_SHARE_DIR` to a folder kept between releases (eg `var/share`, when `var/` is shared) or a deploy starts every count again (as it would on 7.3, where it's in the cache dir). The extension reads `limit` & `interval` when it prepends the limiter, before env vars & parameters are resolved, so set them as plain values, not `%env()%` or `%param%`. `interval` is checked when the config's loaded (a relative time of at least a second, as the limiter reads it), as the framework only parses it when the limiter's first used. `Tests/DependencyInjection/PasswordCheckContainerTest` builds the limiter through the framework, so the service ID & lock factory are checked against it.

**Maintenance Mode** (`Infrastructure/Service/Maintenance*.php`, `EventSubscriber/Maintenance*Subscriber.php`, `Command/MaintenanceCommand.php`): on by default; disable with `xm_symfony.maintenance: false`. It's on while the file `xm_symfony.maintenance.file` (default `%kernel.project_dir%/var/maintenance`, which must survive deploys) exists, so it's turned on & off without deploying: `app:maintenance on|off|status`, or a bare `touch` if the command won't run (an empty/unreadable file means on with the defaults). The file holds `MaintenanceSettings` as JSON: an optional message, end time (read & shown in `xm_symfony.maintenance.time_zone`, default PHP's), allowed IPs/CIDR ranges & the key. Running `on` while it's on updates it; `--allow-ip` adds, `--remove-ip`/`--reset-ips` remove, `--allow-my-ip` reads `SSH_CLIENT`. A new key is generated each time it's turned on (or with `--new-key`); the command shows its URL (`/?maintenance-key=…` on `framework.router.default_uri`). `on` also renders the page (`MaintenancePage`: `@XmSymfony/maintenance.html.twig`, standalone, polls & reloads once it's over; override in `templates/bundles/XmSymfonyBundle/`, extending `@!XmSymfony/…` to fill its blocks) to `<file>.html`; `off` deletes both. `MaintenanceGate` decides each request: allowed IPs (`getClientIp()`, so it depends on `framework.trusted_proxies`, or `mod_remoteip`) & requests with the key in the `X-Maintenance-Key` header or `maintenance-key` cookie get `_maintenance_bypass` set on the request (`BYPASS_ATTRIBUTE`) & carry on; the key in the query string sets the cookie (until the browser's closed) & redirects without it. Everyone else gets a 503, `X-Maintenance: 1`, `Retry-After` & `no-store`: the rendered page (or a plain fallback if the file was created by hand), or for `/graphql…` & requests accepting JSON a GraphQL style error with `extensions.code` `MAINTENANCE` & `extensions.until`. It only needs the autoloader, so the front controller must run it before the kernel's created, so it works even if the app won't boot: the Runtime sends a `Response` returned instead of the kernel — `return static fn (array $context): Kernel|Response => MaintenanceGate::handleGlobals(dirname(__DIR__).'/var/maintenance') ?? new Kernel(…);`. `MaintenanceSubscriber` (kernel.request 255: after `ValidateRequestListener`, before the session, routing & firewall, so no database) runs it again on the kernel's request, to set the bypass attribute (the front controller's run is on its own request) & catch it being turned on in between. `MaintenanceWorkerSubscriber` pauses messenger workers when they start & between messages, waiting inside the worker (not exiting, so a supervisor doesn't restart it in a loop) until it's off; a stop signal (`ConsoleEvents::SIGNAL`) or `messenger:stop-workers` (read from `cache.messenger.restart_workers_signal`) still stops a paused worker.

**Sentry Token Scrubber** (`Infrastructure/Sentry/TokenScrubber.php`): off by default; on once `xm_symfony.sentry_scrubber` is configured (needs `sentry/sentry`, or the container won't build). A project points Sentry at it with `sentry.options.before_send: Xm\SymfonyBundle\Infrastructure\Sentry\TokenScrubber`. Sentry only filters values by their name, so a token in a URL path (eg `/activate/{token}`), or in a query param whose name doesn't look sensitive (eg the login link's `hash`), would be sent. It replaces them in every string in the event: the request, extra, tags, contexts, transaction, message, breadcrumbs & exception values. The bundle has no patterns of its own: the routes are the project's, so each project lists its own, keyed by name (so configs, eg `when@prod`, merge by key & a starter sync merges them by key too):
- `paths: { name: { prefix, segment?, replacement? } }` – the path segment after `prefix` (up to & including its slash). `segment` is a regex (no delimiters) the whole segment must match, so other values after the prefix are kept (eg `[A-Za-z0-9_-]{43}` for a token, so admin UUIDs aren't)
- `query_params: { name: { path, param, replacement? } }` – `param`'s value in a URL on `path`. Sentry sends the query string on its own (`request.query_string`), without the path, so there it's only replaced when the request's `url` is on `path`
- `patterns: { name: { regex, replacement? } }` – anything else, a regex with delimiters & its `preg_replace()` replacement (so `$1` etc work)
- `body_keys: [name, …]` – fields in the request body (`request.data`: form fields, or JSON at any depth, eg GraphQL variables, whether Sentry sent it decoded or as a string) whose values are replaced with `[Filtered]`, matched by the whole name, ignoring case. Sentry's `data_collection` already filters names *containing* password, auth, token, key, secret, credentials, session etc (`Sentry\DataCollection\KeyValueDataFilter`), so only list the others, eg a two-factor `code`. A list, so configs add up: another bundle can add its own (`xm/2fa-bundle` adds `code` & `credential` with a compiler pass, appending to the scrubber's fourth argument) & a project adds more in `xm_symfony.yaml` without repeating them

The `replacement` defaults to `[Filtered]` (Sentry's own). For extra logic, a project's own `before_send` can call the scrubber then do the rest.

**Redirect Targets** (`Security/RedirectTarget.php`): `RedirectTarget::isOwnUrl($request, $url)` says whether a URL taken from the request (eg the login's `_target_path`) is on this site: a path, or an `https://` URL on the request's host, but not `//host` or `/\host`. Symfony's `DefaultAuthenticationSuccessHandler` follows any URL starting with `/` or `http`; `HttpUtils` then keeps an absolute one on the site (the security bundle's `AddSessionDomainConstraintPass` sets its domain regexps to the request's host, or the session cookie's domain & its subdomains), but sends a rejected target to `/`, not the user's default page. `isOwnUrl()` is stricter (only the request's host, over https), so the handler can fall back to its own default. A login success handler's `determineTargetUrl()` falls back to the default target when it's false. A URL with a space or control character is refused, as browsers strip tabs & newlines before parsing (`/<tab>/host` would be `//host` to a caller that sends it as it is).

**Stripe Webhook IPs** (`Infrastructure/Stripe/StripeWebhookIps.php`): `contains($ip)` says whether a request came from one of Stripe's webhook IPs (`https://stripe.com/files/ips/ips_webhooks.txt`), which Stripe recommends checking as well as the signature. It doesn't need `stripe/stripe-php`. Check the signature first (`Webhook::constructEvent()`, local, about 0.1 ms), so only a signed request fetches the list. The list's fetched each time `contains()` is called, so call it once per webhook (3 seconds at most, `max_duration`) & the last one fetched is kept in `cache.app` & used when a fetch fails (logged as a warning); with no cached copy, it's an error & `contains()` is false, so the webhook's rejected & Stripe sends it again. The lines are trimmed & only valid IPs kept, & a response without any never replaces the cached list. The addresses are compared with `IpUtils::checkIp()`, so an IPv6 address written another way still matches. `cache.app` is in the share dir from Symfony 7.4, so set `APP_SHARE_DIR` to a folder kept between releases or a deploy loses the cached list. It's `getClientIp()` that's checked, so it depends on `framework.trusted_proxies`. Locally, `stripe listen`'s requests come from the machine or a container router (eg DDEV's `10.200.x.x`), so let private IPs through in dev before calling it (`IpUtils::isPrivateIp()`).

**Worker & Scheduler Logging** (`EventListener/WorkerLogListener.php`, `EventListener/ScheduledJobLogListener.php`, `Infrastructure/Logger/ScheduledJobLogHandler.php`): registered by the extension, so a project only configures Monolog. `WorkerLogListener` logs to the `worker` channel what each Messenger worker does: its start & stop (with its transports), each message it handles (a scheduled command with its input) & each failure (with the error & whether it'll be retried; it runs after Messenger's retry listener, priority -100), each with the worker's process ID in the context (`process_id`), so the lines of workers running at the same time can be told apart. The starter's cron runs the `async` worker for 30 seconds at a time (`--limit=25 --time-limit=30`, every 2 minutes on production & 5 on staging), so no `async` start for more than a few minutes means it isn't running, & the scheduler worker with no time limit (every 15 minutes, unless one's running), so it only restarts after a deploy or its memory limit. With the Scheduler installed (`symfony/scheduler`), `ScheduledJobLogListener` logs each scheduled run to the `scheduler` channel: when it finished, how long it took & the exit code, then the command's output (an error for a failed run), with the job's name in the context (`jobName()`: the command without `app:`, `:` as `-`). `ScheduledJobLogHandler` (registered with Monolog installed) writes each job to `var/log/scheduler.<job>.log`, each line with the worker's process ID (`ProcessIdProcessor`, as `(pid …)`) to match it with `messenger.log`, opening the file for each record so logrotate's `copytruncate` works, & creating the logs dir. The listeners use `#[WithMonologChannel]`, so the channels exist once MonologBundle's installed. A project's `monolog.yaml`:
- `channels: [scheduler, worker]` (with its others), & a handler for each: `scheduler: { type: service, id: Xm\SymfonyBundle\Infrastructure\Logger\ScheduledJobLogHandler, channels: [scheduler] }` at the top level, & `worker: { type: stream, path: '%kernel.logs_dir%/messenger.log', level: info, channels: [worker] }` in `when@dev` & `when@prod` (& staging)
- `'!scheduler', '!worker'` on prod's main handler's `channels`, so they're kept out of `prod.log`. A failed job or message still reaches it & Sentry through Messenger's own error

Without that config nothing changes but a few more lines in the general logs (dev's log; prod's only when an error writes out the buffer), & a failed scheduled job is reported twice (by the listener & by Messenger). A project with its own logger on a `scheduler` channel gets both in its file, so replace it with this. The workers' cron lines keep `--quiet`: the logs are written by the app. The scheduler has its own worker (`messenger:consume scheduler_default`, its own `flock` lock), so a long job doesn't hold up the `async` queue.

**Content-Disposition** (`Util/ContentDisposition.php`): `ContentDisposition::make($disposition, $filename)` builds the header for any filename, eg one with a user's name in it. Use it instead of `HeaderUtils::makeDisposition()`, which throws on a non-ASCII name without an ASCII fallback, or on `/`, `\` or `%` (Symfony leaves those to the app). It replaces slashes, the characters Windows doesn't allow & control characters with `-`, and makes the fallback by transliterating (`ascii()`, "Zoë" to "Zoe") with anything left over replaced by `_`.

**Metadata Enrichment**: Events are enriched with metadata (IP address, user agent (cut to 500 characters by `RequestInfoProvider`), issuer, causation) via `EventStore/Metadata*Enricher.php` classes.

**Compromised Passwords** (`Util/Assert::compromisedPassword()`): rejects a password in 3 or more haveibeenpwned.com breaches. When the request fails or takes over 3 seconds, the password's allowed. Lines in the response that can't be read are skipped, not a reason to stop: the rest are still checked, so a password found in them is rejected, & it's only allowed if none of them match. Either way, an allowed password that couldn't be fully checked is logged as an error, as it's a skipped security check. `Assert` is static, so `XmSymfonyBundle::boot()` gives it the app's logger (`Assert::setDefaultLogger()`, a closure, so the logger isn't created until it's needed) through the public alias `xm_symfony.logger`, & projects don't have to pass one.

### Code Generation with `make:model`

The `AggregateRootMaker` (`Maker/AggregateRootMaker.php`) scaffolds a complete CQRS/ES model:

**Generated Components**:
- Aggregate Root class with ID and value objects
- Three Commands: Add, Change, Delete
- Three Domain Events: WasAdded, WasChanged, WasDeleted
- Command Handlers for each command
- Repository extending AggregateRepository
- Projection and ReadModel
- Doctrine Entity and Finder
- GraphQL types, queries (single, multiple, count), and mutations
- Complete test suite for all components, including the finder's `findOrThrow()` & `findRefreshed()`
- GraphQL YAML configuration files

**Event getters** build the VO from the payload once & cache it with `??=` (`$this->name ??= Name::fromString($this->payload['name']);`). For a field that can be null, return early first, so `??=` isn't left re-reading the payload: `if (!isset($this->payload['name'])) { return null; }`, then the same `??=`. A field added after events were recorded is read the same way, as older events don't have it.

**After running `make:model`**, you must manually:
1. Add repository config to `config/packages/event_sourcing.yaml`
2. Add projection config to `config/packages/prooph_event_store.yaml`
3. Create event stream: `bin/console event-store:event-stream:create <stream_name>`
4. Update `App\Projection\Table` with new table constant
5. Update `App\Messenger\RunProjectionMiddleware` to map events to projections
6. Update GraphQL permissions
7. Regenerate GraphQL schema: `bin/console app:graphql:dump-schema`

## Important Conventions

**Strict Types**: All PHP files use `declare(strict_types=1);`

**Constructor Injection**: Services use constructor injection (readonly properties preferred for PHP 8.1+)

**Array Alignment**: Binary operator `=>` is aligned in arrays (enforced by php-cs-fixer)

**Overridden Methods**: Methods that override a parent's or implement an interface's have `#[\Override]` (enforced by PHPStan), in the bundle & the `make:model` templates. PHP makes it a fatal error when there's no parent method, so leave it off methods that only exist in some of the supported versions of a dependency (eg `eraseCredentials()`, which Symfony 8 removed from `UserInterface`).

**Return Values That Must Be Used**: Add `#[\NoDiscard]` (with a short reason, unless it's obvious) to methods where ignoring the result is a bug that looks like working code: a changed copy (`with*()`, `Filters::set()`), a check that returns its answer instead of throwing, or a value that's lost if it isn't kept. Not on getters, finders or named constructors. PHP doesn't inherit it, so put it on both an interface's method & its implementations. It needs PHP 8.5 to do anything (8.4 ignores it), & don't use the `(void)` cast, which is a syntax error in 8.4.

**Null Checks**: Check an object that can be null with `null === $x`, not `!$x`. Keep the falsy check for values that are `false` on failure (eg `fetch()`, `createFromFormat()`).

**Testing**: PHPUnit 13 is used. Tests extend PHPUnit\Framework\TestCase and use Mockery for mocking. Test metadata uses attributes (e.g. `#[DataProvider]`), not doc-comment annotations, and data providers must be static.

**Namespace**: All code is under `Xm\SymfonyBundle\`