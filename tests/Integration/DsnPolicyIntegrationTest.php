<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Integration;

use Nowo\BeaconBundle\Bridge\HealthKit\BeaconDsnProbe;
use Nowo\BeaconBundle\Client\BeaconClientFactory;
use Nowo\BeaconBundle\Client\BeaconClientInterface;
use Nowo\BeaconBundle\Client\NullBeaconClient;
use Nowo\BeaconBundle\Command\TestConnectionCommand;
use Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver;
use Nowo\BeaconBundle\DependencyInjection\NowoBeaconExtension;
use Nowo\BeaconBundle\Dsn\DsnPolicy;
use Nowo\BeaconBundle\Dsn\DsnPolicyChecker;
use Nowo\BeaconBundle\Dsn\DsnPolicyReporter;
use Nowo\BeaconBundle\EventListener\BeaconFatalErrorHandler;
use Nowo\BeaconBundle\EventListener\BeaconPhpWarningHandler;
use Nowo\BeaconBundle\Messenger\RemoteRetry\RemoteRetryCredentials;
use Nowo\BeaconBundle\Tests\Fixtures\Credentials\CredentialsFixtures as F;
use Nowo\BeaconBundle\Tests\Fixtures\CredentialsKernel\CredentialsKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Contracts\Service\ResetInterface;

use function file_get_contents;
use function ini_get;
use function ini_set;
use function is_string;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * `nowo_beacon.dsn_policy` (1.28.0) in a booted kernel: a malformed BEACON_DSN from the environment never breaks a
 * request, is written once for the whole kept-alive kernel (worker mode), and makes `nowo:beacon:test --check-only`
 * exit non-zero with `fail`, worker key included.
 */
final class DsnPolicyIntegrationTest extends TestCase
{
    private const SECRET_PART = 'fixture-secret-kernel';

    private ?CredentialsKernel $kernel = null;

    private string $logFile = '';

    private string $previousLog = '';

    protected function setUp(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'beacon-dsn-policy-kernel');
        self::assertIsString($file);
        $this->logFile     = $file;
        $previous          = ini_get('error_log');
        $this->previousLog = is_string($previous) ? $previous : '';
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        $container = $this->kernel?->getContainer();
        if ($container instanceof ContainerInterface) {
            foreach ([BeaconFatalErrorHandler::class, BeaconPhpWarningHandler::class] as $id) {
                $handler = $container->initialized($id) ? $container->get($id) : null;
                if ($handler instanceof BeaconFatalErrorHandler || $handler instanceof BeaconPhpWarningHandler) {
                    $handler->unregister();
                }
            }
        }

