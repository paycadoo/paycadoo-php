<?php

declare(strict_types=1);

namespace Paycadoo\Tests;

use Composer\InstalledVersions;
use Paycadoo\Exception\ConfigException;
use Paycadoo\Exception\HttpException;
use Paycadoo\Exception\NetworkException;
use Paycadoo\Exception\PaycadooException;
use Paycadoo\Exception\TimeoutException;
use Paycadoo\Http\ConnectionException;
use Paycadoo\Http\Request;
use Paycadoo\Http\Response;
use Paycadoo\Internal\Transport;
use Paycadoo\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

/** Deadlines, retries and errors, on a clock that only moves when told to. */
final class TransportTest extends TestCase
{
    /** @var float */
    private $now = 1000.0;

    /** @var int[] */
    private $slept = [];

    private function transport(FakeHttpClient $http, array $options = []): Transport
    {
        return new Transport(
            $options + ['apiKey' => 'test-key', 'httpClient' => $http],
            function (): float {
                return $this->now;
            },
            function (int $ms): void {
                $this->slept[] = $ms;
                $this->now += $ms;
            },
            static function (int $max): int {
                return $max;
            }
        );
    }

    private function catchError(callable $call): PaycadooException
    {
        try {
            $call();
        } catch (PaycadooException $error) {
            return $error;
        }
        self::fail('Expected an exception');
    }

    /** @return callable an answer that arrives after $ms, or times out like curl does */
    private function after(int $ms, Response $response): callable
    {
        return function (Request $request) use ($ms, $response) {
            $this->now += min($ms, $request->getTimeoutMs());

            return $ms >= $request->getTimeoutMs()
                ? new ConnectionException('Operation timed out', true)
                : $response;
        };
    }

