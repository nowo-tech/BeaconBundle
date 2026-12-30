# Code inventory — baseline (100% of production `src/`)

**Last audited:** 2026-12-30 (161/161 files of `git ls-files src`)  
**Aligned with:** **v1.30.x** (usage counts 1.30, [`specs/010-usage-counts`](../010-usage-counts/spec.md); DSN policy and HealthKit probe 1.28, OTLP metrics 1.29; earlier: credentials provider and rotation 1.25, versioned ingest paths 1.23, Messenger / console worker boundaries 1.24, Messenger observability `specs/004`, deploy markers `specs/005`, self-test `specs/006`, Scheduler check-ins `specs/007`, Messenger remote retry `specs/008`, ingest retries `FR-TR-003`)

Every production PHP unit under `src/` is listed. Demos are out of scope.

## Inventory by category

### Bundle and DI (7)

| Path | Role | FR / notes |
|------|------|------------|
| `src/NowoBeaconBundle.php` | Bundle class (boots fatal / PHP warning handlers once per process; registers `ScheduleProviderLocatorPass`, `RecordingFailureSenderPass` and `TaskDescriptionCommandLoaderPass`) | FR-WK-005, FR-PW-001, FR-SCI-003, FR-MRR-001 |
| `src/DependencyInjection/Configuration.php` | Config tree `nowo_beacon` | FR-DI-001 |
| `src/DependencyInjection/Compiler/ScheduleProviderLocatorPass.php` | Schedule providers locator for the catalog builder | FR-SCI-003 |
| `src/DependencyInjection/Compiler/TaskDescriptionCommandLoaderPass.php` | Lazy `console.command_loader` for task descriptions (before removing, after `AddConsoleCommandPass`) | FR-SCI-009 |
| `src/DependencyInjection/Compiler/RecordingFailureSenderPass.php` | Wraps the failure senders of Symfony's failure-transport listener in `RecordingFailureSender` | FR-MRR-001 |
| `src/DependencyInjection/NowoBeaconExtension.php` | DI wiring, Monolog prepend, enable/disable, transports, instrumentation, connection test command | FR-DI-001/002, FR-CL-004, FR-MO-001, FR-LI-*, FR-TR-002, FR-INS-001, FR-CMD-001 |
| `src/Resources/config/services.yaml` | Shared service defaults | — |

### DSN and DSN policy (1.28) (8)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Dsn/BeaconDsn.php` | DSN value object wrapping beacon-php `Dsn` (composition since 1.27; secret in `SensitiveParameterValue`, not serializable) | FR-DSN-003, FR-SEC-001, FR-SDK-002 |
| `src/Dsn/BeaconDsnParser.php` | Parse/validate DSN | FR-DSN-001/002 |
| `src/Dsn/InvalidBeaconDsnException.php` | Parse errors (`InvalidArgumentException` + beacon-php `BeaconExceptionInterface` since 1.27; core exception as previous) | FR-DSN-002, FR-SDK-002 |
| `src/Dsn/DsnPolicy.php` | `nowo_beacon.dsn_policy` enum (`ignore`, `warn`, `fail`) for a missing or malformed DSN / worker key | FR-POL-001 |
| `src/Dsn/DsnCheck.php` | Redacted outcome of one policy check (subject, state, action, reason); never holds the value | FR-POL-002 |
| `src/Dsn/DsnPolicyChecker.php` | On-demand evaluation for `nowo:beacon:test --check-only` and the HealthKit probe; values kept in `SensitiveParameterValue` | FR-POL-002 |
| `src/Dsn/DsnPolicyReporter.php` | Once-per-process `warn` / `fail` message through `error_log()` (never the PSR logger) | FR-POL-003 |
| `src/Bridge/HealthKit/BeaconDsnProbe.php` | HealthKit probe `beacon_dsn` (only when health-kit-bundle is installed): `ok` / `degraded` by policy | FR-POL-004 |

