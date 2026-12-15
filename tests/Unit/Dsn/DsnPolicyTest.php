<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Dsn;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\BeaconBundle\Bridge\HealthKit\BeaconDsnProbe;
use Nowo\BeaconBundle\Client\BeaconClientFactory;
use Nowo\BeaconBundle\Command\TestConnectionCommand;
use Nowo\BeaconBundle\Connection\BeaconConnectionTester;
use Nowo\BeaconBundle\Credentials\BeaconCredentials;
use Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver;
use Nowo\BeaconBundle\Credentials\ResolvedBeaconCredentials;
use Nowo\BeaconBundle\DependencyInjection\Configuration;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Dsn\DsnCheck;
use Nowo\BeaconBundle\Dsn\DsnPolicy;
use Nowo\BeaconBundle\Dsn\DsnPolicyChecker;
use Nowo\BeaconBundle\Dsn\DsnPolicyReporter;
use Nowo\BeaconBundle\Messenger\RemoteRetry\WorkerKey;
use Nowo\BeaconBundle\Tests\Fixtures\Credentials\CredentialsFixtures as F;
use Nowo\BeaconBundle\Tests\Fixtures\Credentials\InMemoryCredentialsStore;
use Nowo\HealthKitBundle\Probe\HealthStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\Service\ResetInterface;