    public function testSendsTheHeadersOfEveryRequest(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['a' => 1]));
        $transport = $this->transport($http, ['headers' => ['X-Shop' => 'one', 'X-Api-Key' => 'other']]);

        $transport->request('POST', '/v2/orders', ['body' => ['a' => 1]], [
            'headers' => ['x-shop' => 'two'],
            'requestId' => 'my-id',
        ]);

        $headers = $http->last()->getHeaders();
        self::assertSame('test-key', $headers['x-api-key']);
        self::assertSame('two', $headers['x-shop']);
        self::assertSame('my-id', $headers['x-request-id']);
        self::assertSame('application/json', $headers['content-type']);
        self::assertSame('application/json', $headers['accept']);
        self::assertSame('https://api.paycadoo.com/v2/orders', $http->last()->getUrl());
    }

    public function testIntroducesItselfWithTheInstalledVersion(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json([]));

        $this->transport($http)->request('GET', '/v2/orders');

        $version = InstalledVersions::getPrettyVersion('paycadoo/client');
        self::assertNotNull($version);
        self::assertSame(Transport::userAgent($version), $http->last()->getHeaders()['user-agent']);
    }

    /**
     * @dataProvider versions
     */
    public function testWritesTheVersionInTheUserAgent(?string $version, string $expected): void
    {
        self::assertSame($expected, Transport::userAgent($version));
    }

    public static function versions(): array
    {
        return [
            'tag' => ['v1.0.1', 'paycadoo-php/1.0.1'],
            'branch' => ['dev-main', 'paycadoo-php/dev-main'],
            'unknown' => [null, 'paycadoo-php'],
        ];
    }

    public function testSendsTheUserAgentOfTheCaller(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json([]));

        $this->transport($http, ['headers' => ['User-Agent' => 'my-shop/2']])->request('GET', '/v2/orders');

        self::assertSame('my-shop/2', $http->last()->getHeaders()['user-agent']);
    }

    public function testBuildsThePathAndTheQuery(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json([]));

        $this->transport($http, ['endpoint' => 'http://localhost:8080/'])->request('GET', '/v2/orders/{id}', [
            'params' => ['id' => 'a/b c'],
            'query' => ['x' => ['1', '2'], 'yes' => true, 'no' => false, 'none' => null, 'text' => 'a&b'],
        ]);

        self::assertSame(
            'http://localhost:8080/v2/orders/a%2Fb%20c?x=1&x=2&yes=true&no=false&text=a%26b',
            $http->last()->getUrl()
        );
        self::assertNull($http->last()->getBody());
        self::assertArrayNotHasKey('content-type', $http->last()->getHeaders());
    }

    /**
     * @dataProvider badIds
     * @param mixed $id
     */
    public function testRefusesAnIdThatWouldChangeThePath($id): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json([]));

        $error = $this->catchError(function () use ($http, $id): void {
            $this->transport($http)->request('GET', '/v2/orders/{id}', ['params' => ['id' => $id]]);
        });

        self::assertInstanceOf(ConfigException::class, $error);
        self::assertCount(0, $http->requests);
    }

    public function badIds(): array
    {
        return ['empty' => [''], 'dot' => ['.'], 'dots' => ['..'], 'null' => [null], 'array' => [[]]];
    }

    /** @dataProvider bodies */
    public function testEncodesObjectsAsObjects(array $body, string $json): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json([]));

        $this->transport($http)->request('POST', '/v2/orders', ['body' => $body]);

        self::assertSame($json, $http->last()->getBody());
    }

    public function bodies(): array
    {
        return [
            'whole body' => [[], '{}'],
            'metadata' => [['metadata' => []], '{"metadata":{}}'],
            'details' => [['details' => []], '{"details":{}}'],
            'method data' => [['paymentMethodData' => []], '{"paymentMethodData":{}}'],
            'a list stays a list' => [['items' => []], '{"items":[]}'],
            'text' => [['title' => 'Zażółć a/b'], '{"title":"Zażółć a/b"}'],
        ];
    }

    public function testRefusesABodyThatIsNotJson(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json([]));

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('POST', '/v2/orders', ['body' => ['title' => "\xff"]]);
        });

        self::assertInstanceOf(ConfigException::class, $error);
        self::assertCount(0, $http->requests);
    }

    /** @dataProvider retryableStatuses */
    public function testRetriesAReadThreeTimes(int $status): void
    {
        $http = new FakeHttpClient(new Response($status, [], 'busy'));

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('GET', '/v2/products');
        });

        self::assertInstanceOf(HttpException::class, $error);
        self::assertCount(3, $http->requests);
        self::assertSame(3, $error->getAttempts());
        self::assertSame([200, 400], $this->slept);
        self::assertSame(
            $http->requests[0]->getHeaders()['x-request-id'],
            $http->requests[2]->getHeaders()['x-request-id']
        );
    }

    public function retryableStatuses(): array
    {
        return array_map(static function (int $status): array {
            return [$status];
        }, [408, 425, 429, 500, 502, 503, 504]);
    }

    /** @dataProvider finalStatuses */
    public function testDoesNotRetryOtherStatuses(int $status): void
    {
        $http = new FakeHttpClient(new Response($status, [], ''));

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('GET', '/v2/products');
        });

        self::assertInstanceOf(HttpException::class, $error);
        self::assertSame($status, $error->getStatus());
        self::assertCount(1, $http->requests);
    }

    public function finalStatuses(): array
    {
        return [[302], [400], [401], [404], [409], [422], [501]];
    }

    public function testRetriesAFailedConnection(): void
    {
        $http = new FakeHttpClient(new ConnectionException('Connection reset'), FakeHttpClient::json(['ok' => 1]));

        self::assertSame(['ok' => 1], $this->transport($http)->request('GET', '/v2/products'));
        self::assertCount(2, $http->requests);
    }

    public function testReportsAnyExceptionOfTheHttpClientAsANetworkError(): void
    {
        $cause = new \LogicException('No route');
        $http = new FakeHttpClient($cause);

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('POST', '/v2/orders', ['body' => []]);
        });

        self::assertInstanceOf(NetworkException::class, $error);
        self::assertSame($cause, $error->getPrevious());
        self::assertSame('POST /v2/orders', $error->getOperation());
        self::assertSame(1, $error->getAttempts());
        self::assertCount(1, $http->requests);
    }

    public function testDoesNotRetryAWrite(): void
    {
        $http = new FakeHttpClient(new Response(503, [], ''));

        $this->catchError(function () use ($http): void {
            $this->transport($http)->request('POST', '/v2/orders', ['body' => []]);
        });

        self::assertCount(1, $http->requests);
    }

    public function testRetriesAWriteTheCallerCalledIdempotent(): void
    {
        $http = new FakeHttpClient(new Response(503, [], ''));

        $this->catchError(function () use ($http): void {
            $this->transport($http)->request('POST', '/v2/orders', ['body' => []], ['idempotent' => true]);
        });

        self::assertCount(3, $http->requests);
    }

    public function testDoesNotRetryAnErrorThatNamesAPayment(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::error(502, 'UNKNOWN', ['paymentId' => 'p1']));

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('POST', '/v2/orders', ['body' => []], ['idempotent' => true]);
        });

        self::assertInstanceOf(HttpException::class, $error);
        self::assertSame('p1', $error->getPaymentId());
        self::assertCount(1, $http->requests);
    }

    public function testTellsAnAttemptThatTimedOut(): void
    {
        $http = new FakeHttpClient($this->after(60000, FakeHttpClient::json([])));

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('POST', '/v2/orders', ['body' => []]);
        });

        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertSame('attempt', $error->getScope());
        self::assertSame(10000, $error->getTimeoutMs());
        self::assertCount(1, $http->requests);
    }

    public function testKeepsAllAttemptsWithinTheTotalLimit(): void
    {
        $http = new FakeHttpClient($this->after(60000, FakeHttpClient::json([])));
        $start = $this->now;

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('GET', '/v2/products', [], ['totalTimeoutMs' => 15000]);
        });

        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertSame('total', $error->getScope());
        self::assertSame(15000, $error->getTimeoutMs());
        self::assertSame([10000, 4800], array_map(static function (Request $request): int {
            return $request->getTimeoutMs();
        }, $http->requests));
        self::assertSame(15000.0, $this->now - $start);
    }

    /** @dataProvider retryAfter */
    public function testWaitsAsLongAsTheServerAsks(string $header, int $min, int $max): void
    {
        $http = new FakeHttpClient(
            new Response(429, ['Retry-After' => $header], ''),
            FakeHttpClient::json([])
        );

        $this->transport($http)->request('GET', '/v2/products');

        self::assertCount(1, $this->slept);
        self::assertGreaterThanOrEqual($min, $this->slept[0]);
        self::assertLessThanOrEqual($max, $this->slept[0]);
    }

    public function retryAfter(): array
    {
        return [
            'seconds' => ['7', 7000, 7000],
            'date' => [gmdate('D, d M Y H:i:s', time() + 20) . ' GMT', 1000, 20000],
            'date in the past' => ['Wed, 21 Oct 2015 07:28:00 GMT', 0, 0],
            'nonsense' => ['soon', 200, 200],
        ];
    }

    public function testDoesNotWaitPastTheTotalLimit(): void
    {
        $http = new FakeHttpClient(new Response(503, ['retry-after' => '3600'], ''));

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('GET', '/v2/products');
        });

        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertSame('total', $error->getScope());
        self::assertInstanceOf(HttpException::class, $error->getPrevious());
        self::assertSame([], $this->slept);
        self::assertCount(1, $http->requests);
    }

    public function testTakesTheRetrySettingsOfTheClient(): void
    {
        $http = new FakeHttpClient(new Response(503, [], ''));

        $this->catchError(function () use ($http): void {
            $this->transport($http, ['retry' => ['attempts' => 5, 'baseDelayMs' => 10, 'maxDelayMs' => 30]])
                ->request('GET', '/v2/products');
        });

        self::assertSame([10, 20, 30, 30], $this->slept);
    }

    public function testDescribesAnErrorResponse(): void
    {
        $details = [['path' => ['price'], 'message' => 'Required']];
        $http = new FakeHttpClient(
            FakeHttpClient::error(400, 'VALIDATION_ERROR', ['errors' => $details], ['X-Request-Id' => 'from-header'])
        );

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('POST', '/v2/orders', ['body' => []]);
        });

        self::assertInstanceOf(HttpException::class, $error);
        self::assertSame(400, $error->getStatus());
        self::assertSame(400, $error->getCode());
        self::assertSame('VALIDATION_ERROR', $error->getErrorCode());
        self::assertSame($details, $error->getDetails());
        self::assertNull($error->getPaymentId());
        self::assertSame('from-header', $error->getRequestId());
        self::assertSame('Paycadoo responded with HTTP 400 VALIDATION_ERROR: Refused', $error->getMessage());
        self::assertStringContainsString('VALIDATION_ERROR', (string) $error->getBody());
    }

    public function testPrefersTheRequestIdOfTheBodyAndFallsBackToItsOwn(): void
    {
        $http = new FakeHttpClient(
            FakeHttpClient::error(400, 'X', ['requestId' => 'from-body'], ['x-request-id' => 'from-header']),
            new Response(400, [], '<html>')
        );
        $transport = $this->transport($http);
        $call = static function () use ($transport): void {
            $transport->request('GET', '/v2/products');
        };

        self::assertSame('from-body', $this->catchError($call)->getRequestId());
        $own = $this->catchError($call);
        self::assertSame($http->last()->getHeaders()['x-request-id'], $own->getRequestId());
        self::assertRegExpCompat('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $own->getRequestId());
    }

    public function testCutsALongErrorBody(): void
    {
        $http = new FakeHttpClient(new Response(400, [], str_repeat('ż', 5000)));

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('GET', '/v2/products');
        });

        self::assertInstanceOf(HttpException::class, $error);
        self::assertLessThanOrEqual(2048, strlen((string) $error->getBody()));
        self::assertNotFalse(json_encode($error->getBody()), 'cut in the middle of a character');
    }

    /** @dataProvider unusableBodies */
    public function testRefusesASuccessItCannotRead(string $body): void
    {
        $http = new FakeHttpClient(new Response(200, ['x-request-id' => 'r1'], $body));

        $error = $this->catchError(function () use ($http): void {
            $this->transport($http)->request('GET', '/v2/products', ['returns' => ['data' => 'array']]);
        });

        self::assertSame(PaycadooException::class, get_class($error));
        self::assertSame('r1', $error->getRequestId());
        self::assertCount(1, $http->requests);
    }

    public function unusableBodies(): array
    {
        return [
            'html' => ['<html></html>'],
            'empty' => [''],
            'scalar' => ['"text"'],
            'another shape' => ['{}'],
            'another type' => ['{"data":"x"}'],
        ];
    }

    /** @dataProvider badCallOptions */
    public function testRefusesACallOptionItCannotUse(array $options): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json([]));

        $error = $this->catchError(function () use ($http, $options): void {
            $this->transport($http)->request('GET', '/v2/products', [], $options);
        });

        self::assertInstanceOf(ConfigException::class, $error);
        self::assertCount(0, $http->requests);
    }

    public function badCallOptions(): array
    {
        return [
            'unknown' => [['timeout' => 5]],
            'key on another method' => [['idempotencyKey' => 'k']],
            'zero timeout' => [['timeoutMs' => 0]],
            'text timeout' => [['totalTimeoutMs' => '5']],
            'idempotent' => [['idempotent' => 1]],
            'line break in a header' => [['headers' => ['x-a' => "a\r\nx-b: c"]]],
            'line break in a header name' => [['headers' => ["x-a\n" => 'a']]],
            'headers' => [['headers' => 'x-a: b']],
            'header value' => [['headers' => ['x-a' => null]]],
            'request id' => [['requestId' => "a\nb"]],
            'empty request id' => [['requestId' => '']],
        ];
    }

    private static function assertRegExpCompat(string $pattern, ?string $value): void
    {
        self::assertSame(1, preg_match($pattern, (string) $value), (string) $value);
    }
}
