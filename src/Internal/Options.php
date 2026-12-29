<?php

declare(strict_types=1);

namespace Paycadoo\Internal;

use Paycadoo\Exception\ConfigException;

/**
 * Checks what the caller passed, before anything is sent. An option given as `null`
 * counts as not given.
 *
 * @internal
 */
final class Options
{
    private const CALL = ['timeoutMs', 'totalTimeoutMs', 'idempotent', 'headers', 'requestId'];

    /** Options every method takes. */
    public static function call(array $options): array
    {
        $options = self::known($options, self::CALL, 'call option');
        self::int($options, 'timeoutMs', 1);
        self::int($options, 'totalTimeoutMs', 1);
        if (isset($options['idempotent']) && !is_bool($options['idempotent'])) {
            throw new ConfigException('Paycadoo option `idempotent` must be a boolean');
        }
        if (isset($options['requestId'])
            && (!is_string($options['requestId']) || preg_match('/^[\x21-\x7e]+$/D', $options['requestId']) !== 1)
        ) {
            throw new ConfigException('Paycadoo option `requestId` must be printable ASCII without spaces');
        }
        $options['headers'] = self::headers($options['headers'] ?? []);

        return $options;
    }

    /** @param string[] $names */
    public static function known(array $options, array $names, string $what): array
    {
        foreach (array_keys($options) as $name) {
            if (!in_array($name, $names, true)) {
                throw new ConfigException("Unknown Paycadoo {$what} `{$name}`");
            }
        }

        return array_filter($options, static function ($value): bool {
            return $value !== null;
        });
    }

    public static function int(array $options, string $name, int $min): void
    {
        if (isset($options[$name]) && (!is_int($options[$name]) || $options[$name] < $min)) {
            throw new ConfigException("Paycadoo option `{$name}` must be an integer, {$min} or more");
        }
    }

    /**
     * @param mixed $headers
     * @return array<string, string> names in lower case, so that two spellings are one header
     */
    public static function headers($headers): array
    {
        if (!is_array($headers)) {
            throw new ConfigException('Paycadoo option `headers` must be an array of name => value');
        }

        $checked = [];
        foreach ($headers as $name => $value) {
            if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', (string) $name) !== 1) {
                throw new ConfigException('Paycadoo option `headers` has an invalid header name');
            }
            if (!is_string($value) || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) === 1) {
                throw new ConfigException("Paycadoo header `{$name}` must be a string without control characters");
            }
            $checked[strtolower((string) $name)] = $value;
        }

        return $checked;
    }

    /**
     * Takes the options of one method out of `$options`, `null` for those not given.
     *
     * @param string[] $names
     */
    public static function take(array &$options, array $names): array
    {
        $taken = [];
        foreach ($names as $name) {
            $taken[$name] = $options[$name] ?? null;
            unset($options[$name]);
        }

        return $taken;
    }

    /**
     * A list of ids. One lost id (`null`) must not turn the filter into "everything".
     *
     * @param mixed $value
     * @return string[]|null
     */
    public static function ids(string $name, $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            throw new ConfigException("Paycadoo `{$name}` must be an array of strings");
        }

        return array_values(array_map(static function ($id) use ($name): string {
            if (!is_string($id) && !is_int($id)) {
                throw new ConfigException("Paycadoo `{$name}` must be an array of strings");
            }

            return (string) $id;
        }, $value));
    }
}
