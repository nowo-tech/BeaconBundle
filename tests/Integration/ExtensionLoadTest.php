<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Integration;

use ArrayObject;
use DateTimeImmutable;
use DomainException;
use LogicException;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Nowo\BeaconBundle\Client\BeaconClientFactory;
use Nowo\BeaconBundle\Client\BeaconClientInterface;
use Nowo\BeaconBundle\Client\NullBeaconClient;
use Nowo\BeaconBundle\Command\DeployCommand;
use Nowo\BeaconBundle\Command\MessengerCommandsCommand;
use Nowo\BeaconBundle\Command\MessengerReportCommand;
use Nowo\BeaconBundle\Command\SchedulerCatalogCommand;
use Nowo\BeaconBundle\Command\SelfTestCommand;
use Nowo\BeaconBundle\Command\TestConnectionCommand;
use Nowo\BeaconBundle\Connection\BeaconConnectionTester;
use Nowo\BeaconBundle\Controller\SelfTestController;
use Nowo\BeaconBundle\DependencyInjection\Configuration;
use Nowo\BeaconBundle\DependencyInjection\NowoBeaconExtension;
use Nowo\BeaconBundle\Dsn\InvalidBeaconDsnException;
use Nowo\BeaconBundle\Envelope\IngestHttpClientFactory;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessageHandler;
use Nowo\BeaconBundle\EventListener\BeaconConsoleErrorListener;
use Nowo\BeaconBundle\EventListener\BeaconExceptionListener;
use Nowo\BeaconBundle\EventListener\BeaconFatalErrorHandler;
use Nowo\BeaconBundle\EventListener\BeaconMessengerFailedListener;
use Nowo\BeaconBundle\EventListener\BeaconMessengerRetryListener;
use Nowo\BeaconBundle\EventListener\BeaconMessengerTransactionListener;
use Nowo\BeaconBundle\EventListener\BeaconPhpWarningHandler;
use Nowo\BeaconBundle\EventListener\BeaconRequestScopeResetListener;
use Nowo\BeaconBundle\EventListener\BeaconRequestTransactionListener;
use Nowo\BeaconBundle\EventListener\BeaconSchedulerCheckInListener;
use Nowo\BeaconBundle\EventListener\BeaconWorkerMemoryListener;
use Nowo\BeaconBundle\EventListener\FlushPendingTransportsListener;
use Nowo\BeaconBundle\Ingest\IngestPathResolver;
use Nowo\BeaconBundle\Instrumentation\DoctrineSqlMiddleware;
use Nowo\BeaconBundle\Instrumentation\TraceableBeaconHttpClient;
use Nowo\BeaconBundle\Messenger\BeaconTraceMiddleware;
use Nowo\BeaconBundle\Messenger\FailureTransport\FailureTransportRecorder;
use Nowo\BeaconBundle\Messenger\RemoteRetry\FailedMessageCommandExecutor;
use Nowo\BeaconBundle\Messenger\RemoteRetry\RemoteCommandClient;
use Nowo\BeaconBundle\Messenger\RemoteRetry\RemoteCommandPoller;
use Nowo\BeaconBundle\Messenger\RemoteRetry\RemoteRetryCredentials;
use Nowo\BeaconBundle\Monolog\BeaconMonologHandler;
use Nowo\BeaconBundle\Routing\BeaconRouteLoader;
use Nowo\BeaconBundle\Scheduler\CheckInPolicy;
use Nowo\BeaconBundle\Scheduler\ScheduleCatalogBuilder;
use Nowo\BeaconBundle\Scheduler\SchedulerRunRegistry;
use Nowo\BeaconBundle\Scheduler\TaskDescriptionResolver;
use Nowo\BeaconBundle\SelfTest\BeaconSelfTest;
use Nowo\BeaconBundle\SelfTest\Message\BeaconSelfTestFailHandler;
use Nowo\BeaconBundle\SelfTest\Message\BeaconSelfTestFailMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

use const E_USER_WARNING;
use const E_WARNING;

final class ExtensionLoadTest extends TestCase
{
    public function testEmptyDsnRegistersNullClient(): void
    {
        $container = $this->createContainer();
        $extension = new NowoBeaconExtension();
        $extension->load([['enabled' => true, 'dsn' => '']], $container);

        self::assertFalse($container->getParameter('nowo.beacon.enabled'));
        self::assertTrue($container->hasAlias(BeaconClientInterface::class));
        self::assertSame(NullBeaconClient::class, (string) $container->getAlias(BeaconClientInterface::class));
        self::assertTrue($container->hasDefinition(NullBeaconClient::class));
        self::assertFalse($container->hasDefinition(BeaconExceptionListener::class));
        self::assertSame(Configuration::ALIAS, $extension->getAlias());
        self::assertTrue($container->hasDefinition(BeaconConnectionTester::class));
        self::assertTrue($container->hasDefinition(TestConnectionCommand::class));
    }

