<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Instrumentation;

use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;

/**
 * The one DBAL 3 / DBAL 4 difference of the bundle's connection wrappers: `exec()` returns `int` in DBAL 3 and
 * `int|string` in DBAL 4. The wrappers come in two variants, each loaded only where its signature is valid; the DBAL 4
 * one returns the value of the driver unchanged.
 *
 * @internal
 */
final class DbalCompat
{
    /**
     * Whether the installed DBAL declares `exec(): int` (DBAL 3).
     */
    public static function execReturnsOnlyInt(): bool
    {
        return self::isOnlyInt((new ReflectionMethod(AbstractConnectionMiddleware::class, 'exec'))->getReturnType());
    }

    /**
     * @internal visible for tests
     */
    public static function isOnlyInt(?ReflectionType $type): bool
    {
        return $type instanceof ReflectionNamedType && $type->getName() === 'int';
    }
}
