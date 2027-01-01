<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Metrics;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\DriverManager;
use Nowo\BeaconBundle\Instrumentation\DbalCompat;
use Nowo\BeaconBundle\Metrics\CountingConnection;
use Nowo\BeaconBundle\Metrics\CountingDriver;
use Nowo\BeaconBundle\Metrics\Dbal3CountingConnection;
use Nowo\BeaconBundle\Metrics\Dbal4CountingConnection;
use Nowo\BeaconBundle\Metrics\DoctrineQueryCountMiddleware;
use Nowo\BeaconBundle\Metrics\QueryCounter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DoctrineQueryCountMiddleware::class)]
#[CoversClass(CountingDriver::class)]
#[CoversClass(CountingConnection::class)]
#[CoversClass(Dbal3CountingConnection::class)]
#[CoversClass(Dbal4CountingConnection::class)]
final class DoctrineQueryCountMiddlewareTest extends TestCase
{
    public function testCountsQueriesStatementsAndPreparesWithoutKeepingSql(): void
    {
        $counter = new QueryCounter();
        $config  = new Configuration();
        $config->setMiddlewares([new DoctrineQueryCountMiddleware($counter)]);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);

        $connection->executeStatement('CREATE TABLE demo (id INTEGER)');
        $connection->executeQuery('SELECT * FROM demo');
        $connection->executeQuery('SELECT * FROM demo WHERE id = ?', [1]);

        self::assertSame(3, $counter->count());
        self::assertStringNotContainsString('demo', (string) json_encode(get_object_vars($counter)));
    }

    public function testTheDbal3ConnectionCountsExec(): void
    {
        if (DbalCompat::execReturnsOnlyInt()) {
            self::markTestSkipped('DBAL 3: the middleware test above runs this connection.');
        }

        // DBAL 4 accepts the DBAL 3 signature too, so this run covers both connections.
        $inner = $this->createStub(DriverConnection::class);
        $inner->method('exec')->willReturn(3);
        $counter = new QueryCounter();

        self::assertSame(3, (new Dbal3CountingConnection($inner, $counter))->exec('DELETE FROM demo'));
        self::assertSame(1, $counter->count());
    }

    public function testTheDbal4ConnectionReturnsAStringUnchanged(): void
    {
        if (DbalCompat::execReturnsOnlyInt()) {
            self::markTestSkipped('DBAL 3 cannot load the DBAL 4 connection.');
        }

        $inner = $this->createStub(DriverConnection::class);
        $inner->method('exec')->willReturn('18446744073709551615');
        $counter = new QueryCounter();

        self::assertSame('18446744073709551615', (new Dbal4CountingConnection($inner, $counter))->exec('DELETE FROM demo'));
        self::assertSame(1, $counter->count());
    }
}
