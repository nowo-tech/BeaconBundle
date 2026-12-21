<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage\Spool;

use Nowo\BeaconBundle\Usage\Spool\SpoolLines;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageBatchEncoder;
use Nowo\BeaconBundle\Usage\UsageWindow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function hash;
use function implode;
use function str_repeat;

#[CoversClass(SpoolLines::class)]
final class SpoolLinesTest extends TestCase
{
    private const HOUR = 1797847200;

    public function testAWindowSurvivesTheSpoolForm(): void
    {
        $a      = hash('sha256', 'a', true);
        $window = new UsageWindow([self::HOUR => ['home' => [2, 1, 0, [$a]], '404' => [0, 1, 0, []]]], 3, 4);
        $text   = SpoolLines::encode($window);

        self::assertStringContainsString(UsageBatchEncoder::token($a), $text);
        self::assertStringNotContainsString($a, $text);
        $aggregator = new UsageAggregator();
        SpoolLines::read($text, $aggregator);
        self::assertEquals($window, $aggregator->drain());
        self::assertSame([7, 5], SpoolLines::totals($window));
        self::assertSame('', SpoolLines::encode(new UsageWindow([], 0, 0)));
    }

    public function testEveryValueIsValidatedOnRead(): void
    {
        $token = UsageBatchEncoder::token(hash('sha256', 'a', true));
        $lines = [
            'not json',
            '"a string"',
            '{"0":1}',
            '["dropped",-1,0]',
            '["dropped",1,"2"]',
            '[1797847201,"home",1,0,0,[]]',
            '[-3600,"home",1,0,0,[]]',
            '["1797847200","home",1,0,0,[]]',
            '[1797847200,7,1,0,0,[]]',
            '[1797847200,"home",-1,0,0,[]]',
            '[1797847200,"home",1,"0",0,[]]',
            '[1797847200,"home",1,0,99999999999,[]]',
            '[1797847200,"home",0,0,0,["' . $token . '"]]',
            '[1797847200,"home",1,0,0,"x"]',
            '[1797847200,"home",1,0,0,{"a":"' . $token . '"}]',
            '[1797847200,"home",1,0,0,[7]]',
            '[1797847200,"home",1,0,0,["' . str_repeat('A', 42) . '="]]',
            '[1797847200,"home",1,0,0]',
            '',
            '[1797847200,"home",1,0,0,["' . $token . '"]]',
            '["dropped",2,3]',
        ];
        $aggregator = new UsageAggregator();
        SpoolLines::read(implode("\n", $lines), $aggregator);

        $window = $aggregator->drain();
        self::assertSame([self::HOUR => ['home' => [1, 0, 0, [hash('sha256', 'a', true)]]]], $window->hours, 'only the two valid lines count');
        self::assertSame(2, $window->droppedRequests);
        self::assertSame(3, $window->droppedTokens);
        self::assertSame([], SpoolLines::tokens([]));
        self::assertNull(SpoolLines::tokens(null));
    }
}
