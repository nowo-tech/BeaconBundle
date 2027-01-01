<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Metrics;

use ArrayObject;
use Closure;
use DateTimeImmutable;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Ingest\IngestPathResolver;
use Nowo\BeaconBundle\Metrics\HttpMetricsListener;
use Nowo\BeaconBundle\Metrics\MessengerMetricsListener;
use Nowo\BeaconBundle\Metrics\MetricAggregator;
use Nowo\BeaconBundle\Metrics\MetricPoint;
use Nowo\BeaconBundle\Metrics\MetricsDsnSource;
use Nowo\BeaconBundle\Metrics\MetricsExporter;
use Nowo\BeaconBundle\Metrics\MetricsFlushListener;
use Nowo\BeaconBundle\Metrics\PeriodicExporterInterface;
use Nowo\BeaconBundle\Metrics\QueryCounter;
use Nowo\BeaconBundle\Metrics\RouteTemplateWarmer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;

use function bin2hex;
use function chmod;
use function count;
use function file_put_contents;
use function getenv;
use function putenv;
use function random_bytes;
use function sys_get_temp_dir;
use function unlink;

#[CoversClass(HttpMetricsListener::class)]
#[CoversClass(MessengerMetricsListener::class)]
#[CoversClass(MetricsFlushListener::class)]
#[CoversClass(QueryCounter::class)]
#[CoversClass(RouteTemplateWarmer::class)]
final class MetricsListenersTest extends TestCase
{
    private function kernel(): HttpKernelInterface
    {
        return $this->createStub(HttpKernelInterface::class);
    }

    /**
     * @return array<string, array{count: int, attributes: array<string, string>, value: float, kind: string}>
     */
    private function recorded(MetricAggregator $aggregator): array
    {
        $out = [];
        foreach ($aggregator->drain()->points as $point) {
            $out[$point->name . '|' . implode(',', $point->attributes)] = ['count' => $point->count, 'attributes' => $point->attributes, 'value' => $point->value, 'kind' => $point->kind];
        }

        return $out;
    }

    /**
     * The map the warmer writes. The router must be asked for its collection exactly once, here: whatever runs
     * afterwards (the listener) must never load the route collection.
     */
    private function warmedMap(): string
    {
        $collection = new RouteCollection();
        $collection->add('user_show', new Route('/users/{id}'));
        $router = $this->createMock(RouterInterface::class);
        $router->expects(self::once())->method('getRouteCollection')->willReturn($collection);

        $file = sys_get_temp_dir() . '/beacon-listener-map-' . bin2hex(random_bytes(4)) . '.php';
        (new RouteTemplateWarmer($router, $file))->warmUp(sys_get_temp_dir());
        self::assertFileExists($file);

        return $file;
    }

    private function request(string $path, string $routeName, string $method = 'GET', int $status = 200, ?HttpMetricsListener $listener = null): void
    {
        $request = Request::create($path, $method);
        if ($routeName !== '') {
            $request->attributes->set('_route', $routeName);
        }

        $listener?->onKernelRequest(new RequestEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST));
        $response = new Response('', $status);
        $listener?->onKernelResponse(new ResponseEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $listener?->onKernelTerminate(new TerminateEvent($this->createStub(HttpKernel::class), $request, $response));
    }

    public function testHttpRequestRecordsTemplateMethodAndStatusClass(): void
    {
        $aggregator = new MetricAggregator();
        $queries    = new QueryCounter();
        $listener   = new HttpMetricsListener($aggregator, $this->warmedMap(), $queries);

        $request = Request::create('/users/12345?token=abc', 'GET');
        $request->attributes->set('_route', 'user_show');
        $listener->onKernelRequest(new RequestEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST));
        $queries->increment();
        $queries->increment();
        $queries->increment();
        $response = new Response('', 404);
        $listener->onKernelResponse(new ResponseEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $listener->onKernelTerminate(new TerminateEvent($this->createStub(HttpKernel::class), $request, $response));

        $points = $aggregator->drain()->points;
        self::assertCount(2, $points);
        self::assertSame('http.server.request.duration', $points[0]->name);
        self::assertSame(['http.request.method' => 'GET', 'http.response.status_class' => '4xx', 'http.route' => '/users/{id}'], $points[0]->attributes);
        self::assertSame('s', $points[0]->unit);
        self::assertSame('db.client.request.query_count', $points[1]->name);
        self::assertSame(3.0, $points[1]->value);
        self::assertSame(0, $queries->count(), 'emptied after the request');
    }

