<?php

declare(strict_types=1);

namespace Paycadoo\Webhook;

use Paycadoo\Exception\ConfigException;

/**
 * Signature of a webhook: HMAC-SHA256, in hex, of
 * `type|order.id|order.status|order.price|order.currency`. Nothing else in the body is signed.
 */
final class Signature
{
    /**
     * @param mixed $secret secret key of the project; an empty one is refused
     * @throws ConfigException
     */
    public static function compute(
        #[\SensitiveParameter]
        $secret,
        string $type,
        array $order
    ): string {
        self::checkSecret($secret);
        $fields = self::fields($type, $order);
        if ($fields === null) {
            throw new ConfigException('Paycadoo webhook signature covers only text and numbers');
        }

        return hash_hmac('sha256', $fields, $secret);
    }

    /**
     * @param mixed $secret    secret key of the project; an empty one is refused
     * @param mixed $signature as received; anything but the right text is `false`
     * @throws ConfigException
     */
    public static function verify(
        #[\SensitiveParameter]
        $secret,
        string $type,
        array $order,
        $signature
    ): bool {
        self::checkSecret($secret);

        return is_string($signature)
            && self::fields($type, $order) !== null
            && hash_equals(self::compute($secret, $type, $order), $signature);
    }

    /**
     * With an empty secret, the usual effect of a missing environment variable, anyone could
     * sign a webhook.
     *
     * @internal
     * @param mixed $secret
     */
    public static function checkSecret(
        #[\SensitiveParameter]
        $secret
    ): void {
        if (!is_string($secret) || trim($secret) === '') {
            throw new ConfigException('Paycadoo webhook secret must not be empty');
        }
    }

    /** `null` when a value is not one the API could have signed. */
    private static function fields(string $type, array $order): ?string
    {
        $fields = [$type];
        foreach (['id', 'status', 'price', 'currency'] as $name) {
            $value = $order[$name] ?? '';
            if (!is_scalar($value)) {
                return null;
            }
            // JSON writes numbers the way they were signed; a cast depends on the locale.
            $fields[] = is_string($value) ? $value : (string) json_encode($value);
        }

        return implode('|', $fields);
    }
}