use function class_implements;
use function file_get_contents;
use function ini_get;
use function ini_set;
use function is_string;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class DsnPolicyTest extends TestCase
{
    /** @var list<string> */
    private array $lines = [];

    public function testDefaultsAreBackwardCompatible(): void
    {
        $policy = new DsnPolicy();

        self::assertSame(DsnPolicy::IGNORE, $policy->onMissing);
        self::assertSame(DsnPolicy::WARN, $policy->onInvalid);
        self::assertSame(DsnPolicy::IGNORE, $policy->actionFor(DsnCheck::OK));
        self::assertSame(DsnPolicy::IGNORE, $policy->actionFor(DsnCheck::MISSING));
        self::assertSame(DsnPolicy::WARN, $policy->actionFor(DsnCheck::INVALID));
    }

    public function testUnknownActionsAreRefused(): void
    {
        try {
            new DsnPolicy('loud');
            self::fail('on_missing must be validated.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('dsn_policy.on_missing', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('dsn_policy.on_invalid');
        new DsnPolicy(DsnPolicy::WARN, 'abort');
    }

    public function testValueChecks(): void
    {
        $policy = new DsnPolicy(DsnPolicy::FAIL, DsnPolicy::FAIL);
        $parser = new BeaconDsnParser();

        self::assertSame(DsnCheck::MISSING, $policy->dsnCheck(null, $parser)->state);
        self::assertSame(DsnCheck::MISSING, $policy->dsnCheck("  \n", $parser)->state);
        $ok = $policy->dsnCheck(' ' . F::CONFIG_DSN . ' ', $parser);
        self::assertSame(DsnCheck::OK, $ok->state);
        self::assertNull($ok->reason);
        self::assertFalse($ok->fails());
        self::assertFalse($ok->isReported());

        self::assertSame(DsnCheck::MISSING, $policy->workerKeyCheck(null)->state);
        self::assertSame(DsnCheck::OK, $policy->workerKeyCheck(F::CONFIG_KEY)->state);
        $invalid = $policy->workerKeyCheck('bwk_short');
        self::assertSame(DsnCheck::INVALID, $invalid->state);
        self::assertSame(DsnCheck::INVALID_WORKER_KEY_REASON, $invalid->reason);
        self::assertTrue($invalid->fails());
    }

    public function testReasonsNeverEchoTheValue(): void
    {
        $policy = new DsnPolicy();
        $parser = new BeaconDsnParser();

        // The core parser quotes the scheme it refuses, which may be anything the operator typed.
        $schemeLeak = $policy->dsnCheck('pubSCHEME://pub:fixture-secret-scheme@beacon.example.invalid/1', $parser);
        self::assertSame(DsnCheck::INVALID, $schemeLeak->state);
        self::assertSame('Unsupported DSN scheme "***". Use http or https.', $schemeLeak->reason);
        self::assertSame(DsnCheck::GENERIC_DSN_REASON, $policy->dsnCheck('pubNOSCHEME:fixture-secret-scheme@beacon.example.invalid/1', $parser)->reason);

        self::assertSame('Unsupported DSN scheme "***". Use http or https.', DsnPolicy::safeReason('Unsupported DSN scheme "ftp". Use http or https.', 'ftp://a:b@c/1'));
        self::assertSame(DsnCheck::GENERIC_DSN_REASON, DsnPolicy::safeReason('Bad value fixture-secret-raw here', 'https://pub:fixture-secret-raw@host/1'));
        self::assertSame('DSN project id must be a positive integer.', DsnPolicy::safeReason('DSN project id must be a positive integer.', 'https://pub:fixture-secret-raw@host/x'));
    }

    public function testCheckDescriptions(): void
    {
        $ok = new DsnCheck(DsnCheck::SUBJECT_DSN, DsnCheck::OK, DsnPolicy::IGNORE);
        self::assertSame('Beacon DSN (BEACON_DSN) is valid.', $ok->describe());
        self::assertFalse($ok->isProblem());

        $key = new DsnCheck(DsnCheck::SUBJECT_WORKER_KEY, DsnCheck::MISSING, DsnPolicy::WARN);
        self::assertSame('Beacon worker key (BEACON_WORKER_KEY) is missing: remote Messenger commands are not polled. nowo_beacon.dsn_policy.on_missing: warn.', $key->describe());

        $dsn = new DsnCheck(DsnCheck::SUBJECT_DSN, DsnCheck::INVALID, DsnPolicy::FAIL, 'bad port');
        self::assertSame('Beacon DSN (BEACON_DSN) is invalid (bad port): Beacon reporting is off (null client). nowo_beacon.dsn_policy.on_invalid: fail.', $dsn->describe());

        self::assertSame(DsnCheck::INVALID, (new DsnPolicy())->checkFor(DsnCheck::SUBJECT_DSN, DsnCheck::INVALID, 'r')->state);
        self::assertNull((new DsnPolicy())->checkFor(DsnCheck::SUBJECT_DSN, DsnCheck::OK, 'ignored')->reason);
    }

    public function testReporterWritesOncePerProblemToTheErrorLog(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'beacon-dsn-policy');
        self::assertIsString($file);
        $previous = ini_get('error_log');
        ini_set('error_log', $file);

        try {
            $reporter = new DsnPolicyReporter(new DsnPolicy(DsnPolicy::WARN, DsnPolicy::FAIL));
            self::assertSame(DsnPolicy::WARN, $reporter->policy()->onMissing);
            $missing = $reporter->policy()->dsnCheck('', new BeaconDsnParser());
            $invalid = $reporter->policy()->dsnCheck('https://pub:fixture-secret-log@beacon.example.invalid/x', new BeaconDsnParser());
            $valid   = $reporter->policy()->dsnCheck(F::CONFIG_DSN, new BeaconDsnParser());
            for ($i = 0; $i < 3; ++$i) {
                $reporter->report($missing);
                $reporter->report($invalid);
                $reporter->report($valid);
            }
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
        }

        $log = (string) file_get_contents($file);
        unlink($file);
        self::assertSame(1, substr_count($log, '[nowo_beacon] warning: Beacon DSN (BEACON_DSN) is missing'));
        self::assertSame(1, substr_count($log, '[nowo_beacon] error: Beacon DSN (BEACON_DSN) is invalid'));
        self::assertStringNotContainsString('fixture-secret-log', $log);
    }

    public function testReporterIsNeverResetBetweenRequests(): void
    {
        // Once per process by design (worker mode): not a ResetInterface, so the services resetter never clears it.
        self::assertArrayNotHasKey(ResetInterface::class, class_implements(DsnPolicyReporter::class) ?: []);

        $reporter = $this->reporter(new DsnPolicy(DsnPolicy::WARN));
        $factory  = new BeaconClientFactory(new BeaconDsnParser(), new MockHttpClient(), dsnPolicy: $reporter);
        for ($request = 0; $request < 5; ++$request) {
            $factory->create(true, '', 'prod', null, 'h', true, 1.0);
        }

        self::assertCount(1, $this->lines);
    }

    public function testFactoryReportsNothingWhenDisabled(): void
    {
        $factory = new BeaconClientFactory(new BeaconDsnParser(), new MockHttpClient(), dsnPolicy: $this->reporter(new DsnPolicy(DsnPolicy::FAIL, DsnPolicy::FAIL)));
        $factory->create(false, 'not a dsn', 'prod', null, 'h', true, 1.0);

        self::assertSame([], $this->lines);
    }

    public function testCheckerWhenDisabledOrWithoutRemoteRetry(): void
    {
        $policy   = new DsnPolicy(DsnPolicy::FAIL, DsnPolicy::FAIL);
        $disabled = new DsnPolicyChecker($policy, new BeaconDsnParser(), false, '', true, '');
        self::assertFalse($disabled->isEnabled());
        self::assertSame([], $disabled->checks());
        self::assertFalse($disabled->fails());

        $dsnOnly = new DsnPolicyChecker($policy, new BeaconDsnParser(), true, F::CONFIG_DSN, false, '');
        self::assertCount(1, $dsnOnly->checks());
        self::assertFalse($dsnOnly->fails());

        $provider = new DsnPolicyChecker($policy, new BeaconDsnParser(), true, '', false, '', $this->resolver(F::CONFIG_DSN, F::CONFIG_KEY));
        self::assertCount(1, $provider->checks());

        // Without a provider the resolver is ignored (static values are checked).
        $static = new DsnPolicyChecker($policy, new BeaconDsnParser(), true, '', false, '', new BeaconCredentialsResolver(new BeaconDsnParser(), F::CONFIG_DSN));
        self::assertSame(DsnCheck::MISSING, $static->checks()[0]->state);
    }

    public function testResolvedStatesDefaultFromTheValues(): void
    {
        $empty = new ResolvedBeaconCredentials(1, new BeaconCredentials(), null, 'p', ResolvedBeaconCredentials::SOURCE_NONE, null, 'p', ResolvedBeaconCredentials::SOURCE_NONE);
        self::assertSame(DsnCheck::MISSING, $empty->dsnState());
        self::assertSame(DsnCheck::MISSING, $empty->workerKeyState());

        $full = new ResolvedBeaconCredentials(1, new BeaconCredentials(F::CONFIG_DSN, F::CONFIG_KEY), (new BeaconDsnParser())->parse(F::CONFIG_DSN), null, ResolvedBeaconCredentials::SOURCE_CONFIG, new WorkerKey(F::CONFIG_KEY), null, ResolvedBeaconCredentials::SOURCE_CONFIG);
        self::assertSame(DsnCheck::OK, $full->dsnState());
        self::assertSame(DsnCheck::OK, $full->workerKeyState());
    }

    public function testResolverReportsOnlyOnceTheProviderIsConsulted(): void
    {
        $store    = new InMemoryCredentialsStore();
        $resolver = $this->resolver('', '', $store, new DsnPolicy(DsnPolicy::FAIL));
        $resolver->resolve();
        self::assertSame([], $this->lines, 'before arm(): configuration only, the provider may still have the DSN');

        $store->record = new BeaconCredentials(F::DB_DSN, F::DB_KEY);
        $resolver->arm();
        self::assertSame(DsnCheck::OK, $resolver->resolve()->dsnState());
        self::assertSame([], $this->lines, 'the provider supplies the DSN');

        $store->record = null;
        self::assertSame(DsnCheck::MISSING, $resolver->resolve()->dsnState());
        self::assertCount(1, $this->lines);
        self::assertStringContainsString('[nowo_beacon] error: Beacon DSN (BEACON_DSN) is missing', $this->lines[0]);
    }

    public function testProviderValuesRefusedWithoutConfigurationAreInvalid(): void
    {
        $store    = new InMemoryCredentialsStore(new BeaconCredentials('ftp://pubPROV:fixture-secret-prov@beacon.example.invalid/1', 'bwk_short'));
        $resolver = $this->resolver('', '', $store);
        $resolver->arm();
        $resolved = $resolver->resolve();

        self::assertSame(DsnCheck::INVALID, $resolved->dsnState());
        self::assertSame('Invalid Beacon DSN from the credentials provider: Unsupported DSN scheme "***". Use http or https.', $resolved->dsnProblem());
        self::assertSame(DsnCheck::INVALID, $resolved->workerKeyState());
        self::assertStringStartsWith('Invalid Beacon worker key from the credentials provider', (string) $resolved->workerKeyProblem());

        $store->record = new BeaconCredentials(F::ATTACKER_DSN);
        $resolver->invalidate();
        $resolved = $resolver->resolve();
        self::assertSame(DsnCheck::INVALID, $resolved->dsnState());
        self::assertStringContainsString('credentials_allowed_origins', (string) $resolved->dsnProblem());
        self::assertStringNotContainsString('attacker', (string) $resolved->dsnProblem());
    }

    public function testConfiguredWorkerKeyKeptFromAnotherOriginIsInvalid(): void
    {
        $store    = new InMemoryCredentialsStore(new BeaconCredentials(F::OTHER_PORT_DSN));
        $resolver = new BeaconCredentialsResolver(new BeaconDsnParser(), F::CONFIG_DSN, F::CONFIG_KEY, $store, 0, null, null, ['https://beacon.example.invalid:8443']);
        $resolver->arm();

        self::assertSame(DsnCheck::INVALID, $resolver->resolve()->workerKeyState());
    }

    public function testCommandOutputForIgnoreAndValidWorkerKey(): void
    {
        $policy  = new DsnPolicy(DsnPolicy::IGNORE, DsnPolicy::IGNORE);
        $checker = new DsnPolicyChecker($policy, new BeaconDsnParser(), true, '', true, F::CONFIG_KEY);
        $command = new CommandTester(new TestConnectionCommand(new BeaconConnectionTester(new BeaconDsnParser(), new MockHttpClient(), true, ''), $checker));

        self::assertSame(0, $command->execute(['--check-only' => true]));
        self::assertStringContainsString('Beacon DSN (BEACON_DSN) is missing', $command->getDisplay());
        self::assertStringContainsString('on_missing: ignore', $command->getDisplay());
        self::assertStringContainsString('Beacon worker key (BEACON_WORKER_KEY) is valid.', $command->getDisplay());
    }

    public function testCommandWithDisabledBeaconOrWithoutCheckOnlyKeepsTheTesterResult(): void
    {
        $policy   = new DsnPolicy(DsnPolicy::FAIL, DsnPolicy::FAIL);
        $disabled = new CommandTester(new TestConnectionCommand(new BeaconConnectionTester(new BeaconDsnParser(), new MockHttpClient(), false, ''), new DsnPolicyChecker($policy, new BeaconDsnParser(), false, '')));
        self::assertSame(1, $disabled->execute(['--check-only' => true]));
        self::assertStringContainsString('DSN is empty', $disabled->getDisplay());

        $send = new CommandTester(new TestConnectionCommand(new BeaconConnectionTester(new BeaconDsnParser(), new MockHttpClient(), true, ''), new DsnPolicyChecker($policy, new BeaconDsnParser(), true, '')));
        self::assertSame(1, $send->execute([]));
        self::assertStringNotContainsString('dsn_policy', $send->getDisplay());
    }

    public function testProbeMessages(): void
    {
        $disabled = (new BeaconDsnProbe(new DsnPolicyChecker(new DsnPolicy(), new BeaconDsnParser(), false, '')))->check(1.0);
        self::assertSame(HealthStatus::Ok, $disabled->status);
        self::assertSame('Beacon is disabled (nowo_beacon.enabled: false).', $disabled->message);

        $ok = (new BeaconDsnProbe(new DsnPolicyChecker(new DsnPolicy(), new BeaconDsnParser(), true, F::CONFIG_DSN, true, F::CONFIG_KEY)))->check(1.0);
        self::assertSame(HealthStatus::Ok, $ok->status);
        self::assertNull($ok->message);
        self::assertSame(['dsn' => 'ok', 'dsn_action' => 'ignore', 'worker_key' => 'ok', 'worker_key_action' => 'ignore'], $ok->data);

        $mixed = (new BeaconDsnProbe(new DsnPolicyChecker(new DsnPolicy(DsnPolicy::WARN, DsnPolicy::FAIL), new BeaconDsnParser(), true, 'nonsense', true, '')))->check(1.0);
        self::assertSame(HealthStatus::Degraded, $mixed->status, 'never error');
        self::assertSame(['dsn' => 'invalid', 'dsn_action' => 'fail', 'worker_key' => 'missing', 'worker_key_action' => 'warn'], $mixed->data);
        self::assertStringContainsString('is invalid', (string) $mixed->message);
        self::assertStringContainsString('is missing', (string) $mixed->message);
    }

    public function testConfiguration(): void
    {
        $defaults = (new Processor())->processConfiguration(new Configuration(), [[]]);
        self::assertSame(['on_missing' => 'ignore', 'on_invalid' => 'warn'], $defaults['dsn_policy']);

        $prod = (new Processor())->processConfiguration(new Configuration(), [['dsn_policy' => ['on_missing' => 'warn', 'on_invalid' => 'fail']]]);
        self::assertSame(['on_missing' => 'warn', 'on_invalid' => 'fail'], $prod['dsn_policy']);

        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['dsn_policy' => ['on_invalid' => 'abort']]]);
    }

    private function resolver(string $dsn, string $key, ?InMemoryCredentialsStore $store = null, DsnPolicy $policy = new DsnPolicy()): BeaconCredentialsResolver
    {
        return new BeaconCredentialsResolver(new BeaconDsnParser(), $dsn, $key, $store ?? new InMemoryCredentialsStore(), 0, new MockClock(new DateTimeImmutable('2026-12-15T10:00:00+00:00')), null, ['https://beacon.example.invalid'], $this->reporter($policy));
    }

    private function reporter(DsnPolicy $policy): DsnPolicyReporter
    {
        return new DsnPolicyReporter($policy, function (string $line): void {
            $this->lines[] = $line;
        });
    }
}
