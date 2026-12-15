<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Dsn;

use DateTimeImmutable;
use Nowo\BeaconBundle\Command\TestConnectionCommand;
use Nowo\BeaconBundle\Connection\BeaconConnectionTester;
use Nowo\BeaconBundle\Credentials\BeaconCredentials;
use Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver;
use Nowo\BeaconBundle\DependencyInjection\NowoBeaconExtension;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Dsn\DsnPolicy;
use Nowo\BeaconBundle\Dsn\DsnPolicyChecker;
use Nowo\BeaconBundle\Envelope\EnvelopeTransportInterface;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Tests\Fixtures\Credentials\CredentialsFixtures as F;
use Nowo\BeaconBundle\Tests\Fixtures\Credentials\InMemoryCredentialsStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\MockHttpClient;

use function print_r;

/**
 * Audit ZKH (1.28.0): a key typed in the scheme position (the core parser echoes the scheme) never reaches any output;
 * the messenger sync transport is declared by its interface.
 */
final class DsnPolicyAuditTest extends TestCase
{
    private const KEY_AS_SCHEME = 'pubSCHEMEKEY';

    private const DSN = self::KEY_AS_SCHEME . '://pub:fixture-secret-audit@beacon.example.invalid/1';

    public function testTesterRealSendAndCheckOnlyWhenDisabledMaskTheScheme(): void
    {
        $send = (new BeaconConnectionTester(new BeaconDsnParser(), new MockHttpClient(), true, self::DSN))->test(false);
        self::assertFalse($send->isSuccess());
        self::assertStringContainsString('"***"', $send->getMessage());
        self::assertStringNotContainsString(self::KEY_AS_SCHEME, $send->getMessage());

        $command = new CommandTester(new TestConnectionCommand(
            new BeaconConnectionTester(new BeaconDsnParser(), new MockHttpClient(), false, self::DSN),
            new DsnPolicyChecker(new DsnPolicy(), new BeaconDsnParser(), false, self::DSN),
        ));
        self::assertSame(1, $command->execute(['--check-only' => true]));
        self::assertStringContainsString('Invalid Beacon DSN', $command->getDisplay());
        self::assertStringNotContainsString(self::KEY_AS_SCHEME, $command->getDisplay());
        self::assertStringNotContainsString('fixture-secret-audit', $command->getDisplay());
    }

    public function testPreviousDsnWarningMasksTheScheme(): void
    {
        $clock    = new MockClock(new DateTimeImmutable('2026-12-15T10:00:00+00:00'));
        $logger   = new ArrayLogger();
        $store    = new InMemoryCredentialsStore(new BeaconCredentials(F::DB_DSN, null, self::DSN, $clock->now()->modify('+1 day')));
        $resolver = new BeaconCredentialsResolver(new BeaconDsnParser(), F::CONFIG_DSN, '', $store, 0, $clock, $logger);
        $resolver->arm();
        $resolver->resolve();

        $logged = print_r($logger, true);
        self::assertStringContainsString('previous Beacon DSN is invalid', $logged);
        self::assertStringNotContainsString(self::KEY_AS_SCHEME, $logged);
    }

    public function testMessengerSyncTransportIsDeclaredByItsInterface(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        (new NowoBeaconExtension())->load([['dsn' => '%env(default::BEACON_DSN)%', 'transport' => ['mode' => 'messenger']]], $container);

        self::assertSame(EnvelopeTransportInterface::class, $container->getDefinition('nowo.beacon.sync_transport')->getClass());
    }
}
