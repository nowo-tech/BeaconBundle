# Upgrading

## Table of contents

- [Unreleased](#unreleased)
- [To 1.31.1](#to-1311)
- [To 1.31.0](#to-1310)
- [To 1.30.1](#to-1301)
- [To 1.30.0](#to-1300)
- [To 1.29.0](#to-1290)
- [To 1.28.0](#to-1280)
- [To 1.27.2](#to-1272)
- [To 1.27.1](#to-1271)
- [To 1.27.0](#to-1270)
- [To 1.27.0](#to-1270-1)
- [To 1.26.0](#to-1260)
- [To 1.25.3](#to-1253)
- [To 1.25.2](#to-1252)
- [To 1.25.1](#to-1251)
- [To 1.25.0](#to-1250)
- [To 1.24.1](#to-1241)
- [To 1.24.0](#to-1240)
  - [To 1.24.0](#to-1240-1)
- [To 1.23.0](#to-1230)
- [To 1.22.0](#to-1220)
- [To 1.22.0](#to-1220-1)
- [To 1.21.0](#to-1210)
- [To 1.21.0](#to-1210-1)
- [To 1.20.0](#to-1200)
- [To 1.19.2](#to-1192)
- [To 1.19.1](#to-1191)
- [To 1.19.0](#to-1190)
- [To 1.18.2](#to-1182)
- [To 1.18.1](#to-1181)
- [To 1.18.0](#to-1180)
- [To 1.17.2](#to-1172)
- [To 1.17.0](#to-1170)
- [To 1.16.0](#to-1160)
- [To 1.15.0](#to-1150)
- [To 1.14.0](#to-1140)
- [To 1.13.1](#to-1131)
- [To 1.13.0](#to-1130)
- [To 1.12.0](#to-1120)
- [To 1.11.1](#to-1111)
- [To 1.11.0](#to-1110)
- [To 1.10.1](#to-1101)
- [To 1.10.0](#to-1100)
- [To 1.9.1](#to-191)
- [To 1.9.0](#to-190)
- [To 1.8.3](#to-183)
- [First install -> 1.0.x](#first-install---10x)
- [Upgrading from 1.0.0 to 1.0.1](#upgrading-from-100-to-101)
- [Upgrading within 1.0.1 → 1.0.5](#upgrading-within-101--105)
- [Upgrading to 1.0.6](#upgrading-to-106)
- [Upgrading from 1.0.6 to 1.1.0](#upgrading-from-106-to-110)
  - [New optional configuration](#new-optional-configuration)
  - [New client APIs](#new-client-apis)
  - [Behaviour](#behaviour)
  - [Compatibility](#compatibility)
- [Upgrading from 1.1.0 to 1.1.1](#upgrading-from-110-to-111)
- [Upgrading from 1.1.1 to 1.2.0](#upgrading-from-111-to-120)
  - [Richer message events](#richer-message-events)
  - [Demo / recipe](#demo--recipe)
- [Upgrading from 1.2.0 to 1.3.0](#upgrading-from-120-to-130)
  - [Stack source context](#stack-source-context)
  - [Monolog handler wiring](#monolog-handler-wiring)
  - [Compatibility](#compatibility-1)
- [Upgrading from 1.3.0 to 1.3.1](#upgrading-from-130-to-131)
- [Upgrading from 1.3.1 to 1.4.0](#upgrading-from-131-to-140)
  - [New optional configuration](#new-optional-configuration-1)
  - [Behaviour](#behaviour-1)
  - [Compatibility](#compatibility-2)
- [Upgrading from 1.4.0 to 1.4.1](#upgrading-from-140-to-141)
- [Upgrading from 1.4.1 to 1.4.2](#upgrading-from-141-to-142)
- [Upgrading from 1.4.2 to 1.4.3](#upgrading-from-142-to-143)
- [Upgrading from 1.4.3 to 1.5.0](#upgrading-from-143-to-150)
  - [Breaking: DSN secret required](#breaking-dsn-secret-required)
  - [Auth wire format](#auth-wire-format)
  - [Behaviour](#behaviour-2)
- [Upgrading from 1.5.0 to 1.5.1](#upgrading-from-150-to-151)
  - [Symfony constraints / path installs](#symfony-constraints--path-installs)
  - [Demo sample app (optional)](#demo-sample-app-optional)
- [Upgrading from 1.5.1 to 1.6.0](#upgrading-from-151-to-160)
  - [Added (opt-in / additive)](#added-opt-in--additive)
- [Upgrading from 1.6.0 to 1.6.1](#upgrading-from-160-to-161)
- [Upgrading from 1.6.1 to 1.6.2](#upgrading-from-161-to-162)
- [Upgrading from 1.6.2 to 1.6.3](#upgrading-from-162-to-163)
- [Upgrading from 1.6.3 to 1.6.4](#upgrading-from-163-to-164)
- [Upgrading from 1.6.4 to 1.6.5](#upgrading-from-164-to-165)
- [Upgrading from 1.6.5 to 1.6.6](#upgrading-from-165-to-166)
- [Upgrading from 1.6.6 to 1.6.7](#upgrading-from-166-to-167)
- [Upgrading from 1.6.7 to 1.6.8](#upgrading-from-167-to-168)
- [Upgrading from 1.6.8 to 1.6.9](#upgrading-from-168-to-169)
- [Upgrading from 1.6.9 to 1.6.10](#upgrading-from-169-to-1610)
  - [Console `extra` shape](#console-extra-shape)
  - [Scheduler context (optional)](#scheduler-context-optional)
- [Upgrading from 1.6.10 to 1.6.11](#upgrading-from-1610-to-1611)
- [Upgrading from 1.7.6 to 1.7.7](#upgrading-from-176-to-177)
- [Upgrading from 1.7.5 to 1.7.6](#upgrading-from-175-to-176)
- [Upgrading from 1.7.4 to 1.7.5](#upgrading-from-174-to-175)
- [Upgrading from 1.7.3 to 1.7.4](#upgrading-from-173-to-174)
- [Upgrading from 1.7.2 to 1.7.3](#upgrading-from-172-to-173)
  - [Connection test command](#connection-test-command)
  - [Compatibility](#compatibility-3)
- [Upgrading from 1.7.0 to 1.7.2](#upgrading-from-170-to-172)
  - [New optional configuration](#new-optional-configuration-2)
  - [Behaviour](#behaviour-3)
  - [Compatibility](#compatibility-4)
- [Upgrading from 1.6.11 to 1.7.0](#upgrading-from-1611-to-170)
  - [DSN project UUID](#dsn-project-uuid)
  - [Breaking: `BeaconDsn::getProjectId()` return type](#breaking-beacondsngetprojectid-return-type)
- [From 1.8.0 to 1.8.1](#from-180-to-181)
- [From 1.8.1 to 1.8.2](#from-181-to-182)

## Unreleased

## To 1.31.1

From **1.31.0**:

```bash
composer update nowo-tech/beacon-bundle
```

No configuration change is required. The pause of the Envelopes (`transport.pause`) behaves
differently:

- **A single transient failure no longer pauses.** A refused connection (or none at all), HTTP 408, 502, 503 and 504
  count as one failure each; the third failure in a row, in all processes together, starts the pause. A 502 during a
  blue/green recreate costs nothing: that Envelope keeps its retries, and an accepted Envelope clears the count. HTTP
  429 still pauses at once.
- **Shorter first pause**: 10 s instead of 30 s, then 20, 40, 80, 160 and 300 s. `Retry-After` is honoured as before
  (at most 300 s).
- **One probe when a pause runs out**: one Envelope of all processes is sent, without retries, while the others are
  still dropped. If it is accepted, the pause ends and the next one starts at 10 s again; if it fails, the next pause
  starts at once, twice as long.
- Against a server that answers 500, 502, 503 or 504 to everything, a pause now starts after up to 5 requests (3 for the
  first Envelope, 1 each for the next two); with 408 or a 5xx outside `retry.status_codes`, after 3. Then it costs 1
  request per pause. Without a connection (refused, or a host name that does not resolve) the curl client makes 3 ×
  (1 + `max_retries`) = 9 attempts before the pause. The native client with a host name that does not resolve blocks
  on each lookup, about 10 s per Envelope with its retries: about 30 s before the pause for the three Envelopes,
  against about 10 s in 1.31.0.
- New metric `beacon.envelope.dropped` (with `metrics.enabled`).
- If `transport.pause.cache` is not set and `cache.app` is on the database (`DoctrineDbalAdapter`, `PdoAdapter`,
  `PdoTagAwareAdapter`, or built from a database DSN known at compile time), the container log
  (profiler, `var/cache/<env>/*Compiler.log`) has a warning. Set `transport.pause.cache` to silence it; naming
  `cache.app` there keeps the current pool.

`EnvelopePause` (internal) has a new optional constructor argument `$metrics` and the method `admit()`; `failed()` now
counts the failure unless `atOnce: true` is passed. `EnvelopeTransport::finalizeStarted()` (internal) has an optional
`$probe` argument.

## To 1.31.0

From **1.30.1**:

```bash
composer update nowo-tech/beacon-bundle
```

No configuration change is required. These defaults behave differently:

- **Envelopes pause while Beacon cannot take requests** (`transport.pause`, on). Without a connection or
  after an HTTP 408, 429, 502, 503 or 504, and after three other failures in a row (another 5xx, no answer in time), the
  Envelopes for that Beacon host and project are dropped for 30 s (doubled at each further pause, 5 minutes at most, or
  the `Retry-After` of the answer within the same limit). Before, each of them opened its own request.
  Processes share the pause through `cache.app` or the pool set in `transport.pause.cache`. To keep the former behaviour:

  ```yaml
  nowo_beacon:
      transport:
          pause: false
  ```

  Before the pause starts, a server that answers 500 to everything gets 5 requests with the default retries (502, 503
  and 504: 3). This holds for Envelopes sent one after another. Envelopes that start together each keep their retries:
  N of them cost up to 3 × N requests, as in 1.30.1. That is the case for all captures of one request or command in
  `async` mode, and for N processes that fail at the same moment: the failures are counted in the cache for all
  processes together, without a lock. An Envelope that fails is dropped as before, in `messenger` mode too: its message is
  acknowledged. **If your `cache.app` is on the database, name another pool in `transport.pause.cache`**: each Envelope
  reads it a few times, on the connection and in the transaction of the application. A cache that fails or is slow raises
  nothing and Envelopes are sent as in 1.30.1.

  With the pause on, `async` and `messenger` sends do not wait for a `Retry-After` above `transport.retry.max_delay_ms`.
  `nowo:beacon:test`, `:deploy` and `:self-test` always send, paused or not. A pool that is private to a process
  (`array`, APCu on the command line) gives a pause per process; one that keeps nothing (`null`) gives none.
- **`server_name` unset is the machine that runs the process.** The name was read while the container was compiled. An
  explicit value, `%env()%` included, is used as written. The parameter `nowo.beacon.server_name` still exists: with an
  explicit name it holds that name; without one it now holds `%env(nowo_beacon_host:server_name)%`, an env placeholder of
  the bundle's own processor (no environment variable is read). Injected into a service or read from the running
  container it gives the host name, as before; code that reads it **while the container is compiled** (an extension, a
  compiler pass) sees the placeholder and must not compare or parse it.
- **First metrics / usage export of a persistent process**: after a random delay of 1 s to one `flush_interval`, then
  every `flush_interval`. Commands run inside such a process no longer export each time they end; what is left is sent
  when the worker stops or the process ends.
- **`capture*()` never throws.** Until now an exception of the Messenger queue (`transport.mode: messenger`) or of a user
  context provider reached the code that captured. The Envelope is now dropped, an error is logged and the method
  returns `null`. If your application catches that exception to report the error elsewhere, or relies on it to stop or
  to roll back, test the return value for `null` instead. The commands `nowo:beacon:deploy`, `:messenger-report`,
  `:scheduler-catalog` and `:self-test` still end with an error then; a client of your own (`BeaconClientInterface`)
  must return an event id for what it sent, because `null` now makes them fail. `:self-test` also ends with an error
  when `before_send` drops its event (no log record then). With a queue on your own database
  connection read [Messenger mode on the application's database](PERFORMANCE.md#messenger-mode-on-the-applications-database).
- **Commands say what happened.** `nowo:beacon:deploy`, `:messenger-report`, `:scheduler-catalog` and `:self-test` printed
  "sent" also when Beacon refused the Envelope or could not be reached. They now print "not sent" (exit code 0, as
  before), with `transport.mode: messenger` "queued", and with a Beacon client of your own (a decorator) "not
  confirmed". With `transport.mode: async` they wait for the answer. Adapt a
  script that reads their text. The self-test endpoint has the new `delivery` values `envelope_queued`,
  `not_confirmed`, `not_accepted` and `dropped`. While workers of 1.30.1 still run, a queued deploy logs one PHP deprecation in them (an unknown
  property); it is sent.
- `debug:container --env-vars` lists `server_name` as an unset variable when the option is left out; it is not an error.

`usage.token_period: none` keeps working in every 1.x version; it is removed in 2.0.

`BeaconClient`, `BeaconClientFactory`, `BeaconConnectionTester`, `EnvelopeTransport`, `MessengerEnvelopeTransport`,
`SendBeaconEnvelopeMessage`, `SendBeaconEnvelopeMessageHandler`, `MetricsExporter` and `UsageExporter` got optional constructor arguments at the end; existing calls keep working and have no pause.

## To 1.30.1

From **1.30.0**:

```bash
composer update nowo-tech/beacon-bundle
```

- `nowo_beacon.usage.token_period: none` is deprecated (a deprecation notice is triggered when it is set) and will be
  removed in 2.0. Remove the setting, or set `month` (the default). Tokens then change every UTC
  month, so a distinct count of people across months is no longer possible.

## To 1.30.0

From **1.29.0**:

```bash
composer update nowo-tech/beacon-bundle
```

From **1.29.x**: no configuration change is required and nothing changes by default: `nowo_beacon.usage` is **off**
and registers nothing while off.

The usage section sends payload version 1 of Beacon's usage ingest, which **Beacon v1.219** and later accept (the
project's *Usage* feature must be on; an older Beacon answers 404 and the bundle stops sending for a day). FrankenPHP
worker mode is recommended; classic PHP-FPM hosts send at most once per `usage.min_interval` (60 s) through APCu or a
file spool under `var/cache/` (keep it out of backups; `usage.spool_dir` must belong to the PHP-FPM user, one per
application). APCu does not isolate applications that share one PHP-FPM pool: give an application that does not trust
the others its own pool, or set `usage.shared_store: file`. To turn it on:

```yaml
nowo_beacon:
    usage:
        enabled: true
        people: true                      # optional: distinct people as HMAC tokens
        key: '%env(BEACON_USAGE_KEY)%'    # 32 random bytes: openssl rand -base64 32; never APP_SECRET
        # token_period: month             # default: tokens change every UTC month (none: per project only)
        # person_filter: App\Beacon\UsagePersonFilter   # recommended with a stateless / token firewall
```

- `people` needs `symfony/security-core` (the security bundle) and a key from an environment variable or Symfony
  secrets; a literal key in a configuration file fails the container build.
- People tokens are pseudonymous personal data: mention the usage statistics in your privacy notice (see
  [USAGE-COUNTS.md](USAGE-COUNTS.md#personal-data-gdpr)). Rotating the key splits the people counts at the change.
- With a lazy firewall, people who only visit pages that never read the user are not counted as people on those
  routes (the bundle never starts the firewall after the response).
- Service accounts and API clients: implement `Nowo\BeaconBundle\Usage\UsagePersonFilterInterface` and set `usage.person_filter`.
- `MetricsFlushListener` now accepts any `PeriodicExporterInterface` (internal; the constructor still takes the metrics
  exporter).

## To 1.29.0

From **1.28.x**:

```bash
composer update nowo-tech/beacon-bundle
```

No configuration change is required and nothing changes by default: `nowo_beacon.metrics` is **off**. To turn the
metrics exporter on:

```yaml
nowo_beacon:
    metrics:
        enabled: true
        # attributes: [plan]   # only the keys you list are accepted by BeaconMetrics; never an identifier of a person
```

- The exporter sends to the project metrics route of your Beacon (`/api/ingest/v1/{projectId}/otlp/v1/metrics`): it
  needs a Beacon that serves it, and a working `BEACON_DSN` (or credentials provider). Without a DSN nothing is
  collected or sent.
- In a persistent process (FrankenPHP worker, `messenger:consume`) the aggregate is exported every `flush_interval`
  seconds; in a classic process after every response. If your worker is not detected (`process: auto` looks at
  `FRANKENPHP_WORKER`), set `metrics.process: persistent`.
- `Nowo\BeaconBundle\Metrics\BeaconMetrics` is always an injectable service; while metrics are off its methods do nothing, so
  application code needs no condition.
- Run `bin/console cache:warmup` (or `cache:clear`) on deploy as usual: a cache warmer writes the route-template map the HTTP instrument reads. Without it, routes are labelled with their name.
- Exports use a client without retries and a short timeout (`metrics.timeout`, 2 s); after a failure they pause for one `flush_interval`.
- Doctrine query counting uses a DBAL middleware (`doctrine.middleware` tag) and needs `doctrine/dbal`; switch it off
  with `metrics.instruments.doctrine: false`.
## To 1.28.0

From **1.27.x**:

```bash
composer update nowo-tech/beacon-bundle
```

No configuration change is required. Behaviour changes:

- **A malformed `BEACON_DSN` no longer throws at runtime.** In 1.27.x the first build of the client threw
  `InvalidBeaconDsnException`, which broke the exception, console and Messenger listeners and the Monolog handler. From
  1.28.0 it gives a `NullBeaconClient` (nothing is sent) plus **one warning per process** on `error_log()` / stderr
  (default `dsn_policy.on_invalid: warn`). The credentials provider mode does the same. If you relied on the exception,
  use `on_invalid: fail` and gate the deploy with `nowo:beacon:test --check-only`.
- An empty DSN stays silent by default (`on_missing: ignore`), as before.
- `nowo:beacon:test --check-only` exits **0** for a missing or invalid DSN unless the policy for that case is `fail`
  (in 1.27.x it exited 1). If your deploy relied on exit 1, keep that behaviour with one line of configuration:
  `nowo_beacon: { dsn_policy: { on_missing: fail, on_invalid: fail } }`.
- In `transport.mode: messenger`, the worker's handler no longer throws for an empty or malformed DSN: it drops the
  Envelope (`NullEnvelopeTransport`) and reports per the policy. `BeaconClientFactory::createSyncTransport()` now
  declares `EnvelopeTransportInterface` as its return type; code that called it directly and used
  `EnvelopeTransport`-only methods must check the type.
- With `messenger.remote_retry.enabled`, `--check-only` also checks `BEACON_WORKER_KEY` under the same policy.

Recommended setup for the host application:

```yaml
# config/packages/nowo_beacon.yaml
nowo_beacon:
    dsn: '%env(trim:string:default::BEACON_DSN)%'

when@prod:
    nowo_beacon:
        dsn_policy:
            on_missing: warn
            on_invalid: fail

when@dev:
    nowo_beacon:
        dsn_policy: { on_missing: ignore, on_invalid: ignore }

when@test:
    nowo_beacon:
        dsn_policy: { on_missing: ignore, on_invalid: ignore }
```

and in the production deploy, after the cache warm-up:

```bash
php bin/console nowo:beacon:test --check-only --env=prod   # exits 1 when a policy says fail
```

If `nowo-tech/health-kit-bundle` is installed, the non-critical `beacon_dsn` probe joins the `ready` group. A missing
or malformed value reports `degraded` (never `error`), so `/health/ready` keeps answering 200 and the instance stays
in traffic; the deploy gate is `--check-only`.

## To 1.27.2

From **1.27.1**:

```bash
composer update nowo-tech/beacon-bundle
```

## To 1.27.1

From **1.27.0**:

```bash
composer update nowo-tech/beacon-bundle
```

The bundle requires `nowo-tech/beacon-php` **^0.3.2**: `Support\SensitiveValueRedactor` delegates to beacon-php's
redactor. No configuration change. If your `composer.json` requires `nowo-tech/beacon-php` directly with a constraint
that excludes 0.3.2, widen it, then run `composer update nowo-tech/beacon-bundle nowo-tech/beacon-php`.

## To 1.27.0

From **1.26.0**:

```bash
composer update nowo-tech/beacon-bundle
```

## To 1.27.0

From **1.26.0**:

```bash
composer update nowo-tech/beacon-bundle nowo-tech/beacon-php
```

The bundle now requires `nowo-tech/beacon-php` **^0.3** (beacon-php 0.3.0 made its state, DSN and exception classes
final). No bundle configuration change. If your `composer.json` pins the bundle exactly (for example `"1.26.0"`) or
requires `nowo-tech/beacon-php` directly with a constraint that excludes 0.3 (for example `"^0.2"`), edit it first,
for example `"nowo-tech/beacon-bundle": "^1.27"` and `"nowo-tech/beacon-php": "^0.3"`, then run the command above.

**Breaking (catch type):** `Nowo\BeaconBundle\Dsn\InvalidBeaconDsnException` no longer extends beacon-php's
`Nowo\Beacon\Dsn\InvalidDsnException`. Code that catches `InvalidDsnException` around `BeaconDsnParser::parse()`
(or around anything that parses the bundle's DSN) must catch `InvalidBeaconDsnException`,
`Nowo\Beacon\Exception\BeaconExceptionInterface` or `InvalidArgumentException` instead; all three keep working. The
core exception is available as `getPrevious()`.

Deprecations (removed in 2.0):

- Type-hint beacon-php's state classes instead of the bundle's: `Nowo\Beacon\Scope\Scope` for
  `Nowo\BeaconBundle\Scope\Scope`, `Nowo\Beacon\Breadcrumb\BreadcrumbBuffer` for
  `Nowo\BeaconBundle\Breadcrumb\BreadcrumbBuffer`, `Nowo\Beacon\Span\SpanBuffer` for
  `Nowo\BeaconBundle\Instrumentation\SpanBuffer`, `Nowo\Beacon\Trace\TraceIdProvider` for
  `Nowo\BeaconBundle\Trace\TraceIdProvider`. The core classes are the services now (tagged `kernel.reset`). The
  bundle class names still work as service ids and classes: each is a wrapper around the same core instance (tags,
  breadcrumbs, spans and trace id are shared) and triggers a deprecation when it is built.
- Read the trace id request attribute with `BeaconTraceRequestListener::REQUEST_ATTRIBUTE` instead of
  `TraceIdProvider::REQUEST_ATTRIBUTE` (same value, `_beacon_trace_id`).

Service overrides:

- The bundle now injects the core service ids (`Nowo\Beacon\Scope\Scope`, `Nowo\Beacon\Breadcrumb\BreadcrumbBuffer`,
  `Nowo\Beacon\Span\SpanBuffer`, `Nowo\Beacon\Trace\TraceIdProvider`). A host that decorated or overrode
  `Nowo\BeaconBundle\Scope\Scope`, `Nowo\BeaconBundle\Trace\TraceIdProvider`,
  `Nowo\BeaconBundle\Breadcrumb\BreadcrumbBuffer` or `Nowo\BeaconBundle\Instrumentation\SpanBuffer` no longer
  affects what the bundle uses: decorate or override the `Nowo\Beacon\…` ids instead.
- Remove host aliases written for 1.26 that point a core id at a bundle id, such as
  `Nowo\Beacon\Scope\Scope: '@Nowo\BeaconBundle\Scope\Scope'`: the bundle id now wraps the core id, so such an
  alias makes the container compile fail with a `ServiceCircularReferenceException`.

Notes:

- `BeaconDsn` keeps its constructor and methods but wraps a core `Dsn` instead of extending it. To hand it to
  beacon-php code that takes a `Nowo\Beacon\Dsn\Dsn`, call `$dsn->toCoreDsn()`. Likewise the deprecated wrappers are
  not instances of the core classes: use `getInner()` or inject the core service.
- DSN validation is beacon-php's `DsnParser`: same rules and messages, except that the "secret key is required" message
  says "Beacon" instead of "Symfony Beacon", and keys containing control characters are refused.

## To 1.26.0

From **1.25.3**:

```bash
composer update nowo-tech/beacon-bundle
```

The bundle now accepts `nowo-tech/beacon-php` **^0.1 || ^0.2**. No configuration or code change:
`composer update nowo-tech/beacon-php` moves to 0.2; hosts that pin 0.1 elsewhere keep it.

- The bundle sends envelopes with its own transport and `nowo_beacon.ingest_paths` resolver (1.23), so beacon-php
  0.2's new `ingest_paths` option, its process-wide `IngestPathResolver::shared()` and the transport changes do not
  apply to the bundle: ingest URLs, fallback and the URL in log records stay as in 1.25.
- Code that builds its own beacon-php `Client` / `Options` next to the bundle follows
  [beacon-php's UPGRADING to 0.2.0](https://github.com/nowo-tech/beacon-php/blob/v0.2.0/docs/UPGRADING.md#to-020)
  (versioned ingest path first; `ingest_paths: legacy` against Beacon < 1.147 under PHP-FPM).

## To 1.25.3

From **1.25.2**:

```bash
composer update nowo-tech/beacon-bundle
```

## To 1.25.2

From **1.25.1**: patch, no configuration change.

```bash
composer update nowo-tech/beacon-bundle
```

- Fixes the service instantiation cycle between the Beacon client, the credentials provider (InstanceSettings bridge)
  and the Beacon Monolog handler: the provider, the resolver's logger and the bridge's InstanceSettings are injected as
  service closures and built on first use. A `#[AutowireServiceClosure(NowoBeaconExtension::INSTANCE_SETTINGS_STORE)]`
  workaround in a host provider keeps working and can be removed.
- `BeaconCredentialsResolver` (`@internal`) accepts a provider or a closure returning one (and a logger or a closure);
  `InstanceSettingsCredentialsStore` accepts InstanceSettings or a closure returning it. Custom providers need no change.

## To 1.25.1

From **1.25.0**: patch with a **behaviour change for hosts that use a credentials provider** (`credentials_provider` or
`instance_settings_bridge`); nothing changes without one.

```bash
composer update nowo-tech/beacon-bundle
```

- A provider DSN (current or previous) now wins only when its origin is allowed: the origin of `nowo_beacon.dsn`, or
  one listed in the new `nowo_beacon.credentials_allowed_origins` (`scheme://host[:port]`, exact match). Any other is
  ignored with one warning and the configured DSN is used.
- **Action needed** if the stored DSN uses another origin than `BEACON_DSN` (a second Beacon host, another port), or if
  `BEACON_DSN` is empty: list the origin, e.g.

  ```yaml
  nowo_beacon:
      credentials_allowed_origins: ['https://beacon.example.com']
  ```

  Otherwise reports go to `BEACON_DSN` (or stop, when it is empty) and the warning names the refused origin.
- `nowo:beacon:credentials:rotate` refuses a new DSN outside the allowed origins.
- `BeaconCredentialsResolver` (`@internal` service) takes the list as a new last constructor argument and has
  `isOriginAllowed()`.

## To 1.25.0

From **1.24.1**: minor, opt-in feature. Without `credentials_provider` / `instance_settings_bridge` the bundle wires and
behaves exactly as 1.24.1.

```bash
composer update nowo-tech/beacon-bundle
```

- **New (opt-in): DSN and worker key from a database, with rotation.** Set `nowo_beacon.credentials_provider` to a
  service implementing `Nowo\BeaconBundle\Credentials\BeaconCredentialsProviderInterface`, or
  `instance_settings_bridge: true` with `nowo-tech/instance-settings-bundle`. `.env` stays the fallback. See
  [CONFIGURATION](CONFIGURATION.md#credentials-provider-and-rotation-125) and
  [USAGE](USAGE.md#credentials-from-a-database-and-rotation-125).
- **With a provider**, an empty `BEACON_DSN` no longer swaps in `NullBeaconClient` at compile time: the listeners are
  registered and the client (`ResolvingBeaconClient`, `@internal`) drops events while no DSN is known. Code that checks
  `nowo.beacon.enabled` sees `true` in that case. `messenger.remote_retry.worker_key` may stay empty when the provider
  supplies the key.
- **Pairing and limits (audit NS):** `BEACON_WORKER_KEY` is never sent to a stored DSN on another origin (store the key
  with the DSN); previous values expiring more than 30 days ahead are ignored; the bridge fields are not portable
  (composer `conflict` with `nowo-tech/instance-settings-bundle` < 1.0). Keep `BEACON_DSN` on the same project as the
  stored DSN: changing the stored project re-targets queued Messenger Envelopes and 401 re-sends. For a compromised key,
  rotate with `--grace=0` and revoke it in Beacon.
- New command `nowo:beacon:credentials:rotate` (registered in every configuration; without a writable store it explains
  how to rotate `.env` values and exits 1).
- New service `Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver` (tagged `kernel.reset`, inert without a
  provider) and compiler pass `CredentialsProviderPass`.
- Internal signature changes (classes are `final`): `SendBeaconEnvelopeMessageHandler` now takes any
  `EnvelopeTransportInterface`; `AsyncEnvelopeTransport`, `RemoteRetryCredentials`, `BeaconConnectionTester` and
  `BeaconSelfTest` take one more optional constructor argument; `BeaconConnectionTester::testDsn()` is new.
- `NowoBeaconBundle::boot()` / `shutdown()` no longer fail on bundle instances that never received a container
  (`lint:container` on a non-debug kernel re-instantiates the bundles).

## To 1.24.1

From **1.24.0**: patch, no configuration change.

```bash
composer update nowo-tech/beacon-bundle
```

- The outermost console command now always clears the Beacon scope when it ends, even when another console listener
  throws or stops propagation, and a nested command never clears the outer command's scope mid-run.
  `BeaconRequestScopeResetListener` (`@internal`) is not autoconfigured any more, now also listens to `console.error`
  and `WorkerMessageSkipEvent`, and its console methods take the console event. New internal
  `Worker\UnitOfWorkFrames` (not a service).

## To 1.24.0

From **1.23.0**:

```bash
composer update nowo-tech/beacon-bundle
```

### To 1.24.0

From **1.23.0**:

```bash
composer update nowo-tech/beacon-bundle
```

Nothing to change in configuration. Breadcrumbs, spans, scope tags and the trace id are now also cleared at the
Messenger boundaries (message received, handled, failed) and at `console.terminate` of the outermost command (not of
a command run in-process from another command or a message handler), not only at the main request, so
the bundle no longer depends on the services resetter for consumers started with `--no-reset` or for long-running
commands.

- Breadcrumbs or tags added **before** a message is received (a `WorkerMessageReceivedEvent` listener with a
  priority above 4096) or **after** it is handled / failed (priority below -4096) are cleared; add them from the
  handler or from a listener between those priorities.
- `BeaconRequestScopeResetListener` is internal: its constructor now takes two iterables (the scope services and the
  pending-transport registry) instead of five services. Only code that builds the listener by hand is affected; the
  bundle wires it itself.

## To 1.23.0

From **1.22.0**:

```bash
composer update nowo-tech/beacon-bundle
```

Nothing to change. The bundle now calls Beacon's versioned ingest paths (`/api/ingest/v1/{projectId}/…`, Beacon
1.147) and, against an older Beacon, falls back once per Beacon target (origin + project id) to the unversioned paths it used before (they stay as
permanent aliases on every Beacon). A long-running process (FrankenPHP worker, Messenger consumer) sends one extra
request (answered 404) per older Beacon; under **PHP-FPM** or for short console commands every request or run that
sends something pays that 404, so set `ingest_paths: legacy` until your Beacon runs 1.147.

```yaml
nowo_beacon:
    ingest_paths: auto   # default; versioned = always /api/ingest/v1 (Beacon >= 1.147); legacy = previous paths only
```

- Firewalls, proxies or egress allow-lists that only let `/api/{projectId}/envelope/` or
  `/api/{projectId}/messenger/commands/…` through: allow `/api/ingest/v1/` as well, or set `ingest_paths: legacy`.
  A proxy that answers the versioned path with something other than 404 / 405 (for example 403) is not treated as an
  older Beacon.
- Tests that assert the exact ingest URL see `/api/ingest/v1/…` now; mock HTTP clients that answer 404 receive a second
  request on the legacy path.

## To 1.22.0

From **1.21.0**:

```bash
composer update nowo-tech/beacon-bundle
```

## To 1.22.0

From **1.21.0** (target **1.22.0**, not yet released):

```bash
composer update nowo-tech/beacon-bundle
```

Nothing to change: with the default configuration the trace middleware is prepended to `messenger.bus.default`
exactly as before. New optional keys:

```yaml
nowo_beacon:
    messenger:
        trace_middleware:
            enabled: true                       # false = no bus gets BeaconTraceMiddleware
            buses: ['messenger.bus.default']    # e.g. [command.bus, event.bus]
```

- `buses` replaces the default list; keep `messenger.bus.default` in it if you still want that bus stamped.
  List only buses your `framework.messenger.buses` declares: like the default, each listed name is merged into the
  Messenger configuration, so an undeclared name becomes an extra (empty) bus.
- With `enabled: false`, messages no longer carry a `BeaconTraceStamp`, so events from handlers are not correlated
  with the request that dispatched them. A middleware you listed yourself in a bus keeps working.

## To 1.21.0

From **1.20.0**:

```bash
composer update nowo-tech/beacon-bundle
```

## To 1.21.0

From **1.20.0** (target **1.21.0**, not yet released):

```bash
composer update nowo-tech/beacon-bundle
```

The bundle now requires [`nowo-tech/beacon-php`](https://github.com/nowo-tech/beacon-php) `^0.1` (installed automatically, with `psr/http-client`, `psr/http-factory`, `psr/http-message` and `symfony/polyfill-mbstring`). No configuration key changed and no service was renamed or removed.

Intended behaviour changes (owner decisions 2026-11-09):

- **No DSN in the Envelope body.** The first NDJSON line is now `{"event_id":"…","sent_at":"…"}`; the secret is sent only in the `X-Beacon-Auth` header. Symfony Beacon authenticates with that header first and needs nothing else. If something between your app and Beacon strips custom `X-*` request headers (a proxy or WAF rule), ingest that only worked thanks to the header `dsn` now fails with **401**: let `X-Beacon-Auth` through. Code that parsed the header `dsn` out of envelopes (custom `before_send` does not see the header; a custom transport or a Messenger middleware might) must read the DSN from configuration instead. Envelopes stored by `transport.mode: messenger` no longer contain the secret; messages queued **before** the upgrade (and those already in its failure transport) still carry the old header `dsn`: drain or purge them, or rotate the key if those transports are shared.
- **Client-side scrubbing before `before_send`.** Sensitive keys in `extra`, `contexts`, `tags` and breadcrumb `data` (`password`, `token`, `secret`, `auth*`, `session*`, `cookie`, `csrf`, `card*`, `cvv`, `iban`, `ssn`, …), credential patterns and Luhn-valid card numbers in strings, credential headers and cookies are replaced with `[Filtered]` before your `before_send` runs. Keys such as `author` or `session_count` match too: rename them in your `extra` / tags if you need the value in Beacon. **Objects in `extra` are summarised**: a `Stringable` becomes its string and any other object its class name, so `DateTimeImmutable`, `JsonSerializable`, `ArrayObject` or public-property objects lose the JSON they had in 1.20 (send `->format(…)`, `->jsonSerialize()` or an array instead). The string patterns of this pass are beacon-php 0.1's: env-style names (`DB_PASSWORD=…`), camelCase names and URL passwords with an empty user are not caught in `extra` / tag / breadcrumb strings (no change from 1.20, which did not scrub them); the bundle's stricter 1.19.2 rules still apply to messages, exception values, URLs and frame vars.
- **`user.ip_address` is removed unless `send.client` is on**, after `before_send`, whoever set it (`Scope::setUser()`, a custom user provider, the hook). Enable `send.client` to keep it.
- **PHP-warning fingerprints are redacted.** A warning whose message contained a secret (`password=…`, a bearer token, a DSN) gets a new fingerprint, so it opens a new issue once; resolve the old one.
- **Redirects are not followed** (unchanged since 1.19.2). A 3xx is now logged as `Beacon ingest answered with a redirect, which is not followed. Point BEACON_DSN at the final Beacon URL.`

Other differences, visible only in edge cases:

- An exception thrown by the HTTP client that is not a `TransportExceptionInterface` is now logged as `Beacon ingest transport failed.` and the send returns `false`, instead of propagating.
- Transport error texts in logs and `TransportResult::getErrorMessage()` have the DSN secret, the auth header value and credential-shaped substrings replaced by `[Filtered]`.
- `BeaconDsn`, `InvalidBeaconDsnException`, `Scope`, `BreadcrumbBuffer`, `TraceIdProvider`, `SpanBuffer` and `UserContextProviderInterface` now extend / implement their beacon-php counterparts (`instanceof` checks against the bundle classes still hold). `Scope` inherits `setUser()` and `setExtra()`: a user set there is sent as the event `user` even when `send.user` is off (its `ip_address` only with `send.client`).

The builder output is byte-identical to 1.20.0 for the same input apart from the header `dsn` (golden tests in `tests/Contract/EnvelopeGoldenBytesTest.php` and `EnvelopeLiveParityTest.php`); the sent payload additionally differs only where the scrubber or the `user.ip_address` rule above applies.

## To 1.20.0

From **1.19.2**:

```bash
composer update nowo-tech/beacon-bundle
```

Target: **1.20.0**.

```bash
composer update nowo-tech/beacon-bundle
```

**Monolog handler (`monolog_handler.enabled: true`) — behaviour change.** Records whose `context.exception` is an `HttpExceptionInterface` with a status code below 500 (404, 403, 405, …) are no longer sent to Beacon, and the main `ignore_exceptions` list now applies to the handler as well. Symfony's `ErrorListener` logs every uncaught 4xx at ERROR, so these were noise issues. The records still reach your other Monolog handlers (files, stderr). To keep the old behaviour:

```yaml
nowo_beacon:
    monolog_handler:
        ignore_http_client_errors: false
```

New options (all optional):

- `monolog_handler.ignore_exceptions`: extra FQCNs skipped by the handler only (the main list always applies).
- `ignore_http_client_errors` (default `false`): apply the same 4xx rule to the HTTP exception listener. If you list `NotFoundHttpException` / `AccessDeniedHttpException` in `ignore_exceptions` only to silence 4xx, you can set this to `true` instead.

Hosts that construct `BeaconMonologHandler` or `BeaconExceptionListener` by hand: the new constructor arguments are appended with defaults, so existing calls still work (a hand-built `BeaconMonologHandler` now skips 4xx by default).

**Broad ignore entries now also cover logged errors (audit IZ-I2):** `ignore_exceptions` applies to `BeaconMonologHandler` too, including exceptions the application catches and logs itself. An entry such as `RuntimeException` therefore also stops a 5xx `HttpException` and those logged errors from reaching Beacon; keep the list narrow. With `monolog_handler.ignore_http_client_errors: true` (default) a 4xx that wraps a real cause (for example the 400 HttpKernel builds from a bad request, or a 422 from `MapRequestPayload`) is skipped by the handler as well (IZ-I3).

## To 1.19.2

From **1.19.1**:

```bash
composer update nowo-tech/beacon-bundle
```

**Security fixes (SEC-004 Appendix CH).** No configuration change. Behaviour notes:
- More values are `[Filtered]` in events (env-style `*_PASSWORD=`, `pass` / `pwd` / `pin` / `session` / `cookie` / `signature` keys, card numbers, …). If a dashboard relied on one of these values, send it under another name or through `before_send`.
- `BeaconDsn`, `WorkerKey` and `RemoteRetryCredentials` can no longer be serialized; `BeaconDsn::getSecretKey()` is unchanged.
- Remote Messenger commands are refused as `expired` when the worker clock lags Beacon by more than 60 s (a command issued "in the future") or when `issued_at` / `expires_at` are not in Beacon's exact `Y-m-d\TH:i:s\Z` UTC format. Keep worker clocks NTP-synchronised; commands from Symfony Beacon are unaffected.
- **Rotate the DSN secret if your Beacon URL ever redirected** to another host (proxy rule, migration, `http://` → another origin): up to 1.19.1 the bundle followed redirects and could forward `X-Beacon-Auth` (and, on 307 / 308, the Envelope with the full DSN) to the redirect target. 1.19.2 never follows redirects.
- `verify_peer: true` (the default) now also overrides a host-wide `framework.http_client` `verify_peer: false` for Beacon requests; set `nowo_beacon.verify_peer: false` explicitly for a self-signed local Beacon.

From **1.19.2**: no change needed. If your Beacon URL answers with a redirect (for example `http://` → `https://`), put
the final URL in `BEACON_DSN`: the bundle no longer follows redirects. Hosts that disable the bundle with Messenger
installed no longer need any workaround for the `BeaconTraceMiddleware` compile error.

From **1.19.1**: no change needed. With `transport.mode: sync`, a Beacon 5xx answer whose `Retry-After` exceeds
`transport.retry.max_delay_ms` is no longer retried (the send returns at once and is logged). To wait for any
`Retry-After` again, set `transport.retry.max_delay_ms: 0` (this also removes the backoff bound) or use
`transport.mode: async` / `messenger`. Self-test routes keep their names and paths; keep the `type: nowo_beacon` import.

## To 1.19.1

From **1.19.0**: no change needed (development dependencies updated).

## To 1.19.0

From **1.18.2**. **Behaviour change (security):** `nowo_beacon.self_test.http.roles: []` with
`self_test.http.enabled: true` is now a configuration error (an empty list denies instead of skipping the role check).
Hosts that relied on the firewall only must list `IS_AUTHENTICATED` (or `PUBLIC_ACCESS`) explicitly:

```yaml
nowo_beacon:
    self_test:
        http:
            enabled: true
            roles: [IS_AUTHENTICATED]
```

The endpoint is disabled by default and defaults to `['ROLE_ADMIN']`; hosts that did not enable it, or kept a
non-empty `roles`, are unaffected.

## To 1.18.2

No change needed. Exception and log messages now have credential-shaped substrings (tokens, API keys, URL passwords,
`password=…`) replaced with `[Filtered]` before sending. A message that used to carry a different token on every event
now reads the same each time, so Beacon may group those events into a new issue once.

## To 1.18.1

No change needed. With `instrumentation.http_client` on, an outbound request's span is now recorded when its response
starts (or fails), not inside `request()`: a response nobody reads leaves no span.

## To 1.18.0

From **1.17.2**:

```bash
composer update nowo-tech/beacon-bundle
```

From **1.17.2** — retries with backoff when Beacon answers 5xx.

```bash
composer update nowo-tech/beacon-bundle
```

- No breaking changes. **Behaviour change:** an Envelope POST answered with 500 / 502 / 503 / 504 is now retried
  twice (waits of about 0.5 s and 1 s). In `sync` mode that wait happens inside the reporting request; worst case per
  send with the defaults is 3 × `timeout` + 1.5 s. To keep the previous behaviour set
  `nowo_beacon.transport.retry.max_retries: 0`; to tune it see
  [CONFIGURATION](CONFIGURATION.md#retries-on-beacon-server-errors).
- `BeaconClientFactory` now receives the `nowo.beacon.ingest_http_client` service instead of `http_client`. If you
  decorated `http_client` to intercept Beacon ingest, the decorator still sees every attempt.

## To 1.17.2

From **1.17.1** — no container kept per kernel boot.

```bash
composer update nowo-tech/beacon-bundle
```

- No breaking changes, no configuration. If your test environment set `register_fatal_handler: false` (or
  `register_php_warning_handler: false`) only to stop PHPUnit memory growing, you can remove it.
- `BeaconFatalErrorHandler::unregister()` and the static `dispatchShutdown()` / `BeaconPhpWarningHandler::dispatch()`
  are new; `NowoBeaconBundle::shutdown()` calls `unregister()` on both.

## To 1.17.0

From **1.16.0** — Monolog self-loop fix, HTTP transaction sampling and route filter.

```bash
composer update nowo-tech/beacon-bundle
```

- No breaking changes. `BeaconRequestTransactionListener` gains optional trailing constructor arguments (`$sampleRate`, `$ignoreRoutes`, `$random`).
- With `monolog_handler.enabled: true`, the bundle transport's own failure / rate-limit logs are no longer sent to Beacon (they stay in your other handlers, e.g. the container log). If you dropped them in a `before_send` hook (message prefix `Beacon ingest transport failed` / `Beacon ingest rate limited`), that rule can go.
- Optional: `http_transaction_sample_rate: 0.1` to keep 10 % of HTTP transactions, and `ignore_routes: [ingest_, api_poll_]` to skip HTTP transactions by route-name prefix. If a `before_send` hook dropped transactions by route name (`$event['transaction']`), move those prefixes to `ignore_routes`.

## To 1.16.0

From **1.15.0** — remote Messenger retry / discard (opt-in), failure-transport ids, Scheduler task descriptions.

```bash
composer update nowo-tech/beacon-bundle
```

- No breaking changes. New constructor arguments are optional and last; `BeaconClientInterface` is unchanged.
- Final Messenger failures gain `extra.messenger.failure_transport` / `failure_message_id` when the failure transport is Doctrine or Redis (ids only). `BeaconMessengerFailedListener` now runs at priority **-150** instead of 0: if you registered your own `WorkerMessageFailedEvent` listener that relied on running *after* Beacon's report, give it a priority below -150.
- `schedule_catalog` entries gain `description` (string|null). Symfony Beacon **< 1.70** ignores the unknown key (verified against the 1.69 `ScheduleCatalogWriter`, which reads known keys only); Beacon ≥ 1.70 stores and shows it. Optional: add `#[BeaconCheckIn(description: …)]` or `scheduler.check_ins.descriptions`, then restart the Scheduler workers (or run `nowo:beacon:scheduler-catalog`).
- To retry / discard failed messages from the Beacon UI ([Usage → Remote retry from Beacon](USAGE.md#remote-retry-from-beacon)):
  1. upgrade Symfony Beacon to a release with remote Messenger commands (spec 154) and create a worker key in Project → Settings → Alerts → Remote Messenger commands;
  2. set `BEACON_WORKER_KEY=bwk_…` on the hosts that run workers (secret);
  3. use a failure transport that can find messages by id (Doctrine or Redis);
  4. set `nowo_beacon.messenger.remote_retry.enabled: true` (optionally `allowed_actions: [retry]`) and restart the workers, or schedule `nowo:beacon:messenger-commands --once`.
  Against an older Beacon the first poll gets `404`: polling pauses for an hour with one warning.

## To 1.15.0

From **1.14.0** — opt-in Symfony Scheduler check-ins.

```bash
composer update nowo-tech/beacon-bundle
```

- No breaking changes; nothing new is sent until you enable it. New constructor arguments are optional and last; `BeaconClientInterface` is unchanged (new optional `CheckInCapableInterface`).
- Messenger failure events of scheduled messages gain `extra.scheduler.run_id`.
- To enable check-ins: upgrade Symfony Beacon to a release with Scheduler check-ins first (older Beacons ignore the items but count them toward the event quota), make sure `symfony/scheduler` is installed, set `nowo_beacon.scheduler.check_ins.enabled: true`, optionally add `#[BeaconCheckIn(maxRuntime: …)]` or `scheduler.check_ins.max_runtime`, then **restart the Scheduler workers** so they send the catalog ([Usage → Scheduler check-ins](USAGE.md#scheduler-check-ins)).

## To 1.14.0

From **1.13.1** — Messenger listeners skip Beacon's own queued send; new `messenger.ignore_message_classes`.

```bash
composer update nowo-tech/beacon-bundle
```

- No breaking changes. New constructor arguments are optional and last.
- With `transport.mode: messenger`, a `before_send` hook that drops events whose `extra.messenger.message_class` is `Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessage` can be removed.
- Optional: route the send to its own no-retry transport ([PERFORMANCE.md](PERFORMANCE.md#messenger-mode-routing)).

## To 1.13.1

From **1.13.0** — security - login-link hash, signatures and OAuth code redacted from request URLs.

```bash
composer update nowo-tech/beacon-bundle
```

- No breaking changes. No application upgrade steps.

## To 1.13.0

From **1.12.0** — security - secret query params redacted in request payloads, SQL literals scrubbed.

```bash
composer update nowo-tech/beacon-bundle
```

- With `send.request` enabled, query parameters with secret-like names arrive as `[Filtered]` in the request URL, query string, Referer and `extra.request_uri`.
- SQL span/breadcrumb descriptions now show `?` for numbers and double-quoted strings (including PostgreSQL quoted identifiers); dashboards grouping on those literals will change.

## To 1.12.0

From **1.11.1** — real-failure self-test (command, service, optional JSON endpoint).

```bash
composer update nowo-tech/beacon-bundle
php bin/console cache:clear
```

- No breaking changes, no required config. The HTTP endpoint is off by default (`nowo_beacon.self_test.http.enabled: false`).
- New command: `php bin/console nowo:beacon:self-test <kind>` (`uncaught-exception`, `php-error`, `php-warning`, `captured-exception`, `captured-message`, `messenger-failure`, `all`). Uncaught kinds exit 1 by design.
- Optional: route `Nowo\BeaconBundle\SelfTest\BeaconSelfTestFailMessage` to an async transport to exercise the worker failure listener (`messenger:consume`).
- Optional endpoint: set `self_test.http.enabled: true` (`path`, `roles`), import routes (`config/routes/nowo_beacon.yaml`: `{ resource: ., type: nowo_beacon }`) and make sure `symfony/security-csrf` + `framework.csrf_protection` are available.
- Apps with their own self-test page can inject `Nowo\BeaconBundle\SelfTest\BeaconSelfTest` and call `run($kind)` instead of maintaining their own failure code. Kind rename vs. Symfony Beacon's former page: `uncaught-error` → `php-error`.

## To 1.11.1

From **1.11.0** — test-only fix (PHP 8.2 / 8.3 compatibility of the test suite).

```bash
composer update nowo-tech/beacon-bundle
```

- No breaking changes. No application upgrade steps; bundle code is unchanged.

## To 1.11.0

From **1.10.1** — opt-in Messenger observability and deploy markers.

```bash
composer update nowo-tech/beacon-bundle
php bin/console cache:clear
```

- No breaking changes. New options under `nowo_beacon.messenger.*` are all off by default (`failure_transports` defaults to `['failed']`).
- **Fix for `transport.mode: async` in workers:** events captured while a Messenger worker handles a message are now sent right after that message (previously only when the worker stopped). Expect worker failures to show up immediately after upgrading.
- Final Messenger failure events now carry `extra.messenger.retry_state` and, for `HandlerFailedException`, a culprit from the root cause. Symfony Beacon ≥ 1.50 groups Messenger failures per handler; older servers simply ignore the new keys.
- Optional: call `php bin/console nowo:beacon:deploy` from your deploy pipeline (deploy markers; servers older than 1.50 ignore `deploy` items).
- Optional: schedule `php bin/console nowo:beacon:messenger-report` (cron or Symfony Scheduler) to feed Beacon's client queue panel. Servers older than 1.50 accept and ignore `queue_snapshot` items.

## To 1.10.1

From **1.10.0** — CI fix and dependency refresh.

```bash
composer update nowo-tech/beacon-bundle
```

- No breaking changes. No application upgrade steps.

## To 1.10.0

From **1.9.1** — opt-in stack frame argument vars (`send.stack_vars`).

```bash
composer update nowo-tech/beacon-bundle
php bin/console cache:clear
```

- **New optional config:** `nowo_beacon.send.stack_vars` (default `false`). When `true` (and `send.stacktrace` is on), frames include Sentry-compatible `vars` from PHP call arguments (redacted / size-capped).
- Pair with Symfony Beacon Issues UI that renders `frame.vars`.
- If `zend.exception_ignore_args=1`, exception frames will not carry arguments.

## To 1.9.1

From **1.9.0** — PHP 8.2 compatibility for the warning interceptor.

```bash
composer update nowo-tech/beacon-bundle
php bin/console cache:clear
```

- No config changes. Install **1.9.1+** if you run PHP 8.2 (typed `const int` in 1.9.0 caused a parse error).

## To 1.9.0

From **1.8.3** — PHP warning interceptor (warnings/notices → Beacon issues without breaking the request).

```bash
composer update nowo-tech/beacon-bundle
php bin/console cache:clear
```

- **New default:** `register_php_warning_handler: true` reports PHP warnings/notices (e.g. undefined array key) as Beacon events and keeps the request running (`php_warning_handler.continue: true`).
- **Opt out:** set `register_php_warning_handler: false` if you prefer Symfony’s ErrorHandler alone (or only Monolog → Beacon).
- **Deprecations** are not captured by default; add them under `php_warning_handler.levels` when needed.
- Disable in `when@test` if PHPUnit `failOnWarning` / handler stacking is noisy.

## To 1.8.3

From **1.8.2** — REQ-CS-008 Igor FrankenPHP worker audit (igor-php require-dev, igor.json, make igor).

```bash
composer update nowo-tech/beacon-bundle
php bin/console cache:clear
```

- No application upgrade steps for require-dev Igor tooling (REQ-CS-008). Consumers do not pull `igor-php/igor-php` transitively.

## First install -> 1.0.x

`1.0.x` is the first public BeaconBundle line. There is no earlier BeaconBundle version to migrate from.

Requirements:

- PHP `>=8.2 <8.6`
- Symfony `^7.0 || ^8.0`

Important defaults to remember on first install:

- empty `BEACON_DSN` means outbound reporting is disabled
- `verify_peer` defaults to `true`
- `register_error_listener` defaults to `true`
- `ignore_exceptions` affects only the automatic exception listener

Minimal first-install config:

```yaml
nowo_beacon:
    enabled: true
    dsn: '%env(string:default::BEACON_DSN)%'
```

Prefer `%env(string:default::BEACON_DSN)%` so an empty env value resolves to `""` instead of `null`.

## Upgrading from 1.0.0 to 1.0.1

- Require PHP **8.2+** (PHP 8.1 is no longer supported).
- Require Symfony **7.0+** or **8.x** (Symfony 6.x is no longer supported).
- No public API changes.

## Upgrading within 1.0.1 → 1.0.5

- **1.0.2–1.0.3**: documentation / sample-app restore only; no consumer code changes.
- **1.0.4**: empty or unset `BEACON_DSN` disables the client at runtime without failing container compilation. Update config to `%env(string:default::BEACON_DSN)%` if you still use a bare `%env(BEACON_DSN)%` that can be empty.
- **1.0.5**: CI-only fix; no consumer changes.

## Upgrading to 1.0.6

- The repository sample app is **only** `demo/symfony8` (`http://localhost:8011`). `demo/symfony7` was removed.
- Bundle Composer constraints are unchanged: Symfony **`^7.0 || ^8.0`** remains supported for applications.
- No public API changes.

## Upgrading from 1.0.6 to 1.1.0

### New optional configuration

```yaml
nowo_beacon:
    register_console_listener: true   # ConsoleEvents::ERROR
    monolog_handler:
        enabled: false                # requires monolog/monolog
        level: error
    send:
        environment: true
        release: true
        server_name: true
        stacktrace: true
        request: true
        user: false                   # PII — opt-in
        runtime: true
        framework: true
        os: true
```

### New client APIs

- `BeaconClientInterface::addBreadcrumb(...)`
- `BeaconClientInterface::captureTransaction(...)`

### Behaviour

- Events always include precise `timestamp` / `datetime`; contexts depend on `send.*`.
- `send.user: true` may transmit personal data — align with your privacy policy.
- Local Beacon from the FrankenPHP demo: prefer `BEACON_DSN=http://KEY:SECRET@host.docker.internal:9081/1` (see Symfony Beacon `docs/DSN.md`).

### Compatibility

- No breaking changes to existing `captureException` / `captureMessage` call sites.
- Apps without Monolog are unaffected when `monolog_handler.enabled` stays `false`.

## Upgrading from 1.1.0 to 1.1.1

- Sample-app fix only (`demo/symfony8` login redirect). No consumer API or config changes.

## Upgrading from 1.1.1 to 1.2.0

### Richer message events

- With default `send.stacktrace: true`, `captureMessage()` now includes a current `stacktrace` (and `culprit`). Disable with `send.stacktrace: false` if you only want exception frames.
- With default `send.request: true`, events/transactions include `request` + `contexts.request` when an HTTP request is active (CLI remains unchanged).
- No breaking API changes; payload shape is richer under the existing defaults.

### Demo / recipe

- Sample app adds `symfony/monolog-bundle`, enables Monolog forwarding (`monolog_handler.enabled: true`), and documents `BEACON_RELEASE`.
- Flex recipe ships explicit `send.*` defaults and `release: '%env(string:default::BEACON_RELEASE)%'`.

## Upgrading from 1.2.0 to 1.3.0

### Stack source context

- With `send.stacktrace: true`, frames may include `abs_path`, `pre_context`, `context_line`, and `post_context` when the PHP file is readable (≈5 lines of context). No config flag; disable stacktraces entirely with `send.stacktrace: false` if you do not want file contents in payloads.
- Pair with **symfony-beacon `v0.5.0+`** to render source snippets in the Issues UI.

### Monolog handler wiring

- If you enabled `monolog_handler` but never saw Monolog records in Beacon, upgrade: the handler is now registered via `monolog.handlers` automatically. Remove any manual `type: service` duplicate if you added one by hand.

### Compatibility

- No breaking API changes to `captureException` / `captureMessage` / `captureTransaction`.

## Upgrading from 1.3.0 to 1.3.1

- Documentation / PHPDoc / spec inventory sync only. **No consumer API or config changes.**

## Upgrading from 1.3.1 to 1.4.0

### New optional configuration

```yaml
nowo_beacon:
    register_messenger_listener: true   # WorkerMessageFailedEvent (needs symfony/messenger)
    auto_http_transaction: false        # opt-in HTTP performance transactions
```

### Behaviour

- With default `register_messenger_listener: true`, final Messenger failures (no retry) are reported when `symfony/messenger` is installed. Disable if you do not want worker failures in Beacon.
- `auto_http_transaction` stays **off** by default. Enable only if you want one transaction per main request (`ignore_paths` are skipped; defaults cover profiler / WDT / build / assets / health / Chrome DevTools).
- `ignore_exceptions` also applies to the Messenger failure listener.

### Compatibility

- No breaking changes to existing capture APIs.
- Apps without Messenger are unaffected (listener is not registered when the Messenger event class is missing).

## Upgrading from 1.4.0 to 1.4.1

Demo / docs only. **No consumer API or config changes.**

- Local pairing with [symfony-beacon](https://github.com/nowo-tech/symfony-beacon) `v0.7.0+`: run `make bootstrap` on the server, then in `demo/symfony8` use `make sync-beacon` (or `make up`).
- Optional: hit `/transaction-nplus1` to exercise Beacon N+1 performance UI.
- Override the Beacon checkout path with `BEACON_REPO=/path/to/symfony-beacon` if repos are not siblings under `repositories/`.

## Upgrading from 1.4.1 to 1.4.2

Bugfix only. **No consumer API or config changes.**

- Message events with `send.stacktrace: true` again include `stacktrace` / `culprit` when the package is checked out under a path that contains `BeaconBundle` (typical GitHub Actions layout).

## Upgrading from 1.4.2 to 1.4.3

Dev / CI tooling only. **No consumer API or config changes.**

- `composer.lock` targets Symfony 7.4 again so installs on PHP 8.2 succeed; Symfony 8 apps are unchanged (constraints remain `^7.0 || ^8.0`).
- Contributors: run `make setup-hooks` so Cursor co-author trailers are stripped from commit messages.

## Upgrading from 1.4.3 to 1.5.0

### Breaking: DSN secret required

Symfony Beacon stores a secret on every generated API key and rejects public-key-only ingest with **HTTP 401** (an unknown or invalid key; `403` means the project's ingestion is suspended). BeaconBundle now requires the secret in `BEACON_DSN`:

```env
# Before (1.4.x — no longer accepted)
BEACON_DSN=https://PUBLIC@localhost:9444/1

# After (1.5.0+)
BEACON_DSN=https://PUBLIC:SECRET@localhost:9444/1
```

Copy the full DSN from Beacon project settings (or `.demo-client.env` after `make seed` / `make sync-beacon`).

### Auth wire format

Outbound requests now include:

- `X-Beacon-Auth: Beacon beacon_key=PUBLIC, beacon_secret=SECRET`
- Envelope header `"dsn": "https://PUBLIC:SECRET@host/projectId"` (unchanged shape, secret always present)

### Behaviour

- HTTP **429** is logged with `retry_after` when present. The transport still does **not** auto-retry (avoid stacking load on a rate-limited project).
- `BeaconDsn::getSecretKey()` returns `string` (no longer nullable).
- Empty `BEACON_DSN` still disables reporting via `NullBeaconClient`.

## Upgrading from 1.5.0 to 1.5.1

No consumer API or Envelope auth changes (still **1.5.0** wire format: required DSN secret + `X-Beacon-Auth`).

### Symfony constraints / path installs

If you consume `dev-main` / `1.5.x-dev` from a path repo or Packagist: Symfony constraints are again `^7.0 || ^8.0` (not `^7.4` only). Symfony 8 apps and `make update-deps` on `demo/symfony8` should resolve normally.

### Demo sample app (optional)

The FrankenPHP demo now exercises more scenarios. After pull:

```bash
cd demo/symfony8
make sync-beacon   # ensure BEACON_DSN includes PUBLIC:SECRET
make up
```

New routes / command: `/full-context`, `/messenger-fail`, `/auto-http`, `php bin/console app:demo-console-boom`. See [USAGE.md](USAGE.md) scenario matrix and [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md).

Demo `nowo_beacon.yaml` enables `auto_http_transaction` and installs `symfony/messenger` for the Messenger failure sample. Production apps can keep previous defaults.

## Upgrading from 1.5.1 to 1.6.0

### Added (opt-in / additive)

- **Tags**: `BeaconClientInterface::setTag()` / `setTags()` / `getTags()` / `clearTags()` — request-scoped; appear as Envelope `tags`.
- **`before_send`**: optional service id; invokable `(array $event): ?array`. Return `null` to drop; exceptions drop the event (fail soft).
- **`instrumentation.doctrine`** / **`instrumentation.http_client`**: default `false`. Enable to record SQL / HTTP spans (and breadcrumbs). Prefer with `auto_http_transaction: true`. Requires `doctrine/dbal` for Doctrine spans.
- **`transport.mode`**: default `sync` (unchanged behaviour). Set `async` to finalize HTTP on terminate, or `messenger` to queue `SendBeaconEnvelopeMessage` (requires `symfony/messenger` + a worker). User-Agent is now versioned from Composer (`beacon-bundle/{version}`).

No breaking changes to existing defaults.

## Upgrading from 1.6.0 to 1.6.1

No consumer API or config changes. Additive only:

- Optional golden Envelope contract fixtures / `make check-envelope-goldens` for maintainers aligning with Symfony Beacon ingest.
- PHPUnit discovers `tests/Contract` via a dedicated testsuite.

## Upgrading from 1.6.1 to 1.6.2

Demo / docs only. **No consumer API or config changes.**

- FrankenPHP demo: set `FRANKENPHP_MODE=worker` (default) or `classic` in `demo/symfony8/.env`. After changing it, recreate containers (`docker compose up -d` / `make up`), not a plain restart.
- See [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md).

## Upgrading from 1.6.2 to 1.6.3

Docs / QA / Spec Kit / coverage only. **No consumer API or config changes.**

- README badges, Documentation section order, FrankenPHP Friendly banner, and coverage claim updated for Nowo bundle standards.
- Maintainers: `make test-coverage-100` (alias `coverage-check`) enforces 100% PHP line coverage; `make down-dev` aliases `down`.
- Optional: ensure `nowo-tech/phpstan-frankenphp` is available in your fork’s `require-dev` if you run the same PHPStan FrankenPHP rulesets locally (already wired in this repo).

## Upgrading from 1.6.3 to 1.6.4

Docs / maintainer tooling / demo image only. **No consumer API or config changes.**

- Symfony 8 FrankenPHP demo: base image is `dunglas/frankenphp:1-php8.5-alpine`. Rebuild the demo image after pull (`make -C demo/symfony8 build` or `docker compose build`).
- Maintainers: `make release-check` now runs `check-open-prs` (fail if unresolved open GitHub PRs remain).
- CI / PHPUnit fail on **direct** Symfony deprecations (`SYMFONY_DEPRECATIONS_HELPER=max[direct]=0`).
- Long docs include a Table of contents; DEMO/PERFORMANCE document ingest timeout hierarchy under FrankenPHP.

## Upgrading from 1.6.4 to 1.6.5

Maintainer / CI only. **No consumer API or config changes.**

- `composer validate --strict` and `make composer-sync` work again after the `platform.php` lock-hash fix (no application code changes).

## Upgrading from 1.6.5 to 1.6.6

Backward compatible for typical apps.

- New runtime dependency: `psr/clock` (^1.0). Run `composer update nowo-tech/beacon-bundle`.
- If you **manually** instantiate `EnvelopeBuilder` or rely on a custom `BeaconClientFactory` wiring, you may pass an optional `Psr\Clock\ClockInterface` (defaults to system clock; DI injects it when available).
- `SendBeaconEnvelopeMessageHandler` carries `#[AsMessageHandler]` (Messenger mode unchanged when configured via the Extension).

## Upgrading from 1.6.6 to 1.6.7

Maintainer / demo tooling only. **No consumer API or config changes.**

- Root and demo Makefiles prefer `docker compose` when available (still fall back to `docker-compose`).
- Demo recipes invoke compose via the shell so a local `demo/symfony8/docker/` directory does not cause `make: docker: Permission denied`.
- Monorepo `update-deps` Makefile includes are optional (`-include`) so a standalone clone / GitHub Actions checkout does not break `make`.

## Upgrading from 1.6.7 to 1.6.8

Backward compatible for typical apps; default noise filtering is slightly broader.

- New optional config: `ignore_paths` (defaults listed in `CONFIGURATION.md` / `IgnoredRequestPath::DEFAULTS`).
- The **HTTP exception listener** now skips those paths (previously only `auto_http_transaction` had a hard-coded skip list).
- `auto_http_transaction` uses the same `ignore_paths` list (adds `/assets` and the Chrome DevTools Appspecific probe vs the old hard-coded set).
- To report every path again: `ignore_paths: []`.
- Replacing the list removes the defaults (same pattern as other array nodes).

## Upgrading from 1.6.8 to 1.6.9

Spec Kit / inventory docs only. **No consumer API or config changes.**

## Upgrading from 1.6.9 to 1.6.10

Backward compatible for typical apps; console `extra` shape changed for dashboards / custom parsers.

### Console `extra` shape

Previously:

```json
{ "console": true, "command": "app:demo" }
```

Now (Messenger-aligned nested object):

```json
{
  "console": {
    "command": "app:demo",
    "exit_code": 1,
    "php_sapi": "cli"
  }
}
```

Raw argv / input arguments are **never** attached (cron wrappers often pass secrets on the CLI).

### Scheduler context (optional)

New config `include_scheduler_context` (default `true`). When `symfony/scheduler` stamps a failing Messenger envelope with `ScheduledStamp`, final failures (`willRetry() === false`) also include:

```json
{
  "scheduler": {
    "schedule_name": "default",
    "recurring_id": "…",
    "triggered_at": "2026-07-31T10:00:00+00:00",
    "trigger": "0 * * * *"
  }
}
```

Disable with `include_scheduler_context: false`. Without `symfony/scheduler` installed the flag is a no-op. Scheduled **message bodies** are never sent.

## Upgrading from 1.6.10 to 1.6.11

Maintainer / CI / demo tooling only. **No consumer API or config changes.**

- `composer.lock` again pins `require-dev` Symfony packages (including `symfony/scheduler`) to **7.4** so PHP 8.2 CI `composer install` succeeds. Run `make composer-sync` after adding Symfony `require-dev` packages.
- Demo smoke / `make up` installs Composer deps before starting the FrankenPHP worker (needed for clean GitHub Actions checkouts).

## Upgrading from 1.7.6 to 1.7.7

Patch release with test-only changes. **No application upgrade steps.** `captureFatalError()` remains `@internal`.

```bash
composer update nowo-tech/beacon-bundle
```

## Upgrading from 1.7.5 to 1.7.6

No application upgrade steps.

```bash
composer update nowo-tech/beacon-bundle
```

## Upgrading from 1.7.4 to 1.7.5

Patch release with test-only changes. **No application upgrade steps.**

```bash
composer update nowo-tech/beacon-bundle
```

## Upgrading from 1.7.3 to 1.7.4

Demos only: Hot Reload Bundle `^1.4` (FrankenPHP Mercure/`hot_reload`, `dev`/`test`). **No consumer API or config changes.**

```bash
composer update nowo-tech/beacon-bundle
```

## Upgrading from 1.7.2 to 1.7.3

Additive diagnostics only. **No breaking API or config changes.**

### Connection test command

After setting `BEACON_DSN`, verify ingest reachability and credentials:

```bash
php bin/console nowo:beacon:test
php bin/console nowo:beacon:test --check-only
php bin/console nowo:beacon:test --message='Hello from CI'
```

The probe always uses **synchronous** HTTP (ignores `transport.mode`) so the exit code matches the real ingest ACK. Console output never includes the DSN secret.

Optional: `symfony/console` (already present in typical FrameworkBundle apps). Suggested in `composer.json` for the `nowo:beacon:test` command.

### Compatibility

- Existing capture APIs and config keys unchanged.
- `EnvelopeTransport::send()` behaviour unchanged; `sendDetailed()` is additive for diagnostics.
- PHP **8.2** compatibility restored for `BeaconDsnParser` (typed class constants require 8.3+).

## Upgrading from 1.7.0 to 1.7.2

Additive / richer extras. **No breaking API changes.** Defaults stay privacy-safe (`send.client` off; fatals on).

### New optional configuration

```yaml
nowo_beacon:
    register_fatal_handler: true   # shutdown capture of fatal PHP errors
    send:
        client: false              # extra.http.client ip/UA (PII) — opt-in
```

### Behaviour

- HTTP exceptions (`send.request: true`): nested `extra.http` with `route`, `controller`, `status_code`, `query_keys`; optional `client` when `send.client: true`.
- Console: also `command_class`, `verbosity`, `cwd`, `missing_arguments`.
- Messenger: also `handler_class`, `transport`, `first_failure_at`; restores `BeaconTraceStamp` into the active trace before capture.
- Correlation: `TraceIdProvider` attaches `extra.trace_id` + tag `trace_id`; HTTP seeds/propagates `X-Beacon-Trace-Id`; Messenger gets `BeaconTraceMiddleware` on `messenger.bus.default`.
- Fatals: `register_fatal_handler: true` (default) reports `E_ERROR` / `E_PARSE` / … with `extra.fatal` (`type`, `file`, `line`).

### Compatibility

- Existing capture APIs unchanged. Disable fatals with `register_fatal_handler: false` if you already handle them.

## Upgrading from 1.6.11 to 1.7.0

### DSN project UUID

Symfony Beacon now emits DSNs whose path is a **project UUID**. `BeaconDsnParser` accepts:

- legacy positive numeric ids (`/1`)
- canonical UUIDs with hyphens (`/019fea2d-507b-7890-8b33-ca488db6f696`)

Arbitrary path segments remain rejected.

### Breaking: `BeaconDsn::getProjectId()` return type

Return type is now `string` (was `int`). Numeric DSNs still work; the getter returns `"1"` instead of `1`. Update any strict `int` type hints or `assertSame(1, …)` comparisons.

The constructor accepts `string|int` for the project id argument.

## From 1.8.0 to 1.8.1

No application upgrade steps.

```bash
composer update nowo-tech/beacon-bundle
```

## From 1.8.1 to 1.8.2

FrankenPHP worker safety (kernel not reset between requests). **No configuration key changes.**

1. New `BeaconRequestScopeResetListener` (`kernel.request`, priority 4096, main requests only) resets `BreadcrumbBuffer`, `SpanBuffer`, `Scope` and `TraceIdProvider`, and flushes leftover async pending POSTs. Breadcrumbs, spans or tags added **before** that point of a request (priority > 4096, or at kernel boot) are cleared; add them later or from a lower-priority `kernel.request` listener.
2. `auto_http_transaction`: stored Request/timing is cleared at the start of every main request (including ignored paths).
3. Async flush on terminate runs after auto HTTP transaction capture (priority `-2048` vs `-1024`).
4. `register_fatal_handler: true` (default) now really registers the fatal-error shutdown function via `NowoBeaconBundle::boot()` (once per process; in worker mode it runs when the worker exits). Set `register_fatal_handler: false` to keep the previous inactive behaviour.
5. `EnvelopeBuilder` source-line cache keeps at most 64 files (LRU). Restart workers on deploy so stack source context stays fresh.

See [`docs/FRANKENPHP-WORKER-AUDIT.md`](FRANKENPHP-WORKER-AUDIT.md).
