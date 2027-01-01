# Performance

BeaconBundle supports three Envelope delivery modes (`nowo_beacon.transport.mode`):

| Mode | Behaviour | Request-path cost |
|------|-----------|-------------------|
| `sync` (default) | Blocks until HTTP status is read | Full network RTT + timeout budget |
| `async` | Starts the POST immediately; finalizes status on `kernel.terminate` / console terminate | Connection start only; status I/O after the response is sent |
| `messenger` | Dispatches `SendBeaconEnvelopeMessage` to the bus; a worker POSTs with sync HTTP | Queue dispatch only (requires `symfony/messenger` + a consumer) |

## Messenger mode: routing

Route the send to its own transport with **no retries**, consumed after your business queues, so a slow or unreachable Beacon never builds a backlog or delays real work. Use `sync://` in tests:

```yaml
framework:
    messenger:
        transports:
            beacon:
                dsn: '%env(MESSENGER_TRANSPORT_DSN)%'
                options: { stream: beacon }   # Redis; use queue_name for Doctrine
                retry_strategy: { max_retries: 0 }
        routing:
            Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessage: beacon

when@test:
    framework:
        messenger:
            transports:
                beacon: 'sync://'
```

```bash
php bin/console messenger:consume async beacon   # beacon last: priority order
```

The Messenger listeners never report on `SendBeaconEnvelopeMessage` itself (no transaction, retry or failure event), so telemetry about a failed send cannot queue another send. This matters most when the app reports to itself (a Beacon server dogfooding its own ingest): web workers only enqueue and never wait on their own server.

## Messenger mode on the application's database

A `doctrine://` transport writes each Envelope through a DBAL connection of the application. While that connection has an
open transaction, the Envelope belongs to it.

This section comes from reading the code of `symfony/doctrine-messenger` 7.4 and 8.2 and of Doctrine DBAL 4. The bundle has
no test for it, and what it says about DBAL 3, PostgreSQL, MySQL and MariaDB has not been tested.

- **Rollback**: the queued Envelope goes away with the rest. The error that caused the rollback is then missing in
  Beacon. Until the commit no consumer sees the Envelope.
- **The insert fails**: the bundle drops the Envelope and logs an error; it never touches the connection, the
  transaction or the entity manager. Symfony's transport wraps the insert in a nested transaction. With DBAL 4 that is a
  savepoint, so the outer transaction can go on. Without savepoints (DBAL 3 unless `use_savepoints` is on) DBAL marks the
  outer transaction as rollback only and PostgreSQL refuses every further statement in it: the next query or the
  `commit()` of the application fails. The record of the bundle, just
  before, is the hint.
- **The table is missing**: with `auto_setup` the transport creates it, and in MySQL and MariaDB creating a table commits
  the open transaction. Run `messenger:setup-transports` in the deploy and set `auto_setup: false`.
- **`doctrine_transaction` middleware**: Envelopes go through `messenger.default_bus`. If that bus has the middleware,
  each capture also flushes your entity manager, and a flush that fails closes it
  while only the record of the bundle says why. Keep the middleware off the default
  bus, or use another transport mode.

To avoid all but the last one, give the queue its own connection, or use Redis, AMQP or `transport.mode: async`:

```yaml
doctrine:
    dbal:
        connections:
            beacon_queue: { url: '%env(resolve:DATABASE_URL)%' }   # same database, its own transaction
framework:
    messenger:
        transports:
            beacon: 'doctrine://beacon_queue?queue_name=beacon&auto_setup=0'
```

## Timeout hierarchy

Outbound ingest uses Symfony HttpClient with `timeout` and `max_duration` from `nowo_beacon.timeout` (default **5.0** seconds). Under FrankenPHP / FPM, keep:

**operation timeout (Beacon HTTP) &lt; PHP request budget &lt; Caddy / reverse-proxy write timeout**

so the bundle deadline fires first, the transport fails soft (log + `false`), and the worker thread is released. See [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md#timeout-hierarchy-req-runtime-001).

## Constraints

Keep these constraints in mind:

- there is **no retry loop** in the client (failed deliveries are logged)
- `timeout` still applies to each HTTP attempt (sync, async finalize, and messenger workers)
- slow or unavailable Beacon servers should fail soft rather than crash the app
- `async` still uses the PHP process; for durable queues prefer `messenger`

Recommended default: keep `timeout` near `5.0` seconds (or lower) and use `async` when ingest latency must not delay HTML/API responses.
