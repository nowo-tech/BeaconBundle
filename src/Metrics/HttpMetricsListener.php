<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Nowo\BeaconBundle\Support\IgnoredRequestPath;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function in_array;
use function intdiv;
use function is_array;
use function is_readable;
use function is_string;
use function microtime;

/**
 * `http.server.request.duration` (histogram, seconds) and `db.client.request.query_count` (histogram) for each main
 * request.
 *
 * Attributes are bounded and carry no request data: `http.route` is the route **template** (`/users/{id}`, never the
 * raw path; `unmatched` without a route), `http.request.method` one of the standard methods (else `_OTHER`) and
 * `http.response.status_class` (`2xx`). Per-request state lives on this listener only until terminate and is emptied by
 * `kernel.reset` and at the next request start.
 */
final class HttpMetricsListener implements EventSubscriberInterface, ResetInterface
{
    public const UNMATCHED = 'unmatched';

    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT', 'TRACE'];

    private ?float $startedAt = null;

    private ?float $duration = null;

    private ?int $status = null;

    /** @var array<string, string>|null route name => template, read once from the warmed file (a server capability, no request data) */
    private ?array $templates = null;

    /**
     * @param list<string> $ignorePaths
     */
    public function __construct(
        private readonly MetricAggregator $aggregator,
        private readonly ?string $routeMapFile = null,
        private readonly ?QueryCounter $queries = null,
        private readonly array $ignorePaths = IgnoredRequestPath::DEFAULTS,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST  => ['onKernelRequest', 256],
            KernelEvents::RESPONSE => ['onKernelResponse', -1024],
            // After BeaconRequestTransactionListener (-1024), before the metrics flush (-2100).
            KernelEvents::TERMINATE => ['onKernelTerminate', -1100],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $this->reset();
        if (IgnoredRequestPath::matches($event->getRequest()->getPathInfo(), $this->ignorePaths)) {
            return;
        }

        $this->queries?->reset();
        $this->startedAt = microtime(true);
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || $this->startedAt === null) {
            return;
        }

        $this->duration = microtime(true) - $this->startedAt;
        $this->status   = $event->getResponse()->getStatusCode();
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        $duration = $this->duration;
        $status   = $this->status;
        $this->reset();
        if ($duration === null || $status === null) {
            return;
        }

        $request = $event->getRequest();
        $method  = $request->getMethod();
        $route   = $request->attributes->get('_route');
        $this->aggregator->histogram('http.server.request.duration', $duration, [
            'http.route'                 => is_string($route) && $route !== '' ? $this->template($route) : self::UNMATCHED,
            'http.request.method'        => in_array($method, self::METHODS, true) ? $method : '_OTHER',
            'http.response.status_class' => intdiv($status, 100) . 'xx',
        ], true, 's');

        if ($this->queries instanceof QueryCounter) {
            $this->aggregator->histogram('db.client.request.query_count', (float) $this->queries->count(), [], true, '{query}', MetricAggregator::COUNT_BOUNDS);
            $this->queries->reset();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function reset(): void
    {
        $this->startedAt = null;
        $this->duration  = null;
        $this->status    = null;
    }

    /**
     * Route template of a route name (`/users/{id}`), from the map {@see RouteTemplateWarmer} wrote at cache warm-up.
     * The route collection is never loaded at runtime (that parses every route file); without the map, or for a route
     * it does not hold, the route name itself is used (bounded, no request data either).
     */
    private function template(string $name): string
    {
        if ($this->templates === null) {
            $map = $this->readMap();
            // @igor-ignore - Read once per process from the warmed cache file (route name => template), no request data.
            $this->templates = $map;
        }

        $template = $this->templates[$name] ?? null;

        return is_string($template) ? $template : $name;
    }

    /**
     * The warmed map, or an empty one when the file is missing, unreadable (warmed by another user) or broken (a
     * truncated write): a metric label must never turn into an error in terminate.
     *
     * @return array<mixed>
     */
    private function readMap(): array
    {
        if ($this->routeMapFile === null || !is_readable($this->routeMapFile)) {
            return [];
        }

        try {
            $map = include $this->routeMapFile;
        } catch (Throwable) {
            return [];
        }

        return is_array($map) ? $map : [];
    }
}
