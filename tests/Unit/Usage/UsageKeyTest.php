<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage;

use LogicException;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Usage\UsageBatchEncoder;
use Nowo\BeaconBundle\Usage\UsageKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

use function base64_encode;
use function hash_hmac;
use function print_r;
use function rtrim;
use function serialize;
use function str_contains;
use function strlen;
use function strtr;
use function var_export;

#[CoversClass(UsageKey::class)]
final class UsageKeyTest extends TestCase
{
    /** Clearly fake test key (≥ 32 bytes). */
    private const KEY = 'test-usage-key-not-a-real-secret-000000';

    public function testTokenIsTheContractHmac(): void
    {
        $key   = new UsageKey(self::KEY);
        $token = $key->token('alice@example.test');

        self::assertSame(hash_hmac('sha256', 'alice@example.test', self::KEY, true), $token);
        // Contract: base64url_nopad(hash_hmac('sha256', $userIdentifier, $usageKey, true)), 43 characters.
        self::assertSame(rtrim(strtr(base64_encode(hash_hmac('sha256', 'alice@example.test', self::KEY, true)), '+/', '-_'), '='), UsageBatchEncoder::token($token));
        self::assertSame(43, strlen(UsageBatchEncoder::token($token)));
        self::assertNull($key->problem());
        self::assertNull($key->token(''), 'an empty identifier is nobody');
    }

    public function testMissingKeyCountsNobodyAndSaysWhyOnce(): void
    {
        $logger = new ArrayLogger();
        $key    = new UsageKey(null, null, $logger);

        self::assertNull($key->token('alice@example.test'));
        self::assertNull($key->token('bob@example.test'));
        self::assertSame(UsageKey::MISSING, $key->problem());
        self::assertCount(1, $logger->records, 'one warning per process');
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame(UsageKey::MISSING, $logger->records[0]['context']['reason']);
        self::assertSame(UsageKey::MISSING, (new UsageKey(''))->problem());
    }

    public function testShortKeyIsRefused(): void
    {
        $logger = new ArrayLogger();
        $key    = new UsageKey('short-test-key', null, $logger);

        self::assertNull($key->token('alice@example.test'));
        self::assertSame(UsageKey::TOO_SHORT, $key->problem());
        self::assertFalse(str_contains(print_r($logger->records, true), 'short-test-key'), 'the key is never logged');
        self::assertNull((new UsageKey(str_repeat('k', UsageKey::MIN_LENGTH)))->problem(), 'exactly the minimum is accepted');
        self::assertSame(UsageKey::TOO_SHORT, (new UsageKey(str_repeat('k', UsageKey::MIN_LENGTH - 1)))->problem());
    }

    public function testTheFrameworkSecretIsNeverUsed(): void
    {
        $logger = new ArrayLogger();
        $key    = new UsageKey(self::KEY, new ContainerBag(new Container(new ParameterBag(['kernel.secret' => self::KEY]))), $logger);

        self::assertNull($key->token('alice@example.test'));
        self::assertSame(UsageKey::FRAMEWORK_SECRET, $key->problem());
        self::assertFalse(str_contains(print_r($logger->records, true), self::KEY));

        $other = new UsageKey(self::KEY, new ContainerBag(new Container(new ParameterBag(['kernel.secret' => 'another-test-secret']))));
        self::assertNull($other->problem());
        $none = new UsageKey(self::KEY, new ContainerBag(new Container(new ParameterBag([]))));
        self::assertNull($none->problem());
    }

    public function testAnUnreadableParameterBagIsNotTheSecret(): void
    {
        $bag = $this->createStub(ContainerBagInterface::class);
        $bag->method('has')->willThrowException(new RuntimeException('boom'));

        self::assertNull((new UsageKey(self::KEY, $bag))->problem());
    }

    public function testTheKeyNeverShowsInDumpsAndCannotBeSerialized(): void
    {
        $key = new UsageKey(self::KEY);

        self::assertFalse(str_contains(print_r($key, true), self::KEY));
        self::assertFalse(str_contains(var_export($key, true), self::KEY));
        self::assertSame(['key' => '***'], $key->__debugInfo());

        $this->expectException(LogicException::class);
        serialize($key);
    }
}
