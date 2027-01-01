<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Instrumentation;

use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Nowo\BeaconBundle\Instrumentation\DbalCompat;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;

#[CoversClass(DbalCompat::class)]
final class DbalCompatTest extends TestCase
{
    public function testOnlyAPlainIntReturnTypeIsDbal3(): void
    {
        self::assertTrue(DbalCompat::isOnlyInt($this->named('int')));
        self::assertFalse(DbalCompat::isOnlyInt($this->named('string')));
        self::assertFalse(DbalCompat::isOnlyInt($this->createStub(ReflectionUnionType::class)));
        self::assertFalse(DbalCompat::isOnlyInt(null));
    }

    private function named(string $name): ReflectionNamedType
    {
        $type = $this->createStub(ReflectionNamedType::class);
        $type->method('getName')->willReturn($name);

        return $type;
    }

    public function testTheInstalledDbalIsRecognised(): void
    {
        $declared = (string) (new ReflectionMethod(AbstractConnectionMiddleware::class, 'exec'))->getReturnType();

        self::assertSame($declared === 'int', DbalCompat::execReturnsOnlyInt(), $declared);
    }
}