### Client API (11)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Client/BeaconClientInterface.php` | Public API | FR-CL-001..008 |
| `src/Client/BeaconClient.php` | Default client (builder → beacon-php `PayloadScrubber` → `before_send` → transport) | FR-CL-001..008, FR-ENV-*, FR-SCOPE-001, FR-SDK-005 |
| `src/Client/BeaconClientFactory.php` | Runtime enable/disable from DSN; picks the bounded ingest client for `sync`, the full one for `async` / `messenger` | FR-DI-002, FR-CL-004, FR-TR-003 |
| `src/Client/NullBeaconClient.php` | Disabled client | FR-CL-004 |
| `src/Client/QueueSnapshotCapableInterface.php` | Optional `captureQueueSnapshot()` capability | FR-MQ-005 |
| `src/Client/DeployCapableInterface.php` | Optional `captureDeploy()` capability | FR-DEP-001 |
| `src/Client/CheckInCapableInterface.php` | Optional `captureScheduleCatalog()` / `captureCheckIn()` capability | FR-SCI-006 |
| `src/Attribute/BeaconCheckIn.php` | `#[BeaconCheckIn(maxRuntime:, enabled:)]` on scheduled message classes | FR-SCI-002 |
| `src/Client/ClientUserAgent.php` | Versioned `User-Agent` | FR-TR-001 |
| `src/Breadcrumb/BreadcrumbBuffer.php` | Deprecated (1.27) wrapper of beacon-php `BreadcrumbBuffer`, the request-scoped service (`kernel.reset`) | FR-CL-005, FR-SDK-002 |
| `src/Scope/Scope.php` | Deprecated (1.27) wrapper of beacon-php `Scope`, the request-scoped tags / user / extras service (`kernel.reset`) | FR-SCOPE-001, FR-CL-007, FR-SDK-002 |

### Envelope and transports (16)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Envelope/TransportResult.php` | Sync POST result VO | FR-CMD-002, FR-TR-001 |
| `src/Envelope/SendOptions.php` | `send.*` value object | FR-ENV-004..006 |
| `src/Envelope/EnvelopeBuilder.php` | NDJSON builder (events, transactions, `queue_snapshot`, `deploy`, `schedule_catalog`, `check_in`) delegating to beacon-php's builder, bundle redaction re-applied, no header DSN | FR-ENV-001..007, FR-WK-004, FR-MQ-005, FR-DEP-001, FR-SCI-006, FR-SDK-003 |
| `src/Envelope/SymfonyRequestContextProvider.php` | Internal: current Symfony request → beacon-php `RequestSnapshot` | FR-ENV-003, FR-SDK-003 |
| `src/Envelope/EnvelopeTransportInterface.php` | Transport contract | FR-TR-001 |
| `src/Envelope/FlushableEnvelopeTransportInterface.php` | Async flush contract | FR-TR-002 |
| `src/Envelope/EnvelopeTransport.php` | Sync HTTP POST ingest through beacon-php `SymfonyHttpClientTransport` (no redirects) | FR-TR-001, FR-ENV-002, FR-SDK-004 |
| `src/Envelope/ExplicitTlsHttpClient.php` | Internal: always sets `verify_peer` / `verify_host` on ingest requests | FR-SEC-001, FR-SDK-004 |
| `src/Envelope/IngestHttpClientFactory.php` | `transport.retry` client (`RetryableHttpClient` + `GenericRetryStrategy`); bounded variant for sync sends | FR-TR-003 |
| `src/Envelope/BoundedRetryAfterStrategy.php` | Sync-only retry strategy: declines a retry whose `Retry-After` exceeds `max_delay_ms` | FR-TR-003 |
| `src/Envelope/AsyncEnvelopeTransport.php` | Defer send until terminate | FR-TR-002 |
| `src/Envelope/MessengerEnvelopeTransport.php` | Queue via Messenger | FR-TR-002 |
| `src/Envelope/PendingTransportRegistry.php` | Tracks flushable transports | FR-TR-002 |
| `src/Envelope/SendBeaconEnvelopeMessage.php` | Messenger message | FR-TR-002 |
| `src/Envelope/SendBeaconEnvelopeMessageHandler.php` | Messenger handler | FR-TR-002 |
| `src/Envelope/NullEnvelopeTransport.php` | Transport without a usable DSN (1.28): drops the Envelope, returns false, never throws in the worker | FR-POL-001, FR-TR-001 |

