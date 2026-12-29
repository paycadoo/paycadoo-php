<?php

declare(strict_types=1);

namespace Paycadoo\Resource;

use Paycadoo\Internal\Options;
use Paycadoo\Internal\Transport;

final class Products
{
    /** @var Transport */
    private $transport;

    /** @internal */
    public function __construct(Transport $transport)
    {
        $this->transport = $transport;
    }

    /**
     * Every matching product, without deleted ones.
     *
     * Options: `externalIds` keeps only these (an empty array keeps none),
     * `excludeExternalIds` drops these, `sortBy` can be `name`.
     *
     * @return array[]
     */
    public function list(array $options = []): array
    {
        $filter = Options::take($options, ['externalIds', 'excludeExternalIds', 'sortBy']);
        $externalIds = Options::ids('externalIds', $filter['externalIds']);
        // No parameter means no filter, so an empty list would return everything.
        if ($externalIds === []) {
            return [];
        }

        return $this->transport->request('GET', '/v2/products', [
            'query' => [
                'externalId' => $externalIds,
                'excludeExternalId' => Options::ids('excludeExternalIds', $filter['excludeExternalIds']),
                'sortBy' => $filter['sortBy'],
            ],
            'returns' => ['data' => 'array'],
        ], $options)['data'];
    }

    /** One product, `null` when there is none or it was deleted. */
    public function get(string $id, array $options = []): ?array
    {
        return $this->transport->requestOrNull('GET', '/v2/products/{id}', ['params' => ['id' => $id]], $options);
    }

    /** The product with your own id, `null` when there is none. */
    public function getByExternalId(string $externalId, array $options = []): ?array
    {
        return $this->list(['externalIds' => [$externalId]] + $options)[0] ?? null;
    }
}
