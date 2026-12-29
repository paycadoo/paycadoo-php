# Paycadoo PHP client

Official PHP client for the [Paycadoo](https://paycadoo.com) API v2: a method for every operation,
time limits and retries that never repeat a payment by accident, exceptions with error codes, and
webhook verification.

For your server only. The API key is a secret and must never reach a browser.

## Installation

```bash
composer require paycadoo/client
```

PHP 7.4 or newer with the `curl` and `json` extensions. There are no other dependencies.

## First payment

```php
use Paycadoo\Client;

$paycadoo = new Client(['apiKey' => getenv('PAYCADOO_API_KEY')]);

$order = $paycadoo->orders->create([
    'merchantId' => 'invoice-1', // your own id; a second order with the same one is refused
    'title' => 'Invoice 1',
    'price' => 12900, // 129.00 PLN
    'currency' => 'PLN',
    'customer' => [
        'id' => 'user-1',
        'email' => 'buyer@example.com',
        'firstName' => 'Jan',
        'lastName' => 'Kowalski',
    ],
    'webhookUrl' => 'https://shop.example/webhooks/paycadoo',
    'returnUrl' => 'https://shop.example/thank-you',
]);

header('Location: ' . $order['paywallUrl']); // the buyer picks a method and pays there
```

You learn that the order was paid from a [webhook](#webhooks). A script you can run is in
[`examples/first-payment.php`](examples/first-payment.php).

## Data

Inputs and results are associative arrays with the field names of the API.

- **Amounts are integers in the minor unit of the currency**: `12900` is 129.00 PLN.
- Dates are RFC 3339 texts. The ones you send need a time zone: `2027-01-01T00:00:00Z`.
- The API refuses a field it does not know with `400 VALIDATION_ERROR`.
- A result is passed on whole, so new fields of the API show up without an update of this package.
  Do not rely on a result having no other fields.

An empty array is sent as `{}` where the API takes an object: `metadata`, `details`,
`paymentMethodData`. Deeper inside `metadata` and `details` PHP cannot tell `[]` from `{}`; use
`new \stdClass()` there for an empty object.

## Configuration

```php
$paycadoo = new Client([
    'apiKey' => getenv('PAYCADOO_API_KEY'),
    'endpoint' => 'https://api.paycadoo.com',
    'timeoutMs' => 10000,
    'totalTimeoutMs' => 30000,
    'retry' => ['attempts' => 3, 'baseDelayMs' => 200, 'maxDelayMs' => 5000],
    'headers' => ['X-Shop' => 'main'],
]);
```

| Option | Default | Meaning |
|---|---|---|
| `apiKey` | required | API key of the project |
| `endpoint` | `https://api.paycadoo.com` | Address of the API, without a path |
| `timeoutMs` | `10000` | Limit of one request |
| `totalTimeoutMs` | `30000` | Limit of the whole call, with retries and the waits between them |
| `retry` | as above | `attempts` counts the first request too |
| `headers` | none | Added to every request |
| `httpClient` | curl | Your own `Paycadoo\Http\HttpClient`, for tests or your own HTTP stack |

Every request carries `User-Agent: paycadoo-php/<version>`. A `User-Agent` of your own in `headers`
replaces it.

Every method takes options of one call as its last argument: `timeoutMs`, `totalTimeoutMs`,
`idempotent`, `headers`, `requestId`.

```php
$paycadoo->orders->get($orderId, ['timeoutMs' => 3000]);
```

A missing key, a wrong value or a misspelled option throws a `ConfigException` before anything is sent.

## Time limits and retries

| Outcome | Repeated |
|---|---|
| `408`, `425`, `429`, `500`, `502`, `503`, `504` | yes |
| no connection, a connection that broke off, one request out of time | yes |
| an error that carries a `paymentId` | never |
| any other status | no |

**Only reads are repeated on their own**: every method that sends a `GET`, and
`subscriptions->calculatePrice`, which saves nothing. The wait between attempts is random and grows; a
`Retry-After` of the server has priority. No wait goes past `totalTimeoutMs`.

**Writes are sent once.** After a timeout, a broken connection, a `5xx` or an answer that cannot be read, a
write may or may not have been applied, so check before you send it again. `'idempotent' => true` in the
options of a call lets the client repeat it, when you know that is safe. `payments->create` is the
exception: only an [idempotency key](#starting-a-payment) allows a repeat there.

## Orders

| Method | Result |
|---|---|
| `orders->create($input, $options)` | `orderId`, `paywallUrl` |
| `orders->createIdempotent($input, $options)` | The same with `reused` and `order`; recovers an order that already exists |
| `orders->get($id, $options)` | Order with `items` and `payments`, or `null` |
| `orders->listForInvoice($invoiceId, $options)` | Every order of an invoice, newest first |
| `orders->fillEmptyTitles($orders, $options)` | Sets missing titles, returns how many changed |
| `orders->paywallUrl($orderId, $options)` | Address of the payment page |

`create` takes exactly one of `customer` and `customerId` (a customer Paycadoo already knows).

### Creating an order safely

`merchantId` is unique in a project. `createIdempotent` uses that: when creating fails for any reason, a
lost response included, it looks for an order with this `merchantId` and returns it.

```php
$result = $paycadoo->orders->createIdempotent(['merchantId' => 'invoice-1', /* ... */]);

$result['reused'];     // true when the order was already there
$result['order'];      // the recovered order, null for a new one
$result['paywallUrl']; // null when the recovered order takes no more payments
```

When there is no such order, you get the original exception.

### Orders of one invoice

When an order expires or is refunded, the next one for the same invoice can have the `merchantId`
`<invoice>/<id of the closed order>`. `listForInvoice` returns them all, along with an order whose `id`
or `merchantId` is the invoice id. `'onlyWithPayments' => true` keeps only orders that are paid or have a
paid or pending payment.

```php
$orders = $paycadoo->orders->listForInvoice('invoice-1', ['onlyWithPayments' => true]);
```

### Titles

```php
$changed = $paycadoo->orders->fillEmptyTitles([['id' => $orderId, 'title' => 'Invoice 1']]);
```

## Payments

| Method | Result |
|---|---|
| `payments->create($input, $options)` | Starts a payment with a chosen method, see below |
| `payments->createManual($input, $options)` | `paymentId`; records a payment received outside Paycadoo |
| `payments->get($id, $options)` | Payment, or `null` |
| `payments->refund($input, $options)` | `refundId`, `status` |

```php
$paycadoo->payments->createManual(['orderId' => $orderId, 'paymentMethodId' => 'bank_transfer']);
$paycadoo->payments->refund(['paymentId' => $paymentId, 'amount' => 1000, 'reason' => 'Return']);
```

### Starting a payment

Use it when the buyer picks the payment method in your shop, not on the payment page of Paycadoo.

```php
$result = $paycadoo->payments->create([
    'orderId' => $orderId,
    'paymentMethodId' => 'blik',
    'ip' => $buyerIp, // the buyer's, not your server's
    'userAgentHeader' => $_SERVER['HTTP_USER_AGENT'],
    'acceptHeader' => $_SERVER['HTTP_ACCEPT'],
    'paymentMethodData' => ['blikCode' => '123456'],
], ['idempotencyKey' => $attemptId]);

if ($result['payment']['status'] === 'REJECTED') {
    // refused at once; $result['rejectReason'] says why, the buyer can try again
} elseif ($result['redirectUrl'] !== null) {
    header('Location: ' . $result['redirectUrl']);
} else {
    // nowhere to go, e.g. the buyer confirms BLIK in the banking app; wait for the webhook
}
```

The result has `paymentId`, `redirectUrl`, `redirectIframeAllowed`, `rejectReason` and `payment`.

- **`redirectUrl` can be `null`.** It means there is nowhere to send the buyer, not that something failed.
- **`PENDING` is not a refusal.** Learn the outcome from the webhook or `payments->get`, and do not start
  another payment right away.
- **A refusal can be a result.** The API answers `201` with a payment that is `REJECTED`, so check the
  status, not only exceptions.
- **It can take long.** The payment provider gets up to 75 seconds, so this method has its own limit of 90
  seconds, whatever the client is set to. Only the options of the call change it. Mind the time limits of
  your own server too.

**Idempotency key.** Make one key for each attempt of the buyer to pay, for example a random id saved with
the attempt before the call. It has 1 to 255 printable ASCII characters. A request repeated with the same
key returns the first payment instead of starting a second one, also when that payment was rejected; a new
attempt of the buyer needs a new key. With a key the client repeats a failed request by itself. Without
one it sends the request once, and the package never makes up a key for you.

**Errors.** They are `HttpException`s with these codes among others:

- `409 PAYMENT_IN_PROGRESS`: another attempt on this order still waits for the provider. Wait for its
  outcome; `getPaymentId()` names it when it is known.
- `409 ORDER_INVALID_STATUS`: the order takes no payments. A repeat with the same key gets it too **once
  the order is paid**, so it can mean that your payment went through. Read the order; do not start another
  payment.
- Any error with a `getPaymentId()`: that payment exists. The client never repeats such a request.

**When you do not know the outcome**, the buyer may still be charged. That is so after a
`TimeoutException`, a `NetworkException`, a `5xx`, a `408` and an answer that cannot be read (a plain
`PaycadooException`), and after any error of a call that was repeated: the last answer says nothing about
the earlier requests. Read the order before anything else:

```php
use Paycadoo\Exception\ConfigException;
use Paycadoo\Exception\HttpException;
use Paycadoo\Exception\PaycadooException;

try {
    $result = $paycadoo->payments->create($input, ['idempotencyKey' => $attemptId]);
} catch (ConfigException $error) {
    throw $error; // nothing was sent
} catch (PaycadooException $error) {
    $status = $error instanceof HttpException ? $error->getStatus() : 500;
    if ($status < 500 && $status !== 408 && $error->getAttempts() === 1) {
        throw $error; // refused, see the codes above
    }

    // The outcome is unknown. When this read fails too, it stays unknown.
    $order = $paycadoo->orders->get($input['orderId']);
    // A PENDING or PAID payment in $order['payments']: wait for the webhook.
    // None: call create() again with the same $attemptId, never with a new one.
}
```

## Products

| Method | Result |
|---|---|
| `products->list($options)` | Every matching product |
| `products->get($id, $options)` | Product, or `null` |
| `products->getByExternalId($externalId, $options)` | Product with your own id, or `null` |

```php
$products = $paycadoo->products->list([
    'externalIds' => ['1', '2'],     // only these; an empty array matches nothing
    'excludeExternalIds' => ['gsm'], // without these
    'sortBy' => 'name',
]);
```

Deleted products are never returned.

## Subscriptions

| Method | Result |
|---|---|
| `subscriptions->create($input, $options)` | `id`; the subscription has no items yet |
| `subscriptions->get($id, $options)` | Subscription without items, or `null` |
| `subscriptions->calculatePrice($input, $options)` | `sum` and `items` with the price of each one |
| `subscriptions->items->insert($input, $options)` | The new item |
| `subscriptions->items->list($options)` | Every matching item that has not ended |
| `subscriptions->items->findActive($options)` | The item running now, or `null` |
| `subscriptions->items->findScheduled($options)` | The item that has not started yet, or `null` |
| `subscriptions->items->end($filter, $endsAt, $options)` | Ends matching items, returns how many changed |
| `subscriptions->items->setEndsAt($id, $endsAt, $options)` | The changed item, or `null` when there is none |

```php
$subscription = $paycadoo->subscriptions->create([
    'customer' => ['id' => 'user-1', 'email' => 'buyer@example.com', 'firstName' => 'Jan', 'lastName' => 'Kowalski'],
    'title' => 'Terminals',
    'interval' => 'MONTHLY',
    'firstBillingDate' => '2027-01-01T00:00:00Z',
    'paymentMethod' => 'card',
    'paymentInAdvance' => false,
    'webhookUrl' => 'https://shop.example/webhooks/paycadoo',
]);

$paycadoo->subscriptions->items->insert([
    'subscriptionId' => $subscription['id'],
    'externalId' => 'device-1',
    'externalProductId' => 'terminal',
    'productId' => $productId,
    'name' => 'Terminal',
    'details' => [],
    'startsAt' => '2027-01-01T00:00:00Z',
    'prices' => [['price' => 4900, 'qty' => 1]],
]);

$price = $paycadoo->subscriptions->calculatePrice([
    'interval' => 'MONTHLY',
    'startDate' => '2027-01-01T00:00:00Z',
    'billingDate' => '2027-02-01T00:00:00Z',
    'paymentInAdvance' => false,
    'items' => [['id' => 'terminal', 'price' => 4900]],
]);
```

`list`, `findActive` and `findScheduled` take the filters `externalId`, `subscriptionId`,
`externalProductIds` and `excludeExternalProductIds` among their options. An item must match all of them,
and an empty `externalProductIds` matches nothing. When several items are planned, `findScheduled` returns
the earliest one, or the latest with `'pick' => 'latest'`.

```php
$ended = $paycadoo->subscriptions->items->end([
    'externalId' => 'device-1',      // this or subscriptionId is required
    'externalProductIds' => ['gsm'],
    'onlyWithoutEndDate' => true,    // leave alone items that already have an end date
]);                                  // no date: they end now
```

A filter key that is `null` or empty throws before anything is sent, so a lost id cannot end more items
than you meant.

## Vouchers

| Method | Result |
|---|---|
| `vouchers->generateOne($input, $options)` | The voucher with its `code` |

```php
$voucher = $paycadoo->vouchers->generateOne(['groupId' => $groupId, 'startBalance' => 5000]);
```

## Exceptions

All of them are in `Paycadoo\Exception` and extend `PaycadooException`, which has `getRequestId()`,
`getAttempts()` and `getOperation()`. Give the request id to our support.

| Class | When | Also has |
|---|---|---|
| `ConfigException` | Something unusable was passed; nothing was sent | |
| `HttpException` | The API answered with an error | `getStatus()`, `getErrorCode()`, `getDetails()`, `getPaymentId()`, `getBody()` |
| `NetworkException` | No whole answer: DNS, TLS, a broken connection | |
| `TimeoutException` | A time limit ran out | `getScope()`: `attempt` or `total`, `getTimeoutMs()` |
| `PaycadooException` | A successful answer that cannot be read; a write was most likely applied | |

```php
use Paycadoo\ErrorCode;
use Paycadoo\Exception\HttpException;

try {
    $paycadoo->payments->refund(['paymentId' => $paymentId, 'amount' => 1000]);
} catch (HttpException $error) {
    if ($error->getErrorCode() !== ErrorCode::REFUND_AMOUNT_EXCEEDED) {
        throw $error;
    }
    // more than is left to refund
}
```

`getErrorCode()` is the stable code of the API; PHP's own `getCode()` is the HTTP status.
`Paycadoo\ErrorCode` has the known codes, and the API may add new ones. `getDetails()` says which fields
failed validation. `getBody()` is cut to 2 KB.

The `get` methods return `null` only when the API says that this very record does not exist
(`ORDER_NOT_FOUND`). Any other `404`, from a wrong address for one, throws.

## Webhooks

Paycadoo sends a `POST` to `webhookUrl` when the state of an order changes.

```php
use Paycadoo\Webhook\WebhookVerifier;

$verifier = new WebhookVerifier(getenv('PAYCADOO_WEBHOOK_SECRET')); // secret key of the project

http_response_code(500); // until the work is done, so that any failure below brings the webhook back

$result = $verifier->parse(file_get_contents('php://input'));
if (!$result->isOk()) {
    error_log('Paycadoo webhook rejected: ' . $result->getReason());
    http_response_code(200); // it would be rejected again, so do not ask for it
    exit;
}
$event = $result->getEvent();

// Before the key is saved: when this throws, the next delivery must not be skipped.
$order = $paycadoo->orders->get($event['order']['id']);
if ($order === null) {
    throw new RuntimeException('Paycadoo order not found');
}

// $db is your PDO connection. Before PHP 8 a failed query does not throw unless you ask for it,
// and the key would be saved without the work.
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->beginTransaction();
try {
    updateShopOrder($db, $order); // copy status and amounts every time, they may change under one status

    // The key comes from the order just read, not from the webhook: a late one may already see it PAID.
    // INSERT ... ON CONFLICT DO NOTHING (MySQL: INSERT IGNORE) into a table with a unique key;
    // false when the key was already there
    if (saveOnce($db, WebhookVerifier::eventKey(['order' => $order])) && $order['status'] === 'PAID') {
        queueShipment($db, $order); // work to be done once
    }
    $db->commit();
} catch (Throwable $error) {
    $db->rollBack(); // the key goes away together with your changes
    throw $error;
}

http_response_code(200);
```

- **`parse` never throws.** It takes the raw body or an array decoded from it. `getReason()` is
  `invalid_json`, `malformed` or `bad_signature`, and `getMessage()` says it in words.
- **Deliveries repeat.** The same change comes at least twice and the deliveries do not differ. Save
  `eventKey` with one atomic write, in the same transaction as your own changes. A `SELECT` followed by an
  `INSERT` lets two deliveries at the same moment through, and a key saved before the work is done loses
  the event when that work fails.
- **Answer `200` only when you are done.** Any other status brings the webhook back. What cannot be rolled
  back, an e-mail for one, belongs after the commit.
- **Read the order again** and count the key from what you have read. The order can be newer than the
  webhook, so two different webhooks may show you the same paid order.
- **One status can come with new amounts.** A partial refund leaves the order `PAID`, so its key is not
  new. Copy the status and the amounts on every delivery, and keep only one-time work behind the key.
  Two webhooks can be handled at the same moment: lock your record, and do not let an older read move it
  back.
- **Trust only what is signed.** The signature covers only `type` and the order's `id`, `status`, `price`
  and `currency`. Everything else in the body is unsigned.

`Paycadoo\Webhook\Signature::compute($secret, $type, $order)` and
`Signature::verify($secret, $type, $order, $signature)` do the signature alone, for your tests for example.

### Failed deliveries

When a webhook cannot be delivered, a notification goes to `<webhookUrl>/fail`. It is **not signed**: log
it, never act on it.

```php
$result = WebhookVerifier::parseFailNotification(file_get_contents('php://input'));
if ($result->isOk()) {
    $notification = $result->getNotification();
    error_log("Paycadoo webhook of order {$notification['orderId']} failed after {$notification['tries']} tries");
}
```

The notification has `webhookId`, `url`, `status`, `tries`, `timeoutStrategy`, `orderId` and `event`, each
one `null` when it could not be read.

## Development

```bash
composer install
composer test
```

`openapi/paycadoo-v2.yaml` is a copy of the API document. The tests check every request of the client
against it and fail when an operation has no method.

## License

MIT