### Context and redaction (9)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Context/UserContextProviderInterface.php` | Optional user context (extends beacon-php's interface) | FR-ENV-006, FR-SDK-002 |
| `src/Context/SecurityUserContextProvider.php` | Security token → user summary | FR-ENV-006 (`send.user`) |
| `src/Context/DatabaseExceptionContext.php` | SQL / SQLSTATE facts → `contexts.db` (forwards to beacon-php) | FR-ENV-007 |
| `src/Support/IgnoredRequestPath.php` | Path-prefix matcher + default ignore list | FR-LI-005 |
| `src/Support/IgnoredException.php` | Shared ignore matcher (`ignore_exceptions`, 4xx `HttpExceptionInterface` rule) for the listeners and the Monolog handler | FR-LI-001 |
| `src/Support/HttpRequestSnapshot.php` | Safe HTTP request extras | FR-ENV-005 |
| `src/Support/ConsoleInputSnapshot.php` | Safe console input extras (no raw argv) | FR-LI-002 |
| `src/Support/SensitiveValueRedactor.php` | Secret-like key / value redaction (free text, maps, URLs, card numbers) | FR-ENV-004..005, FR-ENV-009 |
| `src/Support/FrameVarsSerializer.php` | Frame `vars` from call arguments | FR-ENV-004 (`send.stack_vars`) |

### Event listeners (13)

| Path | Role | FR / notes |
|------|------|------------|
| `src/EventListener/BeaconExceptionListener.php` | `kernel.exception` | FR-LI-001, FR-LI-005 |
| `src/EventListener/BeaconConsoleErrorListener.php` | `ConsoleEvents::ERROR` | FR-LI-002 |
| `src/EventListener/BeaconMessengerFailedListener.php` | Messenger final failures (+ `retry_state`, root-cause culprit, `extra.scheduler.run_id`) | FR-LI-003, FR-MQ-002, FR-SCI-004 |
| `src/EventListener/BeaconSchedulerCheckInListener.php` | Opt-in Scheduler catalog + per-run check-ins | FR-SCI-004, FR-SCI-007 |
| `src/EventListener/BeaconMessengerRetryListener.php` | Opt-in retry / recovered events | FR-MQ-002 |
| `src/EventListener/BeaconMessengerTransactionListener.php` | Opt-in per-message transactions | FR-MQ-001 |
| `src/EventListener/BeaconWorkerMemoryListener.php` | Opt-in worker memory warning | FR-MQ-004 |
| `src/EventListener/BeaconPhpWarningHandler.php` | PHP warnings / notices → events (redacted fingerprint) | FR-PW-001, FR-SDK-006 |
| `src/EventListener/BeaconRequestTransactionListener.php` | Opt-in HTTP transactions | FR-LI-004, FR-LI-005, FR-WK-002 |
| `src/EventListener/BeaconRequestScopeResetListener.php` | Worker-safe scope reset at main request, Messenger message and console terminate (1.24.0) | FR-WK-001, FR-WK-003 |
| `src/EventListener/BeaconTraceRequestListener.php` | Seed / honour trace id | FR-WK-001 |
| `src/EventListener/BeaconFatalErrorHandler.php` | Process shutdown fatals | FR-WK-005 |
| `src/EventListener/FlushPendingTransportsListener.php` | Flush on terminate and after each worker message | FR-TR-002, FR-WK-003, FR-MQ-006 |