    public function testUnmatchedAndUnknownMethodsStayBounded(): void
    {
        $aggregator = new MetricAggregator();
        $listener   = new HttpMetricsListener($aggregator);

        $this->request('/anything/42', '', 'BREW', 200, $listener);
        $this->request('/other', 'ghost_route', 'GET', 503, $listener);

        $points = $aggregator->drain()->points;
        self::assertSame(['http.request.method' => '_OTHER', 'http.response.status_class' => '2xx', 'http.route' => 'unmatched'], $points[0]->attributes);
        self::assertSame('ghost_route', $points[1]->attributes['http.route'], 'no router: the route name, never the path');
        self::assertCount(2, $points);
    }

    public function testUnknownRouteMissingMapAndBrokenMapFallBackToTheName(): void
    {
        $aggregator = new MetricAggregator();
        $broken     = sys_get_temp_dir() . '/beacon-listener-broken-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($broken, "<?php\n\nreturn 'not a map';\n");

        $this->request('/a', 'missing', 'GET', 200, new HttpMetricsListener($aggregator, $this->warmedMap()));
        $this->request('/b', 'no_file', 'GET', 200, new HttpMetricsListener($aggregator, '/nonexistent/map.php'));
        $this->request('/c', 'broken', 'GET', 200, new HttpMetricsListener($aggregator, $broken));
        unlink($broken);

        $routes = array_map(static fn (MetricPoint $p): string => $p->attributes['http.route'], $aggregator->drain()->points);
        self::assertSame(['missing', 'no_file', 'broken'], $routes);
    }

    public function testAnUnreadableOrTruncatedMapFallsBackToTheRouteNameWithoutAnError(): void
    {
        $aggregator = new MetricAggregator();
        $unreadable = sys_get_temp_dir() . '/beacon-listener-unreadable-' . bin2hex(random_bytes(4)) . '.php';
        $truncated  = sys_get_temp_dir() . '/beacon-listener-truncated-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($unreadable, "<?php\n\nreturn ['user_show' => '/users/{id}'];\n");
        chmod($unreadable, 0o000);
        file_put_contents($truncated, "<?php\n\nreturn ['user_show' => '/us");

        $this->request('/a', 'user_show', 'GET', 200, new HttpMetricsListener($aggregator, $unreadable));
        $this->request('/b', 'user_show', 'GET', 200, new HttpMetricsListener($aggregator, $truncated));
        chmod($unreadable, 0o600);
        unlink($unreadable);
        unlink($truncated);

        $routes = array_map(static fn (MetricPoint $p): string => $p->attributes['http.route'], $aggregator->drain()->points);
        self::assertSame(['user_show'], $routes, 'both read as "no map": the route name');
    }

    public function testTheMapIsReadOnceAndTheRouteCollectionIsNeverLoadedAtRuntime(): void
    {
        $aggregator = new MetricAggregator(10000);
        $listener   = new HttpMetricsListener($aggregator, $this->warmedMap());

        for ($i = 0; $i < 20; ++$i) {
            $this->request('/users/' . $i, 'user_show', 'GET', 200, $listener);
        }

        $points = $aggregator->drain()->points;
        self::assertCount(1, $points);
        self::assertSame('/users/{id}', $points[0]->attributes['http.route']);
        self::assertSame(20, $points[0]->count);
    }

