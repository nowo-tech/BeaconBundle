<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Metrics;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Nowo\BeaconBundle\Metrics\CountingConnection;
use Nowo\BeaconBundle\Metrics\CountingDriver;
use Nowo\BeaconBundle\Metrics\DoctrineQueryCountMiddleware;
use Nowo\BeaconBundle\Metrics\QueryCounter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DoctrineQueryCountMiddleware::class)]
#[CoversClass(CountingDriver::class)]
#[CoversClass(CountingConnection::class)]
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
}