### Messenger (trace, failure transport, remote retry) (15)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Messenger/FailureTransport/FailureTransportRecorder.php` | Per-message holder of the failure-transport id (`kernel.reset`, cleared on receive) | FR-MRR-001 |
| `src/Messenger/FailureTransport/RecordingFailureSender.php` | Failure sender decorator recording the returned `TransportMessageIdStamp` (listable transports only) | FR-MRR-001 |
| `src/Messenger/RemoteRetry/WorkerKey.php` | `bwk_…` key, HKDF auth / sign subkeys, Bearer header (wrapped secret, not serializable) | FR-MRR-003, FR-SEC-001 |
| `src/Messenger/RemoteRetry/RemoteRetryCredentials.php` | Lazy DSN + worker key resolution (wrapped raw values), project match | FR-MRR-002, FR-MRR-005, FR-SEC-001 |
| `src/Messenger/RemoteRetry/RemoteCommand.php` | Claimed command VO, canonical string, expected signature | FR-MRR-003, FR-MRR-005 |
| `src/Messenger/RemoteRetry/CommandResult.php` | Result VO (status, outcome, closed reason codes, exception class) | FR-MRR-006 |
| `src/Messenger/RemoteRetry/ClaimResponse.php` | Parsed claim response | FR-MRR-003 |
| `src/Messenger/RemoteRetry/RemoteCommandClient.php` | Claim / result HTTP calls (Bearer key, 3 s timeout, status classification, `Retry-After`) | FR-MRR-003, FR-MRR-008 |
| `src/Messenger/RemoteRetry/RemoteCommandException.php` | Classified HTTP failure (auth / rate limited / unavailable / rejected) | FR-MRR-003 |
| `src/Messenger/RemoteRetry/FailedMessageCommandExecutor.php` | Verification order, retry / discard execution, executed-ids cache | FR-MRR-005, FR-MRR-006 |
| `src/Messenger/RemoteRetry/RemoteCommandPoller.php` | `WorkerRunningEvent` poller (schedule, backoff, pause, pending results) | FR-MRR-003, FR-MRR-007 |
| `src/Messenger/RemoteRetry/PollReport.php` | Poll outcome VO (command / tests) | FR-MRR-004 |
| `src/Messenger/MessengerContext.php` | Shared `extra.messenger` builder (no message body) | FR-LI-003, FR-MQ-003 |
| `src/Messenger/BeaconTraceMiddleware.php` | Trace id propagation across Messenger hops (pass-through while the bundle is disabled) | FR-WK-001, FR-WK-006 |
| `src/Messenger/BeaconTraceStamp.php` | Trace id stamp | FR-WK-001 |

### Scheduler check-ins (5)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Scheduler/CheckInPolicy.php` | Max runtime / opt-out resolution (attribute > config), class + command name only | FR-SCI-002 |
| `src/Scheduler/ScheduleCatalogBuilder.php` | Schedules → `schedule_catalog` entries (static providers only, trigger kinds, next run) | FR-SCI-003 |
| `src/Scheduler/ScheduledRun.php` | Deterministic run id + UTC ATOM dates | FR-SCI-004 |
| `src/Scheduler/SchedulerRunRegistry.php` | Bounded per-process run map (`kernel.reset`) | FR-SCI-007 |
| `src/Scheduler/TaskDescriptionResolver.php` | Catalog entry `description` (attribute > config > command description / method docblock > class docblock), bounded cache | FR-SCI-009 |

### Instrumentation and tracing (5)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Trace/TraceIdProvider.php` | Deprecated (1.27) wrapper of beacon-php `TraceIdProvider`, the request-scoped trace id service (`kernel.reset`) | FR-WK-001, FR-SDK-002 |
| `src/Instrumentation/SpanBuffer.php` | Deprecated (1.27) wrapper of beacon-php `SpanBuffer`, the in-request SQL/HTTP spans service (`kernel.reset`) | FR-INS-001, FR-SDK-002 |
| `src/Instrumentation/SqlNormalizer.php` | Normalize SQL for spans | FR-INS-001 |
| `src/Instrumentation/DoctrineSqlMiddleware.php` | DBAL middleware (+ tracing driver/connection) | FR-INS-001 |
| `src/Instrumentation/TraceableBeaconHttpClient.php` | HttpClient decorator | FR-INS-001 |

