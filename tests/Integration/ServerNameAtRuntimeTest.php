<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Integration;

use FilesystemIterator;
use Nowo\BeaconBundle\Client\BeaconClientInterface;
use Nowo\BeaconBundle\Connection\BeaconConnectionTester;
use Nowo\BeaconBundle\Messenger\RemoteRetry\RemoteCommandClient;
use Nowo\BeaconBundle\Metrics\BeaconMetrics;
use Nowo\BeaconBundle\Metrics\MetricsExporter;
use Nowo\BeaconBundle\Tests\Fixtures\Messenger\RemoteRetryFixtures;
use Nowo\BeaconBundle\Tests\Fixtures\OutageKernel\FakeBeacon;
use Nowo\BeaconBundle\Tests\Fixtures\OutageKernel\OutageKernel;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

use function array_column;
use function bin2hex;
use function file_get_contents;
use function random_bytes;

/**
 * `server_name` unset: the container is compiled on one machine and runs on another (an image built by CI).
 */
#[CoversNothing]
final class ServerNameAtRuntimeTest extends TestCase
{
    private string $name;

    protected function setUp(): void
    {
        FakeBeacon::reset();
        $this->name = bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(OutageKernel::baseDir() . '/' . $this->name);
        FakeBeacon::reset();
    }

    public function testEveryUserOfTheNameReportsTheMachineThatRuns(): void
    {
        $beacon = [
            'metrics'   => ['enabled' => true],
            'messenger' => ['remote_retry' => ['enabled' => true, 'worker_key' => RemoteRetryFixtures::WORKER_KEY]],
        ];

        FakeBeacon::$hostName = 'builder-host'; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        $builder              = new OutageKernel($this->name, $beacon);
        $builder->boot();
        $builder->shutdown();
        self::assertStringNotContainsString('builder-host', $this->compiledFiles());

        FakeBeacon::$hostName = 'runner-host'; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        $kernel               = new OutageKernel($this->name, $beacon);
        $kernel->boot();
        self::assertSame(1, FakeBeacon::$compilations, 'the second kernel runs the container of the first one');

        $container = $kernel->getContainer();
        self::assertSame('runner-host', $container->getParameter('nowo.beacon.server_name'));

        $client = $container->get(BeaconClientInterface::class);
        self::assertInstanceOf(BeaconClientInterface::class, $client);
        $client->captureMessage('hello');

        $tester = $container->get(BeaconConnectionTester::class);
        self::assertInstanceOf(BeaconConnectionTester::class, $tester);
        self::assertTrue($tester->test()->isSuccess());

        $metrics  = $container->get(BeaconMetrics::class);
        $exporter = $container->get(MetricsExporter::class);
        self::assertInstanceOf(BeaconMetrics::class, $metrics);
        self::assertInstanceOf(MetricsExporter::class, $exporter);
        $metrics->counter('jobs.done');
        $exporter->flush();

        $bodies = array_column(FakeBeacon::$requests, 'body');
        self::assertCount(3, $bodies, 'event, connection test, metrics');
        foreach ($bodies as $body) {
            self::assertStringContainsString('runner-host', $body);
        }

        $remote = $container->get(RemoteCommandClient::class);
        self::assertInstanceOf(RemoteCommandClient::class, $remote);
        self::assertSame('runner-host', $remote->serverName());
        $kernel->shutdown();
    }

    public function testAnExplicitNameWins(): void
    {
        $kernel = new OutageKernel($this->name, ['server_name' => 'app-01']);
        $kernel->boot();

        self::assertSame('app-01', $kernel->getContainer()->getParameter('nowo.beacon.server_name'));
        $client = $kernel->getContainer()->get(BeaconClientInterface::class);
        self::assertInstanceOf(BeaconClientInterface::class, $client);
        $client->captureMessage('hello');
        self::assertStringContainsString('"server_name":"app-01"', FakeBeacon::$requests[0]['body']);
        $kernel->shutdown();
    }

    private function compiledFiles(): string
    {
        $content = '';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(OutageKernel::baseDir() . '/' . $this->name, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $content .= file_get_contents($file->getPathname());
            }
        }

        self::assertStringContainsString('nowo_beacon_host', $content);

        return $content;
    }
}
