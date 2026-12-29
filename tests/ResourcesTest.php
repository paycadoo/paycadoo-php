<?php

declare(strict_types=1);

namespace Paycadoo\Tests;

use Paycadoo\Client;
use Paycadoo\ErrorCode;
use Paycadoo\Exception\ConfigException;
use Paycadoo\Exception\HttpException;
use Paycadoo\Exception\PaycadooException;
use Paycadoo\Exception\TimeoutException;
use Paycadoo\Http\ConnectionException;
use Paycadoo\Http\Response;
use Paycadoo\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

/** What the methods do beyond passing a request on. The requests themselves are in ContractTest. */
final class ResourcesTest extends TestCase
{
    private const DATE = '2026-12-31T00:00:00Z';

    private function client(FakeHttpClient $http, array $options = []): Client
    {
        return new Client($options + [
            'apiKey' => 'test-key',
            'httpClient' => $http,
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

    /** @dataProvider readers */
    public function testReturnsNullOnlyWhenTheApiNamesTheMissingRecord(callable $read, string $code): void
    {
        $http = new FakeHttpClient(
            FakeHttpClient::error(404, $code),
            FakeHttpClient::error(404, 'NOT_FOUND'),
            new Response(404, [], '<html>')
        );
        $client = $this->client($http);

        self::assertNull($read($client));
        foreach ([1, 2] as $_) {
            $error = $this->catchError(static function () use ($read, $client): void {
                $read($client);
            });
            self::assertInstanceOf(HttpException::class, $error);
        }
    }

    public function readers(): array
    {
        return [
            'order' => [static function (Client $c) {
                return $c->orders->get('x');
            }, 'ORDER_NOT_FOUND'],
            'payment' => [static function (Client $c) {
                return $c->payments->get('x');
            }, 'PAYMENT_NOT_FOUND'],
            'product' => [static function (Client $c) {
                return $c->products->get('x');
            }, 'PRODUCT_NOT_FOUND'],
            'subscription' => [static function (Client $c) {
                return $c->subscriptions->get('x');
            }, 'SUBSCRIPTION_NOT_FOUND'],
            'item end date' => [static function (Client $c) {
                return $c->subscriptions->items->setEndsAt('x', self::DATE);
            }, 'SUBSCRIPTION_ITEM_NOT_FOUND'],
        ];
    }

    public function testThrowsWhenTheOrderOfAPaywallAddressIsMissing(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::error(404, 'ORDER_NOT_FOUND'));

        $error = $this->catchError(function () use ($http): void {
            $this->client($http)->orders->paywallUrl('x');
        });

        self::assertInstanceOf(HttpException::class, $error);
        self::assertSame(ErrorCode::ORDER_NOT_FOUND, $error->getErrorCode());
    }

    /** @dataProvider writes */
    public function testSendsAWriteOnce(callable $write): void
    {
        $http = new FakeHttpClient(new Response(503, [], ''));

        $this->catchError(function () use ($write, $http): void {
            $write($this->client($http), []);
        });

        self::assertCount(1, $http->requests);
    }

    /** @dataProvider writes */
    public function testRepeatsAWriteOnlyWhenTheCallerSaysItIsSafe(callable $write, bool $repeatable = true): void
    {
        $http = new FakeHttpClient(new Response(503, [], ''));

        $this->catchError(function () use ($write, $http): void {
            $write($this->client($http), ['idempotent' => true]);
        });

        self::assertCount($repeatable ? 3 : 1, $http->requests);
    }

    public function writes(): array
    {
        return [
            'orders.create' => [static function (Client $c, array $o): void {
                $c->orders->create([], $o);
            }],
            'orders.fillEmptyTitles' => [static function (Client $c, array $o): void {
                $c->orders->fillEmptyTitles([['id' => 'x', 'title' => 'y']], $o);
            }],
            // Only a key makes this one safe, whatever the caller says.
            'payments.create' => [static function (Client $c, array $o): void {
                $c->payments->create(['orderId' => 'x'], $o);
            }, false],
            'payments.createManual' => [static function (Client $c, array $o): void {
                $c->payments->createManual(['orderId' => 'x'], $o);
            }],
            'payments.refund' => [static function (Client $c, array $o): void {
                $c->payments->refund(['paymentId' => 'x'], $o);
            }],
            'subscriptions.create' => [static function (Client $c, array $o): void {
                $c->subscriptions->create([], $o);
            }],
            'subscriptions.items.insert' => [static function (Client $c, array $o): void {
                $c->subscriptions->items->insert(['subscriptionId' => 'x'], $o);
            }],
            'subscriptions.items.end' => [static function (Client $c, array $o): void {
                $c->subscriptions->items->end(['externalId' => 'x'], null, $o);
            }],
            'subscriptions.items.setEndsAt' => [static function (Client $c, array $o): void {
                $c->subscriptions->items->setEndsAt('x', self::DATE, $o);
            }],
            'vouchers.generateOne' => [static function (Client $c, array $o): void {
                $c->vouchers->generateOne([], $o);
            }],
        ];
    }

    public function testRepeatsThePriceCalculationBecauseItSavesNothing(): void
    {
        $http = new FakeHttpClient(new Response(503, [], ''));

        $this->catchError(function () use ($http): void {
            $this->client($http)->subscriptions->calculatePrice([]);
        });

        self::assertCount(3, $http->requests);
    }

    public function testPassesNewFieldsOfTheResponseOn(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['orderId' => 'o', 'paywallUrl' => 'u', 'new' => [1]]));

        self::assertSame(
            ['orderId' => 'o', 'paywallUrl' => 'u', 'new' => [1]],
            $this->client($http)->orders->create([])
        );
    }

