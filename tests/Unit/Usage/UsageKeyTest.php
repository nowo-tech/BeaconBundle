<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage;

use LogicException;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Metrics\MetricsDsnSource;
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
use function substr;
use function var_export;

#[CoversClass(UsageKey::class)]
final class UsageKeyTest extends TestCase
{
    /** Clearly fake test key (≥ 32 bytes). */
    private const KEY = 'test-only-usage-key-0123456789-fake-ABCDEF';

    private static function source(string $project = '42'): MetricsDsnSource
    {
        return new MetricsDsnSource(new BeaconDsnParser(), 'https://pubkey:secretkey@beacon.example.test/' . $project);
    }

    public function testTokenIsTheContractHmacWithAKeyDerivedPerProjectAndMonth(): void
    {
        $now = 1797847200.0; // 2026-12-21T10:00:00Z
        $key = new UsageKey(self::KEY, null, null, self::source(), UsageKey::PERIOD_MONTH, static function () use (&$now): float {
            return $now;
        });
        $token = $key->token('alice@example.test');

        $derived = hash_hmac('sha256', 'beacon-usage/v1/42/2026-12', self::KEY, true);
        self::assertSame(hash_hmac('sha256', 'alice@example.test', $derived, true), $token);
        // Contract: base64url_nopad(hash_hmac('sha256', $userIdentifier, $tokenKey, true)), 43 characters.
        self::assertSame(rtrim(strtr(base64_encode($token), '+/', '-_'), '='), UsageBatchEncoder::token($token));
        self::assertSame(43, strlen(UsageBatchEncoder::token($token)));
        self::assertSame($token, $key->token('alice@example.test'), 'stable inside the month');
        self::assertNull($key->problem());
        self::assertNull($key->token(''), 'an empty identifier is nobody');

        $now = 1798761600.0; // 2027-01-01T00:00:00Z
        self::assertSame(hash_hmac('sha256', 'alice@example.test', hash_hmac('sha256', 'beacon-usage/v1/42/2027-01', self::KEY, true), true), $key->token('alice@example.test'), 'a new month, new tokens');
        self::assertNotSame($token, $key->token('alice@example.test'));
    }

    public function testWithoutAPeriodTheTokenKeyIsPerProjectOnly(): void
    {
        $key = new UsageKey(self::KEY, null, null, self::source(), UsageKey::PERIOD_NONE);

        self::assertSame(hash_hmac('sha256', 'alice@example.test', hash_hmac('sha256', 'beacon-usage/v1/42', self::KEY, true), true), $key->token('alice@example.test'));
        self::assertNotSame($key->token('alice@example.test'), (new UsageKey(self::KEY, null, null, self::source('43'), UsageKey::PERIOD_NONE))->token('alice@example.test'), 'one key reused by two projects never links a person');
        self::assertNull((new UsageKey(self::KEY, null, null, new MetricsDsnSource(new BeaconDsnParser(), '')))->token('alice@example.test'), 'no Beacon project, nobody');
        self::assertSame('counts', (new UsageKey(self::KEY, null, null, new MetricsDsnSource(new BeaconDsnParser(), '')))->spoolNamespace());
        self::assertSame(['key' => '***'], $key->__debugInfo());
        self::assertFalse(str_contains(print_r($key, true) . var_export($key, true), self::KEY));
    }

    public function testTheSpoolNamespaceFollowsTheTokenKeyWithoutRevealingIt(): void
    {
        $key       = new UsageKey(self::KEY, null, null, self::source());
        $namespace = $key->spoolNamespace();

        self::assertMatchesRegularExpression('/^k[0-9a-f]{16}$/', $namespace);
        self::assertSame($namespace, (new UsageKey(self::KEY, null, null, self::source()))->spoolNamespace());
        self::assertNotSame($namespace, (new UsageKey(self::KEY . 'rotated', null, null, self::source()))->spoolNamespace(), 'a rotated key gets another store');
        self::assertNotSame($namespace, (new UsageKey(self::KEY, null, null, self::source('43')))->spoolNamespace(), 'another project too');
        self::assertSame('counts', (new UsageKey(null))->spoolNamespace());

        $december = new UsageKey(self::KEY, null, null, self::source(), UsageKey::PERIOD_MONTH, static fn (): float => 1798761599.0);
        $january  = new UsageKey(self::KEY, null, null, self::source(), UsageKey::PERIOD_MONTH, static fn (): float => 1798761600.0);
        self::assertNotSame($december->token('alice@example.test'), $january->token('alice@example.test'));
        self::assertSame($december->spoolNamespace(), $january->spoolNamespace(), 'a new month keeps the store (ZOQ-L2)');
        self::assertMatchesRegularExpression('/^k[0-9a-f]{16}$/', (new UsageKey(self::KEY))->spoolNamespace(), 'without a DSN source (tests)');
    }

    public function testAKeyThatIsNotRandomIsRefused(): void
    {
        self::assertSame(UsageKey::LOW_ENTROPY, (new UsageKey(str_repeat('k', UsageKey::MIN_LENGTH)))->problem());
        self::assertSame(UsageKey::LOW_ENTROPY, (new UsageKey(str_repeat('abcdefghijklmno', 3)))->problem(), '15 distinct bytes');
        self::assertNull((new UsageKey(str_repeat('abcdefghijklmnop', 2)))->problem(), '16 distinct bytes, 32 bytes long');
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
        self::assertNull((new UsageKey(str_repeat('0123456789abcdef', 2)))->problem(), 'exactly the minimum is accepted');
        self::assertSame(UsageKey::TOO_SHORT, (new UsageKey(substr(str_repeat('0123456789abcdef', 2), 1)))->problem());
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
