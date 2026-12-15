<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Symfony\Component\Routing\RouterInterface;

use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function rename;
use function sprintf;
use function tempnam;
use function unlink;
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

        $directory = dirname($this->file);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            return [];
        }

        $temporary = tempnam($directory, 'beacon-routes');
        if ($temporary === false || file_put_contents($temporary, sprintf("<?php\n\nreturn %s;\n", var_export($map, true))) === false || !@rename($temporary, $this->file)) {
            if ($temporary !== false) {
                @unlink($temporary);
            }

            return [];
        }

        return [$this->file];
    }
}
