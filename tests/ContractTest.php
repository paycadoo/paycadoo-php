<?php

declare(strict_types=1);

namespace Paycadoo\Tests;

use Paycadoo\Client;
use Paycadoo\ErrorCode;
use Paycadoo\Http\Request;
use Paycadoo\Http\Response;
use Paycadoo\Tests\Support\ApiDocument;
use Paycadoo\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

/** Every operation of the API document has a method, and what the method sends fits the document. */
final class ContractTest extends TestCase
{
    private const ID = '3f2b8c1e-4d5a-4f8b-9c2d-1a2b3c4d5e6f';
    private const OTHER_ID = 'aa11bb22-cc33-4d44-8e55-ff6677889900';
    private const DATE = '2027-01-01T00:00:00Z';
    private const CUSTOMER = [
        'id' => 'user-1',
        'email' => 'buyer@example.com',
        'firstName' => 'Jan',
        'lastName' => 'Kowalski',
    ];
    private const PAYMENT = [
        'id' => self::OTHER_ID,
        'orderId' => self::ID,
        'status' => 'PENDING',
        'amount' => 12900,
        'currency' => 'PLN',
        'orderCurrencyAmount' => 12900,
        'refundedAmount' => 0,
        'isManual' => false,
        'paymentMethodId' => 'blik',
        'externalId' => null,
        'createdAt' => self::DATE,
    ];
    private const ORDER = [
        'id' => self::ID,
        'status' => 'PENDING',
        'merchantId' => 'invoice-1',
        'title' => 'Invoice 1',
        'price' => 12900,
        'currency' => 'PLN',
        'currentPrice' => 12900,
        'paidAmount' => 0,
        'refundedAmount' => 0,
        'remainingAmount' => 12900,
        'customerId' => 'user-1',
        'createdAt' => self::DATE,
        'items' => [],
        'payments' => [self::PAYMENT],
    ];
    private const PRODUCT = [
        'id' => self::ID,
        'externalId' => 'terminal',
        'name' => 'Terminal',
        'price' => 4900,
        'currency' => 'PLN',
        'imageUrl' => null,
    ];
    private const ITEM = [
        'id' => self::ID,
        'subscriptionId' => self::OTHER_ID,
        'externalId' => 'device-1',
        'externalProductId' => 'terminal',
        'productId' => self::ID,
        'name' => 'Terminal',
        'price' => 4900,
        'qty' => 1,
        'details' => null,
        'startsAt' => self::DATE,
        'endsAt' => null,
        'isPaused' => false,
        'product' => null,
        'pauses' => [],
    ];

