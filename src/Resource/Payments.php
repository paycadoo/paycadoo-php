<?php

declare(strict_types=1);

namespace Paycadoo\Resource;

use Paycadoo\Exception\ConfigException;
use Paycadoo\Internal\Options;
use Paycadoo\Internal\Transport;

final class Payments
{
    /** The gateway gives the payment provider up to 75 seconds, so it must not be cut off earlier. */
    private const CREATE_TIMEOUT_MS = 90000;

    /** @var Transport */
    private $transport;

    /** @internal */
    public function __construct(Transport $transport)
    {
        $this->transport = $transport;
    }

    /**
     * Starts a payment of `orderId` with the chosen method and says where to send the buyer.
     *
     * Repeated on its own only with the option `idempotencyKey` (1 to 255 printable ASCII
     * characters), always under that same key. Without one it is sent once, whatever
     * `idempotent` says. After a timeout, a broken connection, a 5xx or an answer that cannot
     * be read the buyer may still be charged, so look at the `payments` of the order before
     * you try again.
     *
     * A payment the provider rejected at once is a result, not an exception: `status` of the
     * payment is `REJECTED` and `rejectReason` says why.
     *
     * The time limits of the client do not apply here: one attempt and the whole call have
     * 90 seconds, unless this call sets its own.
     *
     * @return array `paymentId`, `redirectUrl` (`null` when there is nowhere to redirect),
     *               `redirectIframeAllowed`, `rejectReason`, `payment`
     */
    public function create(array $input, array $options = []): array
    {
        $hasKey = array_key_exists('idempotencyKey', $options);
        $key = Options::take($options, ['idempotencyKey'])['idempotencyKey'];
        $options = Options::call($options);
        if ($hasKey) {
            // No space at either end: HTTP trims it, and the server would see another key.
            if (!is_string($key) || preg_match('/^(?! )[\x20-\x7e]{1,255}(?<! )$/D', $key) !== 1) {
                throw new ConfigException(
                    'Paycadoo option `idempotencyKey` must be 1 to 255 printable ASCII characters'
                        . ' without a space at either end'
                );
            }
            $options['headers']['idempotency-key'] = $key;
        }
        $options['idempotent'] = $hasKey && ($options['idempotent'] ?? true);

        $payment = $this->transport->request('POST', '/v2/orders/{id}/payments', [
            'params' => ['id' => $input['orderId'] ?? null],
            'body' => array_diff_key($input, ['orderId' => true]),
            'returns' => ['id' => 'string'],
        ], $options + ['timeoutMs' => self::CREATE_TIMEOUT_MS, 'totalTimeoutMs' => self::CREATE_TIMEOUT_MS]);

        $answer = Options::take($payment, ['redirectUrl', 'redirectIframeAllowed', 'rejectReason']);

        return ['paymentId' => $payment['id']] + $answer + ['payment' => $payment];
    }

    /**
     * Records a payment of `orderId` received outside Paycadoo, a bank transfer for one.
     * Never repeated on its own: a repeat would book the money twice.
     *
     * @return array `paymentId`
     */
    public function createManual(array $input, array $options = []): array
    {
        return $this->transport->request('POST', '/v2/orders/{id}/manual-payments', [
            'params' => ['id' => $input['orderId'] ?? null],
            'body' => array_diff_key($input, ['orderId' => true]),
        ], $options);
    }

    /** One payment, `null` when there is none. */
    public function get(string $id, array $options = []): ?array
    {
        return $this->transport->requestOrNull('GET', '/v2/payments/{id}', ['params' => ['id' => $id]], $options);
    }

    /**
     * Refunds `amount` of `paymentId`. Never repeated on its own: each call moves money.
     * Refused with `REFUND_AMOUNT_EXCEEDED`, `REFUND_IN_PROGRESS` or `PAYMENT_NOT_REFUNDABLE`.
     *
     * @return array `refundId`, `status`
     */
    public function refund(array $input, array $options = []): array
    {
        return $this->transport->request('POST', '/v2/payments/{id}/refunds', [
            'params' => ['id' => $input['paymentId'] ?? null],
            'body' => array_diff_key($input, ['paymentId' => true]),
        ], $options);
    }
}
