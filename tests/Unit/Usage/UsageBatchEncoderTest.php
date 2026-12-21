<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage;

use DateTimeImmutable;
use Nowo\BeaconBundle\Tests\Fixtures\Usage\BeaconUsageRules;
use Nowo\BeaconBundle\Usage\UsageBatch;
use Nowo\BeaconBundle\Usage\UsageBatchEncoder;
use Nowo\BeaconBundle\Usage\UsageWindow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function count;
use function hash;
use function json_decode;
use function preg_match;
use function str_pad;
use function str_repeat;
use function strlen;

use const JSON_THROW_ON_ERROR;
use const STR_PAD_LEFT;

#[CoversClass(UsageBatchEncoder::class)]
#[CoversClass(UsageBatch::class)]
final class UsageBatchEncoderTest extends TestCase
{
    /** 2026-12-21T10:00:00Z */
    private const HOUR = 1797847200;

    private int $ids = 0;

    private function encoder(int $maxBytes = UsageBatchEncoder::MAX_BODY_BYTES): UsageBatchEncoder
    {
        return new UsageBatchEncoder(fn (): string => 'batch-' . str_pad((string) ++$this->ids, 4, '0', STR_PAD_LEFT), $maxBytes);
    }

    private static function token(string $seed): string
    {
        return hash('sha256', $seed, true);
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . (self::HOUR + 1800));
    }

    public function testBuildsPayloadVersionOne(): void
    {
        $window = new UsageWindow([
            self::HOUR - 3600 => ['home' => [5, 0, 0, []]],
            self::HOUR        => ['invoice_show' => [2, 3, 1, [self::token('a')]], 'a/b' => [0, 1, 0, []]],
        ], 4, 7);

        $batches = $this->encoder()->encode($window, self::HOUR - 7200);
        self::assertCount(1, $batches);
        $token = UsageBatchEncoder::token(self::token('a'));
        self::assertSame(
            '{"version":1,"batch_id":"batch-0001","hours":['
            . '{"hour":"2026-12-21T09:00:00Z","routes":[{"route":"home","ok":5,"client_error":0,"server_error":0}]},'
            . '{"hour":"2026-12-21T10:00:00Z","routes":[{"route":"invoice_show","ok":2,"client_error":3,"server_error":1,"people":["' . $token . '"]},'
            . '{"route":"a/b","ok":0,"client_error":1,"server_error":0}]}],'
            . '"dropped":{"requests":4,"tokens":7}}',
            $batches[0]->body,
        );
        self::assertSame('batch-0001', $batches[0]->id);
        self::assertSame(self::HOUR - 3600, $batches[0]->oldestHour);
        self::assertSame(1, $batches[0]->tokens);
        self::assertSame(['id' => 'batch-0001', 'tokens' => 1, 'attempts' => 0], $batches[0]->__debugInfo());
        self::assertSame(['entries' => 3, 'tokens' => 1, 'dropped_requests' => 4, 'dropped_tokens' => 7], BeaconUsageRules::check($batches[0]->body, self::now()));
    }

    public function testNumericRouteNamesStayStrings(): void
    {
        $batches = $this->encoder()->encode(new UsageWindow([self::HOUR => ['404' => [1, 0, 0, []]]], 0, 0), 0);

        self::assertStringContainsString('"route":"404"', $batches[0]->body);
        BeaconUsageRules::check($batches[0]->body, self::now());
    }

    public function testHoursBeaconWouldRefuseAsTooOldAreLeftOut(): void
    {
        $window = new UsageWindow([self::HOUR - 7200 => ['old' => [1, 0, 0, []]], self::HOUR => ['new' => [1, 0, 0, []]]], 0, 0);

        $batches = $this->encoder()->encode($window, self::HOUR - 3600);
        self::assertCount(1, $batches);
        self::assertStringNotContainsString('"old"', $batches[0]->body);
        self::assertSame([], $this->encoder()->encode($window, self::HOUR + 3600), 'nothing left: nothing to send, dropped counts included');
        self::assertSame([], $this->encoder()->encode(new UsageWindow([], 0, 0), 0));
    }

    public function testTheDefaultBatchIdIsRandomAndValid(): void
    {
        $encoder = new UsageBatchEncoder();
        $window  = new UsageWindow([self::HOUR => ['home' => [1, 0, 0, []]]], 0, 0);
        $first   = $encoder->encode($window, 0)[0]->id;
        $second  = $encoder->encode($window, 0)[0]->id;

        self::assertSame(1, preg_match('/^[a-f0-9]{32}$/', $first));
        self::assertNotSame($first, $second);
    }

    public function testAFullWindowIsSplitIntoBatchesBeaconAccepts(): void
    {
        // 2000 routes of 191 characters over 4 hours and 20 000 people: far more than 512 KiB as one body.
        $hours  = [];
        $people = 0;
        for ($i = 0; $i < 2000; ++$i) {
            $hour   = self::HOUR - intdiv($i, 500) * 3600;
            $name   = str_pad('r' . $i, 191, 'x');
            $tokens = [];
            for ($t = 0; $t < 10; ++$t) {
                $tokens[] = self::token($i . '-' . $t);
            }

            $people += 10;
            $hours[$hour][$name] = [12, 1, 2, $tokens];
        }

        ksort($hours);
        $window  = new UsageWindow($hours, 3, 9);
        $batches = $this->encoder()->encode($window, self::HOUR - 47 * 3600);

        self::assertGreaterThan(1, count($batches));
        $this->assertSameTotals($window, $batches);
        self::assertSame(20000, $people);
    }

    public function testOneRouteWithMorePeopleThanOneBodyHoldsIsSplitWithOkDivided(): void
    {
        $tokens = [];
        for ($t = 0; $t < 20000; ++$t) {
            $tokens[] = self::token('p' . $t);
        }

        $window  = new UsageWindow([self::HOUR => ['dashboard' => [25000, 4, 5, $tokens], 'home' => [1, 0, 0, []]]], 0, 0);
        $batches = $this->encoder()->encode($window, 0);

        self::assertGreaterThan(1, count($batches));
        $this->assertSameTotals($window, $batches);
    }

    public function testHoursThatHaveNotStartedAreNeverSent(): void
    {
        $window  = new UsageWindow([self::HOUR => ['now' => [1, 0, 0, []]], self::HOUR + 3600 => ['ahead' => [1, 0, 0, []]]], 0, 0);
        $batches = $this->encoder()->encode($window, 0, self::HOUR);

        self::assertCount(1, $batches);
        self::assertStringContainsString('"now"', $batches[0]->body);
        self::assertStringNotContainsString('"ahead"', $batches[0]->body);
    }

    public function testTheBodyBudgetLeavesMarginUnderBeaconsLimit(): void
    {
        $routes = [];
        for ($i = 0; $i < 500; ++$i) {
            $people = [];
            for ($p = 0; $p < 40; ++$p) {
                $people[] = self::token($i . '-' . $p);
            }

            $routes[str_repeat('r', 150) . $i] = [40, 0, 0, $people];
        }

        foreach ((new UsageBatchEncoder())->encode(new UsageWindow([self::HOUR => $routes], 0, 0), 0) as $batch) {
            self::assertLessThanOrEqual(UsageBatchEncoder::MAX_BODY_BYTES, strlen($batch->body));
        }
    }

    public function testABatchSurvivesTheSpoolForm(): void
    {
        $batch = $this->encoder()->encode(new UsageWindow([self::HOUR => ['home' => [1, 0, 0, [self::token('a')]]]], 0, 0), 0)[0]->attempted();
        $again = UsageBatch::fromArray($batch->toArray());

        self::assertEquals($batch, $again);
        self::assertNull(UsageBatch::fromArray('x'));
        self::assertNull(UsageBatch::fromArray(['id' => 'short'] + $batch->toArray()));
        self::assertNull(UsageBatch::fromArray(['body' => ''] + $batch->toArray()));
        self::assertNull(UsageBatch::fromArray(['attempts' => '1'] + $batch->toArray()));
    }

    public function testAttemptedKeepsTheBatchIdAndBody(): void
    {
        $batch = $this->encoder()->encode(new UsageWindow([self::HOUR => ['home' => [1, 0, 0, []]]], 0, 0), 0)[0];
        $again = $batch->attempted()->attempted();

        self::assertSame($batch->id, $again->id);
        self::assertSame($batch->body, $again->body);
        self::assertSame(2, $again->attempts);
    }

    /**
     * Every batch passes Beacon's rules, `dropped` rides only in the last one, and the batches add up to the window.
     *
     * @param list<UsageBatch> $batches
     */
    private function assertSameTotals(UsageWindow $window, array $batches): void
    {
        $counts = [];
        $tokens = [];
        $last   = count($batches) - 1;
        foreach ($batches as $index => $batch) {
            self::assertLessThanOrEqual(BeaconUsageRules::MAX_BYTES, strlen($batch->body));
            $checked = BeaconUsageRules::check($batch->body, self::now());
            self::assertSame($index === $last ? $window->droppedRequests : 0, $checked['dropped_requests']);
            self::assertSame($index === $last ? $window->droppedTokens : 0, $checked['dropped_tokens']);

            /** @var array{hours: list<array{hour: string, routes: list<array{route: string, ok: int, client_error: int, server_error: int, people?: list<string>}>}>} $payload */
            $payload = json_decode($batch->body, true, 8, JSON_THROW_ON_ERROR);
            $seen    = [];
            foreach ($payload['hours'] as $hour) {
                foreach ($hour['routes'] as $route) {
                    $key = $hour['hour'] . ' ' . $route['route'];
                    self::assertArrayNotHasKey($key, $seen, 'one entry per route and hour in a batch');
                    $seen[$key] = true;
                    $counts[$key] ??= [0, 0, 0];
                    $counts[$key][0] += $route['ok'];
                    $counts[$key][1] += $route['client_error'];
                    $counts[$key][2] += $route['server_error'];
                    foreach ($route['people'] ?? [] as $token) {
                        $tokens[$key][$token] = true;
                    }
                }
            }
        }

        $expectedCounts = [];
        $expectedTokens = [];
        foreach ($window->hours as $hour => $routes) {
            foreach ($routes as $route => [$ok, $clientError, $serverError, $people]) {
                $key                  = gmdate('Y-m-d\TH:00:00\Z', $hour) . ' ' . $route;
                $expectedCounts[$key] = [$ok, $clientError, $serverError];
                foreach ($people as $raw) {
                    $expectedTokens[$key][UsageBatchEncoder::token($raw)] = true;
                }
            }
        }

        self::assertEquals($expectedCounts, $counts);
        self::assertEquals($expectedTokens, $tokens);
    }
}