    public function testIgnoredPathsSubRequestsAndMissingResponsesRecordNothing(): void
    {
        $aggregator = new MetricAggregator();
        $listener   = new HttpMetricsListener($aggregator, null, null, ['/health']);

        $this->request('/health/live', 'health', 'GET', 200, $listener);

        $sub = Request::create('/x');
        $listener->onKernelRequest(new RequestEvent($this->kernel(), $sub, HttpKernelInterface::SUB_REQUEST));
        $listener->onKernelResponse(new ResponseEvent($this->kernel(), $sub, HttpKernelInterface::SUB_REQUEST, new Response()));
        $main = Request::create('/y');
        $listener->onKernelResponse(new ResponseEvent($this->kernel(), $main, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $listener->onKernelTerminate(new TerminateEvent($this->createStub(HttpKernel::class), $main, new Response()));

        self::assertTrue($aggregator->drain()->isEmpty());
        self::assertArrayHasKey(KernelEvents::TERMINATE, HttpMetricsListener::getSubscribedEvents());
    }

    public function testResetClearsPerRequestState(): void
    {
        $aggregator = new MetricAggregator();
        $listener   = new HttpMetricsListener($aggregator);
        $request    = Request::create('/z');
        $listener->onKernelRequest(new RequestEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST));
        $listener->onKernelResponse(new ResponseEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $listener->reset();
        $listener->onKernelTerminate(new TerminateEvent($this->createStub(HttpKernel::class), $request, new Response()));

        self::assertTrue($aggregator->drain()->isEmpty());
        $counter = new QueryCounter();
        $counter->increment();
        $counter->reset();
        self::assertSame(0, $counter->count());
    }

    private function envelope(object $message, bool $scheduled = false): Envelope
    {
        return new Envelope($message, $scheduled ? [new ScheduledStamp(new MessageContext('default', 'id', new PeriodicalTrigger(60), new DateTimeImmutable()))] : []);
    }

    public function testMessengerRecordsHandledFailedAndDuration(): void
    {
        $aggregator = new MetricAggregator();
        $listener   = new MessengerMetricsListener($aggregator);
        $envelope   = $this->envelope(new stdClass());

        $listener->onReceived(new WorkerMessageReceivedEvent($envelope, 'async'));
        $listener->onHandled(new WorkerMessageHandledEvent($envelope, 'async'));
        $listener->onReceived(new WorkerMessageReceivedEvent($envelope, 'async'));
        $listener->onFailed(new WorkerMessageFailedEvent($envelope, 'async', new RuntimeException('secret detail')));

        $recorded = $this->recorded($aggregator);
        self::assertSame(1.0, $recorded['messenger.message.handled|stdClass']['value']);
        self::assertSame(1.0, $recorded['messenger.message.failed|stdClass']['value']);
        self::assertSame(1, $recorded['messenger.message.duration|stdClass,handled']['count']);
        self::assertSame(1, $recorded['messenger.message.duration|stdClass,failed']['count']);
        self::assertCount(4, $recorded);
        self::assertCount(3, MessengerMetricsListener::getSubscribedEvents());
    }

    public function testMessengerWithoutAStartRecordsOnlyTheCounter(): void
    {
        $aggregator = new MetricAggregator();
        $listener   = new MessengerMetricsListener($aggregator);

        $listener->onHandled(new WorkerMessageHandledEvent($this->envelope(new stdClass()), 'async'));

        self::assertCount(1, $aggregator->drain()->points);
    }

    public function testScheduledRunsGetTheirOwnDurationAndRedispatchIsUnwrapped(): void
    {
        $aggregator = new MetricAggregator();
        $listener   = new MessengerMetricsListener($aggregator);
        $inner      = new class {
        };

        $listener->onReceived(new WorkerMessageReceivedEvent($this->envelope(new RedispatchMessage(new Envelope($inner), 'async'), true), 'scheduler_default'));
        $listener->onHandled(new WorkerMessageHandledEvent($this->envelope(new RedispatchMessage(new Envelope($inner), 'async'), true), 'scheduler_default'));
        $listener->onReceived(new WorkerMessageReceivedEvent($this->envelope(new RedispatchMessage($inner, 'async'), true), 'scheduler_default'));
        $listener->onHandled(new WorkerMessageHandledEvent($this->envelope(new RedispatchMessage($inner, 'async'), true), 'scheduler_default'));

        $points = $aggregator->drain()->points;
        $names  = array_map(static fn (MetricPoint $p): string => $p->name, $points);
        self::assertContains('scheduler.run.duration', $names);
        foreach ($points as $point) {
            foreach ($point->attributes as $value) {
                self::assertStringNotContainsString("\0", $value, 'anonymous classes carry no NUL byte and no file path');
            }
        }

        self::assertSame('class@anonymous', $points[0]->attributes['messenger.message.class']);
    }

    public function testMessengerAndSchedulerInstrumentsCanBeSwitchedOffSeparately(): void
    {
        $aggregator    = new MetricAggregator();
        $schedulerOnly = new MessengerMetricsListener($aggregator, false, true);
        $off           = new MessengerMetricsListener($aggregator, true, false);
        $envelope      = $this->envelope(new stdClass(), true);

        $schedulerOnly->onReceived(new WorkerMessageReceivedEvent($envelope, 't'));
        $schedulerOnly->onHandled(new WorkerMessageHandledEvent($envelope, 't'));
        $names = array_map(static fn (MetricPoint $p): string => $p->name, $aggregator->drain()->points);
        self::assertSame(['scheduler.run.duration'], $names);

        $off->onReceived(new WorkerMessageReceivedEvent($envelope, 't'));
        $off->onHandled(new WorkerMessageHandledEvent($envelope, 't'));
        $names = array_map(static fn (MetricPoint $p): string => $p->name, $aggregator->drain()->points);
        self::assertNotContains('scheduler.run.duration', $names);
        self::assertCount(2, $names);
    }

    /**
     * @return array{0: MetricsExporter, 1: ArrayObject<int, string>}
     */
    private function exporter(int $interval = 0): array
    {
        /** @var ArrayObject<int, string> $urls */
        $urls   = new ArrayObject();
        $client = new MockHttpClient(static function (string $method, string $url) use ($urls): MockResponse {
            $urls[] = $url;

            return new MockResponse('', ['http_code' => 202]);
        });

        $aggregator = new MetricAggregator();
        $aggregator->counter('x', 1.0, [], true);
        $exporter = new MetricsExporter($aggregator, new MetricsDsnSource(new BeaconDsnParser(), 'https://k:s@beacon.example.test/1'), $client, new IngestPathResolver('versioned'), [], $interval, false);

        return [$exporter, $urls];
    }

    public function testFlushListenerExportsAtEveryTerminateInAClassicProcess(): void
    {
        [$exporter, $urls] = $this->exporter();
        $listener          = new MetricsFlushListener($exporter, 'classic');

        $listener->onKernelTerminate();

        self::assertCount(1, $urls);
        self::assertArrayHasKey('kernel.terminate', MetricsFlushListener::getSubscribedEvents());
    }

    public function testFlushListenerFollowsTheIntervalInAPersistentProcessAndArmsShutdownOnce(): void
    {
        [$exporter, $urls] = $this->exporter();
        $armed             = [];
        $listener          = new MetricsFlushListener($exporter, 'persistent', null, static function (callable $callback) use (&$armed): void {
            $armed[] = $callback;
        });

        $listener->onKernelTerminate();
        $listener->onKernelTerminate();

        self::assertCount(1, $urls, 'flush_interval 0 in this fixture: due at once, once per call with data');
        self::assertCount(1, $armed);
    }

    public function testAutoWithNeitherSignalIsClassic(): void
    {
        self::withWorkerSignals(false, false, function (): void {
            self::assertSame(1, $this->exportsAfterOneTerminate(), 'classic: exports at terminate');
        });
    }

    public function testAutoWithOnlyTheServerVariableIsPersistent(): void
    {
        self::withWorkerSignals(true, false, function (): void {
            self::assertSame(0, $this->exportsAfterOneTerminate(), 'persistent: not due yet');
        });
    }

    public function testAutoWithOnlyTheEnvironmentVariableIsPersistent(): void
    {
        // As inside the request handler of a FrankenPHP 1.14 worker.
        self::withWorkerSignals(false, true, function (): void {
            self::assertSame(0, $this->exportsAfterOneTerminate(), 'persistent: not due yet');
        });
    }

    public function testAutoUsesTheInjectedDetector(): void
    {
        [$exporter] = $this->exporter();
        $armed      = 0;
        $listener   = new MetricsFlushListener($exporter, 'auto', static fn (): bool => true, static function () use (&$armed): void {
            ++$armed;
        });

        $listener->onKernelTerminate();

        self::assertSame(1, $armed);
    }

    public function testConsoleCommandsFlushUnlessTheyAreAConsumer(): void
    {
        [$exporter, $urls] = $this->exporter();
        $listener          = new MetricsFlushListener($exporter, 'classic', null, static function (callable $callback): void {
        });

        $listener->onConsoleTerminate(new ConsoleTerminateEvent(new Command('app:import'), new ArrayInput([]), new NullOutput(), 0));
        self::assertCount(1, $urls);

        [$exporter2, $urls2] = $this->exporter();
        $consumer            = new MetricsFlushListener($exporter2, 'classic', null, static function (callable $callback): void {
        });
        $consumer->onConsoleTerminate(new ConsoleTerminateEvent(new Command('messenger:consume'), new ArrayInput([]), new NullOutput(), 0));
        self::assertCount(1, $urls2, 'interval 0 in this fixture');

        $consumer->onConsoleTerminate(new ConsoleTerminateEvent(new Command('messenger:consume'), new ArrayInput([]), new NullOutput(), 0));
    }

    public function testCommandsInsideAPermanentProcessRespectTheInterval(): void
    {
        $armed    = 0;
        $register = static function (callable $callback) use (&$armed): void {
            ++$armed;
        };
        $end = static fn (): ConsoleTerminateEvent => new ConsoleTerminateEvent(new Command('app:import'), new ArrayInput([]), new NullOutput(), 0);

        // A command started from a message (RunCommandMessage), first message included; whatever `process` says.
        [$exporter, $urls] = $this->exporter(60);
        $worker            = new MetricsFlushListener($exporter, 'classic', null, $register);
        $worker->onWorkerStarted();
        $worker->onConsoleTerminate($end());
        $worker->onConsoleTerminate($end());
        self::assertCount(0, $urls);
        self::assertSame(1, $armed, 'the shutdown hook sends the rest');
        $worker->onWorkerStopped();
        self::assertCount(1, $urls, 'nothing is lost at the end');

        // A command run inside a FrankenPHP worker.
        [$exporter2, $urls2] = $this->exporter(60);
        (new MetricsFlushListener($exporter2, 'auto', static fn (): bool => true, $register))->onConsoleTerminate($end());
        self::assertCount(0, $urls2);
        self::assertSame(2, $armed); // @phpstan-ignore staticMethod.impossibleType (set by a closure)
        $exporter2->shutdown();
        self::assertCount(1, $urls2);
    }

    public function testTheWorkerFlagEndsWithTheWorkerAndClassicCommandsStillExportAtOnce(): void
    {
        self::assertArrayHasKey(WorkerStartedEvent::class, MetricsFlushListener::getSubscribedEvents());

        $exporter = $this->createMock(PeriodicExporterInterface::class);
        $exporter->expects(self::exactly(2))->method('flush');
        $exporter->expects(self::never())->method('flushIfDue');
        $listener = new MetricsFlushListener($exporter, 'classic');
        $listener->onWorkerStarted();
        $listener->onWorkerStopped();
        $listener->onConsoleTerminate(new ConsoleTerminateEvent(new Command('app:import'), new ArrayInput([]), new NullOutput(), 0));
    }

    public function testWorkerEventsExportByIntervalAndAtStop(): void
    {
        [$exporter, $urls] = $this->exporter();
        $listener          = new MetricsFlushListener($exporter, 'persistent', null, static function (callable $callback): void {
        });

        $listener->onWorkerRunning();
        self::assertCount(1, $urls);

        [$exporter2, $urls2] = $this->exporter();
        (new MetricsFlushListener($exporter2, 'persistent', null, static function (callable $callback): void {
        }))->onWorkerStopped();
        self::assertCount(1, $urls2);
    }

    public function testShutdownUsesPhpsRegistrationByDefault(): void
    {
        [$exporter] = $this->exporter();
        $listener   = new MetricsFlushListener($exporter, 'persistent');

        $listener->onWorkerRunning();

        self::assertFalse($exporter->armShutdown(), 'armed by the listener, PHP will call shutdown() at the end of the process');
    }

    private function exportsAfterOneTerminate(): int
    {
        // One interval of 60 s: a persistent process is not due yet, a classic one exports at terminate.
        [$exporter, $urls] = $this->exporter(60);
        $listener          = new MetricsFlushListener($exporter, 'auto', null, static function (callable $callback): void {
        });
        $listener->onKernelTerminate();

        return count($urls);
    }

    /**
     * @param Closure(): void $test
     */
    private static function withWorkerSignals(bool $server, bool $env, Closure $test): void
    {
        $savedServer = $_SERVER['FRANKENPHP_WORKER'] ?? null;
        $savedEnv    = getenv('FRANKENPHP_WORKER');
        unset($_SERVER['FRANKENPHP_WORKER']);
        putenv('FRANKENPHP_WORKER'); // @phpstan-ignore frankenphp.classic.noPutenv (the test sets and restores the signal of a FrankenPHP worker)
        if ($server) {
            $_SERVER['FRANKENPHP_WORKER'] = '1';
        }
        if ($env) {
            putenv('FRANKENPHP_WORKER=1'); // @phpstan-ignore frankenphp.classic.noPutenv (the test sets and restores the signal of a FrankenPHP worker)
        }

        try {
            $test();
        } finally {
            unset($_SERVER['FRANKENPHP_WORKER']);
            if ($savedServer !== null) {
                $_SERVER['FRANKENPHP_WORKER'] = $savedServer;
            }
            putenv($savedEnv === false ? 'FRANKENPHP_WORKER' : 'FRANKENPHP_WORKER=' . $savedEnv); // @phpstan-ignore frankenphp.classic.noPutenv (the test sets and restores the signal of a FrankenPHP worker)
        }
    }
}
