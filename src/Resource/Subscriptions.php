<?php

declare(strict_types=1);

namespace Paycadoo\Resource;

use Paycadoo\Internal\Transport;

final class Subscriptions
{
    /** @var SubscriptionItems */
    public $items;

    /** @var Transport */
    private $transport;

    /** @internal */
    public function __construct(Transport $transport)
    {
        $this->transport = $transport;
        $this->items = new SubscriptionItems($transport);
    }

    /**
     * Creates a subscription without items; add them with `items->insert`. Never repeated on
     * its own: a repeat would be a second subscription.
     *
     * @return array `id`
     */
    public function create(array $input, array $options = []): array
    {
        return $this->transport->request('POST', '/v2/subscriptions', ['body' => $input], $options);
    }

    /** One subscription without its items, `null` when there is none. */
    public function get(string $id, array $options = []): ?array
    {
        return $this->transport->requestOrNull('GET', '/v2/subscriptions/{id}', ['params' => ['id' => $id]], $options);
    }

    /**
     * What the period that ends on `billingDate` would cost. Saves nothing, so it is repeated
     * like a read.
     *
     * @return array `sum` and `items`, the price of each one
     */
    public function calculatePrice(array $input, array $options = []): array
    {
        return $this->transport->request(
            'POST',
            '/v2/subscriptions/price',
            ['body' => $input],
            $options + ['idempotent' => true]
        );
    }
}
