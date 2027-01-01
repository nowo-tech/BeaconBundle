<?php

declare(strict_types=1);

use Nowo\BeaconBundle\Client\BeaconClient;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Envelope\EnvelopeBuilder;
use Nowo\BeaconBundle\Envelope\EnvelopePause;
use Nowo\BeaconBundle\Envelope\EnvelopeTransport;
use Nowo\BeaconBundle\EventListener\BeaconFatalErrorHandler;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/*
 * Runs in its own PHP process (BeaconFatalErrorHandlerTest): the memory limit is hit while an Envelope is sent, or
 * while the pause calls the cache (argument "cache"). Prints one line for each Envelope that reaches the HTTP client.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

ini_set('display_errors', '0'); // @phpstan-ignore frankenphp.worker.noPersistentIniSet (own CLI process of one test)
ini_set('memory_limit', '64M'); // @phpstan-ignore frankenphp.worker.noPersistentIniSet (own CLI process of one test)

$fatal = static function (): void {
    static $done = false; // @phpstan-ignore frankenphp.worker.noStaticLocalVariable (own CLI process of one test)
    if (!$done) {
        $done = true;
        str_repeat('x', 1 << 30); // @phpstan-ignore function.resultUnused (allocates until the memory limit is hit)
    }
};
$where = $argv[1] ?? 'send';
$http  = new MockHttpClient(static function (string $method, string $url, array $options) use ($fatal, $where): MockResponse {
    if ($where === 'send') {
        $fatal();
    }

    echo 'sent ', str_contains((string) $options['body'], 'Allowed memory size') ? 'fatal' : 'other', "\n";

    return new MockResponse('', ['http_code' => 202]);
});
$pause = new EnvelopePause(static function () use ($fatal, $where): ArrayAdapter {
    if ($where === 'cache') {
        $fatal();
    }

    return new ArrayAdapter();
});
$dsn    = (new BeaconDsnParser())->parse('https://pubkey:fixture-secret@beacon.example.test/5');
$client = new BeaconClient(new EnvelopeTransport($http, $dsn, pause: $pause), new EnvelopeBuilder('test'), pause: $pause);
(new BeaconFatalErrorHandler($client))->register();

$client->captureMessage('interrupted');
echo "not reached\n";
