<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Integration;

use Nowo\BeaconBundle\Client\BeaconClientInterface;
use Nowo\BeaconBundle\Envelope\EnvelopePause;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessage;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessageHandler;
use Nowo\BeaconBundle\Tests\Fixtures\OutageKernel\FakeBeacon;
use Nowo\BeaconBundle\Tests\Fixtures\OutageKernel\OutageKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function bin2hex;
use function count;
use function microtime;
use function random_bytes;

/**
 * `transport.pause` in booted kernels. Two kernels of one name are two processes of a host: they share only the
 * filesystem pool behind `cache.app` (and the compiled container).
 */
#[CoversClass(EnvelopePause::class)]
final class EnvelopePauseIntegrationTest extends TestCase
{
    /** @var list<OutageKernel> */
    private array $kernels = [];

    private string $name;

    protected function setUp(): void
    {
        FakeBeacon::reset();
        $this->name = bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach ($this->kernels as $kernel) {
            $kernel->shutdown();
        }

        (new Filesystem())->remove(OutageKernel::baseDir() . '/' . $this->name);
        FakeBeacon::reset();
    }

    /**
     * @param array<string, mixed> $beacon
     */
    private function process(array $beacon = [], bool $failingCache = false): OutageKernel
    {
        $kernel = new OutageKernel($this->name, $beacon, $failingCache);
        $kernel->boot();

        return $this->kernels[] = $kernel;
    }

    private function capture(OutageKernel $kernel, int $times): int
    {
        $client = $kernel->getContainer()->get(BeaconClientInterface::class);
        self::assertInstanceOf(BeaconClientInterface::class, $client);
        for ($i = 0; $i < $times; ++$i) {
            $client->captureMessage('message ' . $i);
        }

        return count(FakeBeacon::$requests);
    }

    private function consume(OutageKernel $kernel, int $times): int
    {
        $handler = $kernel->getContainer()->get(SendBeaconEnvelopeMessageHandler::class);
        self::assertInstanceOf(SendBeaconEnvelopeMessageHandler::class, $handler);
        for ($i = 0; $i < $times; ++$i) {
            $handler(new SendBeaconEnvelopeMessage("envelope\n"));
        }

        return count(FakeBeacon::$requests);
    }

    public function testTwoProcessesShareThePauseOfADeadServer(): void
    {
        FakeBeacon::$status = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)

        self::assertSame(3, $this->capture($this->process(), 5), 'three refused connections in a row');
        self::assertSame(3, $this->capture($this->process(), 5), 'the second process opens no request');
        self::assertSame(1, FakeBeacon::$compilations);
    }

    public function testMessengerConsumersShareItTooAndNeverWaitForALongRetryAfter(): void
    {
        FakeBeacon::$status  = 503; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        FakeBeacon::$headers = ['Retry-After: 120']; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        $beacon              = ['transport' => ['mode' => 'messenger']];
        $start               = microtime(true);

        self::assertSame(3, $this->consume($this->process($beacon), 5));
        self::assertSame(3, $this->consume($this->process($beacon), 5));
        self::assertSame(3, $this->capture($this->process($beacon), 5), 'a queued Envelope is dropped by its handler');
        self::assertLessThan(5.0, microtime(true) - $start, 'three boots, no wait');
    }

    public function testOneEnvelopeThatTheServerAnswersWith500DoesNotEmptyTheQueueOfAConsumer(): void
    {
        $beacon = ['transport' => ['mode' => 'messenger', 'retry' => ['max_retries' => 0]]];

        FakeBeacon::$status = 500; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        self::assertSame(1, $this->consume($this->process($beacon), 1));
        FakeBeacon::$status = 202; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        self::assertSame(11, $this->consume($this->process($beacon), 10));

        FakeBeacon::$status = 500; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        self::assertSame(12, $this->consume($this->process($beacon), 1));
        self::assertSame(14, $this->consume($this->process($beacon), 5), 'the third failure in a row, whatever the process');
    }

    public function testThePoolOfThePauseCanBeChosen(): void
    {
        $kernel             = $this->process(['transport' => ['pause' => ['cache' => 'cache.system']]], true);
        FakeBeacon::$status = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)

        self::assertSame(3, $this->capture($kernel, 5), 'cache.app fails, the chosen pool does not');
    }

    public function testTurnedOffEveryEnvelopeOpensItsRequest(): void
    {
        FakeBeacon::$status = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)

        $kernel = $this->process(['transport' => ['pause' => false]]);

        self::assertSame(5, $this->capture($kernel, 5));
    }

    public function testACacheFailureForwardedToBeaconNeverLoops(): void
    {
        foreach (['sync', 'messenger'] as $mode) {
            FakeBeacon::$requests = []; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
            $this->name .= $mode;
            $kernel = $this->process(['transport' => ['mode' => $mode]], true);

            self::assertSame(2, $this->capture($kernel, 2), $mode . ': only the captured messages');
            FakeBeacon::$status = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
            self::assertSame(4, $this->capture($kernel, 2), $mode . ': without a cache there is no pause');
            FakeBeacon::$status = 202; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
            $kernel->shutdown();
            (new Filesystem())->remove(OutageKernel::baseDir() . '/' . $this->name);
        }
    }
}
