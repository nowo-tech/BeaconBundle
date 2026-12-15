<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Dsn;

use DateTimeImmutable;
use Nowo\BeaconBundle\Bridge\HealthKit\BeaconDsnProbe;
use Nowo\BeaconBundle\Client\BeaconClientFactory;
use Nowo\BeaconBundle\Client\NullBeaconClient;
use Nowo\BeaconBundle\Client\ResolvingBeaconClient;
use Nowo\BeaconBundle\Command\TestConnectionCommand;
use Nowo\BeaconBundle\Connection\BeaconConnectionTester;
use Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Dsn\DsnCheck;
use Nowo\BeaconBundle\Dsn\DsnPolicy;
use Nowo\BeaconBundle\Dsn\DsnPolicyChecker;
use Nowo\BeaconBundle\Dsn\DsnPolicyReporter;
use Nowo\BeaconBundle\Messenger\RemoteRetry\RemoteRetryCredentials;
use Nowo\BeaconBundle\Tests\Fixtures\Credentials\CredentialsFixtures as F;
use Nowo\BeaconBundle\Tests\Fixtures\Credentials\InMemoryCredentialsStore;
use Nowo\HealthKitBundle\Probe\HealthStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function implode;
use function print_r;

/**
 * `nowo_beacon.dsn_policy` (1.28.0): every action (ignore / warn / fail) × state (missing / invalid) × mode (static /
 * credentials provider) × value (DSN / worker key), through the runtime path (client factory or remote-retry
 * credentials), the once-per-process line, `nowo:beacon:test --check-only` and the HealthKit probe.
 */
final class DsnPolicyMatrixTest extends TestCase
{
    /** Never printed: the invalid values below embed it. */
    private const SECRET_PART = 'fixture-secret-matrix';

    private const INVALID_DSN = 'https://pubMATRIX:' . self::SECRET_PART . '@beacon.example.invalid/not-a-project';

    private const INVALID_KEY = 'bwk_' . self::SECRET_PART . '!';

    /** @var list<string> */
    private array $lines = [];

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function matrix(): iterable
    {
        foreach (DsnPolicy::ACTIONS as $action) {
            foreach ([DsnCheck::MISSING, DsnCheck::INVALID] as $state) {
                foreach (['static', 'provider'] as $mode) {
                    foreach ([DsnCheck::SUBJECT_DSN, DsnCheck::SUBJECT_WORKER_KEY] as $subject) {
                        yield $action . ' ' . $state . ' ' . $mode . ' ' . $subject => [$action, $state, $mode, $subject];
                    }
                }
            }
        }
    }

    #[DataProvider('matrix')]
    public function testPolicy(string $action, string $state, string $mode, string $subject): void
    {
        $policy   = new DsnPolicy($action, $action);
        $reporter = $this->reporter($policy);
        $raw      = $state === DsnCheck::MISSING ? '' : ($subject === DsnCheck::SUBJECT_DSN ? self::INVALID_DSN : self::INVALID_KEY);
        $dsn      = $subject === DsnCheck::SUBJECT_DSN ? $raw : F::CONFIG_DSN;
        $key      = $subject === DsnCheck::SUBJECT_WORKER_KEY ? $raw : F::CONFIG_KEY;
        $resolver = $mode === 'provider'
            ? new BeaconCredentialsResolver(new BeaconDsnParser(), $dsn, $key, new InMemoryCredentialsStore(), 0, new MockClock(new DateTimeImmutable('2026-12-15T10:00:00+00:00')), null, [], $reporter)
            : null;
        $resolver?->arm();

        // Runtime path: never throws, Beacon off for that value, at most one line.
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 200]));
        if ($subject === DsnCheck::SUBJECT_DSN) {
            $factory = new BeaconClientFactory(new BeaconDsnParser(), $http, dsnPolicy: $reporter);
            $client  = $resolver instanceof BeaconCredentialsResolver
                ? $factory->createResolving($resolver, 'test', null, 'h', true, 1.0)
                : $factory->create(true, $dsn, 'test', null, 'h', true, 1.0);
            self::assertInstanceOf($resolver instanceof BeaconCredentialsResolver ? ResolvingBeaconClient::class : NullBeaconClient::class, $client);
            self::assertNull($client->captureMessage('one'));
            self::assertNull($client->captureMessage('two'));
            self::assertSame(0, $http->getRequestsCount());
        } else {
            $credentials = new RemoteRetryCredentials(new BeaconDsnParser(), $dsn, $key, $resolver, $reporter);
            self::assertNotNull($credentials->problem());
            self::assertNotNull($credentials->problem());
            self::assertNull($credentials->workerKey());
        }

        if ($action === DsnPolicy::IGNORE) {
            self::assertSame([], $this->lines);
        } else {
            self::assertCount(1, $this->lines, 'once per process');
            self::assertStringStartsWith('[nowo_beacon] ' . ($action === DsnPolicy::FAIL ? 'error' : 'warning') . ': ', $this->lines[0]);
            self::assertStringContainsString(' is ' . $state, $this->lines[0]);
            self::assertStringContainsString('nowo_beacon.dsn_policy.on_' . $state . ': ' . $action, $this->lines[0]);
            self::assertStringContainsString($subject === DsnCheck::SUBJECT_DSN ? 'BEACON_DSN' : 'BEACON_WORKER_KEY', $this->lines[0]);
        }

        // Checker, command and probe agree.
        $checker = new DsnPolicyChecker($policy, new BeaconDsnParser(), true, $dsn, $subject === DsnCheck::SUBJECT_WORKER_KEY, $key, $resolver);
        $checks  = $checker->checks();
        $check   = $checks[$subject === DsnCheck::SUBJECT_DSN ? 0 : 1];
        self::assertSame($subject, $check->subject);
        self::assertSame($state, $check->state);
        self::assertSame($action, $check->action);
        self::assertSame($action === DsnPolicy::FAIL, $checker->fails());

        $tester  = new BeaconConnectionTester(new BeaconDsnParser(), new MockHttpClient(), true, $dsn, credentials: $resolver);
        $command = new CommandTester(new TestConnectionCommand($tester, $checker));
        $exit    = $command->execute(['--check-only' => true]);
        $display = $command->getDisplay();
        self::assertSame($action === DsnPolicy::FAIL ? Command::FAILURE : Command::SUCCESS, $exit, $display);
        self::assertStringContainsString('is ' . $state, $display);

        $probe = (new BeaconDsnProbe($checker))->check(1.0);
        // Never error (owner 2026-12-15): degraded at worst, the action is in the data.
        self::assertSame($action === DsnPolicy::IGNORE ? HealthStatus::Ok : HealthStatus::Degraded, $probe->status);
        self::assertSame($state, $probe->data[$subject]);
        self::assertSame($action, $probe->data[$subject . '_action']);

        $everything = implode("\n", $this->lines) . $display . $probe->message . print_r($probe->data, true) . print_r($checks, true) . print_r($checker, true);
        self::assertStringNotContainsString(self::SECRET_PART, $everything);
        self::assertStringNotContainsString('pubMATRIX', $everything);
    }

    private function reporter(DsnPolicy $policy): DsnPolicyReporter
    {
        return new DsnPolicyReporter($policy, function (string $line): void {
            $this->lines[] = $line;
        });
    }
}
