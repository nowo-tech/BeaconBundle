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
        # person_filter: App\Beacon\UsagePersonFilter   # answer false for service accounts
```

```bash
# a random key of at least 32 bytes, kept like any other secret (never in the repository)
openssl rand -base64 48
```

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
| `usage.key` | string (env) | `null` | At least 32 bytes, only from `%env()%` (or Symfony secrets). A literal value, `APP_SECRET` or `kernel.secret` is refused when the container is built. |
| `usage.person_filter` | service id | `null` | A `Nowo\BeaconBundle\Usage\UsagePersonFilterInterface`; `false` = not a person. |
| `usage.flush_interval` | int, 1–3600 | `300` | Seconds between exports in a persistent process (≤ 1 hour, as Beacon expects). |
| `usage.process` | `auto` \| `persistent` \| `classic` | `auto` | As `metrics.process`: `auto` treats a FrankenPHP worker as persistent. |
| `usage.timeout` | float | `2.0` | Seconds an export may take. |
| `usage.max_routes` | int, 1–2000 | `2000` | (route, hour) entries kept between exports; at most 500 per hour. |
| `usage.max_people` | int, 0–20000 | `20000` | Tokens kept between exports. |

`ignore_paths` and `ignore_routes` (route-name prefixes) apply: those requests are not counted at all.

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
| a 4xx or 5xx answer | not use |
| no valid key | nobody is counted; one warning per process says why |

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
`Cache-Control: private` or session start because of Beacon).

The filter is asked only for a main request with an `ok` answer, a signed-in user and a valid key. It must not keep
the user; an exception counts the request without a person and is not logged.

## The usage key

`token = base64url_without_padding(HMAC-SHA-256(key = usage key, message = $user->getUserIdentifier()))` — 43
characters. The identifier goes straight into `hash_hmac()` and is not kept anywhere: not in the payload, a log, the
profiler, an exception, a Messenger message or the process memory (the aggregate holds the 32-byte HMACs only).

- **Dedicated**: never the framework secret. The bundle refuses `APP_SECRET` / `kernel.secret` at build and compares
  the key with `kernel.secret` at runtime; it never falls back to another secret.
- **From the environment only** (`%env(BEACON_USAGE_KEY)%` or Symfony secrets); a literal key in a configuration file
  is refused. It is never logged, dumped (`__debugInfo`) or serialized.
- **At least 32 bytes**; a shorter key counts nobody.
- **Rotation**: a new key gives every person a new token, so Beacon counts the same person once under each key: the
  people counts of the day (and week, month) of the change are split, and can be up to twice the real number. Rotate
  when the key may have leaked, ideally at the start of a day of low traffic, and keep the old key nowhere.
- **One key per application**: with the same key in two applications, Beacon could correlate their tokens if both
  report to the same project; keep keys separate.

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
- At most 48 hours (hours older than 47 hours are left out), 500 routes an hour, 2 000 routes and 20 000 tokens a
  batch, bodies under 480 KiB (Beacon accepts 512 KiB); larger windows become several batches. Bodies of 1 KiB or more
  are gzip-encoded when `ext-zlib` is loaded.
- `people` only with `people: true`, only for `ok` answers, each token once per route and hour, `count(people) ≤ ok`.
- `dropped.requests`: requests of routes left out by `max_routes` / the 500-an-hour bound; `dropped.tokens`: people
  left out by `max_people` (an upper bound). Beacon shows the count as incomplete instead of as good.
- Nothing else: no path, URL, query, IP address, user agent, user id, e-mail or session.

## When it is sent, and Beacon's answers

Like the metrics exporter: in a classic process after every response (`kernel.terminate`); in a FrankenPHP worker or
Messenger worker every `flush_interval` seconds and when the worker stops. Always after the response is sent, with a
client that never retries and never follows redirects.

| Answer | What happens |
| --- | --- |
| `200` (also `"duplicate": true`) | done |
| `401` | bad credentials, unknown project or the project's Usage feature is off: the batch is dropped and nothing is sent for 24 hours (or until a deploy with another `release` or project directory, or a cleared `cache.app`) |
| `404` / `405` | a Beacon older than 1.219: as 401 |
| `403` | ingest disabled: dropped, paused one hour |
| `413` | split into smaller batches (new ids), sent at the next flush; dropped if it cannot be split |
| `429` | kept with its id, sent again after `Retry-After` (at most one hour) |
| `408`, `5xx`, network error | kept with its id, sent again after one `flush_interval`; dropped after 3 attempts |
| `400`, `422`, other | dropped; logged once (422 with Beacon's fixed text) |

There is never a retry loop: at most one attempt per batch and flush. A pause is shared by the processes of one
deploy through a small `cache.app` item keyed per Beacon host and project. While paused, nothing is drained: the
bounded aggregate keeps counting and the excess is reported in `dropped`. Log lines carry a status, a class name or
Beacon's fixed text, never a URL, a credential, a token or a body.

## Worker mode, memory and concurrency

- The aggregate is the only state kept across requests (by design, not `kernel.reset`): at most 2 000 entries and
  20 000 tokens, about 4 MiB in the worst case, plus the batches of one window waiting for an answer. The listener
  holds no state.
- A crash loses at most what the metrics exporter would: the counts since the last export.
- Several workers and servers each send their own batches with their own ids; Beacon adds them up (a later batch for
  the same hour adds to it). Nothing assumes one process.

## Personal data (GDPR)

- **What it is**: a people token is **pseudonymous personal data** (GDPR art. 4(5)): whoever holds the usage key can
  compute the token of a known identifier. Route counts without people are not personal data.
- **In the application**: tokens live only in memory until the next export (at most `flush_interval`, one hour); the
  bundle stores nothing at rest and logs no token or identifier. The key is the means of re-identification: keep it
  secret, never share it with Beacon (it never leaves the application).
- **In Beacon** (D-20261221-76): each token is combined with a key of the project (HMAC-SHA-256, first 64 bits), added
  to a HyperLogLog sketch and discarded; it is not stored, logged or queued. Counts under 5 are shown as "fewer than 5".
  Retention: requests per hour and route 35 days; per day 3 years; people sketches per hour and per route and day 35
  days, per day 400 days; people per day, week and month (numbers) 3 years; batch ids 3 days.
- **Rights of the data subject**: a sketch cannot be searched for, or have removed, one person; Beacon holds no token
  to find. Requests for access or erasure therefore concern the application's own data, not the usage counts; Beacon
  can erase a project's usage data as a whole.
- **Legal basis and notice**: the host decides (typically legitimate interest in measuring the use of its own
  service) and mentions the usage statistics, the pseudonymisation and the retention above in its privacy notice.
  Turn `people` off where no basis applies.

## Turning it off

- `people: false` stops tokens at once (next deploy / cache clear); route counts continue.
- `enabled: false` (or removing the section) removes everything usage-related from the container.
- To stop Beacon from accepting usage at all, turn the project's Usage feature off in Beacon (the bundle then gets
  `401` and stops sending for a day at a time).
