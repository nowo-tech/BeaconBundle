<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Instrumentation;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\DriverManager;
use Nowo\Beacon\Breadcrumb\BreadcrumbBuffer;
use Nowo\Beacon\Span\SpanBuffer;
use Nowo\BeaconBundle\Instrumentation\Dbal3BeaconTracingConnection;
use Nowo\BeaconBundle\Instrumentation\Dbal4BeaconTracingConnection;
use Nowo\BeaconBundle\Instrumentation\DbalCompat;
use Nowo\BeaconBundle\Instrumentation\DoctrineSqlMiddleware;
use PHPUnit\Framework\TestCase;

final class DoctrineSqlMiddlewareTest extends TestCase
{
    public function testRecordsSpansAndBreadcrumbsForSql(): void
    {
        $spans  = new SpanBuffer();
        $crumbs = new BreadcrumbBuffer();

        $config = new Configuration();
        $config->setMiddlewares([new DoctrineSqlMiddleware($spans, $crumbs)]);

        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ], $config);

        $connection->executeStatement('CREATE TABLE demo (id INTEGER)');
        $connection->executeQuery('SELECT * FROM demo WHERE id = 1');
        $connection->prepare('SELECT id FROM demo WHERE id = ?');

        self::assertNotEmpty($spans->all());
        self::assertNotEmpty($crumbs->all());
        self::assertSame('db.sql.query', $spans->all()[0]['op']);
    }

    public function testTheDbal3ConnectionTracesExec(): void
    {
        if (DbalCompat::execReturnsOnlyInt()) {
            self::markTestSkipped('DBAL 3: the middleware test above runs this connection.');
        }

        // DBAL 4 accepts the DBAL 3 signature too, so this run covers both connections.
        $inner = $this->createStub(DriverConnection::class);
        $inner->method('exec')->willReturn(3);
        $spans = new SpanBuffer();

        self::assertSame(3, (new Dbal3BeaconTracingConnection($inner, $spans, new BreadcrumbBuffer()))->exec('DELETE FROM demo'));
        self::assertCount(1, $spans->all());
    }

    public function testTheDbal4ConnectionReturnsAStringUnchanged(): void
    {
        if (DbalCompat::execReturnsOnlyInt()) {
            self::markTestSkipped('DBAL 3 cannot load the DBAL 4 connection.');
        }

        $inner = $this->createStub(DriverConnection::class);
        $inner->method('exec')->willReturn('18446744073709551615');
        $spans = new SpanBuffer();

        self::assertSame('18446744073709551615', (new Dbal4BeaconTracingConnection($inner, $spans, new BreadcrumbBuffer()))->exec('DELETE FROM demo'));
        self::assertCount(1, $spans->all());
    }
}