    /** @return array<string, array{0: callable, 1: array}> operationId => the call and a response of the API */
    private static function calls(): array
    {
        return [
            'createOrder' => [static function (Client $c): array {
                return $c->orders->create([
                    'id' => self::ID,
                    'merchantId' => 'invoice-1',
                    'title' => 'Invoice 1',
                    'price' => 12900,
                    'currency' => 'PLN',
                    'webhookUrl' => 'https://shop.example/webhook',
                    'returnUrl' => 'https://shop.example/thanks',
                    'ip' => '192.0.2.1',
                    'metadata' => [],
                    'items' => [['name' => 'Shoes', 'price' => 12900, 'qty' => 1]],
                    'customer' => self::CUSTOMER,
                ]);
            }, ['orderId' => self::ID, 'paywallUrl' => 'https://pay.example/1']],
            'listInvoiceOrders' => [static function (Client $c): array {
                return $c->orders->listForInvoice('invoice-1', ['onlyWithPayments' => true]);
            }, ['data' => [self::ORDER]]],
            'fillOrderTitles' => [static function (Client $c): int {
                return $c->orders->fillEmptyTitles([['id' => self::ID, 'title' => 'Invoice 1']]);
            }, ['updated' => 1]],
            'getOrder' => [static function (Client $c): ?array {
                return $c->orders->get(self::ID);
            }, self::ORDER],
            'getPaywallUrl' => [static function (Client $c): string {
                return $c->orders->paywallUrl(self::ID);
            }, ['url' => 'https://pay.example/1']],
            'createManualPayment' => [static function (Client $c): array {
                return $c->payments->createManual([
                    'orderId' => self::ID,
                    'paymentMethodId' => 'bank_transfer',
                    'amount' => 12900,
                    'currency' => 'PLN',
                    'externalId' => 'transfer-1',
                    'ip' => '192.0.2.1',
                ]);
            }, ['paymentId' => self::OTHER_ID]],
            'startPayment' => [static function (Client $c): array {
                return $c->payments->create([
                    'orderId' => self::ID,
                    'paymentMethodId' => 'blik',
                    'ip' => '192.0.2.1',
                    'userAgentHeader' => 'Mozilla/5.0',
                    'acceptHeader' => '*/*',
                    'amount' => 12900,
                    'currency' => 'PLN',
                    'fingerprint' => 'f1',
                    'referrer' => 'https://shop.example/cart',
                    'paymentMethodData' => ['blikCode' => '123456', 'blikSave' => true],
                ], ['idempotencyKey' => 'attempt-1']);
            }, self::PAYMENT + ['redirectUrl' => null, 'redirectIframeAllowed' => null, 'rejectReason' => null]],
            'getPayment' => [static function (Client $c): ?array {
                return $c->payments->get(self::OTHER_ID);
            }, self::PAYMENT],
            'refundPayment' => [static function (Client $c): array {
                return $c->payments->refund(['paymentId' => self::OTHER_ID, 'amount' => 100, 'reason' => 'Return']);
            }, ['refundId' => self::ID, 'status' => 'PENDING']],
            'listProducts' => [static function (Client $c): array {
                return $c->products->list([
                    'externalIds' => ['1', '2'],
                    'excludeExternalIds' => ['3', '4'],
                    'sortBy' => 'name',
                ]);
            }, ['data' => [self::PRODUCT]]],
            'getProduct' => [static function (Client $c): ?array {
                return $c->products->get(self::ID);
            }, self::PRODUCT],
            'createSubscription' => [static function (Client $c): array {
                return $c->subscriptions->create([
                    'customer' => self::CUSTOMER,
                    'title' => 'Terminals',
                    'interval' => 'CUSTOM',
                    'customInterval' => ['months' => 2],
                    'firstBillingDate' => self::DATE,
                    'paymentMethod' => 'card',
                    'paymentInAdvance' => false,
                    'webhookUrl' => 'https://shop.example/webhook',
                    'currency' => 'PLN',
                ]);
            }, ['id' => self::ID]],
            'calculateSubscriptionPrice' => [static function (Client $c): array {
                return $c->subscriptions->calculatePrice([
                    'interval' => 'MONTHLY',
                    'startDate' => self::DATE,
                    'billingDate' => '2027-02-01T00:00:00+01:00',
                    'paymentInAdvance' => false,
                    'items' => [['id' => 'a', 'price' => 4900]],
                ]);
            }, ['sum' => 4900, 'items' => [['id' => 'a', 'price' => 4900]]]],
            'getSubscription' => [static function (Client $c): ?array {
                return $c->subscriptions->get(self::ID);
            }, [
                'id' => self::ID,
                'title' => 'Terminals',
                'status' => 'ACTIVE',
                'customerId' => 'user-1',
                'interval' => 'MONTHLY',
                'customInterval' => null,
                'currency' => 'PLN',
                'paymentMethod' => 'card',
                'paymentInAdvance' => false,
                'webhookUrl' => 'https://shop.example/webhook',
                'firstBillingDate' => self::DATE,
                'currentBillingDate' => null,
                'lastBillingDate' => null,
                'createdAt' => self::DATE,
            ]],
            'createSubscriptionItem' => [static function (Client $c): array {
                return $c->subscriptions->items->insert([
                    'subscriptionId' => self::OTHER_ID,
                    'externalId' => 'device-1',
                    'externalProductId' => 'terminal',
                    'productId' => self::ID,
                    'name' => 'Terminal',
                    'imageUrl' => 'https://shop.example/terminal.png',
                    'details' => [],
                    'startsAt' => self::DATE,
                    'prices' => [['price' => 4900, 'qty' => 1]],
                ]);
            }, self::ITEM],
            'listSubscriptionItems' => [static function (Client $c): ?array {
                return $c->subscriptions->items->findActive([
                    'externalId' => 'device-1',
                    'subscriptionId' => self::OTHER_ID,
                    'externalProductIds' => ['terminal', 'gsm'],
                    'excludeExternalProductIds' => ['sim', 'case'],
                ]);
            }, ['data' => [self::ITEM]]],
            'endSubscriptionItems' => [static function (Client $c): int {
                return $c->subscriptions->items->end([
                    'externalId' => 'device-1',
                    'subscriptionId' => self::OTHER_ID,
                    'externalProductIds' => ['terminal'],
                    'onlyWithoutEndDate' => true,
                ], self::DATE);
            }, ['ended' => 1]],
            'updateSubscriptionItem' => [static function (Client $c): ?array {
                return $c->subscriptions->items->setEndsAt(self::ID, self::DATE);
            }, self::ITEM],
            'createVoucher' => [static function (Client $c): array {
                return $c->vouchers->generateOne(['groupId' => self::ID, 'startBalance' => 5000]);
            }, [
                'id' => self::ID,
                'code' => 'ABCD-1234',
                'startBalance' => 5000,
                'currency' => 'PLN',
                'endsAt' => null,
            ]],
        ];
    }

