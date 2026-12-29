<?php

declare(strict_types=1);

namespace Paycadoo\Resource;

use Paycadoo\ErrorCode;
use Paycadoo\Exception\ConfigException;
use Paycadoo\Exception\HttpException;
use Paycadoo\Exception\PaycadooException;
use Paycadoo\Internal\Options;
use Paycadoo\Internal\Transport;

final class Orders
{
    /** @var Transport */
    private $transport;

    /** @internal */
    public function __construct(Transport $transport)
    {
        $this->transport = $transport;
    }

    /**
     * Creates an order. Never repeated on its own: after a timeout the order may exist, and
     * a second attempt could be a second order. Use `createIdempotent` instead.
     *
     * An `id` or `merchantId` already taken fails with `ORDER_ALREADY_EXISTS`.
     *
     * @return array `orderId`, `paywallUrl`
     */
    public function create(array $input, array $options = []): array
    {
        return $this->transport->request('POST', '/v2/orders', ['body' => $input], $options);
    }

    /**
     * Creates an order, or recovers the one that already exists under this `merchantId`.
     *
     * Recovery runs after any failure, not only `ORDER_ALREADY_EXISTS`: when a response is
     * lost after the order was written, the error is a timeout. When there is no such order,
     * the original error is thrown.
     *
     * @return array `orderId`, `paywallUrl` (`null` when the recovered order takes no more
     *               payments), `reused`, `order` (the recovered order, `null` for a new one)
     */
    public function createIdempotent(array $input, array $options = []): array
    {
        $merchantId = $input['merchantId'] ?? null;
        if (!is_string($merchantId) || $merchantId === '') {
            throw new ConfigException('Paycadoo orders->createIdempotent needs a `merchantId`');
        }

        try {
            return $this->create($input, $options) + ['reused' => false, 'order' => null];
        } catch (ConfigException $error) {
            throw $error;
        } catch (PaycadooException $error) {
            $order = $this->findByMerchantId($merchantId, $options);
            if ($order === null) {
                throw $error;
            }
        }

        try {
            $paywallUrl = $this->paywallUrl($order['id'], $options);
        } catch (HttpException $error) {
            if ($error->getErrorCode() !== ErrorCode::ORDER_INVALID_STATUS) {
                throw $error;
            }
            $paywallUrl = null;
        }

        return ['orderId' => $order['id'], 'paywallUrl' => $paywallUrl, 'reused' => true, 'order' => $order];
    }

    /** One order with its items and payments, `null` when there is none. */
    public function get(string $id, array $options = []): ?array
    {
        return $this->transport->requestOrNull('GET', '/v2/orders/{id}', ['params' => ['id' => $id]], $options);
    }

    /**
     * Every order of one invoice, newest first: an invoice whose order expired or was
     * refunded has more than one. Matches the `id` or `merchantId` of an order, and a
     * `merchantId` of the form `<invoice>/<closed order>`.
     *
     * Option `onlyWithPayments`: only orders that are paid or have a paid or pending payment.
     *
     * @return array[]
     */
    public function listForInvoice(string $invoiceId, array $options = []): array
    {
        $filter = Options::take($options, ['onlyWithPayments']);
        if ($invoiceId === '') {
            throw new ConfigException('Paycadoo orders->listForInvoice needs an invoice id');
        }
        if ($filter['onlyWithPayments'] !== null && !is_bool($filter['onlyWithPayments'])) {
            throw new ConfigException('Paycadoo option `onlyWithPayments` must be a boolean');
        }

        return $this->transport->request('GET', '/v2/orders', [
            'query' => ['invoiceId' => $invoiceId, 'onlyWithPayments' => $filter['onlyWithPayments'] ?: null],
            'returns' => ['data' => 'array'],
        ], $options)['data'];
    }

    /**
     * Sets titles of orders that have none and returns how many changed. An order that
     * already has a title is left alone. Never repeated on its own.
     *
     * @param array[] $orders each with `id` and `title`
     */
    public function fillEmptyTitles(array $orders, array $options = []): int
    {
        if ($orders === []) {
            return 0;
        }

        return $this->transport->request('POST', '/v2/orders/fill-titles', [
            'body' => ['orders' => array_values($orders)],
            'returns' => ['updated' => 'integer'],
        ], $options)['updated'];
    }

    /** Address of the payment page. An order that takes no more payments fails with `ORDER_INVALID_STATUS`. */
    public function paywallUrl(string $orderId, array $options = []): string
    {
        return $this->transport->request('GET', '/v2/orders/{id}/paywall-url', [
            'params' => ['id' => $orderId],
            'returns' => ['url' => 'string'],
        ], $options)['url'];
    }

    private function findByMerchantId(string $merchantId, array $options): ?array
    {
        try {
            $orders = $this->listForInvoice($merchantId, $options);
        } catch (PaycadooException $error) {
            // The caller needs to see why the order was not created, not this.
            return null;
        }
        foreach ($orders as $order) {
            // The list also has orders with this `id` and later orders of the same invoice.
            if (($order['merchantId'] ?? null) === $merchantId) {
                return $order;
            }
        }

        return null;
    }
}
