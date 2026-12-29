<?php

declare(strict_types=1);

namespace Paycadoo\Webhook;

use Paycadoo\Exception\ConfigException;

/** Reads webhooks and checks their signature. Sends nothing and needs no API key. */
final class WebhookVerifier
{
    /** @var string */
    private $secret;

    /**
     * @param mixed $secret secret key of the project
     * @throws ConfigException when it is empty
     */
    public function __construct(
        #[\SensitiveParameter]
        $secret
    ) {
        Signature::checkSecret($secret);
        $this->secret = $secret;
    }

    /** Without the secret. */
    public function __debugInfo(): array
    {
        return [];
    }

    /**
     * Reads a webhook and checks its signature. Never throws, whatever the body: a broken
     * webhook is a result, because your answer should be `200` either way.
     *
     * The signature covers values, not bytes, so a decoded array is as good as the raw text.
     *
     * @param mixed $body raw JSON text, or an array decoded from it
     */
    public function parse($body): WebhookResult
    {
        [$payload, $reason, $message] = self::decode($body);
        if ($payload === null) {
            return new WebhookResult(null, $reason, $message);
        }

        $order = $payload['order'] ?? null;
        $signature = $payload['signature'] ?? null;
        if (!is_array($order)) {
            return new WebhookResult(null, 'malformed', 'Missing `order`');
        }
        if (!is_string($signature) || $signature === '') {
            return new WebhookResult(null, 'malformed', 'Missing `signature`');
        }
        if (!is_string($order['id'] ?? null) || !is_string($order['status'] ?? null)) {
            return new WebhookResult(null, 'malformed', 'Order is missing `id` or `status`');
        }

        $type = is_string($payload['type'] ?? null) ? $payload['type'] : 'order';
        if (!Signature::verify($this->secret, $type, $order, $signature)) {
            return new WebhookResult(null, 'bad_signature', 'Signature does not match');
        }

        return new WebhookResult(['type' => $type, 'order' => $order, 'signature' => $signature]);
    }

    /**
     * `<order id>:<order status>`, the only thing that identifies a delivery. The same change
     * is delivered more than once, and the deliveries do not differ. Read the order first and
     * count the key from it (`['order' => $order]`): a late webhook may already see a newer
     * status. Save the key with one atomic write in the same transaction as your own changes; a
     * key saved earlier loses the event when the rest fails. Keep only one-time work behind it:
     * a partial refund changes the amounts and not the status, so its key is not new.
     */
    public static function eventKey(array $event): string
    {
        $id = $event['order']['id'] ?? null;
        $status = $event['order']['status'] ?? null;
        if (!is_string($id) || !is_string($status)) {
            throw new ConfigException('Paycadoo eventKey needs an event returned by parse()');
        }

        return "{$id}:{$status}";
    }

    /**
     * Reads the notification sent to `<webhookUrl>/fail` when a webhook could not be delivered.
     *
     * It is not signed: log it, never act on it. The order it was about is there whenever the
     * original body can be read.
     *
     * @param mixed $body raw JSON text, or an array decoded from it
     */
    public static function parseFailNotification($body): FailNotificationResult
    {
        [$payload, $reason, $message] = self::decode($body);
        if ($payload === null) {
            return new FailNotificationResult(null, $reason, $message);
        }
        $webhook = $payload['webhook'] ?? null;
        if (!is_array($webhook)) {
            return new FailNotificationResult(null, 'malformed', 'Missing `webhook`');
        }

        $event = self::decodeHex($webhook['body'] ?? null);
        $text = static function (string $name) use ($webhook): ?string {
            return is_string($webhook[$name] ?? null) ? $webhook[$name] : null;
        };

        return new FailNotificationResult([
            'webhookId' => $text('id'),
            'url' => $text('url'),
            'status' => $text('status'),
            'tries' => is_int($webhook['tries'] ?? null) ? $webhook['tries'] : null,
            'timeoutStrategy' => $text('timeoutStrategy'),
            'orderId' => is_string($event['order']['id'] ?? null) ? $event['order']['id'] : null,
            'event' => $event,
        ]);
    }

    /**
     * @param mixed $body
     * @return array{0: ?array, 1: ?string, 2: ?string} the payload, or the reason and a message
     */
    private static function decode($body): array
    {
        if (is_string($body)) {
            $body = json_decode($body, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return [null, 'invalid_json', json_last_error_msg()];
            }
        }

        return is_array($body) ? [$body, null, null] : [null, 'malformed', 'Body is not an object'];
    }

    /**
     * The original webhook, written as hex. It may be cut or missing; the notification is
     * worth reading without it.
     *
     * @param mixed $hex
     */
    private static function decodeHex($hex): ?array
    {
        if (!is_string($hex) || strlen($hex) % 2 !== 0 || preg_match('/^[0-9a-f]+$/iD', $hex) !== 1) {
            return null;
        }
        $event = json_decode((string) hex2bin($hex), true);

        return is_array($event) && is_array($event['order'] ?? null) ? $event : null;
    }
}