    public function testEveryOperationHasAMethod(): void
    {
        self::assertEqualsCanonicalizing(array_keys(ApiDocument::load()->operations()), array_keys(self::calls()));
    }

    /** @dataProvider operations */
    public function testTheMethodSendsWhatTheDocumentDescribes(string $operationId): void
    {
        $api = ApiDocument::load();
        $operation = $api->operations()[$operationId];
        self::assertArrayHasKey($operationId, self::calls(), 'operation without a method');
        [$call, $answer] = self::calls()[$operationId];
        self::assertSame('', $api->problems($operation['response'], json_decode(json_encode($answer))), 'test answer');

        $http = new FakeHttpClient(new Response($operation['status'], [], (string) json_encode($answer)));
        $call(new Client(['apiKey' => 'test-key', 'httpClient' => $http]));

        self::assertCount(1, $http->requests);
        $request = $http->last();
        self::assertSame($operation['method'], $request->getMethod());
        self::assertSame('test-key', $request->getHeaders()['x-api-key']);
        $this->checkAddress($api, $operation, $request);
        $this->checkHeaders($operation, $request);
        if ($operation['body'] === null) {
            self::assertNull($request->getBody());
        } else {
            self::assertSame('', $api->problems($operation['body'], json_decode((string) $request->getBody())));
        }
    }

    public function operations(): array
    {
        $ids = array_keys(ApiDocument::load()->operations());

        return array_combine($ids, array_map(static function (string $id): array {
            return [$id];
        }, $ids));
    }

    /** The path is the one of this operation, and every query parameter is known. */
    private function checkAddress(ApiDocument $api, array $operation, Request $request): void
    {
        $url = (string) preg_replace('~^https://api\.paycadoo\.com~', '', $request->getUrl());
        [$path, $query] = explode('?', $url, 2) + [1 => ''];
        $pattern = preg_replace('/\{\w+\}/', '[0-9a-f-]{36}', $operation['path']);
        self::assertSame(1, preg_match("~^{$pattern}$~D", $path), "{$path} is not {$operation['path']}");

        $sent = [];
        foreach (array_filter(explode('&', $query)) as $pair) {
            [$name, $value] = array_map('rawurldecode', explode('=', $pair, 2));
            $sent[$name][] = $value;
        }
        $known = [];
        foreach ($operation['parameters'] as $parameter) {
            if ($parameter['in'] !== 'query') {
                continue;
            }
            $name = $parameter['name'];
            $known[] = $name;
            self::assertArrayHasKey($name, $sent, 'the call in this test should use every parameter');
            $type = $parameter['schema']['type'];
            if ($type !== 'array') {
                self::assertCount(1, $sent[$name]);
            }
            $value = $type === 'array' ? $sent[$name] : $sent[$name][0];
            $value = $type === 'boolean' ? json_decode($value) : $value;
            self::assertSame('', $api->problems($parameter['schema'], $value), $name);
        }
        self::assertSame([], array_diff(array_keys($sent), $known), 'unknown query parameters');
    }

    private function checkHeaders(array $operation, Request $request): void
    {
        $described = [];
        foreach ($operation['parameters'] as $parameter) {
            if ($parameter['in'] === 'header') {
                $described[] = strtolower($parameter['name']);
            }
        }
        $usual = ['x-api-key', 'x-request-id', 'accept', 'content-type', 'user-agent'];
        self::assertSame($described, array_values(array_diff(array_keys($request->getHeaders()), $usual)));
    }

    public function testEveryErrorCodeOfTheDocumentHasAConstant(): void
    {
        preg_match_all('/`([^`\n]+)`/', ApiDocument::load()->text(), $quoted);
        preg_match_all('/\b[A-Z][A-Z0-9_]{2,}\b/', implode(' ', $quoted[1]), $words);
        $notErrors = ['CUSTOM', 'GET', 'PAID', 'PENDING', 'REJECTED'];
        $codes = array_diff(array_unique($words[0]), $notErrors);
        $constants = (new \ReflectionClass(ErrorCode::class))->getConstants();

        self::assertGreaterThan(30, count($codes));
        self::assertSame([], array_values(array_diff($codes, $constants)));
        self::assertSame(array_keys($constants), array_values($constants));
    }
}
