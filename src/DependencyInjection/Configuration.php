<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\DependencyInjection;

use Nowo\BeaconBundle\Dsn\DsnPolicy;
use Nowo\BeaconBundle\Messenger\RemoteRetry\RemoteCommand;
use Nowo\BeaconBundle\Scheduler\CheckInPolicy;
use Nowo\BeaconBundle\Support\IgnoredRequestPath;
use Nowo\BeaconBundle\Support\SensitiveValueRedactor;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageKey;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

use function interface_exists;
use function is_string;
use function parse_url;
use function preg_match;
use function str_starts_with;
use function trim;

/**
 * Defines the configuration tree for `nowo_beacon`.
 *
 * Point the DSN at any Beacon host (domain, subdomain, and optional port)
 * using `BEACON_DSN` (empty disables reporting).
 */
final class Configuration implements ConfigurationInterface
{
    public const ALIAS = 'nowo_beacon';

    /**
     * Builds the `nowo_beacon` configuration tree.
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder(self::ALIAS);
        $rootNode    = $treeBuilder->getRootNode();

        $this->addEnabledToInstanceSettingsBridgeSections($rootNode);
        $this->addTransportToRegisterPhpWarningHandlerSections($rootNode);
        $this->addPhpWarningHandlerToIncludeSchedulerContextSections($rootNode);
        $this->addMessengerSection($rootNode);
        $this->addSchedulerToInstrumentationSections($rootNode);
        $this->addMonologHandlerToSelfTestSections($rootNode);
        $this->addSendSection($rootNode);
        $this->addMetricsSection($rootNode);
        $this->addUsageSection($rootNode);
        $rootNode
            ->validate()
                // 1.25: a credentials provider may supply the worker key at runtime.
                ->ifTrue(static fn (array $v): bool => (bool) ($v['messenger']['remote_retry']['enabled'] ?? false)
                    && (!is_string($v['messenger']['remote_retry']['worker_key'] ?? null) || trim($v['messenger']['remote_retry']['worker_key']) === '')
                    && ($v['credentials_provider'] ?? null) === null
                    && !(bool) ($v['instance_settings_bridge'] ?? false))
                ->thenInvalid('nowo_beacon.messenger.remote_retry.worker_key is required when remote_retry is enabled (use %%env(BEACON_WORKER_KEY)%%), unless credentials_provider or instance_settings_bridge supplies it.')
            ->end();

        return $treeBuilder;
    }

    /**
     * Adds the `enabled` to `instance_settings_bridge` settings.
     */
    private function addEnabledToInstanceSettingsBridgeSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->booleanNode('enabled')
                    ->info('Master switch. When false, no events are sent even if DSN is set.')
                    ->defaultTrue()
                ->end()
                ->scalarNode('dsn')
                    ->info('Beacon DSN: https://PUBLIC_KEY:SECRET_KEY@host:port/PROJECT_ID_OR_UUID (empty disables sending). Prefer %env(default::BEACON_DSN)%.')
                    ->defaultValue('')
                ->end()
                ->arrayNode('dsn_policy')
                    ->info('1.28.0: what a missing or malformed BEACON_DSN / BEACON_WORKER_KEY does at runtime (ignore | warn | fail). Beacon is always off for that value (null client / no polling) and never throws; warn writes one line per process to error_log/stderr; fail does the same at error level, makes nowo:beacon:test --check-only exit non-zero (the deploy gate); the non-critical HealthKit beacon_dsn probe reports degraded for warn and fail, never error. Env-only (never from the database).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('on_missing')
                            ->info('Empty DSN / worker key (default ignore: as before 1.28).')
                            ->values(DsnPolicy::ACTIONS)
                            ->defaultValue(DsnPolicy::DEFAULT_ON_MISSING)
                        ->end()
                        ->enumNode('on_invalid')
                            ->info('Malformed DSN / worker key (default warn).')
                            ->values(DsnPolicy::ACTIONS)
                            ->defaultValue(DsnPolicy::DEFAULT_ON_INVALID)
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('environment')
                    ->info('Environment tag sent with events (e.g. prod, staging).')
                    ->defaultValue('%kernel.environment%')
                ->end()
                ->scalarNode('release')
                    ->info('Optional release / version string attached to events.')
                    ->defaultNull()
                ->end()
                ->scalarNode('server_name')
                    ->info('Hostname tag for events. Defaults to gethostname() when null.')
                    ->defaultNull()
                ->end()
                ->booleanNode('verify_peer')
                    ->info('TLS certificate verification. Set false for local self-signed Beacon HTTPS (dev only).')
                    ->defaultTrue()
                ->end()
                ->floatNode('timeout')
                    ->info('HTTP timeout in seconds for ingest requests.')
                    ->defaultValue(5.0)
                    ->min(0.1)
                ->end()
                ->enumNode('ingest_paths')
                    ->info('Beacon ingest paths: auto = versioned /api/ingest/v1/{projectId}/… first, once more on the legacy /api/{projectId}/… path after a 404/405 (older Beacon), remembered per origin + project id; versioned = always /api/ingest/v1 (Beacon >= 1.147); legacy = always the unversioned paths.')
                    ->values(['auto', 'versioned', 'legacy'])
                    ->defaultValue('auto')
                ->end()
                ->scalarNode('credentials_provider')
                    ->info('Service id of a Nowo\\BeaconBundle\\Credentials\\BeaconCredentialsProviderInterface (DSN / worker key kept in a database, a vault…). Read at runtime; its values win over dsn and messenger.remote_retry.worker_key, which stay the fallback. null = configuration only (as before 1.25).')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || trim($v) === '' || str_starts_with(trim($v), '@')))
                        ->thenInvalid('nowo_beacon.credentials_provider must be a service id (without "@") or null.')
                    ->end()
                ->end()
                ->arrayNode('credentials_allowed_origins')
                    ->info('1.25.1: origins (scheme://host[:port], exactly as in the DSN) a credentials provider DSN may target. The origin of nowo_beacon.dsn is always allowed; empty list and no configured DSN: every provider DSN is refused.')
                    ->scalarPrototype()
                        ->validate()
                            ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('#^https?://[^/\s:@?\#]+(:[0-9]{1,5})?/?$#i', trim($v)) !== 1 || parse_url(trim($v)) === false)
                            ->thenInvalid('Each nowo_beacon.credentials_allowed_origins entry must be an origin such as https://beacon.example.com or https://beacon.example.com:9447 (no path, no credentials).')
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
                ->integerNode('credentials_cache_ttl')
                    ->info('Seconds a credentials provider answer is reused (0 = read on every use). The cache also expires on kernel.reset and when the stored credentials change (InstanceSettings bridge).')
                    ->defaultValue(60)
                    ->min(0)
                    ->max(3600)
                ->end()
                ->booleanNode('instance_settings_bridge')
                    ->info('Keep the DSN and worker key in the "beacon" InstanceSettings section (encrypted at rest, write-only form, audited) and use it as credentials provider when credentials_provider is null. Requires nowo-tech/instance-settings-bundle.')
                    ->defaultFalse()
                ->end()
            ->end();
    }

    /**
     * Adds the `transport` to `register_php_warning_handler` settings.
     */
    private function addTransportToRegisterPhpWarningHandlerSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('transport')
                    ->info('Outbound Envelope delivery mode.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('mode')
                            ->info('sync = block on HTTP; async = start HTTP and finalize on kernel/console terminate; messenger = queue via Symfony Messenger (requires symfony/messenger).')
                            ->values(['sync', 'async', 'messenger'])
                            ->defaultValue('sync')
                        ->end()
                        ->arrayNode('retry')
                            ->info('Retry an Envelope POST when Beacon answers with a server error (5xx), waiting between attempts (exponential backoff with jitter; a Retry-After header is honoured). Applies to every mode; set max_retries to 0 to disable.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('max_retries')
                                    ->info('Extra attempts after the first one (0 = no retry).')
                                    ->defaultValue(2)
                                    ->min(0)
                                    ->max(10)
                                ->end()
                                ->integerNode('delay_ms')
                                    ->info('Wait before the first retry, in milliseconds.')
                                    ->defaultValue(500)
                                    ->min(0)
                                ->end()
                                ->floatNode('multiplier')
                                    ->info('Factor applied to the wait before each further retry.')
                                    ->defaultValue(2.0)
                                    ->min(1.0)
                                ->end()
                                ->integerNode('max_delay_ms')
                                    ->info('Upper bound of one wait, in milliseconds (0 = no bound). In sync mode a Retry-After above it ends the retries instead of being waited for.')
                                    ->defaultValue(5000)
                                    ->min(0)
                                ->end()
                                ->floatNode('jitter')
                                    ->info('Random variation applied to each wait (0.0–1.0).')
                                    ->defaultValue(0.1)
                                    ->min(0.0)
                                    ->max(1.0)
                                ->end()
                                ->arrayNode('status_codes')
                                    ->info('HTTP status codes from Beacon that trigger a retry.')
                                    ->integerPrototype()->min(500)->max(599)->end()
                                    ->defaultValue([500, 502, 503, 504])
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('register_error_listener')
                    ->info('When true, register a kernel.exception listener that reports uncaught exceptions.')
                    ->defaultTrue()
                ->end()
                ->arrayNode('ignore_exceptions')
                    ->info('FQCN list of exception classes that must not be reported by the error listener.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->booleanNode('ignore_http_client_errors')
                    ->info('When true, the HTTP exception listener also skips any HttpExceptionInterface with a status code below 500 (404, 403, 405, …). Default false (4xx stay reported by the listener unless listed in ignore_exceptions).')
                    ->defaultFalse()
                ->end()
                ->arrayNode('ignore_paths')
                    ->info('HTTP path prefixes skipped by the exception listener and auto HTTP transactions. Trailing slashes are ignored. Defaults match Beacon host infra exclusions (profiler, WDT, build, assets, health) plus Chrome DevTools Appspecific probe.')
                    ->scalarPrototype()->end()
                    ->defaultValue(IgnoredRequestPath::DEFAULTS)
                ->end()
                ->booleanNode('register_console_listener')
                    ->info('When true, report uncaught console command errors (ConsoleEvents::ERROR).')
                    ->defaultTrue()
                ->end()
                ->booleanNode('register_messenger_listener')
                    ->info('When true and symfony/messenger is installed, report WorkerMessageFailedEvent failures that will not retry.')
                    ->defaultTrue()
                ->end()
                ->booleanNode('register_fatal_handler')
                    ->info('When true, register a shutdown function that reports fatal PHP errors (E_ERROR, E_PARSE, …).')
                    ->defaultTrue()
                ->end()
                ->booleanNode('register_php_warning_handler')
                    ->info('When true, capture PHP warnings/notices as Beacon issues without converting them to exceptions (request continues).')
                    ->defaultTrue()
                ->end()
            ->end();
    }

    /**
     * Adds the `php_warning_handler` to `include_scheduler_context` settings.
     */
    private function addPhpWarningHandlerToIncludeSchedulerContextSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('php_warning_handler')
                    ->info('Options for register_php_warning_handler.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('continue')
                            ->info('When true (default), handled warnings are reported and not rethrown — the request keeps running even under Symfony debug ErrorHandler.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('capture_silenced')
                            ->info('When true, also report @-silenced warnings/notices.')
                            ->defaultFalse()
                        ->end()
                        ->arrayNode('levels')
                            ->info('PHP error kinds to capture: warning, user_warning, notice, user_notice, deprecated, user_deprecated, core_warning, compile_warning. Empty = default warnings+notices (no deprecations).')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('include_scheduler_context')
                    ->info('When true and a Messenger failure envelope carries Symfony Scheduler ScheduledStamp, attach extra.scheduler (name, recurring id, trigger, triggered_at). Never attaches the message body.')
                    ->defaultTrue()
                ->end()
            ->end();
    }

    /**
     * Adds the `transactions` to `remote_retry` settings.
     */
    private function addMessengerTransactionsToRemoteRetrySections(ArrayNodeDefinition $messenger): void
    {
        $messenger
            ->children()
                ->booleanNode('transactions')
                    ->info('Send one performance transaction per handled message (op queue.process, status ok/failed/retry, handler, transport). Doctrine/HttpClient spans are attached when instrumentation is enabled.')
                    ->defaultFalse()
                ->end()
                ->floatNode('transaction_sample_rate')
                    ->info('Fraction of messages that send a transaction (0.0–1.0).')
                    ->defaultValue(1.0)
                    ->min(0.0)
                    ->max(1.0)
                ->end()
                ->booleanNode('report_retries')
                    ->info('Send a warning event (retry_state will_retry) when a handler fails and Messenger will retry the message.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('report_recovered')
                    ->info('Send an info event (retry_state recovered) when a message succeeds after at least one retry.')
                    ->defaultFalse()
                ->end()
                ->floatNode('retry_sample_rate')
                    ->info('Fraction of retry / recovered events that are sent (0.0–1.0).')
                    ->defaultValue(1.0)
                    ->min(0.0)
                    ->max(1.0)
                ->end()
                ->floatNode('worker_memory_warning_ratio')
                    ->info('When set (e.g. 0.8), warn once per worker process when memory usage reaches this fraction of PHP memory_limit. Null disables.')
                    ->defaultNull()
                    ->min(0.05)
                    ->max(1.0)
                ->end()
                ->arrayNode('ignore_message_classes')
                    ->info('Message FQCNs (subclasses / interfaces match) that the Messenger failure, retry and transaction listeners never report. Beacon\'s own SendBeaconEnvelopeMessage is always skipped.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('trace_middleware')
                    ->info('Messenger trace correlation (1.22+): prepend BeaconTraceMiddleware to these buses so dispatched messages carry a BeaconTraceStamp and consumed ones restore the trace id. Set enabled: false to leave every bus untouched.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Prepend the trace middleware to the buses below (default true, as before 1.22).')
                            ->defaultTrue()
                        ->end()
                        ->arrayNode('buses')
                            ->info('Bus names (framework.messenger.buses keys) that get the middleware. Default: messenger.bus.default.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->defaultValue(['messenger.bus.default'])
                            ->requiresAtLeastOneElement()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('failure_transports')
                    ->info('Transport names flagged as failure transports by nowo:beacon:messenger-report (and the default of remote_retry.failure_transports).')
                    ->scalarPrototype()->end()
                    ->defaultValue(['failed'])
                ->end()
                ->arrayNode('remote_retry')
                    ->info('Retry or discard one failed message from the Beacon UI: workers poll Beacon (outbound HTTPS only) for signed, expiring commands. Off by default; needs a Beacon worker key and a Beacon that supports it.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Poll Beacon for remote Messenger commands (requires symfony/messenger, BEACON_DSN and worker_key).')
                            ->defaultFalse()
                        ->end()
                        ->scalarNode('worker_key')
                            ->info('Beacon worker key (bwk_…, Beacon → Settings → Alerts → Remote Messenger commands). Keep it in an env var; required when enabled.')
                            ->defaultValue('%env(default::BEACON_WORKER_KEY)%')
                        ->end()
                        ->arrayNode('allowed_actions')
                            ->info('Actions this app accepts: retry and / or discard (e.g. [retry] forbids remote discards).')
                            ->scalarPrototype()
                                ->validate()
                                    ->ifNotInArray(RemoteCommand::ACTIONS)
                                    ->thenInvalid('Invalid nowo_beacon.messenger.remote_retry.allowed_actions entry %s (allowed: retry, discard).')
                                ->end()
                            ->end()
                            ->defaultValue(RemoteCommand::ACTIONS)
                        ->end()
                        ->arrayNode('failure_transports')
                            ->info('Failure transports commands may act on (empty = messenger.failure_transports). They must find messages by id (Doctrine, Redis).')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->integerNode('poll_interval')
                            ->info('Seconds between polls (10 … 600); Beacon may ask for longer with poll_after.')
                            ->defaultValue(30)
                            ->min(10)
                            ->max(600)
                        ->end()
                        ->booleanNode('poll_in_workers')
                            ->info('Poll from running messenger:consume workers between messages. False = only nowo:beacon:messenger-commands polls.')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `messenger` section; its large children have their own methods.
     */
    private function addMessengerSection(ArrayNodeDefinition $rootNode): void
    {
        $messenger = $rootNode->children()->arrayNode('messenger');
        $messenger
            ->info('Opt-in Messenger worker observability (requires symfony/messenger). Final failures are always reported by register_messenger_listener.')
            ->addDefaultsIfNotSet();
        $this->addMessengerTransactionsToRemoteRetrySections($messenger);
    }

    /**
     * Adds the `scheduler` to `instrumentation` settings.
     */
    private function addSchedulerToInstrumentationSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('scheduler')
                    ->info('Symfony Scheduler integration (requires symfony/scheduler).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('check_ins')
                            ->info('Scheduler check-ins: a schedule catalog when a scheduler worker starts and one check-in per run (in_progress / ok / error), so Beacon detects missed, too long and failed runs. Off by default; enable it only with a Beacon that supports check-ins.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')
                                    ->info('Send the schedule catalog and run check-ins (requires symfony/scheduler and symfony/messenger).')
                                    ->defaultFalse()
                                ->end()
                                ->arrayNode('max_runtime')
                                    ->info('Max runtime in seconds (1 … 604800) per message FQCN (subclasses / interfaces match) or command name (RunCommandMessage). #[BeaconCheckIn(maxRuntime: …)] on the message class wins.')
                                    ->useAttributeAsKey('name')
                                    ->normalizeKeys(false)
                                    ->integerPrototype()
                                        ->min(CheckInPolicy::MAX_RUNTIME_MIN)
                                        ->max(CheckInPolicy::MAX_RUNTIME_MAX)
                                    ->end()
                                    ->defaultValue([])
                                ->end()
                                ->arrayNode('ignore')
                                    ->info('Message FQCNs (subclasses / interfaces match) or command names that are never checked in nor listed in the catalog. #[BeaconCheckIn(enabled: …)] wins.')
                                    ->scalarPrototype()->end()
                                    ->defaultValue([])
                                ->end()
                                ->arrayNode('descriptions')
                                    ->info('Human description of a task (plain text, one line, ≤ 500 chars) per message FQCN (subclasses / interfaces match) or command name. #[BeaconCheckIn(description: …)] wins; the command description and docblock summaries are the fallbacks.')
                                    ->useAttributeAsKey('name')
                                    ->normalizeKeys(false)
                                    ->scalarPrototype()->end()
                                    ->defaultValue([])
                                ->end()
                                ->integerNode('catalog_refresh_hours')
                                    ->info('Re-send the schedule catalog from a running scheduler worker every N hours (1 … 168).')
                                    ->defaultValue(24)
                                    ->min(1)
                                    ->max(168)
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('auto_http_transaction')
                    ->info('When true, send a performance transaction for each main HTTP request (skips ignore_paths, ignore_routes and unsampled requests).')
                    ->defaultFalse()
                ->end()
                ->floatNode('http_transaction_sample_rate')
                    ->info('Fraction of main HTTP requests that send a transaction when auto_http_transaction is on (0.0–1.0).')
                    ->defaultValue(1.0)
                    ->min(0.0)
                    ->max(1.0)
                ->end()
                ->arrayNode('ignore_routes')
                    ->info('Route-name prefixes whose HTTP transactions are never sent (auto_http_transaction), e.g. ingest or polling routes.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->scalarNode('before_send')
                    ->info('Optional service id of an invokable that receives the event/transaction payload array and returns the mutated array, or null to drop the send.')
                    ->defaultNull()
                ->end()
                ->arrayNode('instrumentation')
                    ->info('Opt-in automatic spans / breadcrumbs for Doctrine SQL and HttpClient requests.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('doctrine')
                            ->info('When true and doctrine/dbal is installed, record SQL query spans and breadcrumbs.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('http_client')
                            ->info('When true, decorate http_client to record outbound HTTP spans and breadcrumbs (Beacon Envelope calls are skipped).')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `monolog_handler` to `self_test` settings.
     */
    private function addMonologHandlerToSelfTestSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('monolog_handler')
                    ->info('Optional Monolog handler (requires monolog/monolog). Disabled by default.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultFalse()
                        ->end()
                        ->scalarNode('level')
                            ->info('Minimum Monolog level to forward (e.g. error, warning).')
                            ->defaultValue('error')
                        ->end()
                        ->arrayNode('ignore_exceptions')
                            ->info('Extra exception FQCNs skipped by the Monolog handler only, on top of the main ignore_exceptions list (which always applies).')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->booleanNode('ignore_http_client_errors')
                            ->info('When true (default), records whose context.exception is an HttpExceptionInterface with status < 500 are not sent: Symfony ErrorListener logs every uncaught 4xx at ERROR. Other handlers still receive the record.')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('self_test')
                    ->info('Self-test producing real failures (console: nowo:beacon:self-test, always available).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('http')
                            ->info('Optional JSON endpoint (import routes with type nowo_beacon). Disabled by default.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')
                                    ->info('Register the self-test controller and routes (GET status, POST {path}/{kind} with CSRF).')
                                    ->defaultFalse()
                                ->end()
                                ->scalarNode('path')
                                    ->info('Route path of the self-test endpoint.')
                                    ->defaultValue('/_beacon/self-test')
                                    ->cannotBeEmpty()
                                    ->validate()
                                        ->ifTrue(static fn (mixed $path): bool => !is_string($path) || !str_starts_with($path, '/'))
                                        ->thenInvalid('nowo_beacon.self_test.http.path must start with "/" (got %s).')
                                    ->end()
                                ->end()
                                ->arrayNode('roles')
                                    ->info('Roles allowed to use the endpoint (any of them). Must not be empty while enabled (an empty list denies). To rely on the firewall alone, list IS_AUTHENTICATED (or PUBLIC_ACCESS) explicitly.')
                                    ->scalarPrototype()->end()
                                    ->defaultValue(['ROLE_ADMIN'])
                                ->end()
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $http): bool => ($http['enabled'] ?? false) === true && ($http['roles'] ?? []) === [])
                                ->thenInvalid('nowo_beacon.self_test.http.roles must not be empty while self_test.http.enabled is true (an empty list denies everyone). List the roles allowed to trigger the self-test, or IS_AUTHENTICATED / PUBLIC_ACCESS to rely on the firewall.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `send` section.
     */
    private function addSendSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('send')
                    ->info('Opt-in/out switches for categories of context attached to outbound events.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('environment')
                            ->info('Send environment tag.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('release')
                            ->info('Send release / code version when configured.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('server_name')
                            ->info('Send server hostname tag.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('stacktrace')
                            ->info('Send stack frames and culprit for exceptions, and current stack for captureMessage().')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('request')
                            ->info('Attach current HTTP request (url/method/query) to events and transactions when a request is available.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('user')
                            ->info('Send authenticated user summary (may include PII). Disabled by default.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('runtime')
                            ->info('Send PHP runtime version in contexts.runtime.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('framework')
                            ->info('Send Symfony version in contexts.framework when available.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('os')
                            ->info('Send OS family/version in contexts.os.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('client')
                            ->info('Attach client IP and User-Agent on HTTP events (PII). Disabled by default.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('stack_vars')
                            ->info('Attach function argument summaries as frame vars (Sentry-compatible). May include PII; disabled by default. Requires send.stacktrace.')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `metrics` section (1.29.0): the OTLP metrics exporter, off by default.
     */
    private function addMetricsSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('metrics')
                    ->info('1.29.0: OTLP/HTTP protobuf metrics exporter (delta temporality) to the project metrics route. Off by default. Aggregated in process, flushed by time, on terminate (classic) or on worker shutdown.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Collect and export metrics. Needs a working DSN; otherwise nothing is collected or sent.')
                            ->defaultFalse()
                        ->end()
                        ->integerNode('flush_interval')
                            ->info('Seconds between exports in a persistent process (FrankenPHP worker, Messenger worker).')
                            ->defaultValue(60)
                            ->min(1)
                            ->max(3600)
                        ->end()
                        ->enumNode('process')
                            ->info('auto = detect a FrankenPHP worker (flush by interval) or a classic process (flush on every terminate); persistent / classic force one of them.')
                            ->values(['auto', 'persistent', 'classic'])
                            ->defaultValue('auto')
                        ->end()
                        ->arrayNode('instruments')
                            ->info('Built-in instruments.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('http_server')->info('http.server.request.duration histogram (route template, method, status class) and the Doctrine query count per request.')->defaultTrue()->end()
                                ->booleanNode('messenger')->info('Messenger handled / failed counters and duration per message class.')->defaultTrue()->end()
                                ->booleanNode('doctrine')->info('db.client.request.query_count histogram (needs doctrine/dbal and http_server).')->defaultTrue()->end()
                                ->booleanNode('process_memory')->info('process.memory.peak gauge at every export.')->defaultTrue()->end()
                                ->booleanNode('scheduler')->info('scheduler.run.duration histogram for scheduled messages (needs symfony/scheduler and messenger).')->defaultTrue()->end()
                            ->end()
                        ->end()
                        ->arrayNode('attributes')
                            ->info('Allowlist of attribute keys accepted by BeaconMetrics::counter() / gauge() / histogram(); every other key is dropped. Never list identifiers of people (email, user id, IP, token).')
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^[a-z][a-z0-9_.]{0,63}$/', $v) !== 1)
                                    ->thenInvalid('Each nowo_beacon.metrics.attributes entry must match [a-z][a-z0-9_.]{0,63}.')
                                ->end()
                                ->validate()
                                    ->ifTrue(static fn (string $v): bool => SensitiveValueRedactor::isSensitiveKey($v))
                                    ->thenInvalid('A nowo_beacon.metrics.attributes key must not look sensitive (the same keys Beacon redacts elsewhere: token, password, secret, authorization, cookie, dsn, …).')
                                ->end()
                            ->end()
                            ->defaultValue([])
                        ->end()
                        ->floatNode('timeout')
                            ->info('Seconds an export may take (connect + transfer). Short on purpose: the export never retries and a failed one pauses exports for one flush_interval.')
                            ->defaultValue(2.0)
                            ->min(0.1)
                        ->end()
                        ->integerNode('max_series')
                            ->info('Upper bound of distinct (name, attributes) series kept between two exports; excess is dropped and counted in beacon.metrics.dropped.')
                            ->defaultValue(500)
                            ->min(1)
                            ->max(10000)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `usage` section (1.30.0): requests per hour and route name, optionally the people as tokens, sent to
     * Beacon's usage ingest (Beacon >= 1.219). Off by default.
     */
    private function addUsageSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('usage')
                    ->info('1.30.0: usage counts per UTC hour and route name (ok / client_error / server_error) sent to Beacon\'s usage ingest (Beacon >= 1.219, the project\'s Usage feature on). Off by default. Aggregated in process, flushed like metrics. ignore_paths and ignore_routes apply.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Count requests and send the counts. Needs a working DSN; otherwise nothing is sent.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('people')
                            ->info('Also send the distinct people of each route and hour, as tokens: HMAC-SHA-256 of the user identifier with nowo_beacon.usage.key (pseudonymous personal data, see docs/USAGE-COUNTS.md). Only signed-in users with a 1xx-3xx answer; never anonymous, impersonated, second-factor-pending sessions or users the person_filter refuses. Needs symfony/security-core.')
                            ->defaultFalse()
                        ->end()
                        ->scalarNode('key')
                            ->info('Usage key for the people tokens: at least ' . UsageKey::MIN_LENGTH . ' bytes, from an environment variable or Symfony secrets (%env(BEACON_USAGE_KEY)%); a literal value, APP_SECRET or kernel.secret is refused. Without a valid key nobody is counted (one warning per process says why). Rotating it splits the people counts at the change.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('person_filter')
                            ->info('Service id of a Nowo\\BeaconBundle\\Usage\\UsagePersonFilterInterface: answer false for service accounts and other users that are not people. null = every signed-in user is a person.')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || trim($v) === '' || str_starts_with(trim($v), '@')))
                                ->thenInvalid('nowo_beacon.usage.person_filter must be a service id (without "@") or null.')
                            ->end()
                        ->end()
                        ->integerNode('flush_interval')
                            ->info('Seconds between exports in a persistent process (FrankenPHP worker, Messenger worker); at most one hour, as Beacon expects. A classic process exports at every terminate.')
                            ->defaultValue(300)
                            ->min(1)
                            ->max(3600)
                        ->end()
                        ->enumNode('process')
                            ->info('auto = detect a FrankenPHP worker (flush by interval) or a classic process (flush on every terminate); persistent / classic force one of them.')
                            ->values(['auto', 'persistent', 'classic'])
                            ->defaultValue('auto')
                        ->end()
                        ->floatNode('timeout')
                            ->info('Seconds an export may take (connect + transfer).')
                            ->defaultValue(2.0)
                            ->min(0.1)
                        ->end()
                        ->integerNode('max_routes')
                            ->info('Upper bound of (route, hour) entries kept between two exports (Beacon accepts ' . UsageAggregator::MAX_ROUTES . ' per batch and ' . UsageAggregator::MAX_ROUTES_PER_HOUR . ' per hour); the requests of the routes left out are sent as dropped.requests.')
                            ->defaultValue(UsageAggregator::MAX_ROUTES)
                            ->min(1)
                            ->max(UsageAggregator::MAX_ROUTES)
                        ->end()
                        ->integerNode('max_people')
                            ->info('Upper bound of people tokens kept between two exports (Beacon accepts ' . UsageAggregator::MAX_TOKENS . ' per batch); the excess is sent as dropped.tokens, so Beacon shows the count as incomplete.')
                            ->defaultValue(UsageAggregator::MAX_TOKENS)
                            ->min(0)
                            ->max(UsageAggregator::MAX_TOKENS)
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $v): bool => (bool) $v['enabled'] && (bool) $v['people'] && !interface_exists(TokenStorageInterface::class))
                        ->thenInvalid('nowo_beacon.usage.people needs symfony/security-core (composer require symfony/security-bundle).')
                    ->end()
                ->end()
            ->end();
    }
}