### Monolog (1)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Monolog/BeaconMonologHandler.php` | Optional Monolog → Beacon (skips transport self-logs) | FR-MO-001, FR-MO-002 |

### Console commands and connection test (8)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Command/TestConnectionCommand.php` | Console `nowo:beacon:test` | FR-CMD-001..007 (`specs/003-connection-test-command`) |
| `src/Command/MessengerReportCommand.php` | Console `nowo:beacon:messenger-report` (`queue_snapshot`) | FR-MQ-005 (`specs/004-messenger-observability`) |
| `src/Command/DeployCommand.php` | Console `nowo:beacon:deploy` (`deploy` item) | FR-DEP-001 (`specs/005-deploy-markers`) |
| `src/Command/SchedulerCatalogCommand.php` | Console `nowo:beacon:scheduler-catalog` (`schedule_catalog`) | FR-SCI-005 (`specs/007-scheduler-check-ins`) |
| `src/Command/MessengerCommandsCommand.php` | Console `nowo:beacon:messenger-commands [--once] [--time-limit]` (remote command polling outside workers) | FR-MRR-004 (`specs/008-messenger-remote-retry`) |
| `src/Command/SelfTestCommand.php` | Console `nowo:beacon:self-test` (real failures) | FR-ST-001..003 (`specs/006-self-test`) |
| `src/Connection/BeaconConnectionTester.php` | DSN parse + sync probe | FR-CMD-002..007 |
| `src/Connection/ConnectionTestResult.php` | Probe result VO | FR-CMD-* |

### Self-test (service, HTTP endpoint, routing) (8)

| Path | Role | FR / notes |
|------|------|------------|
| `src/SelfTest/BeaconSelfTest.php` | Public self-test service (`status`, `assertReady`, `run`, `flush`) | FR-ST-001..004 |
| `src/SelfTest/SelfTestResult.php` | Returning-kind result VO | FR-ST-001 |
| `src/SelfTest/SelfTestUnavailableException.php` | Not configured / prerequisite missing | FR-ST-003 |
| `src/SelfTest/BeaconSelfTestException.php` | Deliberate failure | FR-ST-004 |
| `src/SelfTest/Message/BeaconSelfTestFailMessage.php` | Messenger message whose handler fails | FR-ST-001 |
| `src/SelfTest/Message/BeaconSelfTestFailHandler.php` | Always-failing handler (messenger only) | FR-ST-001, FR-ST-005 |
| `src/Controller/SelfTestController.php` | Optional JSON endpoint (roles + CSRF); `#[Route]` attributes, never autoconfigured | FR-ST-006, FR-ST-007 |
| `src/Routing/BeaconRouteLoader.php` | `type: nowo_beacon` loader: imports the controller attributes when enabled, applies `self_test.http.path` | FR-ST-006 |

