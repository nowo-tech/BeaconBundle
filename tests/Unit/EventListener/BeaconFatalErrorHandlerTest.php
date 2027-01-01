<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\EventListener;

use Nowo\BeaconBundle\Client\BeaconClientInterface;
use Nowo\BeaconBundle\Client\NullBeaconClient;
use Nowo\BeaconBundle\EventListener\BeaconFatalErrorHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WeakReference;

use function dirname;
use function escapeshellarg;
use function gc_collect_cycles;
use function shell_exec;

use const PHP_BINARY;

final class BeaconFatalErrorHandlerTest extends TestCase
{
    public function testRegisterRegistersTheShutdownFunctionOnceAndTracksTheLatestHandler(): void
    {
        $first  = new BeaconFatalErrorHandler(new NullBeaconClient(), true);
        $second = new BeaconFatalErrorHandler(new NullBeaconClient(), true);
        $first->register();
        $second->register();

        self::assertTrue((new ReflectionProperty(BeaconFatalErrorHandler::class, 'shutdownFunctionRegistered'))->getValue());
        self::assertSame($second, $this->active());

        $first->unregister();
        self::assertSame($second, $this->active(), 'a handler that is no longer active leaves the active one alone');

        $second->unregister();
        $second->unregister();
        self::assertNull($this->active());
    }

    public function testDispatchShutdownForwardsToTheActiveHandler(): void
    {
        $client = $this->createMock(BeaconClientInterface::class);
        $client->expects(self::once())->method('isEnabled')->willReturn(false);

        $handler = new BeaconFatalErrorHandler($client, true);
        $handler->register();
        BeaconFatalErrorHandler::dispatchShutdown();

        $handler->unregister();
        BeaconFatalErrorHandler::dispatchShutdown();
    }

    /**
     * 1.31: the guard of an interrupted send must not swallow the report of the fatal error that interrupted it.
     */
    #[DataProvider('interruptedCalls')]
    public function testAFatalErrorDuringASendIsReportedByTheRealShutdown(string $where): void
    {
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/Fixtures/fatal-during-send.php') . ' ' . $where . ' 2>/dev/null');

        self::assertSame("sent fatal\n", $output);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function interruptedCalls(): iterable
    {
        yield 'HTTP request' => ['send'];
        yield 'cache call of the pause' => ['cache'];
    }

    public function testUnregisteredHandlerIsFreed(): void
    {
        $handler = new BeaconFatalErrorHandler(new NullBeaconClient(), true);
        $handler->register();
        $handler->unregister();
        $reference = WeakReference::create($handler);
        unset($handler);
        gc_collect_cycles();

        self::assertNull($reference->get());
    }

    private function active(): ?BeaconFatalErrorHandler
    {
        $value = (new ReflectionProperty(BeaconFatalErrorHandler::class, 'active'))->getValue();

        return $value instanceof BeaconFatalErrorHandler ? $value : null;
    }
}
