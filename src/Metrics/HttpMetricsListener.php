<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Nowo\BeaconBundle\Support\IgnoredRequestPath;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function array_key_exists;
use function count;
use function in_array;
use function intdiv;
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

    /** Upper bound of the route name → template map. */
    private const MAX_TEMPLATES = 512;

    private ?float $startedAt = null;

    private ?float $duration = null;

    private ?int $status = null;

    /** @var array<string, string> route name => template (bounded, a server capability, no request data) */
    private array $templates = [];

    /**
     * @param list<string> $ignorePaths
     */
    public function __construct(
        private readonly MetricAggregator $aggregator,
        private readonly ?RouterInterface $router = null,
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
     * Route template of a route name (`/users/{id}`); the name itself when the router does not know it.
     */
    private function template(string $name): string
    {
        if (array_key_exists($name, $this->templates)) {
            return $this->templates[$name];
        }

        $template = $name;
        try {
            $route = $this->router?->getRouteCollection()->get($name);
            if ($route instanceof Route) {
                $template = $route->getPath();
            }
        } catch (Throwable) {
            // The route collection could not be read: the name is bounded and carries no request data either.
        }

        if (count($this->templates) >= self::MAX_TEMPLATES) {
            // @igor-ignore - Bounded server capability cache (route name => template), no request data.
            $this->templates = [];
        }

        // @igor-ignore - Bounded server capability cache (route name => template), no request data.
        $this->templates[$name] = $template;

        return $template;
    }
}
