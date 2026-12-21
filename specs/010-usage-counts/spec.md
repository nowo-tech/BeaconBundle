# Feature Specification: Usage counts per route, people as tokens (BB-USAGE)

**Feature Branch**: `feat/usage-people-tokens`

**Created**: 2026-12-21

**Status**: Implemented, target **1.30.0** (unreleased); needs a security audit before release (pseudonymous personal data)

**Input**: Beacon request BB-USAGE (spec 322 FR-001 / FR-002, owner decision D-20261221-76) and Beacon's usage ingest
contract, payload version 1 (`docs/dev/USAGE-INGEST.md` at symfony-beacon `ee6a944`, endpoint live on Beacon v1.219).
Owner requirements of 2026-12-21: off by default with no runtime cost, a dedicated key never `kernel.secret`, the
identifier never leaves the HMAC call, FrankenPHP worker safety, the contract's bounds and answers exactly, GDPR docs.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Requests per hour and route (Priority: P1)

As a Beacon user, I see how often each route of my application is used per hour, with its 4xx / 5xx share.

**Acceptance Scenarios**:

1. **Given** `usage.enabled: true` and a DSN, **When** main requests are answered, **Then** Beacon receives
   `{"version":1,"batch_id":…,"hours":[{"hour":"YYYY-MM-DDTHH:00:00Z","routes":[{"route":<name>,"ok","client_error","server_error"}]}],"dropped":{…}}`
   at `POST /api/ingest/v1/{projectId}/usage` with the DSN's `X-Beacon-Auth`.
2. **Given** an exception turned into a 500 by the error controller, or a sub-request, **Then** the main request counts once.
3. **Given** `ignore_paths` / `ignore_routes`, **Then** those requests are not counted.
4. **Given** the section is absent or `enabled: false`, **Then** no usage service exists (nothing runs, no query, no request).

### User Story 2 - Distinct people per route, never who (Priority: P1)

As a Beacon user, I see how many different people used each route, and nobody — me, Beacon or a log — can see who.

**Acceptance Scenarios**:

1. **Given** `people: true` and a key of ≥ 32 bytes from an environment variable, **When** a signed-in user gets a 1xx–3xx
   answer, **Then** the batch holds `base64url_nopad(HMAC-SHA-256(key, userIdentifier))` once per route and hour.
2. **Given** an anonymous request, an impersonated session (`IS_IMPERSONATOR`), a sign-in waiting for its second factor,
   a user the host's `UsagePersonFilterInterface` refuses, or a 4xx / 5xx answer, **Then** no token is recorded (the
   request still counts).
3. **Given** no key, a short key or the framework secret, **Then** nobody is counted and one warning per process says why;
   a literal key, `APP_SECRET` or `kernel.secret` in configuration is refused at container build.
4. **Then** the identifier is in no payload, log record, exception, dump of the aggregate, outbox or Messenger message.

### User Story 3 - Safe under load and in workers (Priority: P1)

As an operator, usage never slows a response, never grows without bound and never leaks between requests.

**Acceptance Scenarios**:

1. **Given** a FrankenPHP worker, **Then** the export runs after the response (`kernel.terminate`) once per
   `flush_interval` (≤ 1 hour) and at worker shutdown; a classic process exports at every terminate.
2. **Given** any traffic, **Then** the aggregate holds at most 2 000 (route, hour) entries, 500 per hour and 20 000 tokens;
   the excess is counted in `dropped.requests` / `dropped.tokens`.
3. **Given** a 429, 5xx or network error, **Then** the batch is kept with the same id and sent once at the next allowed
   flush; never a retry loop. 401 / 404 stop sending for a day, 403 for an hour, 413 splits, 400 / 422 drop.
4. **Given** several workers or servers, **Then** each sends its own batches (own ids); only the pause is shared (cache).

## Requirements *(mandatory)*

- **FR-USE-001**: Configuration `nowo_beacon.usage` (`enabled`, `people`, `key`, `person_filter`, `flush_interval`,
  `process`, `timeout`, `max_routes`, `max_people`), all off / safe by default.