### Credentials provider and rotation (1.25) (11)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Credentials/BeaconCredentials.php` | Provider record VO: DSN + worker key, each with an optional previous value and expiry | FR-CRD-001 |
| `src/Credentials/BeaconCredentialsProviderInterface.php` | Port: host-side credentials source (`current()`) | FR-CRD-001 |
| `src/Credentials/BeaconCredentialsStoreInterface.php` | Writable provider used by the rotate command (`save()`) | FR-CRD-004 |
| `src/Credentials/BeaconCredentialsResolver.php` | Effective credentials: provider merged over the configuration, cached for `credentials_cache_ttl`, origin allow-list | FR-CRD-002, FR-CRD-003 |
| `src/Credentials/ResolvedBeaconCredentials.php` | Parsed snapshot with a `generation` counter | FR-CRD-002 |
| `src/Credentials/ResolvingEnvelopeTransport.php` | Messenger-mode transport that follows the effective credentials | FR-CRD-002 |
| `src/Credentials/RotatingEnvelopeTransport.php` | Transport of one generation with the bounded 401 resend on the previous DSN | FR-CRD-005 |
| `src/Client/ResolvingBeaconClient.php` | Client that rebuilds its inner client when the credentials change | FR-CRD-002 |
| `src/Command/RotateCredentialsCommand.php` | `nowo:beacon:credentials:rotate` (hidden input, self-test, restore on failure) | FR-CRD-004 |
| `src/DependencyInjection/Compiler/CredentialsProviderPass.php` | Compile-time check of `credentials_provider`; writable provider for the command | FR-CRD-001 |
| `src/EventListener/BeaconCredentialsArmListener.php` | Arms provider reads on the first request / command / worker start (boot uses the configuration only) | FR-CRD-003 |

### InstanceSettings bridge (1.25) (3)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Bridge/InstanceSettings/BeaconSettingsSection.php` | `beacon` settings section (encrypted, write-only, not portable) | FR-CRD-006 |
| `src/Bridge/InstanceSettings/InstanceSettingsCredentialsStore.php` | Credentials store backed by the section | FR-CRD-006 |
| `src/Bridge/InstanceSettings/InstanceSettingsCredentialsListener.php` | Expires the credentials cache after the section is saved; notice without values | FR-CRD-006 |

### Ingest paths (1.23) (4)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Ingest/IngestPaths.php` | Versioned and legacy ingest URLs | FR-ING-001 |
| `src/Ingest/IngestPathMode.php` | `ingest_paths` mode enum (`auto`, `versioned`, `legacy`) | FR-ING-001 |
| `src/Ingest/IngestPathResolver.php` | Per-target memory of the served paths (bounded) | FR-ING-002 |
| `src/Envelope/UsedUrlLogger.php` | Log decorator writing the ingest URL actually used | FR-ING-002 |

### Worker boundaries (1.24) (1)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Worker/UnitOfWorkFrames.php` | Outermost request / message / command tracking for the scope reset listener | FR-WK-007 |

### Metrics (1.29) (14)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Metrics/BeaconMetrics.php` | Public metrics API (counter, gauge, histogram) with attribute allowlist and series cap | FR-MET-001, FR-MET-002 |
| `src/Metrics/MetricAggregator.php` | Bounded in-process aggregation between exports (delta temporality), drained at every export | FR-MET-002, FR-MET-003 |
| `src/Metrics/MetricPoint.php` | One aggregated series of an export window (internal) | FR-MET-002 |
| `src/Metrics/MetricSnapshot.php` | Series, dropped count and window of one export (internal) | FR-MET-002 |
| `src/Metrics/MetricsExporter.php` | OTLP/HTTP protobuf export with the Envelope auth header, TLS and ingest path negotiation; sync or async | FR-MET-004 |
| `src/Metrics/OtlpMetricsEncoder.php` | Hand-written OTLP `ExportMetricsServiceRequest` protobuf encoder | FR-MET-004 |
| `src/Metrics/MetricsDsnSource.php` | DSN the exporter posts to (credentials resolver first); never throws (internal) | FR-MET-004, FR-CRD-002 |
| `src/Metrics/MetricsFlushListener.php` | Decides when the exporter runs: terminate in classic processes, `flush_interval` and shutdown in workers | FR-MET-003 |
| `src/Metrics/HttpMetricsListener.php` | `http.server.request.duration` and `db.client.request.query_count` per main request, route template only | FR-MET-005 |
| `src/Metrics/MessengerMetricsListener.php` | Messenger handled / failed / duration and `scheduler.run.duration` per message class | FR-MET-005 |
| `src/Metrics/DoctrineQueryCountMiddleware.php` | DBAL middleware counting statements (never SQL text) | FR-MET-005 |
| `src/Metrics/QueryCounter.php` | Statements of the current unit of work, reset by `kernel.reset` (internal) | FR-MET-005 |
| `src/Metrics/RouteTemplateWarmer.php` | Dumps route name to path template at cache warm-up | FR-MET-005 |
| `src/DependencyInjection/Compiler/MetricsHttpClientPass.php` | Picks the undecorated `http_client.transport` when `retry_failed` decorates `http_client` | FR-MET-004 |