    public function testEnabledFalseRegistersNullClientEvenWithValidDsn(): void
    {
        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'enabled' => false,
            'dsn'     => 'https://pubkey:secret@beacon.example.com/5',
        ]], $container);

        self::assertFalse($container->getParameter('nowo.beacon.enabled'));
        self::assertSame(NullBeaconClient::class, (string) $container->getAlias(BeaconClientInterface::class));
        self::assertFalse($container->hasDefinition(BeaconExceptionListener::class));
    }

    public function testValidDsnWiresBeaconClientFactory(): void
    {
        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'enabled'           => true,
            'dsn'               => 'https://pubkey:secret@beacon.example.com:9444/5',
            'environment'       => 'test',
            'release'           => '1.0.0',
            'server_name'       => 'ci-host',
            'verify_peer'       => false,
            'timeout'           => 1.5,
            'ignore_exceptions' => [RuntimeException::class],
            'before_send'       => 'app.beacon_before_send',
        ]], $container);

        self::assertTrue($container->getParameter('nowo.beacon.enabled'));
        self::assertSame('https://pubkey:secret@beacon.example.com:9444/5', $container->getParameter('nowo.beacon.dsn'));
        self::assertTrue($container->hasDefinition(BeaconClientFactory::class));
        self::assertTrue($container->hasDefinition('nowo.beacon.client'));
        self::assertSame('nowo.beacon.client', (string) $container->getAlias(BeaconClientInterface::class));
        self::assertTrue($container->hasDefinition(BeaconExceptionListener::class));

        $clientDefinition = $container->getDefinition('nowo.beacon.client');
        self::assertEquals([new Reference(BeaconClientFactory::class), 'create'], $clientDefinition->getFactory());
        self::assertTrue($clientDefinition->getArgument('$enabled'));
        self::assertSame('https://pubkey:secret@beacon.example.com:9444/5', $clientDefinition->getArgument('$dsn'));
        self::assertSame(1.5, $clientDefinition->getArgument('$timeout'));
        self::assertFalse($clientDefinition->getArgument('$verifyPeer'));
        self::assertEquals(new Reference('app.beacon_before_send'), $clientDefinition->getArgument('$beforeSend'));

        $listenerDefinition = $container->getDefinition(BeaconExceptionListener::class);
        self::assertEquals(new Reference(BeaconClientInterface::class), $listenerDefinition->getArgument('$client'));
        self::assertTrue($listenerDefinition->getArgument('$enabled'));
        self::assertSame([RuntimeException::class], $listenerDefinition->getArgument('$ignoreExceptions'));
        self::assertTrue($listenerDefinition->getArgument('$sendRequest'));
        self::assertSame([
            '/_profiler',
            '/_wdt',
            '/build',
            '/assets',
            '/health',
            '/.well-known/appspecific/com.chrome.devtools.json',
        ], $listenerDefinition->getArgument('$ignorePaths'));
        self::assertArrayHasKey('user', $clientDefinition->getArgument('$send'));
        self::assertFalse($clientDefinition->getArgument('$send')['user']);

        self::assertEquals(
            new Reference('nowo.beacon.ingest_http_client'),
            $container->getDefinition(BeaconClientFactory::class)->getArgument('$httpClient'),
        );
        $ingestClient = $container->getDefinition('nowo.beacon.ingest_http_client');
        self::assertSame([IngestHttpClientFactory::class, 'create'], $ingestClient->getFactory());
        self::assertEquals(
            [new Reference('http_client'), 2, 500, 2.0, 5000, 0.1, [500, 502, 503, 504], true],
            $ingestClient->getArguments(),
        );
        self::assertEquals(
            new Reference('nowo.beacon.ingest_http_client.sync'),
            $container->getDefinition(BeaconClientFactory::class)->getArgument('$syncHttpClient'),
        );
        $syncIngestClient = $container->getDefinition('nowo.beacon.ingest_http_client.sync');
        self::assertSame([IngestHttpClientFactory::class, 'create'], $syncIngestClient->getFactory());
        self::assertEquals(
            [new Reference('http_client'), 2, 500, 2.0, 5000, 0.1, [500, 502, 503, 504], true],
            $syncIngestClient->getArguments(),
        );
    }

    public function testTransportRetryOptionsReachTheIngestClient(): void
    {
        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'dsn'       => 'https://pubkey:secret@beacon.example.com:9444/5',
            'transport' => ['retry' => [
                'max_retries'  => 4,
                'delay_ms'     => 250,
                'multiplier'   => 3.0,
                'max_delay_ms' => 2000,
                'jitter'       => 0.0,
                'status_codes' => [503],
            ]],
        ]], $container);

        self::assertEquals(
            [new Reference('http_client'), 4, 250, 3.0, 2000, 0.0, [503], true],
            $container->getDefinition('nowo.beacon.ingest_http_client')->getArguments(),
        );
        self::assertEquals(
            [new Reference('http_client'), 4, 250, 3.0, 2000, 0.0, [503], true],
            $container->getDefinition('nowo.beacon.ingest_http_client.sync')->getArguments(),
        );
    }

    public function testWorkerSafetyServicesAreRegistered(): void
    {
        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'enabled' => true,
            'dsn'     => 'https://pubkey:secret@beacon.example.com/5',
        ]], $container);

        self::assertTrue($container->hasDefinition(BeaconRequestScopeResetListener::class));
        self::assertTrue($container->getDefinition(BeaconRequestScopeResetListener::class)->hasTag('kernel.event_subscriber'));

        $fatal = $container->getDefinition(BeaconFatalErrorHandler::class);
        self::assertTrue($fatal->isPublic());
        self::assertFalse($fatal->hasMethodCall('register'));

        $warning = $container->getDefinition(BeaconPhpWarningHandler::class);
        self::assertTrue($warning->isPublic());
        self::assertSame(BeaconPhpWarningHandler::DEFAULT_LEVELS, $warning->getArgument('$levels'));
        self::assertTrue($warning->getArgument('$continue'));
    }

    public function testPhpWarningHandlerCanBeDisabled(): void
    {
        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'enabled'                      => true,
            'dsn'                          => 'https://pubkey:secret@beacon.example.com/5',
            'register_php_warning_handler' => false,
        ]], $container);

        self::assertFalse($container->hasDefinition(BeaconPhpWarningHandler::class));
    }

    public function testPhpWarningHandlerCustomLevels(): void
    {
        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'enabled'                      => true,
            'dsn'                          => 'https://pubkey:secret@beacon.example.com/5',
            'register_php_warning_handler' => true,
            'php_warning_handler'          => [
                'continue'         => false,
                'capture_silenced' => true,
                'levels'           => ['warning', 'user_warning'],
            ],
        ]], $container);

        $warning = $container->getDefinition(BeaconPhpWarningHandler::class);
        self::assertSame(E_WARNING | E_USER_WARNING, $warning->getArgument('$levels'));
        self::assertFalse($warning->getArgument('$continue'));
        self::assertTrue($warning->getArgument('$captureSilenced'));
    }

    public function testRegisterErrorListenerFalseRemovesListener(): void
    {
        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'enabled'                 => true,
            'dsn'                     => 'https://pubkey:secret@beacon.example.com/5',
            'register_error_listener' => false,
        ]], $container);

        self::assertFalse($container->hasDefinition(BeaconExceptionListener::class));
        self::assertSame('nowo.beacon.client', (string) $container->getAlias(BeaconClientInterface::class));
    }

    public function testInvalidLiteralDsnThrowsAtCompileTime(): void
    {
        $this->expectException(InvalidBeaconDsnException::class);

        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([[
            'enabled' => true,
            'dsn'     => 'https://pubkey:secret@beacon.example.com/not-a-number',
        ]], $container);
    }

    public function testAsyncTransportRegistersFlushListener(): void
    {
        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'enabled'   => true,
            'dsn'       => 'https://pubkey:secret@beacon.example.com/5',
            'transport' => ['mode' => 'async'],
        ]], $container);

        self::assertTrue($container->hasDefinition(FlushPendingTransportsListener::class));
    }

    public function testMessengerTransportRegistersHandlerAndFlush(): void
    {
        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'enabled'   => true,
            'dsn'       => 'https://pubkey:secret@beacon.example.com/5',
            'transport' => ['mode' => 'messenger'],
        ]], $container);

        self::assertTrue($container->hasDefinition(FlushPendingTransportsListener::class));
        self::assertTrue($container->hasDefinition('nowo.beacon.sync_transport'));
        self::assertTrue($container->hasDefinition(SendBeaconEnvelopeMessageHandler::class));
    }

    public function testDisablesOptionalListenersAndEnablesInstrumentation(): void
    {
        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'enabled'                      => true,
            'dsn'                          => 'https://pubkey:secret@beacon.example.com/5',
            'register_console_listener'    => false,
            'register_messenger_listener'  => true,
            'include_scheduler_context'    => false,
            'auto_http_transaction'        => true,
            'http_transaction_sample_rate' => 0.25,
            'ignore_routes'                => ['ingest_', 'api_poll_'],
            'monolog_handler'              => ['enabled' => true, 'level' => 'warning'],
            'instrumentation'              => [
                'doctrine'    => true,
                'http_client' => true,
            ],
        ]], $container);

        self::assertFalse($container->hasDefinition(BeaconConsoleErrorListener::class));
        self::assertTrue($container->hasDefinition(BeaconMessengerFailedListener::class));
        self::assertFalse(
            $container->getDefinition(BeaconMessengerFailedListener::class)->getArgument('$includeSchedulerContext'),
        );
        self::assertTrue($container->hasDefinition(BeaconRequestTransactionListener::class));
        $tx = $container->getDefinition(BeaconRequestTransactionListener::class);
        self::assertSame(0.25, $tx->getArgument('$sampleRate'));
        self::assertSame(['ingest_', 'api_poll_'], $tx->getArgument('$ignoreRoutes'));
        self::assertTrue($container->hasDefinition(DoctrineSqlMiddleware::class));
        self::assertTrue($container->hasDefinition(TraceableBeaconHttpClient::class));
        if (class_exists(AbstractProcessingHandler::class)) {
            self::assertTrue($container->hasDefinition(BeaconMonologHandler::class));
            $handler = $container->getDefinition(BeaconMonologHandler::class);
            self::assertSame([], $handler->getArgument('$ignoreExceptions'));
            self::assertTrue($handler->getArgument('$ignoreHttpClientErrors'));
        }
        self::assertFalse($container->getDefinition(BeaconExceptionListener::class)->getArgument('$ignoreHttpClientErrors'));
    }

    public function testMonologHandlerSharesIgnoreRulesWithExceptionListener(): void
    {
        if (!class_exists(AbstractProcessingHandler::class)) {
            self::markTestSkipped('monolog/monolog not installed');
        }

        $container = $this->createContainer();

        (new NowoBeaconExtension())->load([[
            'enabled'                   => true,
            'dsn'                       => 'https://pubkey:secret@beacon.example.com/5',
            'ignore_exceptions'         => [LogicException::class, RuntimeException::class],
            'ignore_http_client_errors' => true,
            'monolog_handler'           => [
                'enabled'                   => true,
                'ignore_exceptions'         => [RuntimeException::class, DomainException::class],
                'ignore_http_client_errors' => false,
            ],
        ]], $container);

        $handler = $container->getDefinition(BeaconMonologHandler::class);
        self::assertSame(
            [LogicException::class, RuntimeException::class, DomainException::class],
            $handler->getArgument('$ignoreExceptions'),
        );
        self::assertFalse($handler->getArgument('$ignoreHttpClientErrors'));

        $listener = $container->getDefinition(BeaconExceptionListener::class);
        self::assertSame([LogicException::class, RuntimeException::class], $listener->getArgument('$ignoreExceptions'));
        self::assertTrue($listener->getArgument('$ignoreHttpClientErrors'));
    }

    public function testPrependSkipsWithoutMonologExtension(): void
    {
        $container = $this->createContainer();
        $extension = new NowoBeaconExtension();
        $extension->prepend($container);

        self::assertSame([], $container->getExtensionConfig('monolog'));
    }

    public function testPrependSkipsWhenMonologHandlerDisabled(): void
    {
        $container = $this->createContainer();
        $this->registerMonologExtension($container);
        $container->prependExtensionConfig('nowo_beacon', [
            'monolog_handler' => ['enabled' => false],
        ]);

        (new NowoBeaconExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('monolog'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function reportingOffProvider(): iterable
    {
        yield 'enabled: false' => [['enabled' => false, 'dsn' => 'https://pubkey:secret@beacon.example.com/5']];
        yield 'no DSN' => [['enabled' => true, 'dsn' => '']];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('reportingOffProvider')]
    public function testMonologHandlerCompilesAsANoOpWhenReportingIsOff(array $config): void
    {
        if (!class_exists(AbstractProcessingHandler::class)) {
            self::markTestSkipped('monolog/monolog not installed');
        }

        $container = $this->createContainer();
        $this->registerMonologExtension($container);
        $config['monolog_handler'] = ['enabled' => true];
        $container->prependExtensionConfig('nowo_beacon', $config);

        $extension = new NowoBeaconExtension();
        $extension->prepend($container);
        self::assertSame(BeaconMonologHandler::class, $container->getExtensionConfig('monolog')[0]['handlers']['nowo_beacon']['id']);
        $extension->load([$config], $container);

        // As MonologBundle does with a `service` handler: the logger references the id that prepend() named.
        $container->setDefinition('monolog.logger', (new Definition(ArrayObject::class, [[new Reference(BeaconMonologHandler::class)]]))->setPublic(true));
        $container->setAlias('test.beacon_client', BeaconClientInterface::class)->setPublic(true);
        $container->compile(true);

        $client = $container->get('test.beacon_client');
        self::assertInstanceOf(NullBeaconClient::class, $client);
        self::assertFalse($client->isEnabled());

        $logger = $container->get('monolog.logger');
        self::assertInstanceOf(ArrayObject::class, $logger);
        $handler = $logger[0];
        self::assertInstanceOf(BeaconMonologHandler::class, $handler);
        // The record is taken and bubbles on; the null client receives nothing to send.
        self::assertFalse($handler->handle(new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'app',
            level: Level::Error,
            message: 'boom log',
        )));
    }

    public function testPrependWiresMonologHandlerWhenEnabled(): void
    {
        $container = $this->createContainer();
        $this->registerMonologExtension($container);
        $container->registerExtension(new NowoBeaconExtension());
        $container->prependExtensionConfig('nowo_beacon', [
            'monolog_handler' => ['enabled' => true, 'level' => 'warning'],
        ]);

        (new NowoBeaconExtension())->prepend($container);

        $monolog = $container->getExtensionConfig('monolog');
        self::assertNotEmpty($monolog);
        self::assertSame('service', $monolog[0]['handlers']['nowo_beacon']['type']);
        self::assertSame(BeaconMonologHandler::class, $monolog[0]['handlers']['nowo_beacon']['id']);
        self::assertSame('warning', $monolog[0]['handlers']['nowo_beacon']['level']);
    }

    public function testPrependWiresMessengerTraceMiddlewareWhenFrameworkPresent(): void
    {
        $container = $this->createContainer();
        $container->registerExtension(new class extends Extension {
            public function getAlias(): string
            {
                return 'framework';
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }
        });

        (new NowoBeaconExtension())->prepend($container);

        $framework = $container->getExtensionConfig('framework');
        self::assertNotEmpty($framework);
        self::assertSame(
            BeaconTraceMiddleware::class,
            $framework[0]['messenger']['buses']['messenger.bus.default']['middleware'][0],
        );
    }

    public function testPrependSkipsTraceMiddlewareWhenDisabled(): void
    {
        $container = $this->createContainer();
        $this->registerFrameworkExtension($container);
        $container->prependExtensionConfig('nowo_beacon', [
            'messenger' => ['trace_middleware' => ['enabled' => false]],
        ]);

        (new NowoBeaconExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('framework'));
    }

    public function testPrependWiresTraceMiddlewareOnConfiguredBuses(): void
    {
        $container = $this->createContainer();
        $this->registerFrameworkExtension($container);
        $container->prependExtensionConfig('nowo_beacon', [
            'messenger' => ['trace_middleware' => ['buses' => ['command.bus', 'event.bus', 'command.bus']]],
        ]);

        (new NowoBeaconExtension())->prepend($container);

        $framework = $container->getExtensionConfig('framework');
        self::assertSame(
            [
                'command.bus' => ['middleware' => [BeaconTraceMiddleware::class]],
                'event.bus'   => ['middleware' => [BeaconTraceMiddleware::class]],
            ],
            $framework[0]['messenger']['buses'],
        );
    }

    public function testTraceMiddlewareBusesMustNotBeEmpty(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [
            ['messenger' => ['trace_middleware' => ['buses' => []]]],
        ]);
    }

    public function testTraceMiddlewareDefaults(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[]]);

        self::assertSame(
            ['enabled' => true, 'buses' => ['messenger.bus.default']],
            $config['messenger']['trace_middleware'],
        );
    }

    public function testRegisterNullClientRemovesOptionalListenersWhenPresent(): void
    {
        $container = $this->createContainer();
        $container->setDefinition(BeaconMessengerFailedListener::class, new Definition(BeaconMessengerFailedListener::class));
        $container->setDefinition(BeaconRequestTransactionListener::class, new Definition(BeaconRequestTransactionListener::class));

        $method = new ReflectionMethod(NowoBeaconExtension::class, 'registerNullClient');
        $method->setAccessible(true);
        $method->invoke(new NowoBeaconExtension(), $container);

        self::assertFalse($container->hasDefinition(BeaconMessengerFailedListener::class));
        self::assertFalse($container->hasDefinition(BeaconRequestTransactionListener::class));
        self::assertSame(NullBeaconClient::class, (string) $container->getAlias(BeaconClientInterface::class));
    }

    public function testMessengerObservabilityIsOptIn(): void
    {
        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([['dsn' => 'https://pub:secret@beacon.example.com/1']], $container);

        self::assertFalse($container->hasDefinition(BeaconMessengerTransactionListener::class));
        self::assertFalse($container->hasDefinition(BeaconMessengerRetryListener::class));
        self::assertFalse($container->hasDefinition(BeaconWorkerMemoryListener::class));
        self::assertTrue($container->hasDefinition(MessengerReportCommand::class));
        self::assertSame(['failed'], $container->getDefinition(MessengerReportCommand::class)->getArgument('$failureTransports'));
        self::assertTrue($container->hasDefinition(DeployCommand::class));
    }

    public function testMessengerObservabilityWiresListenersWhenEnabled(): void
    {
        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([[
            'dsn'       => 'https://pub:secret@beacon.example.com/1',
            'messenger' => [
                'transactions'                => true,
                'transaction_sample_rate'     => 0.25,
                'report_recovered'            => true,
                'retry_sample_rate'           => 0.5,
                'worker_memory_warning_ratio' => 0.9,
                'failure_transports'          => ['failed', 'failed_high'],
                'ignore_message_classes'      => ['App\\Message\\PingMessage'],
            ],
        ]], $container);

        $tx = $container->getDefinition(BeaconMessengerTransactionListener::class);
        self::assertSame(0.25, $tx->getArgument('$sampleRate'));
        self::assertSame(['App\\Message\\PingMessage'], $tx->getArgument('$ignoreMessageClasses'));
        self::assertTrue($tx->hasTag('kernel.reset'));

        $retry = $container->getDefinition(BeaconMessengerRetryListener::class);
        self::assertFalse($retry->getArgument('$reportRetries'));
        self::assertTrue($retry->getArgument('$reportRecovered'));
        self::assertSame(0.5, $retry->getArgument('$sampleRate'));
        self::assertSame(['App\\Message\\PingMessage'], $retry->getArgument('$ignoreMessageClasses'));
        self::assertSame(
            ['App\\Message\\PingMessage'],
            $container->getDefinition(BeaconMessengerFailedListener::class)->getArgument('$ignoreMessageClasses'),
        );

        self::assertSame(0.9, $container->getDefinition(BeaconWorkerMemoryListener::class)->getArgument('$ratio'));
        self::assertSame(
            ['failed', 'failed_high'],
            $container->getDefinition(MessengerReportCommand::class)->getArgument('$failureTransports'),
        );
    }

    public function testIngestPathResolverIsSharedAndNotResetWithTheKernel(): void
    {
        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([['dsn' => 'https://pk:sk@beacon.example.com/5']], $container);

        $resolver = $container->getDefinition(IngestPathResolver::class);
        self::assertSame('auto', $resolver->getArgument('$mode'));
        // LO-L4: process-wide server capability, not request state; a reset per Messenger message would re-probe.
        self::assertFalse($resolver->hasTag('kernel.reset'));
        self::assertSame('auto', $container->getParameter('nowo.beacon.ingest_paths'));
        foreach ([BeaconClientFactory::class, BeaconConnectionTester::class] as $service) {
            $reference = $container->getDefinition($service)->getArgument('$ingestPaths');
            self::assertInstanceOf(Reference::class, $reference);
            self::assertSame(IngestPathResolver::class, (string) $reference);
        }

        $legacy = $this->createContainer();
        (new NowoBeaconExtension())->load([['dsn' => '', 'ingest_paths' => 'legacy']], $legacy);
        self::assertSame('legacy', $legacy->getDefinition(IngestPathResolver::class)->getArgument('$mode'));
    }

    public function testUnknownIngestPathsValueIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [['ingest_paths' => 'v2']]);
    }

    public function testMessengerReportCommandIsRegisteredWithNullClient(): void
    {
        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([[
            'dsn'       => '',
            'messenger' => ['transactions' => true, 'report_retries' => true],
        ]], $container);

        self::assertTrue($container->hasDefinition(MessengerReportCommand::class));
        self::assertFalse($container->hasDefinition(BeaconMessengerTransactionListener::class));
        self::assertFalse($container->hasDefinition(BeaconMessengerRetryListener::class));
    }

    public function testSelfTestServicesAreRegisteredWithNullClient(): void
    {
        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([['dsn' => '']], $container);

        $service = $container->getDefinition(BeaconSelfTest::class);
        self::assertFalse($service->getArgument('$reportingEnabled'));
        self::assertEquals(new Reference(BeaconClientInterface::class), $service->getArgument('$client'));
        self::assertEquals(new Reference('messenger.default_bus', ContainerBuilder::NULL_ON_INVALID_REFERENCE), $service->getArgument('$bus'));
        self::assertTrue($container->getDefinition(SelfTestCommand::class)->hasTag('console.command'));
        self::assertSame(
            [['handles' => BeaconSelfTestFailMessage::class]],
            $container->getDefinition(BeaconSelfTestFailHandler::class)->getTag('messenger.message_handler'),
        );

        $loader = $container->getDefinition(BeaconRouteLoader::class);
        self::assertTrue($loader->hasTag('routing.loader'));
        self::assertFalse($loader->getArgument('$selfTestEnabled'));
        self::assertFalse($container->hasDefinition(SelfTestController::class));
    }

    public function testSelfTestHttpControllerWhenEnabled(): void
    {
        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([[
            'dsn'                          => 'https://pubkey:secret@beacon.example.com/5',
            'register_console_listener'    => false,
            'register_php_warning_handler' => false,
            'self_test'                    => ['http' => ['enabled' => true, 'path' => '/admin/beacon-selftest', 'roles' => ['ROLE_OPS']]],
        ]], $container);

        $service = $container->getDefinition(BeaconSelfTest::class);
        self::assertTrue($service->getArgument('$reportingEnabled'));
        self::assertFalse($service->getArgument('$consoleListener'));
        self::assertFalse($service->getArgument('$phpWarningHandler'));
        self::assertTrue($service->getArgument('$exceptionListener'));

        $loader = $container->getDefinition(BeaconRouteLoader::class);
        self::assertTrue($loader->getArgument('$selfTestEnabled'));
        self::assertSame('/admin/beacon-selftest', $loader->getArgument('$selfTestPath'));

        $controller = $container->getDefinition(SelfTestController::class);
        self::assertTrue($controller->isPublic());
        self::assertTrue($controller->hasTag('controller.service_arguments'));
        self::assertSame(['ROLE_OPS'], $controller->getArgument('$roles'));
        self::assertEquals(new Reference('security.csrf.token_manager', ContainerBuilder::NULL_ON_INVALID_REFERENCE), $controller->getArgument('$csrfTokenManager'));
    }

    public function testSchedulerCheckInsAreOptIn(): void
    {
        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([[
            'dsn' => 'https://pubkey:secret@beacon.example.com:9444/5',
        ]], $container);

        self::assertTrue($container->hasDefinition(ScheduleCatalogBuilder::class));
        self::assertTrue($container->hasDefinition(SchedulerCatalogCommand::class));
        self::assertFalse($container->getDefinition(SchedulerCatalogCommand::class)->getArgument('$checkInsEnabled'));
        self::assertFalse($container->hasDefinition(BeaconSchedulerCheckInListener::class));
        self::assertFalse($container->hasDefinition(SchedulerRunRegistry::class));
        self::assertNull($container->getDefinition(BeaconMessengerFailedListener::class)->getArgument('$checkInRuns'));
    }

    public function testSchedulerCheckInsWireListenerWhenEnabled(): void
    {
        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([[
            'dsn'       => 'https://pubkey:secret@beacon.example.com:9444/5',
            'scheduler' => ['check_ins' => [
                'enabled'               => true,
                'max_runtime'           => ['app:reports:nightly' => 1800],
                'ignore'                => ['app:noisy'],
                'descriptions'          => ['app:reports:nightly' => 'Nightly report.'],
                'catalog_refresh_hours' => 6,
            ]],
        ]], $container);

        $listener = $container->getDefinition(BeaconSchedulerCheckInListener::class);
        self::assertTrue($listener->hasTag('kernel.event_subscriber'));
        self::assertSame(6, $listener->getArgument('$catalogRefreshHours'));
        self::assertTrue($container->getDefinition(SchedulerRunRegistry::class)->hasTag('kernel.reset'));
        self::assertSame(['app:reports:nightly' => 1800], $container->getDefinition(CheckInPolicy::class)->getArgument('$maxRuntime'));
        self::assertSame(['app:noisy'], $container->getDefinition(CheckInPolicy::class)->getArgument('$ignore'));
        self::assertSame(['app:reports:nightly' => 'Nightly report.'], $container->getDefinition(CheckInPolicy::class)->getArgument('$descriptions'));
        self::assertEquals(new Reference(TaskDescriptionResolver::class), $container->getDefinition(ScheduleCatalogBuilder::class)->getArgument('$descriptions'));
        self::assertNull($container->getDefinition(TaskDescriptionResolver::class)->getArgument('$commandLoader'), 'set by TaskDescriptionCommandLoaderPass');
        self::assertTrue($container->getDefinition(SchedulerCatalogCommand::class)->getArgument('$checkInsEnabled'));
        self::assertEquals(
            new Reference(SchedulerRunRegistry::class),
            $container->getDefinition(BeaconMessengerFailedListener::class)->getArgument('$checkInRuns'),
        );

        // Empty DSN: command only (explains why nothing is sent), no worker listener.
        $null = $this->createContainer();
        (new NowoBeaconExtension())->load([[
            'dsn'       => '',
            'scheduler' => ['check_ins' => ['enabled' => true]],
        ]], $null);
        self::assertTrue($null->hasDefinition(SchedulerCatalogCommand::class));
        self::assertFalse($null->hasDefinition(BeaconSchedulerCheckInListener::class));
    }

    public function testFailureIdsRecorderAndListenerPriority(): void
    {
        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([[
            'dsn' => 'https://pubkey:secret@beacon.example.com:9444/5',
        ]], $container);

        $listener = $container->getDefinition(BeaconMessengerFailedListener::class);
        self::assertSame([['event' => WorkerMessageFailedEvent::class, 'priority' => -150]], $listener->getTag('kernel.event_listener'));
        self::assertEquals(new Reference(FailureTransportRecorder::class), $listener->getArgument('$failureRecorder'));
        $recorder = $container->getDefinition(FailureTransportRecorder::class);
        self::assertTrue($recorder->hasTag('kernel.event_subscriber'));
        self::assertTrue($recorder->hasTag('kernel.reset'));

        // Remote retry is off by default: only the command (which explains why).
        self::assertTrue($container->hasDefinition(MessengerCommandsCommand::class));
        self::assertNull($container->getDefinition(MessengerCommandsCommand::class)->getArgument('$poller'));
        self::assertFalse($container->hasDefinition(RemoteCommandPoller::class));

        $null = $this->createContainer();
        (new NowoBeaconExtension())->load([['dsn' => '']], $null);
        self::assertFalse($null->hasDefinition(FailureTransportRecorder::class));
        self::assertTrue($null->hasDefinition(MessengerCommandsCommand::class));
    }

    public function testRemoteRetryWiresPollerWhenEnabled(): void
    {
        $container = $this->createContainer();
        (new NowoBeaconExtension())->load([[
            'dsn'       => '%env(BEACON_DSN)%',
            'messenger' => [
                'failure_transports' => ['failed', 'failed_high'],
                'remote_retry'       => ['enabled' => true, 'allowed_actions' => ['retry'], 'poll_interval' => 60],
            ],
        ]], $container);

        $poller = $container->getDefinition(RemoteCommandPoller::class);
        self::assertTrue($poller->hasTag('kernel.event_subscriber'));
        self::assertFalse($poller->hasTag('kernel.reset'), 'the poll schedule must survive Messenger\'s per-message reset');
        self::assertSame(60, $poller->getArgument('$pollInterval'));
        self::assertEquals(new Reference(RemoteCommandPoller::class), $container->getDefinition(MessengerCommandsCommand::class)->getArgument('$poller'));

        $executor = $container->getDefinition(FailedMessageCommandExecutor::class);
        self::assertSame(['retry'], $executor->getArgument('$allowedActions'));
        self::assertSame(['failed', 'failed_high'], $executor->getArgument('$failureTransports'));
        self::assertEquals(new Reference('cache.app', ContainerBuilder::NULL_ON_INVALID_REFERENCE), $executor->getArgument('$cache'));
        self::assertEquals(new Reference('messenger.receiver_locator', ContainerBuilder::NULL_ON_INVALID_REFERENCE), $executor->getArgument('$receiverLocator'));

        $credentials = $container->getDefinition(RemoteRetryCredentials::class);
        self::assertSame('%env(BEACON_DSN)%', $credentials->getArgument('$rawDsn'));
        self::assertSame('%env(default::BEACON_WORKER_KEY)%', $credentials->getArgument('$rawWorkerKey'));
        self::assertSame(RemoteCommandClient::class, $container->getDefinition(RemoteCommandClient::class)->getClass());

        // Explicit failure transports win; poll_in_workers: false leaves polling to the command.
        $own = $this->createContainer();
        (new NowoBeaconExtension())->load([[
            'dsn'       => 'https://pubkey:secret@beacon.example.com:9444/5',
            'messenger' => ['remote_retry' => [
                'enabled'            => true,
                'worker_key'         => 'bwk_AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8',
                'failure_transports' => ['dlq'],
                'poll_in_workers'    => false,
            ]],
        ]], $own);
        self::assertFalse($own->getDefinition(RemoteCommandPoller::class)->hasTag('kernel.event_subscriber'));
        self::assertSame(['dlq'], $own->getDefinition(FailedMessageCommandExecutor::class)->getArgument('$failureTransports'));

        // Reporting off (empty DSN): nothing to poll.
        $off = $this->createContainer();
        (new NowoBeaconExtension())->load([['dsn' => '', 'messenger' => ['remote_retry' => ['enabled' => true]]]], $off);
        self::assertFalse($off->hasDefinition(RemoteCommandPoller::class));
    }

    public function testRemoteRetryEnvPlaceholderKeyIsCheckedAtRuntimeAndLiteralKeysAtCompileTime(): void
    {
        // As in a real kernel: %env()% is already a placeholder string (env_…) when the extension loads.
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag());
        $container->setParameter('kernel.environment', 'test');
        $resolved = $container->getParameterBag()->get('env(BEACON_WORKER_KEY)');
        (new NowoBeaconExtension())->load([[
            'dsn'       => 'https://pubkey:secret@beacon.example.com:9444/5',
            'messenger' => ['remote_retry' => ['enabled' => true, 'worker_key' => $resolved]],
        ]], $container);
        self::assertTrue($container->hasDefinition(RemoteCommandPoller::class));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is not a Beacon worker key');
        (new NowoBeaconExtension())->load([[
            'dsn'       => 'https://pubkey:secret@beacon.example.com:9444/5',
            'messenger' => ['remote_retry' => ['enabled' => true, 'worker_key' => 'pk_live_123']],
        ]], $this->createContainer());
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');

        return $container;
    }

    private function registerFrameworkExtension(ContainerBuilder $container): void
    {
        $container->registerExtension(new class extends Extension {
            public function getAlias(): string
            {
                return 'framework';
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }
        });
    }

    private function registerMonologExtension(ContainerBuilder $container): void
    {
        $container->registerExtension(new class extends Extension {
            public function getAlias(): string
            {
                return 'monolog';
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }
        });
    }
}