- **FR-USE-002**: `UsageListener` counts main requests on `kernel.response` (priority -1050); route name (never a path),
  `(unmatched)` without a route, `(invalid-route-name)` for names Beacon would refuse.
- **FR-USE-003**: Person = authenticated token user, not `NullToken`, not `SwitchUserToken`, not a token with the
  `nowo.authentication_pending` attribute or a scheb/2fa `TwoFactorTokenInterface`, not refused by the host port; only
  for 1xx–3xx answers. The token is read from `security.untracked_token_storage` when SecurityBundle provides it
  (`UsageTokenStoragePass`), so reading it never marks the session as used.
- **FR-USE-004**: `UsageKey`: env-only key, ≥ 32 bytes, ≠ `kernel.secret`, held in `SensitiveParameterValue`, not
  serializable; the identifier is passed directly to `hash_hmac` and not kept.
- **FR-USE-005**: `UsageAggregator`: bounded, UTC whole hours (Unix clock), raw 32-byte tokens, `dropped` counts.
- **FR-USE-006**: `UsageBatchEncoder`: payload version 1, bodies < 480 KiB (Beacon: 512 KiB), hours older than 47 hours
  left out, `dropped` in the last batch, oversize routes split with `ok` divided (`count(people) ≤ ok` everywhere).
- **FR-USE-007**: `UsageExporter`: answers per the contract (table in the class doc), batch id kept on retry, gzip above
  1 KiB, no redirects, the plain (non-retrying) HTTP client, logs a status / class / Beacon's fixed text only.
- **FR-USE-008**: Docs: `docs/USAGE-COUNTS.md` (what is sent, GDPR, retention on Beacon, rotation, how to turn it off),
  CONFIGURATION, SECURITY, FRANKENPHP-WORKER-AUDIT, CHANGELOG `[Unreleased]`, UPGRADING (Beacon v1.219).

## Design decisions and open questions

| # | Question | Decision (recommended) |
| --- | --- | --- |
| Q-1 | Where does the key come from? | `usage.key` from `%env()%` (or Symfony secrets) only; literal values refused at build. Not added to `BeaconCredentialsProviderInterface` in 1.30 (a later minor can, additively). |
| Q-2 | Minimum key length | 32 bytes (checked at runtime, env values are unknown at build). |
| Q-3 | Name of requests without a route / with a refused name | `(unmatched)` / `(invalid-route-name)`, counted (not dropped), so totals stay right. |
| Q-4 | Default flush interval | 300 s (metrics: 60 s); fewer, larger batches; still ≤ 1 hour. |
| Q-5 | 403 (ingest disabled) — the contract says nothing | Drop and pause one hour. |
| Q-6 | 404 / 405 (Beacon before 1.219) | Treated like 401: drop, pause 24 h, log "Beacon older than 1.219". No legacy path. |
| Q-7 | 5xx / network errors — the contract says nothing | Keep the batch (same id), at most 3 attempts, one per flush interval. |
| Q-8 | "Until the next deploy" for 401 | Pause key includes `kernel.project_dir` and `release`; a new release or path, a cleared `cache.app` or 24 h restart sending. |
| Q-9 | Async transport mode | Usage is always synchronous in `kernel.terminate` (after the response); one small POST per flush. |
| Q-10 | Who counts in `dropped.tokens` | One per refused (route, hour, token) observation — an upper bound, Beacon only uses it as "incomplete". |

## Success Criteria *(mandatory)*

- **SC-USE-001**: Every batch the encoder builds passes a test copy of Beacon's `UsageBatchParser` rules
  (`tests/Fixtures/Usage/BeaconUsageRules.php`), including a full window (2 000 routes × 191 characters, 20 000 tokens).
- **SC-USE-002**: A kernel test with real requests proves: anonymous / impersonated / MFA-pending / filtered users are not
  people, 4xx / 5xx are not people, error-controller and sub-requests count once, and the identifier appears in no
  request body, log record or dump; worker mode keeps only the aggregate between requests.
- **SC-USE-003**: Line coverage 100 %, PHPStan level 8, PHP-CS-Fixer, Rector, Igor clean.
