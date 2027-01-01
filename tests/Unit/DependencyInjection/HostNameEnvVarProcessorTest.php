<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\DependencyInjection;

use Closure;
use Nowo\BeaconBundle\DependencyInjection\HostNameEnvVarProcessor;
use Nowo\BeaconBundle\DependencyInjection\NowoBeaconExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function gethostname;

#[CoversClass(HostNameEnvVarProcessor::class)]
final class HostNameEnvVarProcessorTest extends TestCase
{
    private function resolve(?Closure $hostName): string
    {
        return (new HostNameEnvVarProcessor($hostName))->getEnv('nowo_beacon_host', 'server_name', static function (): never {
            self::fail('No environment variable is read.');
        });
    }

    public function testItAnswersWithTheHostNameOfTheMachine(): void
    {
        self::assertSame(['nowo_beacon_host' => 'string'], HostNameEnvVarProcessor::getProvidedTypes());
        self::assertSame(gethostname() ?: 'unknown', $this->resolve(null));
        self::assertSame('web-3', $this->resolve(static fn (): string => 'web-3'));
        self::assertSame('unknown', $this->resolve(static fn (): bool => false));
        self::assertSame('unknown', $this->resolve(static fn (): string => ''));
    }

    public function testAnExplicitNameStaysAsWrittenAndRegistersNothing(): void
    {
        foreach (['app-01', '%env(APP_HOST)%'] as $explicit) {
            $container = $this->load(['server_name' => $explicit]);
            self::assertSame($explicit, $container->getParameter('nowo.beacon.server_name'));
            self::assertFalse($container->hasDefinition(HostNameEnvVarProcessor::class));
        }

        foreach ([[], ['server_name' => null], ['server_name' => '']] as $unset) {
            $container = $this->load($unset);
            self::assertSame(HostNameEnvVarProcessor::PLACEHOLDER, $container->getParameter('nowo.beacon.server_name'));
            self::assertTrue($container->getDefinition(HostNameEnvVarProcessor::class)->hasTag('container.env_var_processor'));
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        (new NowoBeaconExtension())->load([$config + ['dsn' => 'https://pubkey:fixture-secret@beacon.example.test/5']], $container);

        return $container;
    }
}
