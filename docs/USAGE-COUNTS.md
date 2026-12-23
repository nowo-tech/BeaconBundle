# Usage counts (1.30+)

`nowo_beacon.usage` sends Beacon how often each route of the application is used per hour and, optionally, how many
**different people** used it, without ever sending who they are. It needs **Beacon 1.219** or later with the project's
**Usage** feature on, and is **off by default**.

## Table of contents

- [Turning it on](#turning-it-on)
- [Settings](#settings)
- [What is counted](#what-is-counted)
- [Who is a person](#who-is-a-person)
- [The usage key](#the-usage-key)
- [What is sent](#what-is-sent)
- [When it is sent, and Beacon's answers](#when-it-is-sent-and-beacons-answers)
- [Worker mode, memory and concurrency](#worker-mode-memory-and-concurrency)
- [Classic processes: the shared store](#classic-processes-the-shared-store)
- [Personal data (GDPR)](#personal-data-gdpr)
- [Turning it off](#turning-it-off)

## Turning it on

```yaml
# config/packages/nowo_beacon.yaml
nowo_beacon:
    usage:
        enabled: true          # requests per hour and route
        people: true           # also distinct people, as tokens (needs a key)
        key: '%env(BEACON_USAGE_KEY)%'
        # token_period: month  # default: a person's tokens change every UTC month
        # person_filter: App\Beacon\UsagePersonFilter   # answer false for service accounts and API clients
```

```bash
# 32 random bytes (44 characters), kept like any other secret (never in the repository)
openssl rand -base64 32
```

FrankenPHP worker mode is the recommended setup: the counts stay in the worker's memory and are sent every
`flush_interval`. Classic PHP-FPM works too, through a [shared store](#classic-processes-the-shared-store).

Requests are counted only for the main request of an HTTP kernel and sent to
`POST {dsn origin}/api/ingest/v1/{projectId}/usage` with the DSN's `X-Beacon-Auth` header (the same credentials as
errors and metrics; with a `credentials_provider`, rotations are followed). Without a usable DSN nothing is sent.

Without the section, or with `enabled: false`, **nothing** of it exists in the container: no listener runs, no query is
made and no request is sent.

## Settings

| Setting | Type | Default | Notes |
|---|---|---|---|
| `usage.enabled` | bool | `false` | Count requests and send the counts. |
| `usage.people` | bool | `false` | Also count distinct people as tokens. Needs `symfony/security-core` and a key. |
| `usage.key` | string (env) | `null` | At least 32 bytes with at least 16 distinct bytes, only from `%env()%` (or Symfony secrets). A literal value, `APP_SECRET` or `kernel.secret` is refused when the container is built. It may stay in place with `enabled` or `people` off. |
| `usage.token_period` | `month` \| `none` (deprecated) | `month` | `month`: the token key is derived per Beacon project and UTC calendar month; `none` (deprecated since 1.30.1, removed in the next minor): per project only. See [the usage key](#the-usage-key). |
| `usage.person_filter` | service id | `null` | A `Nowo\BeaconBundle\Usage\UsagePersonFilterInterface`; `false` = not a person. |
| `usage.flush_interval` | int, 1–3600 | `300` | Seconds between exports in a persistent process (≤ 1 hour, as Beacon expects). |
| `usage.min_interval` | int, 1–3600 | `60` | Classic processes: seconds between two exports of the whole host. |
| `usage.shared_store` | `auto` \| `file` | `auto` | Classic processes: APCu when enabled, otherwise the file spool; `file` always uses the spool. |
| `usage.spool_dir` | path | `%kernel.cache_dir%/nowo_beacon_usage` | Directory of the file spool. |
| `usage.process` | `auto` \| `persistent` \| `classic` | `auto` | As `metrics.process`: `auto` treats a FrankenPHP worker as persistent. |
| `usage.timeout` | float, 0.1–5 | `1.0` | Seconds an export may take: a slow Beacon never holds a PHP process for long. |
| `usage.max_routes` | int, 1–2000 | `2000` | (route, hour) entries kept between exports; at most 500 per hour. |
| `usage.max_people` | int, 0–20000 | `20000` | Tokens kept between exports. |

`ignore_paths` and `ignore_routes` (route-name prefixes) apply: those requests are not counted at all.

**Route names must not carry personal data.** Beacon receives the route name as it is. With a dynamic router (Symfony
CMF `DynamicRouter`, some CMSs) `_route` can be a content path that names a person or a tenant: add those routes to
`ignore_routes`.

## What is counted

For each main request, when its final response is known (after the error controller has turned an exception into that
response, so a failed request counts once):

- the **route name** (`invoice_show`; never the path or the URL), `(unmatched)` when no route matched (a 404 before
  routing), `(invalid-route-name)` for a name Beacon would refuse (not 1–191 printable ASCII characters);
- the **outcome**: `ok` for 1xx–3xx, `client_error` for 4xx, `server_error` for 5xx. Only `ok` is use;
- with `people`, the **token** of the person who got an `ok` answer.

Sub-requests (forwards, fragments, the error controller) are not counted. The hour is the whole UTC hour of the
server clock; the time zone of PHP never matters.

## Who is a person

The user of the authenticated security token, unless:

| Case | Why |
| --- | --- |
| no token, no user, a `NullToken` | anonymous |
| a `SwitchUserToken` (`IS_IMPERSONATOR`) | impersonation: neither the impersonator nor the impersonated user is counted |
| a token with the `nowo.authentication_pending` attribute (AuthKit, UserKit) or a scheb/2fa `TwoFactorTokenInterface` | the sign-in waits for its second factor |
| the `person_filter` answers `false` | service accounts, API clients, monitoring users |
| a UserKit `PendingAuthenticationTokenInterface` token | the sign-in waits for another step |
| a session exists but the firewall did not run during the request | a lazy firewall the page did not need (below) |
| a 4xx or 5xx answer | not use |
| no valid key | nobody is counted; one warning per process says why |

**Without a `person_filter`, every signed-in principal is a person**, including the machine users of a stateless API
or token firewall. Set a filter whenever such a firewall exists:

```php
use Nowo\BeaconBundle\Usage\UsagePersonFilterInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class UsagePersonFilter implements UsagePersonFilterInterface
{
    public function isPerson(UserInterface $user): bool
    {
        return !in_array('ROLE_API_CLIENT', $user->getRoles(), true);
    }
}
```

The token is read from SecurityBundle's untracked token storage, so counting never marks the session as used (no
`Cache-Control: private` because of Beacon), and the listener **never starts the firewall itself**: on a lazy firewall
(Symfony's default), a page that never read the user did not run the firewall, and reading the token after the
response would reopen and lock the session that Symfony already saved, reload the user and write the session again at
the end of the request (with a non-locking session handler that could undo a concurrent sign-out). So people who only
visit pages that never read the user are **not counted as people on those routes** (the requests still count). The
read is not moved earlier either: before the session listener it would mark the session as used and turn cached
public pages private.

The filter is asked only for a main request with an `ok` answer, a signed-in user and a valid key. It must not keep
the user; an exception counts the request without a person and is not logged.

## The usage key

`token = base64url_without_padding(HMAC-SHA-256(key = token key, message = $user->getUserIdentifier()))` — 43
characters. The identifier goes straight into `hash_hmac()` and is not kept anywhere: not in the payload, a log, the
profiler, an exception, a Messenger message or the process memory (the aggregate holds the 32-byte HMACs only).

The **token key** is derived inside the bundle from the usage key; Beacon's contract does not change:

| `token_period` | Token key | Effect |
| --- | --- | --- |
| `month` (default) | `HMAC-SHA-256(usage key, "beacon-usage/v1/" . projectId . "/" . "YYYY-MM")` (UTC month) | A person's tokens change every month: no link between months. Hour counts, and day and month counts in UTC, stay exact (Beacon merges the hourly sketches inside one UTC month); a local (non-UTC) day or month across the UTC change of month, counts people active on both sides twice; a distinct count across months is impossible. |
| `none` (**deprecated** since 1.30.1, removed in the next minor) | `HMAC-SHA-256(usage key, "beacon-usage/v1/" . projectId)` | Stable tokens per project: cross-month counts, but one person stays linkable across months, against data minimisation. Setting it triggers a deprecation notice. |

Both are per Beacon project: one usage key reused by several applications or projects never links a person across
them. The default (`month`) is confirmed by the owner with the release; it is one setting.

- **Dedicated**: never the framework secret. The bundle refuses `APP_SECRET` / `kernel.secret` at build and compares
  the key with `kernel.secret` at runtime; it never falls back to another secret.
- **From the environment only** (`%env(BEACON_USAGE_KEY)%` or Symfony secrets); a literal key in a configuration file
  is refused. It is never logged, dumped (`__debugInfo`) or serialized.
- **Random**: at least 32 bytes and 16 distinct bytes (`openssl rand -base64 32`); otherwise nobody is counted and one
  warning per process says why.
- **What Symfony shows**: `debug:container --env-vars` (dev) shows the key's value like every environment variable;
  the profiler never records the export (it runs at `kernel.terminate`, after the profile was saved).
- **Rotation**: a new key gives every person a new token, so the people counts of the day (and month) of the
  change are split and can be up to twice the real number. Rotate when the key may have leaked, ideally at the start
  of a day of low traffic, and keep the old key nowhere.

## What is sent

Payload version 1 of Beacon's usage ingest (`docs/dev/USAGE-INGEST.md` in Beacon):

```json
{
  "version": 1,
  "batch_id": "5f0c1e2d3a4b5c6d7e8f9a0b1c2d3e4f",
  "hours": [
    {"hour": "2026-12-21T10:00:00Z", "routes": [
      {"route": "invoice_show", "ok": 120, "client_error": 3, "server_error": 0,
       "people": ["pV3x0x0Kq3m1N2cS6m3W4bQGQ4YgD6f0n6m2c7kq9rE"]}
    ]}
  ],
  "dropped": {"requests": 0, "tokens": 0}
}
```

- `batch_id`: 32 random hex characters, new per batch and the same on every retry (Beacon counts a batch once).
- At most 48 hours (hours older than 47 hours are left out, and an hour is sent only once it has started on the
  server's clock; Beacon ≥ 1.219 accepts an hour up to 5 minutes ahead of its own clock), 500 routes an hour, 2 000
  routes and 20 000 tokens a batch, bodies under 400 KiB (Beacon accepts 512 KiB, so a `413` stays out of reach);
  larger windows become several batches. Bodies of 1 KiB or more are gzip-encoded when `ext-zlib` is loaded.
- One route and hour may be split across batches, processes and servers: Beacon adds the counts up and merges the
  people of every batch into one HyperLogLog sketch per project, route and hour (register maximum), so a person in two
  batches counts once.
- `people` only with `people: true`, only for `ok` answers, each token once per route and hour, `count(people) ≤ ok`.
- `dropped.requests`: requests of routes left out by `max_routes` / the 500-an-hour bound; `dropped.tokens`: people
  left out by `max_people` (an upper bound). Beacon shows the count as incomplete instead of as good.
- Nothing else: no path, URL, query, IP address, user agent, user id, e-mail or session.

## When it is sent, and Beacon's answers

In a FrankenPHP worker or Messenger worker every `flush_interval` seconds and when the worker stops; in classic
processes at most once per `min_interval` per host, through the [shared store](#classic-processes-the-shared-store).
Always after the response is sent, with a client that never retries and never follows redirects, within `timeout`.

| Answer | What happens |
| --- | --- |
| `200` (also `"duplicate": true`) | done |
| `401` | wrong key, an unknown project (deliberate: Beacon gives no way to tell whether a project exists; the client pauses one hour like for any 401), or the project's Usage feature is off: what is held is dropped and nothing is sent for one hour |
| `403` | ingest disabled: dropped, paused one hour |
| `404` / `405` | unknown project, or a Beacon older than 1.219: dropped, paused 24 hours (or until a deploy with another `release` or project directory, or a cleared `cache.app`) |
| `413`, `422`, `400`, other | the batch is dropped, never retried or split; the status (only) is logged at most once per hour |
| `429` | kept with its id, sent again after `Retry-After` (at most one hour), or after 5 minutes without one |
| `408`, `5xx`, network error | kept with its id, sent again after one interval, then after two; dropped after 3 attempts |

There is never a retry loop: at most one attempt per batch and flush. A pause is shared by the processes of one
deploy through a small `cache.app` item keyed per Beacon host and project. During a `401`–`405` pause what is counted
is dropped (Beacon would refuse it); during a `429` / `5xx` pause it is kept, bounded, and the excess is reported in
`dropped`. Log lines carry a status or a class name, never a URL, a credential, a token or a body.

## Worker mode, memory and concurrency

- The aggregate is the only state kept across requests (by design, not `kernel.reset`): at most 2 000 entries and
  20 000 tokens, about 4 MiB in the worst case, plus the batches of one window waiting for an answer. The listener
  holds no state.
- A crash, or the end of a worker that could not export (killed, or Beacon unreachable at shutdown), loses the counts
  since the last export: the bundle cannot report those. It reports in `dropped` what it leaves out itself (bounds, a
  full shared store).
- Several workers and servers each send their own batches with their own ids; Beacon adds them up (a later batch for
  the same hour adds to it). Nothing assumes one process.

## Classic processes: the shared store

PHP-FPM (or CGI) memory does not survive a request, and one POST per request would be too much. With `process: auto`
outside a worker, or `classic`, each request adds its counts to a store shared by the host, and the first request
after `min_interval` (60 s) that gets the store's lock sends everything:

- **APCu** (`shared_store: auto` and APCu enabled in the process): shared memory of the PHP-FPM pool, never on disk.
  Keys carry a hash of the project directory and environment, so applications sharing a pool do not mix by mistake;
  this is **no isolation**: every script of one pool can read the whole APCu cache. Run an application that does not
  trust the others in its own PHP-FPM pool (its own user), or set `shared_store: file`.
- **File spool** otherwise: `spool_dir` (default `var/cache/<env>/nowo_beacon_usage`), directory mode `0700`, files
  `0600` whatever the umask; a directory others could read is closed first. **`spool_dir` must belong to the PHP-FPM
  user**, and each application needs its own: the directory is created only by a request with counts (never by a
  console command, `due` or the lock), and a directory owned by another user, read-only or not closable is not used
  (one warning per hour across processes through `cache.app`; the counts are lost until it is fixed). The purge never
  follows a link and never touches a directory of another user.

Rules both follow:

- It holds route names, counts and **people tokens — never an identifier or the key**, only until the next export
  (`min_interval`, longer only during a `429` / `5xx` pause): what was claimed is deleted, and anything older than 48
  hours is deleted unread.
- **Bounded**: 8 MiB of counts; beyond, what did not fit only adds to one `dropped` counter (APCu `apcu_inc`, or a
  small file under `flock`), so every overflow is reported in `dropped`. The claimed
  counts go through the same bounds as a worker (`max_routes`, `max_people`, 500 routes an hour).
- **One flusher, no double counting**: the flush takes a non-blocking lock (`flock` / `apcu_add`); the counts are
  claimed atomically (rename / delete of the claimed entries); the batches are kept in an outbox until Beacon answered,
  so a process that crashes mid-flush leaves them, with **the same batch ids**, to the next flusher (Beacon ignores a
  batch it already has), and a retry by another process keeps the id too. A crash loses at most the counts of the
  crashed request.
- **Emptied on change**: the store is named after the per-project key (key and Beacon project), so a rotated key or
  another project starts a new store and the old one is deleted at the next flush. A **change of month keeps the
  store**: every entry already carries the tokens of its own month, so counts not yet sent and held batches survive
  it.
- A `cache:clear` (file spool) or a PHP-FPM restart (APCu) loses at most one `min_interval` of counts.
- **Backups**: the default spool is under `var/cache/`, which SiteBackup excludes by default (`backup.exclude_patterns`
  `var/cache/*`). Hosts that change those patterns, or `spool_dir`, add the spool to `backup.forbidden_paths` (which
  cannot be overridden), e.g. `var/cache/*/nowo_beacon_usage/**`. Other backup tools: exclude it the same way.
- Nothing of it is touched by a persistent process, and no session is read or written.

## Personal data (GDPR)

- **What it is**: a people token is **pseudonymous personal data** (GDPR art. 4(5)): whoever holds the usage key can
  compute the token of a known identifier. **Route counts without people can be personal data too**: the hourly `ok`
  count of a route only one known person can use (a single admin, a per-person page) is that person's activity
  timeline. Add such routes to `ignore_routes`, as well as routes whose names can name a person (dynamic routers).
- **In the application**: in a worker, tokens live only in memory until the next export (at most `flush_interval`).
  In classic processes they are **at rest on the host** in the shared store (APCu or the `0600` spool) until the next
  export, normally at most `min_interval`, never more than 48 hours; keep the spool out of backups (above). The bundle
  logs no token or identifier. The key is the means of re-identification: keep it secret, never share it with Beacon
  (it never leaves the application).
- **Linkability**: the token key is derived per Beacon project, and by default per UTC month (`token_period: month`):
  whoever sees payloads (Beacon, a TLS-terminating proxy) can link one person's routes and hours inside one month of
  one project, not across months or projects. A distinct count across months is then impossible. With
  `token_period: none` tokens are stable per project and link a person across months; `none` is deprecated since
  1.30.1 and will be removed in the next minor.
- **In Beacon** (D-20261221-76): each token is combined with a key of the project (HMAC-SHA-256, first 64 bits), added
  to a HyperLogLog sketch and discarded; it is not stored, logged or queued. Counts under 5 are shown as "fewer than 5".
  Retention: requests per hour and route 35 days; per day 3 years; people sketches per hour and per route and day 35
  days, per day 400 days; people per day and month (numbers) 3 years; batch ids 3 days. Sketches derived from
  tokens are personal data for as long as they are kept; treat Beacon as a processor (art. 28).
- **Rights of the data subject**: a sketch cannot be searched for, or have removed, one person; Beacon holds no token
  to find. Requests for access or erasure therefore concern the application's own data, not the usage counts; Beacon
  can erase a project's usage data as a whole.
- **Legal basis and notice**: the host decides (typically legitimate interest in measuring the use of its own
  service) and mentions the usage statistics, the pseudonymisation and the retention above in its privacy notice.
  Turn `people` off where no basis applies.

## Turning it off

- `people: false` stops tokens at once (next deploy / cache clear); route counts continue. The `key` setting may stay.
- `enabled: false` (or removing the section) removes everything usage-related from the container; the `key` setting
  may stay (only its placeholder is kept, so the container still builds).
- To stop Beacon from accepting usage at all, turn the project's Usage feature off in Beacon (the bundle then gets
  `401` and stops sending for an hour at a time).
