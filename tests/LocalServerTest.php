<?php

declare(strict_types=1);

namespace Paycadoo\Tests;

use Paycadoo\Client;
use Paycadoo\Exception\HttpException;
use Paycadoo\Exception\NetworkException;
use Paycadoo\Exception\PaycadooException;
use Paycadoo\Exception\TimeoutException;
use Paycadoo\Tests\Support\LocalServer;
use PHPUnit\Framework\TestCase;

/** Counts what really reaches a server: a second write here would be a second charge. */
final class LocalServerTest extends TestCase
{
    /** @var LocalServer */
    private $server;

    protected function setUp(): void
    {
        $this->server = new LocalServer();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    private function client(string $scenario): Client
    {
        return new Client([
            'apiKey' => 'test-key',
            'endpoint' => $this->server->endpoint(),
            'headers' => ['x-scenario' => $scenario],
            'retry' => ['baseDelayMs' => 0],
        ]);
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

    public function testSendsTheRequestAsItIs(): void
    {
        $payment = $this->client('')->payments->create(
            ['orderId' => 'o 1', 'paymentMethodId' => 'żółw'],
            ['idempotencyKey' => 'k1']
        );

        self::assertSame('p1', $payment['paymentId']);
        self::assertSame([[
            'method' => 'POST',
            'uri' => '/v2/orders/o%201/payments',
            'key' => 'k1',
            'apiKey' => 'test-key',
            'body' => '{"paymentMethodId":"żółw"}',
        ]], $this->server->requests());
    }

    public function testSendsAWriteThatTimedOutOnce(): void
    {
        $error = $this->catchError(function (): void {
            $this->client('slow')->orders->create(['title' => 'a'], ['timeoutMs' => 200]);
        });

        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertSame('attempt', $error->getScope());
        self::assertCount(1, $this->server->requests());
    }

    public function testSendsAPaymentWithoutAKeyOnce(): void
    {
        $error = $this->catchError(function (): void {
            $this->client('slow')->payments->create(['orderId' => 'o1'], ['timeoutMs' => 200, 'idempotent' => true]);
        });

        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertCount(1, $this->server->requests());
    }

    public function testRepeatsAReadAfter503(): void
    {
        self::assertSame('p1', $this->client('busy')->payments->get('p1')['id']);
        self::assertSame(['GET', 'GET'], array_column($this->server->requests(), 'method'));
    }

    public function testRepeatsAPaymentUnderTheSameKey(): void
    {
        $this->client('busy')->payments->create(['orderId' => 'o1'], ['idempotencyKey' => 'k1']);

        self::assertSame(['k1', 'k1'], array_column($this->server->requests(), 'key'));
    }

    public function testDoesNotRepeatAPaymentTheProviderRefused(): void
    {
        $error = $this->catchError(function (): void {
            $this->client('refused by provider')->payments->create(['orderId' => 'o1'], ['idempotencyKey' => 'k1']);
        });

        self::assertInstanceOf(HttpException::class, $error);
        self::assertSame('p1', $error->getPaymentId());
        self::assertCount(1, $this->server->requests());
    }

    public function testDoesNotFollowARedirect(): void
    {
        $error = $this->catchError(function (): void {
            $this->client('redirect')->payments->get('p1');
        });

        self::assertInstanceOf(HttpException::class, $error);
        self::assertSame(307, $error->getStatus());
        self::assertSame(['/v2/payments/p1'], array_column($this->server->requests(), 'uri'));
    }

    /**
     * The status said 201, but the answer did not arrive whole: the outcome is unknown.
     *
     * @dataProvider brokenBodies
     */
    public function testTreatsAnAnswerThatBreaksOffAsNoAnswer(string $scenario, string $exception): void
    {
        $error = $this->catchError(function () use ($scenario): void {
            $this->client($scenario)->payments->create(['orderId' => 'o1'], ['timeoutMs' => 1000]);
        });

        self::assertInstanceOf($exception, $error);
        self::assertCount(1, $this->server->requests());
    }

    /** @dataProvider brokenBodies */
    public function testRepeatsAReadWhoseAnswerBrokeOff(string $scenario): void
    {
        self::assertSame('p1', $this->client($scenario)->payments->get('p1', ['timeoutMs' => 1000])['id']);
        self::assertCount(2, $this->server->requests());
    }

    /** @dataProvider brokenBodies */
    public function testRepeatsAPaymentWithAKeyWhoseAnswerBrokeOff(string $scenario): void
    {
        $this->client($scenario)->payments->create(
            ['orderId' => 'o1'],
            ['timeoutMs' => 1000, 'idempotencyKey' => 'k1']
        );

        self::assertSame(['k1', 'k1'], array_column($this->server->requests(), 'key'));
    }

    public function brokenBodies(): array
    {
        return [
            'connection closed too early' => ['cut body', NetworkException::class],
            'body that never ends' => ['stuck body', TimeoutException::class],
        ];
    }

    public function testReportsAServerThatIsNotThere(): void
    {
        $client = new Client(['apiKey' => 'test-key', 'endpoint' => 'http://127.0.0.1:1', 'retry' => ['attempts' => 1]]);

        self::assertInstanceOf(NetworkException::class, $this->catchError(static function () use ($client): void {
            $client->payments->get('p1');
        }));
    }
}
