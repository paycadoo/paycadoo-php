<?php

declare(strict_types=1);

namespace Paycadoo\Tests;

use Paycadoo\Client;
use Paycadoo\Exception\ConfigException;
use Paycadoo\Exception\PaycadooException;
use Paycadoo\Http\ConnectionException;
use Paycadoo\Http\Response;
use Paycadoo\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private const KEY = 'secret-key-value';

    /** @dataProvider badOptions */
    public function testRefusesOptionsItCannotUse(array $options): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json([]));

        try {
            new Client($options + ['apiKey' => self::KEY, 'httpClient' => $http]);
            self::fail('Expected an exception');
        } catch (ConfigException $error) {
            self::assertStringNotContainsString(self::KEY, self::dump($error));
        }
    }

    /** The message and what the stack trace says about the calls inside this package. */
    private static function dump(\Throwable $error): string
    {
        $dump = $error->getMessage();
        foreach ($error->getTrace() as $frame) {
            if (preg_match('/^Paycadoo\\\\(?!Tests)/', $frame['class'] ?? '') === 1) {
                $dump .= print_r($frame, true);
            }
        }
        self::assertStringContainsString('[function]', $dump);

        return $dump;
    }

    public function badOptions(): array
    {
        return [
            'no key' => [['apiKey' => null]],
            'key from a missing variable' => [['apiKey' => false]],
            'empty key' => [['apiKey' => '']],
            'blank key' => [['apiKey' => ' ']],
            'key with a line break' => [['apiKey' => self::KEY . "\r\nx-a: b"]],
            'unknown option' => [['timeout' => 5]],
            'empty endpoint' => [['endpoint' => '']],
            'endpoint from a missing variable' => [['endpoint' => false]],
            'endpoint without a scheme' => [['endpoint' => 'api.paycadoo.com']],
            'endpoint of another scheme' => [['endpoint' => 'ftp://api.paycadoo.com']],
            'endpoint with a path' => [['endpoint' => 'https://api.paycadoo.com/v2']],
            'endpoint with a password' => [['endpoint' => 'https://a:b@api.paycadoo.com']],
            'endpoint with a line break' => [['endpoint' => "https://api.paycadoo.com\n"]],
            'endpoint with a wrong port' => [['endpoint' => 'https://api.paycadoo.com:99999']],
            'timeout' => [['timeoutMs' => 0]],
            'total timeout' => [['totalTimeoutMs' => 1.5]],
            'retry' => [['retry' => 3]],
            'unknown retry option' => [['retry' => ['attempt' => 3]]],
            'no attempts' => [['retry' => ['attempts' => 0]]],
            'header' => [['headers' => ['x-a' => "a\nb"]]],
            'http client' => [['httpClient' => new \stdClass()]],
        ];
    }

    public function testTakesNullAsNotGiven(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['url' => 'https://example.com']));
        $client = new Client(['apiKey' => self::KEY, 'endpoint' => null, 'httpClient' => $http]);

        $client->orders->paywallUrl('o1', ['timeoutMs' => null]);

        self::assertStringStartsWith('https://api.paycadoo.com/', $http->last()->getUrl());
    }

    public function testDoesNotShowTheKeyInADump(): void
    {
        $client = new Client(['apiKey' => self::KEY]);

        ob_start();
        var_dump($client, $client->subscriptions->items);
        $dump = ob_get_clean() . print_r($client, true);

        self::assertStringNotContainsString(self::KEY, $dump);
    }

    public function testDoesNotShowTheKeyInAnException(): void
    {
        $http = new FakeHttpClient(
            new ConnectionException('Failed for ' . self::KEY),
            FakeHttpClient::error(400, 'X', ['echo' => self::KEY]),
            new Response(200, [], '<html>' . self::KEY)
        );
        $client = new Client(['apiKey' => self::KEY, 'httpClient' => $http, 'retry' => ['attempts' => 1]]);

        foreach ([1, 2, 3] as $_) {
            try {
                $client->orders->get('o1');
                self::fail('Expected an exception');
            } catch (PaycadooException $error) {
                self::assertStringNotContainsString(self::KEY, self::dump($error));
            }
        }
    }
}
