<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Instrumentation;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Nowo\Beacon\Breadcrumb\BreadcrumbBuffer as CoreBreadcrumbBuffer;
use Nowo\Beacon\Span\SpanBuffer as CoreSpanBuffer;
use Nowo\BeaconBundle\Breadcrumb\BreadcrumbBuffer;

use function microtime;
use function round;

/**
 * Connection of {@see DoctrineSqlMiddleware}; `exec()` is in {@see Dbal3BeaconTracingConnection} and
 * {@see Dbal4BeaconTracingConnection}, whose signatures differ.
 *
 * @internal
 */
abstract class BeaconTracingConnection extends AbstractConnectionMiddleware
{
    public function __construct(
        DriverConnection $connection,
        private readonly CoreSpanBuffer|SpanBuffer $spanBuffer,
        private readonly CoreBreadcrumbBuffer|BreadcrumbBuffer $breadcrumbBuffer,
    ) {
        parent::__construct($connection);
    }

    public function query(string $sql): Result
    {
        return $this->trace($sql, fn (): Result => parent::query($sql));
    }

    public function prepare(string $sql): Statement
    {
        // @igor-ignore - Not shared worker service state.
        $this->breadcrumbBuffer->add(
            SqlNormalizer::normalize($sql),
            'db.query',
            'info',
            ['op' => 'db.sql.prepare'],
            'query',
        );

        return parent::prepare($sql);
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    protected function trace(string $sql, callable $callback): mixed
    {
        $start       = microtime(true);
        $description = SqlNormalizer::normalize($sql);

        try {
            return $callback();
        } finally {
            $end = microtime(true);
            // @igor-ignore - Not shared worker service state.
            $this->spanBuffer->add('db.sql.query', $description, $start, $end);
            // @igor-ignore - Not shared worker service state.
            $this->breadcrumbBuffer->add(
                $description,
                'db.query',
                'info',
                [
                    'op'       => 'db.sql.query',
                    'duration' => round(($end - $start) * 1000, 2),
                ],
                'query',
            );
        }
    }
}
