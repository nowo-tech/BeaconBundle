<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Integration;

use ArrayObject;
use Nowo\BeaconBundle\EventListener\BeaconFatalErrorHandler;
use Nowo\BeaconBundle\EventListener\BeaconPhpWarningHandler;
use Nowo\BeaconBundle\Metrics\BeaconMetrics;
use Nowo\BeaconBundle\Metrics\MetricsExporter;
use Nowo\BeaconBundle\Tests\Fixtures\MetricsKernel\MetricsKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use function str_contains;

/**
 * `nowo_beacon.metrics` in a booted kernel (classic process): a request and an application metric end up in one OTLP
 * export that is sent after the response, to the project's metrics route.
 */
final class MetricsExporterIntegrationTest extends TestCase
{
    public function testRequestAndApplicationMetricsAreExportedAtTerminate(): void
    {
        unset($_SERVER['FRANKENPHP_WORKER']);
        $kernel = new MetricsKernel();
        $kernel->boot();
        $container = $kernel->getContainer();

        $metrics = $container->get(BeaconMetrics::class);
        self::assertInstanceOf(BeaconMetrics::class, $metrics);
        self::assertTrue($metrics->isEnabled());
        self::assertInstanceOf(MetricsExporter::class, $container->get(MetricsExporter::class));
        $metrics->counter('orders.created', 2, ['plan' => 'pro', 'email' => 'someone@example.com']);

        $request  = Request::create('/users/42?token=abc');
        $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
        $kernel->terminate($request, $response);

        $requests = $container->get('app.metrics_requests');
        self::assertInstanceOf(ArrayObject::class, $requests);
        // Only the OTLP requests count here.
        $exports = array_values(array_filter($requests->getArrayCopy(), static fn (array $entry): bool => str_contains($entry[0], '/otlp/')));
        self::assertCount(1, $exports);
        [$url, $body] = $exports[0];
        self::assertSame('https://beacon.example.invalid/api/ingest/v1/7/otlp/v1/metrics', $url);
        self::assertTrue(str_contains((string) $body, 'orders.created'));
        self::assertTrue(str_contains((string) $body, 'http.server.request.duration'));
        self::assertFileExists($kernel->getBuildDir() . '/nowo_beacon_route_templates.php', 'written by the cache warmer, in the build directory');
        self::assertTrue(str_contains((string) $body, '/users/{id}'), 'the route template is the label');
        self::assertFalse(str_contains((string) $body, '/users/42'), 'the raw path is never a label');
        self::assertFalse(str_contains((string) $body, 'token=abc'));
        self::assertFalse(str_contains((string) $body, 'someone@example.com'));
        self::assertFalse(str_contains((string) $body, 'secretkey'));

        foreach ([BeaconFatalErrorHandler::class, BeaconPhpWarningHandler::class] as $id) {
            $handler = $container->initialized($id) ? $container->get($id) : null;
            if ($handler instanceof BeaconFatalErrorHandler || $handler instanceof BeaconPhpWarningHandler) {
                $handler->unregister();
            }
        }

        $kernel->shutdown();
    }
}