    public function testRefusesAnUnknownOptionOfAMethod(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['data' => []]));

        $error = $this->catchError(function () use ($http): void {
            $this->client($http)->products->list(['externalId' => ['1']]);
        });

        self::assertInstanceOf(ConfigException::class, $error);
        self::assertCount(0, $http->requests);
    }

    // Orders

    public function testListsOrdersOfAnInvoice(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['data' => [['id' => 'o1']]]));
        $orders = $this->client($http)->orders;

        self::assertSame([['id' => 'o1']], $orders->listForInvoice('inv/1'));
        self::assertStringEndsWith('/v2/orders?invoiceId=inv%2F1', $http->last()->getUrl());
        $orders->listForInvoice('i', ['onlyWithPayments' => true]);
        self::assertStringEndsWith('?invoiceId=i&onlyWithPayments=true', $http->last()->getUrl());

        self::assertInstanceOf(ConfigException::class, $this->catchError(static function () use ($orders): void {
            $orders->listForInvoice('');
        }));
        self::assertCount(2, $http->requests);
    }

    public function testFillsNoTitlesWithoutARequest(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json([]));

        self::assertSame(0, $this->client($http)->orders->fillEmptyTitles([]));
        self::assertCount(0, $http->requests);
    }

    public function testCreatesAnOrderIdempotently(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['orderId' => 'o1', 'paywallUrl' => 'u'], 201));

        self::assertSame(
            ['orderId' => 'o1', 'paywallUrl' => 'u', 'reused' => false, 'order' => null],
            $this->client($http)->orders->createIdempotent(['merchantId' => 'm1'])
        );
        self::assertCount(1, $http->requests);
    }

    /** @dataProvider lostCreations */
    public function testRecoversTheOrderThatAlreadyExists($failure): void
    {
        $order = ['id' => 'o1', 'merchantId' => 'm1'];
        $http = new FakeHttpClient(
            $failure,
            FakeHttpClient::json(['data' => [['id' => 'o2', 'merchantId' => 'm1/o1'], $order]]),
            FakeHttpClient::json(['url' => 'https://example.com/pay'])
        );

        self::assertSame(
            ['orderId' => 'o1', 'paywallUrl' => 'https://example.com/pay', 'reused' => true, 'order' => $order],
            $this->client($http)->orders->createIdempotent(['merchantId' => 'm1'])
        );
        self::assertSame(['POST', 'GET', 'GET'], array_map(static function ($request): string {
            return $request->getMethod();
        }, $http->requests));
    }

    public function lostCreations(): array
    {
        return [
            'refused as existing' => [FakeHttpClient::error(409, 'ORDER_ALREADY_EXISTS')],
            'lost response' => [new ConnectionException('Timed out', true)],
        ];
    }

    public function testRecoversAClosedOrderWithoutAnAddress(): void
    {
        $http = new FakeHttpClient(
            FakeHttpClient::error(409, 'ORDER_ALREADY_EXISTS'),
            FakeHttpClient::json(['data' => [['id' => 'o1', 'merchantId' => 'm1']]]),
            FakeHttpClient::error(409, 'ORDER_INVALID_STATUS')
        );

        $result = $this->client($http)->orders->createIdempotent(['merchantId' => 'm1']);

        self::assertNull($result['paywallUrl']);
        self::assertTrue($result['reused']);
    }

    /** @dataProvider failedLookups */
    public function testThrowsTheFirstErrorWhenThereIsNoOrderToRecover(Response $lookup): void
    {
        $http = new FakeHttpClient(FakeHttpClient::error(400, 'VALIDATION_ERROR'), $lookup);

        $error = $this->catchError(function () use ($http): void {
            $this->client($http)->orders->createIdempotent(['merchantId' => 'm1']);
        });

        self::assertInstanceOf(HttpException::class, $error);
        self::assertSame('VALIDATION_ERROR', $error->getErrorCode());
    }

    public function failedLookups(): array
    {
        return [
            'none' => [FakeHttpClient::json(['data' => []])],
            'only a later order of the invoice' => [
                FakeHttpClient::json(['data' => [['id' => 'o2', 'merchantId' => 'm1/o1']]]),
            ],
            'lookup failed' => [FakeHttpClient::error(401, 'UNAUTHORIZED')],
        ];
    }

    public function testNeedsAMerchantIdToCreateIdempotently(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json([]));

        foreach ([[], ['merchantId' => null], ['merchantId' => '']] as $input) {
            self::assertInstanceOf(ConfigException::class, $this->catchError(function () use ($http, $input): void {
                $this->client($http)->orders->createIdempotent($input);
            }));
        }
        self::assertCount(0, $http->requests);
    }

    // Payments

    private static function startedPayment(array $overrides = []): Response
    {
        return FakeHttpClient::json($overrides + [
            'id' => 'p1',
            'orderId' => 'o1',
            'status' => 'PENDING',
            'redirectUrl' => 'https://example.com/bank',
            'redirectIframeAllowed' => false,
            'rejectReason' => null,
        ], 201);
    }

    public function testStartsAPayment(): void
    {
        $http = new FakeHttpClient(self::startedPayment());

        $result = $this->client($http)->payments->create(['orderId' => 'o1', 'paymentMethodId' => 'blik']);

        self::assertSame([
            'paymentId' => 'p1',
            'redirectUrl' => 'https://example.com/bank',
            'redirectIframeAllowed' => false,
            'rejectReason' => null,
            'payment' => ['id' => 'p1', 'orderId' => 'o1', 'status' => 'PENDING'],
        ], $result);
        self::assertSame(['paymentMethodId' => 'blik'], $http->lastBody());
        self::assertStringEndsWith('/v2/orders/o1/payments', $http->last()->getUrl());
        self::assertArrayNotHasKey('idempotency-key', $http->last()->getHeaders());
    }

    public function testReturnsAPaymentRejectedAtOnce(): void
    {
        $http = new FakeHttpClient(self::startedPayment([
            'status' => 'REJECTED',
            'redirectUrl' => null,
            'redirectIframeAllowed' => null,
            'rejectReason' => 'BLIK_INVALID_CODE',
        ]));

        $result = $this->client($http)->payments->create(['orderId' => 'o1']);

        self::assertSame('REJECTED', $result['payment']['status']);
        self::assertSame('BLIK_INVALID_CODE', $result['rejectReason']);
        self::assertNull($result['redirectUrl']);
    }

    public function testRepeatsAPaymentOnlyUnderTheSameKey(): void
    {
        $http = new FakeHttpClient(
            new ConnectionException('Connection reset'),
            new Response(503, [], ''),
            self::startedPayment()
        );

        $this->client($http)->payments->create(['orderId' => 'o1'], [
            'idempotencyKey' => 'attempt 1',
            'headers' => ['Idempotency-Key' => 'other'],
        ]);

        self::assertSame(['attempt 1', 'attempt 1', 'attempt 1'], array_map(static function ($request): string {
            return $request->getHeaders()['idempotency-key'];
        }, $http->requests));
    }

    public function testDoesNotRepeatAPaymentWithAKeyWhenTheCallerForbidsIt(): void
    {
        $http = new FakeHttpClient(new Response(503, [], ''));

        $this->catchError(function () use ($http): void {
            $this->client($http)->payments->create(['orderId' => 'o1'], [
                'idempotencyKey' => 'k',
                'idempotent' => false,
            ]);
        });

        self::assertCount(1, $http->requests);
    }

    /**
     * @dataProvider badKeys
     * @param mixed $key
     */
    public function testRefusesAKeyTheServerCouldReadDifferently($key): void
    {
        $http = new FakeHttpClient(self::startedPayment());

        $error = $this->catchError(function () use ($http, $key): void {
            $this->client($http)->payments->create(['orderId' => 'o1'], ['idempotencyKey' => $key]);
        });

        self::assertInstanceOf(ConfigException::class, $error);
        self::assertCount(0, $http->requests);
    }

    public function badKeys(): array
    {
        return [
            'empty' => [''],
            'null' => [null],
            'number' => [7],
            'too long' => [str_repeat('a', 256)],
            'line break' => ["a\n"],
            'letters outside ASCII' => ['ż'],
            'space at the end' => ['a '],
        ];
    }

    public function testTakesTheLongestKey(): void
    {
        $http = new FakeHttpClient(self::startedPayment());

        $this->client($http)->payments->create(['orderId' => 'o1'], ['idempotencyKey' => str_repeat('a', 255)]);

        self::assertCount(1, $http->requests);
    }

    /** @dataProvider paymentTimeouts */
    public function testGivesAPaymentItsOwnTimeLimit(array $options, int $min, int $max): void
    {
        $http = new FakeHttpClient(self::startedPayment());

        $this->client($http, ['timeoutMs' => 1000, 'totalTimeoutMs' => 2000])
            ->payments->create(['orderId' => 'o1'], $options);

        self::assertGreaterThan($min, $http->last()->getTimeoutMs());
        self::assertLessThanOrEqual($max, $http->last()->getTimeoutMs());
    }

    public function paymentTimeouts(): array
    {
        return [
            'default' => [[], 89000, 90000],
            'one attempt' => [['timeoutMs' => 50000], 49999, 50000],
            'whole call' => [['totalTimeoutMs' => 40000], 39000, 40000],
        ];
    }

    public function testNeedsAnOrderToStartAPayment(): void
    {
        $http = new FakeHttpClient(self::startedPayment());

        self::assertInstanceOf(ConfigException::class, $this->catchError(function () use ($http): void {
            $this->client($http)->payments->create(['paymentMethodId' => 'blik']);
        }));
        self::assertCount(0, $http->requests);
    }

    public function testTellsATimedOutPayment(): void
    {
        $http = new FakeHttpClient(new ConnectionException('Timed out', true));

        $error = $this->catchError(function () use ($http): void {
            $this->client($http)->payments->create(['orderId' => 'o1'], ['timeoutMs' => 5]);
        });

        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertCount(1, $http->requests);
    }

    // Products

    public function testListsProducts(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['data' => [['id' => 'p1'], ['id' => 'p2']]]));
        $products = $this->client($http)->products;

        self::assertCount(2, $products->list());
        self::assertStringEndsWith('/v2/products', $http->last()->getUrl());

        // Keys left by array_filter() and numbers made of array keys do not matter.
        $products->list(['externalIds' => [3 => 1, 5 => '2'], 'excludeExternalIds' => ['x'], 'sortBy' => 'name']);
        self::assertStringEndsWith(
            '?externalId=1&externalId=2&excludeExternalId=x&sortBy=name',
            $http->last()->getUrl()
        );

        self::assertSame(['id' => 'p1'], $products->getByExternalId('1'));
        self::assertStringEndsWith('?externalId=1', $http->last()->getUrl());
    }

    public function testReturnsNullForAnUnknownExternalId(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['data' => []]));

        self::assertNull($this->client($http)->products->getByExternalId('1'));
    }

    /** @dataProvider lists */
    public function testAnEmptyListOfIdsMatchesNothing(callable $list): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['data' => [['id' => 'x']]]));

        self::assertSame([], $list($this->client($http), []));
        foreach ([[null], 'x', ['a', false]] as $lost) {
            self::assertInstanceOf(ConfigException::class, $this->catchError(function () use ($list, $http, $lost): void {
                $list($this->client($http), $lost);
            }));
        }
        self::assertCount(0, $http->requests);
    }

    public function lists(): array
    {
        return [
            'products' => [static function (Client $c, $ids): array {
                return $c->products->list(['externalIds' => $ids]);
            }],
            'items' => [static function (Client $c, $ids): array {
                return $c->subscriptions->items->list(['externalId' => 'x', 'externalProductIds' => $ids]);
            }],
        ];
    }

    // Subscription items

    public function testPutsTheSubscriptionOfAnItemInThePath(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['id' => 'i1'], 201));

        $this->client($http)->subscriptions->items->insert(['subscriptionId' => 's1', 'details' => []]);

        self::assertStringEndsWith('/v2/subscriptions/s1/items', $http->last()->getUrl());
        self::assertSame('{"details":{}}', $http->last()->getBody());
    }

    public function testListsItemsByEveryFilter(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['data' => [['id' => 'i1']]]));

        self::assertSame([['id' => 'i1']], $this->client($http)->subscriptions->items->list([
            'externalId' => 'd1',
            'subscriptionId' => 's1',
            'externalProductIds' => ['1', '2'],
            'excludeExternalProductIds' => ['gsm'],
            'timeoutMs' => 5000,
        ]));
        self::assertStringEndsWith(
            '/v2/subscription-items?externalId=d1&subscriptionId=s1&externalProductId=1&externalProductId=2'
                . '&excludeExternalProductId=gsm',
            $http->last()->getUrl()
        );
    }

    public function testFindsTheItemThatRunsAndTheOneThatIsPlanned(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['data' => [['id' => 'first'], ['id' => 'last']]]));
        $items = $this->client($http)->subscriptions->items;

        self::assertSame('first', $items->findActive(['externalId' => 'd1'])['id']);
        self::assertStringEndsWith('?externalId=d1&state=active', $http->last()->getUrl());
        self::assertSame('first', $items->findScheduled()['id']);
        self::assertStringEndsWith('?state=scheduled', $http->last()->getUrl());
        self::assertSame('first', $items->findScheduled(['pick' => 'earliest'])['id']);
        self::assertSame('last', $items->findScheduled(['pick' => 'latest'])['id']);
        self::assertInstanceOf(ConfigException::class, $this->catchError(static function () use ($items): void {
            $items->findScheduled(['pick' => 'newest']);
        }));
    }

    public function testFindsNoItem(): void
    {
        $items = $this->client(new FakeHttpClient(FakeHttpClient::json(['data' => []])))->subscriptions->items;

        self::assertNull($items->findActive());
        self::assertNull($items->findScheduled(['pick' => 'latest']));
    }

    public function testEndsItems(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['ended' => 2]));
        $items = $this->client($http)->subscriptions->items;

        self::assertSame(2, $items->end(['externalId' => 'd1']));
        self::assertSame(['externalId' => 'd1'], $http->lastBody());

        $filter = ['subscriptionId' => 's1', 'externalProductIds' => ['gsm'], 'onlyWithoutEndDate' => true];
        $items->end($filter, self::DATE);
        self::assertSame($filter + ['endsAt' => self::DATE], $http->lastBody());
    }

    public function testSendsIdsOfItemsToEndAsText(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['ended' => 1]));

        $this->client($http)->subscriptions->items->end([
            'externalId' => 7,
            'subscriptionId' => 8,
            'externalProductIds' => [9],
        ]);

        self::assertSame(
            ['externalId' => '7', 'subscriptionId' => '8', 'externalProductIds' => ['9']],
            $http->lastBody()
        );
    }

    public function testEndsNothingForAnEmptyListOfProducts(): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['ended' => 2]));

        self::assertSame(0, $this->client($http)->subscriptions->items->end([
            'externalId' => 'd1',
            'externalProductIds' => [],
        ]));
        self::assertCount(0, $http->requests);
    }

    /** @dataProvider lostFilters */
    public function testRefusesToEndItemsByAFilterThatLostAKey(array $filter): void
    {
        $http = new FakeHttpClient(FakeHttpClient::json(['ended' => 2]));

        $error = $this->catchError(function () use ($http, $filter): void {
            $this->client($http)->subscriptions->items->end($filter);
        });

        self::assertInstanceOf(ConfigException::class, $error);
        self::assertCount(0, $http->requests);
    }

    public function lostFilters(): array
    {
        return [
            'nothing' => [[]],
            'only a product' => [['externalProductIds' => ['gsm']]],
            'null device' => [['externalId' => null, 'subscriptionId' => 's1']],
            'empty device' => [['externalId' => '', 'subscriptionId' => 's1']],
            'device from a missing value' => [['externalId' => false, 'subscriptionId' => 's1']],
            'empty subscription' => [['externalId' => 'd1', 'subscriptionId' => '']],
            'null products' => [['externalId' => 'd1', 'externalProductIds' => null]],
            'null among products' => [['externalId' => 'd1', 'externalProductIds' => [null]]],
        ];
    }
}
