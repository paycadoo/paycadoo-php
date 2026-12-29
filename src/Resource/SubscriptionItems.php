<?php

declare(strict_types=1);

namespace Paycadoo\Resource;

use Paycadoo\Exception\ConfigException;
use Paycadoo\Internal\Options;
use Paycadoo\Internal\Transport;

/**
 * Items of subscriptions. `list`, `findActive` and `findScheduled` take filters among their
 * options, and an item must match every one given: `externalId`, `subscriptionId`,
 * `externalProductIds` (an empty array matches nothing), `excludeExternalProductIds`.
 */
final class SubscriptionItems
{
    /** @var Transport */
    private $transport;

    /** @internal */
    public function __construct(Transport $transport)
    {
        $this->transport = $transport;
    }

    /**
     * Adds an item to `subscriptionId`. Never repeated on its own: a repeat would be a second
     * item to pay for.
     *
     * @return array the item
     */
    public function insert(array $input, array $options = []): array
    {
        return $this->transport->request('POST', '/v2/subscriptions/{id}/items', [
            'params' => ['id' => $input['subscriptionId'] ?? null],
            'body' => array_diff_key($input, ['subscriptionId' => true]),
        ], $options);
    }

    /**
     * Every matching item that has not ended, the newest first.
     *
     * @return array[]
     */
    public function list(array $options = []): array
    {
        return $this->query($options, null);
    }

    /** The item running now, by the clock of the server; the newest when there are more. */
    public function findActive(array $options = []): ?array
    {
        return $this->query($options, 'active')[0] ?? null;
    }

    /**
     * The item that has not started yet. When there are more, option `pick` chooses:
     * `earliest` (default) or `latest`.
     */
    public function findScheduled(array $options = []): ?array
    {
        $pick = Options::take($options, ['pick'])['pick'] ?? 'earliest';
        if ($pick !== 'earliest' && $pick !== 'latest') {
            throw new ConfigException('Paycadoo option `pick` must be `earliest` or `latest`');
        }
        // The earliest start comes first.
        $items = $this->query($options, 'scheduled');

        return $items[$pick === 'latest' ? count($items) - 1 : 0] ?? null;
    }

    /**
     * Ends the matching items that have not ended yet and returns how many changed. Without
     * `$endsAt` they end now. Never repeated on its own: a late repeat could end an item
     * added in the meantime.
     *
     * `$filter`: `externalId` or `subscriptionId` (at least one), `externalProductIds`,
     * `onlyWithoutEndDate` to leave alone items that already have an end date.
     */
    public function end(array $filter, ?string $endsAt = null, array $options = []): int
    {
        // A key without a value must not drop out of the filter: "items of this device"
        // would become "every item of the subscription".
        foreach ($filter as $name => $value) {
            $isId = $name === 'externalId' || $name === 'subscriptionId';
            if ($value === null || $value === '' || ($isId && !is_string($value) && !is_int($value))) {
                throw new ConfigException("Paycadoo subscriptions->items->end got no value for `{$name}`");
            }
            if ($isId) {
                // The API takes only text, and an id from a database is often an integer.
                $filter[$name] = (string) $value;
            }
        }
        if (!isset($filter['externalId']) && !isset($filter['subscriptionId'])) {
            throw new ConfigException('Paycadoo subscriptions->items->end needs `externalId` or `subscriptionId`');
        }
        if (isset($filter['externalProductIds'])) {
            $filter['externalProductIds'] = Options::ids('externalProductIds', $filter['externalProductIds']);
            if ($filter['externalProductIds'] === []) {
                return 0;
            }
        }
        if ($endsAt !== null) {
            $filter['endsAt'] = $endsAt;
        }

        return $this->transport->request('POST', '/v2/subscription-items/end', [
            'body' => $filter,
            'returns' => ['ended' => 'integer'],
        ], $options)['ended'];
    }

    /** Sets the end date of one item, `null` when there is no such item. Never repeated on its own. */
    public function setEndsAt(string $id, string $endsAt, array $options = []): ?array
    {
        return $this->transport->requestOrNull('PATCH', '/v2/subscription-items/{id}', [
            'params' => ['id' => $id],
            'body' => ['endsAt' => $endsAt],
        ], $options);
    }

    private function query(array $options, ?string $state): array
    {
        $filter = Options::take(
            $options,
            ['externalId', 'subscriptionId', 'externalProductIds', 'excludeExternalProductIds']
        );
        foreach (['externalId', 'subscriptionId'] as $name) {
            if ($filter[$name] !== null && !is_string($filter[$name]) && !is_int($filter[$name])) {
                throw new ConfigException("Paycadoo option `{$name}` must be a string");
            }
        }
        $productIds = Options::ids('externalProductIds', $filter['externalProductIds']);
        // No parameter means no filter, so an empty list would return everything.
        if ($productIds === []) {
            return [];
        }

        return $this->transport->request('GET', '/v2/subscription-items', [
            'query' => [
                'externalId' => $filter['externalId'],
                'subscriptionId' => $filter['subscriptionId'],
                'externalProductId' => $productIds,
                'excludeExternalProductId' => Options::ids(
                    'excludeExternalProductIds',
                    $filter['excludeExternalProductIds']
                ),
                'state' => $state,
            ],
            'returns' => ['data' => 'array'],
        ], $options)['data'];
    }
}
