<?php

declare(strict_types=1);

namespace Paycadoo;

use Paycadoo\Internal\Transport;
use Paycadoo\Resource\Orders;
use Paycadoo\Resource\Payments;
use Paycadoo\Resource\Products;
use Paycadoo\Resource\Subscriptions;
use Paycadoo\Resource\Vouchers;

/**
 * Client of the Paycadoo API v2.
 *
 * Inputs and results are associative arrays with the field names of the API. Amounts are
 * integers in minor units, dates are RFC 3339 strings with a time zone.
 */
final class Client
{
    /** @var Orders */
    public $orders;

    /** @var Payments */
    public $payments;

    /** @var Products */
    public $products;

    /** @var Subscriptions */
    public $subscriptions;

    /** @var Vouchers */
    public $vouchers;

    /**
     * Options:
     * - `apiKey` (required): API key of the project;
     * - `endpoint`: address of the API, `https://api.paycadoo.com` by default;
     * - `timeoutMs`: limit of one request, 10000 by default;
     * - `totalTimeoutMs`: limit of a whole call with its retries, 30000 by default;
     * - `retry`: `attempts` (3), `baseDelayMs` (200), `maxDelayMs` (5000);
     * - `headers`: added to every request;
     * - `httpClient`: a `Paycadoo\Http\HttpClient` to use instead of curl.
     *
     * @throws Exception\ConfigException
     */
    public function __construct(
        #[\SensitiveParameter]
        array $options
    ) {
        // Stack traces show arguments as they are now, so the key must not stay there.
        $config = $options;
        $options = [];

        $transport = new Transport($config);
        $this->orders = new Orders($transport);
        $this->payments = new Payments($transport);
        $this->products = new Products($transport);
        $this->subscriptions = new Subscriptions($transport);
        $this->vouchers = new Vouchers($transport);
    }
}