### Usage counts (1.30) (15)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Usage/UsageListener.php` | Counts each main request once: route name, outcome and, with `people` on, the person token | FR-USE-002, FR-USE-003 |
| `src/Usage/UsagePersonFilterInterface.php` | Host port: whether a signed-in user is a person | FR-USE-003 |
| `src/DependencyInjection/Compiler/UsageTokenStoragePass.php` | Reads the token from the untracked token storage so counting never marks the session as used | FR-USE-003 |
| `src/Usage/UsageKey.php` | Keyed person token (HMAC-SHA-256) and spool namespace | FR-USE-004 |
| `src/Usage/UsageAggregator.php` | Bounded in-process sum per UTC hour and route | FR-USE-005 |
| `src/Usage/UsageWindow.php` | What the aggregator drains | FR-USE-005 |
| `src/Usage/UsageBatch.php` | One batch ready to send, with its id and attempts | FR-USE-006, FR-USE-007 |
| `src/Usage/UsageBatchEncoder.php` | JSON batches, payload version 1 | FR-USE-006 |
| `src/Usage/UsageExporter.php` | Sends the batches to the Beacon usage ingest | FR-USE-007 |
| `src/Metrics/PeriodicExporterInterface.php` | Shared flush contract of the metrics and usage exporters | FR-USE-007 |
| `src/Usage/Spool/UsageSpoolInterface.php` | Shared store port for classic PHP processes | FR-USE-009 |
| `src/Usage/Spool/ApcuUsageSpool.php` | APCu store | FR-USE-009 |
| `src/Usage/Spool/FileUsageSpool.php` | File store for hosts without APCu | FR-USE-009 |
| `src/Usage/Spool/SpoolLines.php` | Text form of the counts in a spool file | FR-USE-009 |
| `src/Usage/Spool/UsageSpoolFactory.php` | Chooses APCu or files | FR-USE-009 |

### Translations (1.25, 1.27) (7)

| Path | Role | FR / notes |
|------|------|------------|
| `src/Resources/translations/NowoBeaconBundle.en.yaml` | Labels of the `beacon` settings section (reference catalogue) | FR-CRD-006 |
| `src/Resources/translations/NowoBeaconBundle.es.yaml` | Spanish labels | FR-CRD-006 |
| `src/Resources/translations/NowoBeaconBundle.de.yaml` | German labels (1.27) | FR-CRD-006 |
| `src/Resources/translations/NowoBeaconBundle.fr.yaml` | French labels (1.27) | FR-CRD-006 |
| `src/Resources/translations/NowoBeaconBundle.it.yaml` | Italian labels (1.27) | FR-CRD-006 |
| `src/Resources/translations/NowoBeaconBundle.nl.yaml` | Dutch labels (1.27) | FR-CRD-006 |
| `src/Resources/translations/NowoBeaconBundle.pt.yaml` | Portuguese labels (1.27) | FR-CRD-006 |

## Coverage summary

| Metric | Value |
|--------|-------|
| PHP production files (`git ls-files 'src/*.php' \| wc -l`) | 153 |
| Other production files (`services.yaml` + 7 translation catalogues) | 8 |
| **Total production sources** (`git ls-files src \| wc -l`) | **161** |
| Rows mapped in this inventory | **161** |
| Unmapped files | 0 (no placeholder IDs) |
| Success criteria in `spec.md` | SC-001 … SC-007 |
