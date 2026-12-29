<?php

/**
 * Creates an order, reads it back and prints the address of its payment page.
 *
 *     composer install
 *     PAYCADOO_API_KEY=... php examples/first-payment.php
 *
 * PAYCADOO_ENDPOINT changes the address of the API.
 */

declare(strict_types=1);

use Paycadoo\Client;
use Paycadoo\Exception\HttpException;
use Paycadoo\Exception\PaycadooException;

$autoload = __DIR__ . '/../vendor/autoload.php';
// Installed as a package, this file is in vendor/paycadoo/client/examples.
require is_file($autoload) ? $autoload : __DIR__ . '/../../../autoload.php';

try {
    $paycadoo = new Client([
        'apiKey' => getenv('PAYCADOO_API_KEY'),
        'endpoint' => getenv('PAYCADOO_ENDPOINT') ?: null,
    ]);

    $created = $paycadoo->orders->create([
        'merchantId' => 'example-' . bin2hex(random_bytes(8)),
        'title' => 'Example order',
        'price' => 12900, // 129.00 PLN
        'currency' => 'PLN',
        'customer' => [
            'id' => 'example-customer',
            'email' => 'buyer@example.com',
            'firstName' => 'Jan',
            'lastName' => 'Kowalski',
        ],
        'items' => [['name' => 'Shoes', 'price' => 12900, 'qty' => 1]],
        // Without these two the addresses set in the project are used.
        'webhookUrl' => 'https://example.com/webhooks/paycadoo',
        'returnUrl' => 'https://example.com/thank-you',
    ]);
    echo "Created order: {$created['orderId']}\n";

    $order = $paycadoo->orders->get($created['orderId']);
    if ($order === null) {
        throw new RuntimeException('The order just created was not found');
    }
    echo "Status: {$order['status']}, to pay: {$order['remainingAmount']} {$order['currency']} (minor units)\n";

    echo 'Payment page: ' . $paycadoo->orders->paywallUrl($order['id']) . "\n";
} catch (PaycadooException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    if ($error instanceof HttpException && $error->getDetails() !== null) {
        fwrite(STDERR, json_encode($error->getDetails(), JSON_PRETTY_PRINT) . "\n");
    }
    fwrite(STDERR, 'Request id: ' . ($error->getRequestId() ?? 'none') . "\n");
    exit(1);
}
