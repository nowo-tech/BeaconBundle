# Beacon Bundle

[![CI](https://github.com/nowo-tech/BeaconBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/BeaconBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/beacon-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/beacon-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/beacon-bundle.svg)](https://packagist.org/packages/nowo-tech/beacon-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/BeaconBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/BeaconBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Install from [Packagist](https://packagist.org/packages/nowo-tech/beacon-bundle) and give the repo a star on GitHub.

Symfony client for [Symfony Beacon](https://github.com/nowo-tech/symfony-beacon), the self-hosted error-tracking server from Nowo. BeaconBundle sends Envelope requests to any Beacon host described by a DSN and provides both manual APIs and an optional automatic exception listener.

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**.

## Features

- DSN-driven ingest with host, optional port, public key, **required secret**, and project id
- Empty DSN disables reporting without changing application code
- Envelope transport to `POST /api/ingest/v1/{project_id}/envelope/` (Beacon ≥ 1.147; one-time fallback to the legacy `/api/{project_id}/envelope/` on older Beacon, `ingest_paths`) with `X-Beacon-Auth` + envelope DSN auth
- Delivery modes: `transport.mode` `sync` (default), `async` (finalize on terminate), or `messenger` (queue)
- Versioned `User-Agent` (`beacon-bundle/{composer-version}`)
- Manual APIs through `BeaconClientInterface`
- Optional `kernel.exception` listener for uncaught HTTP exceptions
- `ignore_exceptions` / `ignore_paths` support for listener-side filtering (defaults align with Beacon host infra exclusions + Chrome DevTools probe)
- Configurable outbound context (`send.*`: stacktrace, request, user, PHP/Symfony versions, OS, …)
- Message events can include current stacktrace; frames may include source context when files are readable
- HTTP events attach request URL/method (and safe headers) when available
- Breadcrumbs (`addBreadcrumb`) and performance transactions (`captureTransaction`)
- Public **tags** API (`setTag` / `setTags`) and optional **`before_send`** scrubbing hook
- Built on the framework-free SDK [`nowo-tech/beacon-php`](https://github.com/nowo-tech/beacon-php): client-side scrubbing of sensitive keys, credentials and card numbers before `before_send`; the DSN secret is sent only in the `X-Beacon-Auth` header (1.21+)
- Opt-in Doctrine SQL + HttpClient request spans / breadcrumbs (`instrumentation.*`)
- Database exceptions attach `contexts.db` (SQLSTATE / SQL) without requiring Doctrine instrumentation
- Optional console / Messenger failure listeners (nested console extras; optional Scheduler `ScheduledStamp` context) and optional Monolog handler
- Opt-in Messenger observability: per-message transactions (`queue.process`), retry / recovered events, worker memory warning, and `nowo:beacon:messenger-report` queue snapshots
- Opt-in Symfony Scheduler check-ins (`scheduler.check_ins`): schedule catalog on worker start (with a human `description` per task) and one check-in per run (`in_progress` / `ok` / `error`), `#[BeaconCheckIn(maxRuntime: …, description: …)]`, `nowo:beacon:scheduler-catalog` — Beacon alerts on missed, too long and repeatedly failing tasks (requires a Beacon with check-in support)
- Opt-in remote retry / discard of one failed Messenger message from the Beacon UI (`messenger.remote_retry`): workers poll signed, expiring commands over outbound HTTPS (no inbound endpoint), `nowo:beacon:messenger-commands` for cron; final failures carry the failure-transport id (`failure_transport`, `failure_message_id`) for Doctrine / Redis failure transports
- `nowo:beacon:deploy` deploy markers (release / environment / commit) for Beacon's suspect-deploy hints
- Optional automatic HTTP request transactions (`auto_http_transaction`) with sampling (`http_transaction_sample_rate`) and route-name filter (`ignore_routes`)
- Console command `nowo:beacon:test` to probe DSN connectivity (sync Envelope; `--check-only` available)
- `nowo_beacon.dsn_policy` (1.28+): a missing or malformed `BEACON_DSN` / `BEACON_WORKER_KEY` never breaks a request; `ignore`, `warn` (one stderr line per process) or `fail` (`nowo:beacon:test --check-only` exits 1, optional non-critical HealthKit `beacon_dsn` probe)
- `nowo_beacon.metrics` (1.29+, off by default): an OTLP/HTTP protobuf metrics exporter (HTTP request duration, Messenger, Doctrine query count, scheduler, peak memory) plus the `BeaconMetrics` API; bounded series, attribute allowlist, worker-safe. See [CONFIGURATION](docs/CONFIGURATION.md#metrics-exporter-129)
- `nowo_beacon.usage` (1.30+, off by default): requests per hour and route name for Beacon 1.219+, optionally the distinct people as HMAC tokens of a dedicated key (pseudonymous; never anonymous, impersonated or service-account users). See [USAGE-COUNTS](docs/USAGE-COUNTS.md)
- `nowo:beacon:self-test` producing **real** failures (uncaught exception / PHP error, PHP warning, captured exception / message, Messenger handler failure) reported by the bundle's own listeners, plus an optional, disabled-by-default JSON endpoint (`self_test.http`) and a public `BeaconSelfTest` service for admin pages
- Precise timestamps (fractional Unix + ISO-8601 with microseconds)
- Local FrankenPHP demo covering messages, exceptions, full context, fingerprints, breadcrumbs, user, transactions / N+1, auto HTTP tx, Monolog, Messenger failures, and console errors

## Installation

```bash
composer require nowo-tech/beacon-bundle
```

Symfony Flex registers the bundle, creates `config/packages/nowo_beacon.yaml`, and adds an empty `BEACON_DSN` entry to your env file.

## Quick start

Full walkthrough (create a Beacon project, copy the DSN, verify events): [Getting started](docs/GETTING_STARTED.md).

```env
BEACON_DSN=https://PUBLIC_KEY:SECRET_KEY@localhost:9444/1
```

```yaml
nowo_beacon:
    enabled: true
    dsn: '%env(string:default::BEACON_DSN)%'
    environment: '%kernel.environment%'
    release: null
    server_name: null
    verify_peer: true
    timeout: 5.0
    register_error_listener: true
    ignore_exceptions: []
    send:
        environment: true
        release: true
        server_name: true
        stacktrace: true
        # stack_vars: true  # opt-in frame argument vars (PII)
        request: true
        user: false          # opt-in; may include PII
        runtime: true        # PHP version
        framework: true      # Symfony version
        os: true
```

See [Configuration](docs/CONFIGURATION.md) for the full `send.*` reference.

Verify the DSN:

```bash
php bin/console nowo:beacon:test
```

For local self-signed HTTPS only:

```yaml
when@dev:
    nowo_beacon:
        verify_peer: false
```

```php
use Nowo\BeaconBundle\Client\BeaconClientInterface;

final class PaymentService
{
    public function __construct(private readonly BeaconClientInterface $beacon)
    {
    }

    public function charge(): void
    {
        try {
            // ...
        } catch (\Throwable $exception) {
            $this->beacon->captureException($exception, ['order_id' => 42]);
            throw $exception;
        }
    }
}
```

## DSN format

```text
{scheme}://{public_key}:{secret}@{host}[:{port}]/{project_id}
```

`project_id` is a **positive numeric legacy id** or a **canonical project UUID** (Symfony Beacon settings / `buildDsn`).

| Example | Meaning |
|---------|---------|
| `https://KEY:SECRET@localhost:9444/1` | Local HTTPS Beacon on port `9444`, numeric project `1` |
| `https://KEY:SECRET@localhost:9447/019fea2d-507b-7890-8b33-ca488db6f696` | Local HTTPS Beacon, project UUID |
| `https://KEY:SECRET@errors.example.com/3` | Hosted Beacon over default HTTPS port |
| `http://KEY:SECRET@beacon.internal:9081/2` | Internal HTTP Beacon (Docker ingest) |

Generate keys in Beacon project settings, or run `make seed` in the `symfony-beacon` repository to create demo data and print a DSN (includes secret).

## FrankenPHP worker

This bundle is **compatible with FrankenPHP worker mode when the kernel is not reset between requests** (scenario B). Request-scoped breadcrumbs, spans, tags, trace ids, auto HTTP transactions and async pending POSTs are cleared without relying on Symfony’s `services_resetter`. Details: [FrankenPHP worker audit](docs/FRANKENPHP-WORKER-AUDIT.md).

The bundled demo uses FrankenPHP. Default **`FRANKENPHP_MODE=worker`**; set `classic` for `Caddyfile.dev` (hot-reload friendly). See [Demo/FrankenPHP](docs/DEMO-FRANKENPHP.md).

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)

### Additional documentation

- [Getting started (Symfony Beacon + bundle)](docs/GETTING_STARTED.md)
- [Demo/FrankenPHP](docs/DEMO-FRANKENPHP.md)
- [FrankenPHP worker audit (reset_kernel false)](docs/FRANKENPHP-WORKER-AUDIT.md)
- [GitHub CI](docs/GITHUB_CI.md)
- [Performance](docs/PERFORMANCE.md)
- [PSR evaluation (REQ-CS-007)](docs/PSR.md)

## Tests and coverage

Run the test suite with:

```bash
composer test
composer test-coverage
```

or, in the Docker-based maintainer workflow:

```bash
make test
make test-coverage
make test-coverage-100
```

Coverage (Lines): **100.00%** (measured with `make test-coverage` / PCOV).

| Suite | Status |
|-------|--------|
| PHP unit + integration | 100.00% Lines |
| TypeScript / Python | N/A (no frontend or Python in this bundle) |

Justified exclusions (REQ-TEST-003): the inline `@codeCoverageIgnore` markers in `src/` only cover branches a
supported install cannot reach in the test environment — optional-dependency guards (`class_exists` /
`interface_exists` for Messenger, Scheduler and `composer/runtime-api`), reflection fallbacks around Symfony
internals, and defensive returns that the surrounding code already rules out (empty DSN secret after `parse_url`,
`file()` failure on an existing file, empty filtered stack trace, non-`RedeliveryStamp` first stamp, DBAL exception
bindings). New markers need the same justification in review.

## License

This bundle is released under the [MIT License](LICENSE).