        $this->kernel?->shutdown();
        $this->kernel = null;
        (new Filesystem())->remove(CredentialsKernel::baseDir());
        ini_set('error_log', $this->previousLog);
        @unlink($this->logFile);
        unset($_SERVER['BEACON_DSN'], $_SERVER['BEACON_WORKER_KEY']);
    }

    public function testMalformedEnvDsnNeverBreaksRequestsAndIsReportedOncePerProcess(): void
    {
        $this->env('BEACON_DSN', 'https://pubKERNEL:' . self::SECRET_PART . '@beacon.example.invalid/not-a-project');
        $container = $this->boot(['dsn' => '%env(BEACON_DSN)%', 'dsn_policy' => ['on_invalid' => 'fail']]);

        self::assertInstanceOf(NullBeaconClient::class, $container->get(BeaconClientInterface::class));
        $http = $container->get('http_kernel');
        self::assertInstanceOf(HttpKernelInterface::class, $http);
        for ($i = 0; $i < 5; ++$i) {
            $request  = Request::create('/report/' . $i);
            $response = $http->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
            self::assertSame(200, $response->getStatusCode());
            if ($http instanceof TerminableInterface) {
                $http->terminate($request, $response);
            }
            $resetter = $container->get('services_resetter');
            self::assertInstanceOf(ResetInterface::class, $resetter);
            $resetter->reset();
        }

        $log = (string) file_get_contents($this->logFile);
        self::assertSame(1, substr_count($log, '[nowo_beacon] error: Beacon DSN (BEACON_DSN) is invalid'), $log);
        self::assertStringNotContainsString(self::SECRET_PART, $log);

        [$exit, $output] = $this->checkOnly();
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('is invalid', $output);
        self::assertStringNotContainsString(self::SECRET_PART, $output);
    }

    public function testCheckOnlyCoversTheWorkerKey(): void
    {
        $this->env('BEACON_DSN', F::CONFIG_DSN);
        $this->env('BEACON_WORKER_KEY', 'bwk_' . self::SECRET_PART . '!');
        $this->boot([
            'dsn'        => '%env(BEACON_DSN)%',
            'dsn_policy' => ['on_missing' => 'warn', 'on_invalid' => 'fail'],
            'messenger'  => ['remote_retry' => ['enabled' => true, 'worker_key' => '%env(BEACON_WORKER_KEY)%']],
        ]);

        [$exit, $output] = $this->checkOnly();
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('DSN is valid', $output);
        self::assertStringContainsString('Beacon worker key (BEACON_WORKER_KEY) is invalid', $output);
        self::assertStringNotContainsString(self::SECRET_PART, $output);
    }

    public function testMissingEnvDsnWithWarnExitsZero(): void
    {
        $this->env('BEACON_DSN', '');
        $this->boot(['dsn' => '%env(BEACON_DSN)%', 'dsn_policy' => ['on_missing' => 'warn']]);

        [$exit, $output] = $this->checkOnly();
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Beacon DSN (BEACON_DSN) is missing', $output);
    }

    public function testExtensionWiring(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        (new NowoBeaconExtension())->load([[
            'dsn'                  => '%env(default::BEACON_DSN)%',
            'credentials_provider' => 'app.beacon_credentials',
            'dsn_policy'           => ['on_missing' => 'warn', 'on_invalid' => 'fail'],
            'messenger'            => ['remote_retry' => ['enabled' => true]],
        ]], $container);

        self::assertSame(['$onMissing' => 'warn', '$onInvalid' => 'fail'], $container->getDefinition(DsnPolicy::class)->getArguments());
        $reporter = new Reference(DsnPolicyReporter::class);
        self::assertEquals($reporter, $container->getDefinition(BeaconClientFactory::class)->getArgument('$dsnPolicy'));
        self::assertEquals($reporter, $container->getDefinition(BeaconCredentialsResolver::class)->getArgument('$dsnPolicy'));
        self::assertEquals($reporter, $container->getDefinition(RemoteRetryCredentials::class)->getArgument('$dsnPolicy'));
        self::assertEquals(new Reference(DsnPolicyChecker::class), $container->getDefinition(TestConnectionCommand::class)->getArgument('$dsnPolicy'));

        $checker = $container->getDefinition(DsnPolicyChecker::class);
        self::assertTrue($checker->getArgument('$enabled'));
        self::assertTrue($checker->getArgument('$remoteRetry'));
        self::assertEquals(new Reference(BeaconCredentialsResolver::class), $checker->getArgument('$credentials'));
        self::assertSame([], $container->getDefinition(DsnPolicyReporter::class)->getTags(), 'never reset per request');

        self::assertSame(
            [NowoBeaconExtension::HEALTH_KIT_PROBE_TAG => [['name' => BeaconDsnProbe::NAME, 'groups' => ['ready'], 'critical' => false]]],
            $container->getDefinition(BeaconDsnProbe::class)->getTags(),
        );
    }

    /**
     * @param array<string, mixed> $beacon
     */
    private function boot(array $beacon): ContainerInterface
    {
        (new Filesystem())->remove(CredentialsKernel::baseDir());
        $this->kernel = new CredentialsKernel('none', $beacon);
        $this->kernel->boot();

        return $this->kernel->getContainer();
    }

    /**
     * @return array{int, string}
     */
    private function checkOnly(): array
    {
        self::assertNotNull($this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $exit   = $application->run(new ArrayInput(['command' => 'nowo:beacon:test', '--check-only' => true]), $output);

        return [$exit, $output->fetch()];
    }

    private function env(string $name, string $value): void
    {
        $_SERVER[$name] = $value;
    }
}
