<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Symfony\Component\Routing\RouterInterface;

use function sprintf;
use function var_export;

/**
 * Dumps (with a router; otherwise nothing) `route name => path template` at cache warm-up, so {@see HttpMetricsListener} never loads the route
 * collection at runtime (loading it parses every route file and reflects every attribute controller, which a classic
 * PHP process would pay after every routed request).
 */
final class RouteTemplateWarmer implements CacheWarmerInterface
{
    public const FILE = 'nowo_beacon_route_templates.php';

    public function __construct(
        private readonly ?RouterInterface $router,
        private readonly string $file,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function isOptional(): bool
    {
        return false;
    }

    /**
     * {@inheritdoc}
     *
     * @return list<string>
     */
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        if (!$this->router instanceof RouterInterface) {
            // No router in this host: nothing to dump, the listener labels routes with their name.
            return [];
        }

        $map = [];
        foreach ($this->router->getRouteCollection() as $name => $route) {
            $map[$name] = $route->getPath();
        }

        try {
            // dumpFile() writes a temporary file, applies 0666 & ~umask (tempnam's 0600 would make the file
            // unreadable for a web user when warm-up runs as another one) and renames it atomically.
            (new Filesystem())->dumpFile($this->file, sprintf("<?php\n\nreturn %s;\n", var_export($map, true)));
        } catch (IOException) {
            return [];
        }

        return [$this->file];
    }
}
