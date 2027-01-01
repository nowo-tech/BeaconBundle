<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Command;

use Nowo\BeaconBundle\Client\BeaconClient;
use Nowo\BeaconBundle\Client\NullBeaconClient;
use Nowo\BeaconBundle\Command\DeployCommand;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Envelope\EnvelopeBuilder;
use Nowo\BeaconBundle\Envelope\EnvelopeTransportInterface;
use Nowo\BeaconBundle\Tests\Fixtures\RecordingBeaconClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class DeployCommandTest extends TestCase
{
    public function testSendsDeployWithOptionsOrConfiguredDefaults(): void
    {
        $client = new RecordingBeaconClient();
        $tester = new CommandTester(new DeployCommand($client, ' 1.0.0 ', 'prod'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Deploy of 1.0.0 handed over, not confirmed', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute([
            '--release'     => '2.0.0',
            '--environment' => 'staging',
            '--commit'      => 'abc123',
            '--url'         => 'https://ci.example.com/1',
            '--name'        => '  ',
        ]));

        self::assertSame([
            ['release' => '1.0.0', 'environment' => 'prod', 'commit' => null, 'url' => null, 'name' => null],
            ['release' => '2.0.0', 'environment' => 'staging', 'commit' => 'abc123', 'url' => 'https://ci.example.com/1', 'name' => null],
        ], $client->deploys);
    }

    /**
     * The queue is down: the client drops the Envelope instead of throwing (1.31), so the exit code has to say it.
     */
    public function testADroppedEnvelopeFailsTheCommand(): void
    {
        $transport = $this->createStub(EnvelopeTransportInterface::class);
        $transport->method('getDsn')->willReturn((new BeaconDsnParser())->parse('https://pubkey:fixture-secret@beacon.example.test/5'));
        $transport->method('send')->willThrowException(new RuntimeException('queue down'));
        $tester = new CommandTester(new DeployCommand(new BeaconClient($transport, new EnvelopeBuilder('test')), '1.0.0'));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Deploy of 1.0.0 not sent', $tester->getDisplay());
    }

    public function testFailsWithoutReleaseAndSkipsWhenDisabled(): void
    {
        $noRelease = new CommandTester(new DeployCommand(new RecordingBeaconClient()));
        self::assertSame(Command::FAILURE, $noRelease->execute([]));

        $disabled = new CommandTester(new DeployCommand(new NullBeaconClient(), '1.0.0'));
        self::assertSame(Command::SUCCESS, $disabled->execute([]));
        self::assertStringContainsString('deploy not sent', $disabled->getDisplay());
    }
}
