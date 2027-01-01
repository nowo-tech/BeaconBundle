<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Integration;

use Nowo\BeaconBundle\Client\BeaconClientInterface;
use Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver;
use Nowo\BeaconBundle\Tests\Fixtures\OutageKernel\FakeBeacon;
use Nowo\BeaconBundle\Tests\Fixtures\OutageKernel\WiringKernel;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

use function bin2hex;
use function count;
use function extension_loaded;
use function random_bytes;

/**
 * The container compiles, every command that may use the pause can be built, and the pause works exactly when it is
 * on: with and without a DSN, disabled, without the pause and with another pool, in several kinds of host application.
 */
#[CoversNothing]
final class PauseWiringMatrixTest extends TestCase
{
    private const DSN = 'https://pubkey:fixture-secret@beacon.example.invalid/7';

    private string $name;

    protected function setUp(): void
    {
        FakeBeacon::reset();
        $this->name                              = bin2hex(random_bytes(6));
        $_SERVER['NOWO_BEACON_MATRIX_DSN']       = self::DSN;
        $_SERVER['NOWO_BEACON_MATRIX_EMPTY_DSN'] = '';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['NOWO_BEACON_MATRIX_DSN'], $_SERVER['NOWO_BEACON_MATRIX_EMPTY_DSN']);
        (new Filesystem())->remove(WiringKernel::baseDir() . '/' . $this->name);
        FakeBeacon::reset();
    }

    /**
     * Configuration, Messenger, Monolog, Doctrine, requests of three captures against a server that answers 429, and
     * for some: DSN of the credentials provider, debug mode.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: bool, 2: bool, 3: bool, 4: int, 5?: string|null, 6?: bool}>
     */
    public static function applications(): iterable
    {
        $retry   = ['retry' => ['max_retries' => 0]];
        $configs = [
            'DSN'                       => [['dsn' => self::DSN, 'transport' => $retry], 1],
            'empty DSN'                 => [['dsn' => ''], 0],
            'no DSN'                    => [[], 0],
            'enabled: false'            => [['dsn' => self::DSN, 'enabled' => false], 0],
            'pause off'                 => [['dsn' => self::DSN, 'transport' => $retry + ['pause' => false]], 3],
            'pause off in the long way' => [['dsn' => self::DSN, 'transport' => $retry + ['pause' => ['enabled' => false]]], 3],
            'another pool'              => [['dsn' => self::DSN, 'transport' => $retry + ['pause' => ['cache' => 'cache.system']]], 1],
            'another pool, no DSN'      => [['transport' => ['pause' => ['cache' => 'cache.system']]], 0],
            'DSN from env'              => [['dsn' => '%env(NOWO_BEACON_MATRIX_DSN)%', 'transport' => $retry], 1],
            'DSN from env, empty'       => [['dsn' => '%env(NOWO_BEACON_MATRIX_EMPTY_DSN)%', 'transport' => $retry], 0],
            // The three start before the first answer is read.
            'async' => [['dsn' => self::DSN, 'transport' => $retry + ['mode' => 'async']], 3],
        ];
        $hosts = [
            'plain'     => [false, false, false],
            'Messenger' => [true, false, false],
            'Monolog'   => [false, true, false],
            'Doctrine'  => [false, false, true],
            'all'       => [true, true, true],
        ];
        foreach ($hosts as $host => $parts) {
            foreach ($configs as $name => [$config, $requests]) {
                yield $host . ', ' . $name => [$config, ...$parts, $requests];
            }

            // A DSN of the provider is used only for an allowed origin.
            $provider = ['credentials_provider' => WiringKernel::PROVIDER, 'credentials_allowed_origins' => ['https://beacon.example.invalid'], 'transport' => $retry];
            yield $host . ', DSN of a credentials provider' => [$provider, ...$parts, 1, self::DSN];
            yield $host . ', credentials provider without a DSN' => [$provider, ...$parts, 0, ''];
            yield $host . ', debug' => [['dsn' => self::DSN, 'transport' => $retry], ...$parts, 1, null, true];
            yield $host . ', debug, no DSN' => [[], ...$parts, 0, null, true];

            if ($parts[2]) {
                yield $host . ', pool on the DBAL connection' => [['dsn' => self::DSN, 'transport' => $retry + ['pause' => ['cache' => WiringKernel::DBAL_POOL]]], ...$parts, 1];
            }

            if ($parts[0]) {
                yield $host . ', Envelopes on the bus' => [['dsn' => self::DSN, 'transport' => $retry + ['mode' => 'messenger']], ...$parts, 1];
            }
        }
    }

    /**
     * @param array<string, mixed> $beacon
     */
    #[DataProvider('applications')]
    public function testTheApplicationCompilesAndPausesWhenItShould(array $beacon, bool $messenger, bool $monolog, bool $doctrine, int $requests, ?string $storedDsn = null, bool $debug = false): void
    {
        if ($doctrine && !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Needs pdo_sqlite.');
        }

        $kernel = new WiringKernel($this->name, $beacon, $messenger, $monolog, $doctrine, $storedDsn, $debug);
        $kernel->boot();

        try {
            // A real host arms the credentials provider on its first request, console command or worker start.
            if ($kernel->getContainer()->has(BeaconCredentialsResolver::class)) {
                $resolver = $kernel->getContainer()->get(BeaconCredentialsResolver::class);
                self::assertInstanceOf(BeaconCredentialsResolver::class, $resolver);
                $resolver->arm();
            }

            $client = $kernel->getContainer()->get(BeaconClientInterface::class);
            self::assertInstanceOf(BeaconClientInterface::class, $client);
            // 429 pauses at once; since 1.31.1 other failures only count (the third in a row pauses).
            FakeBeacon::$status = 429; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
            for ($i = 0; $i < 3; ++$i) {
                $client->captureMessage('message');
            }

            self::assertCount($requests, FakeBeacon::$requests, 'also no record of the pause became an Envelope');

            FakeBeacon::$status = 202; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
            $sends              = $requests > 0 ? 1 : 0;
            self::assertSame(0, $this->command($kernel, ['command' => 'nowo:beacon:test', '--check-only' => true], [0, 1]));
            self::assertSame($sends, $this->command($kernel, ['command' => 'nowo:beacon:deploy', '--release' => '1.0.0'], [0]));
            self::assertSame($sends, $this->command($kernel, ['command' => 'nowo:beacon:self-test', 'type' => 'captured-message'], [$sends === 1 ? 0 : 1]));
        } finally {
            $kernel->shutdown();
        }
    }

    /**
     * @param array<string, mixed> $input
     * @param list<int> $exitCodes
     *
     * @return int requests that the command opened
     */
    private function command(WiringKernel $kernel, array $input, array $exitCodes): int
    {
        $before      = count(FakeBeacon::$requests);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $output = new BufferedOutput();

        self::assertContains($application->run(new ArrayInput($input), $output), $exitCodes, $output->fetch());

        return count(FakeBeacon::$requests) - $before;
    }
}
