<?php

declare(strict_types=1);

namespace Paycadoo\Internal;

use Composer\InstalledVersions;
use Paycadoo\Exception\ConfigException;
use Paycadoo\Exception\HttpException;
use Paycadoo\Exception\NetworkException;
use Paycadoo\Exception\PaycadooException;
use Paycadoo\Exception\TimeoutException;
use Paycadoo\Http\ConnectionException;
use Paycadoo\Http\CurlHttpClient;
use Paycadoo\Http\HttpClient;
use Paycadoo\Http\Request;
use Paycadoo\Http\Response;

/**
 * One call of the API: address, headers, time limits, retries and errors.
 *
 * @internal
 */
final class Transport
{
    private const DEFAULT_ENDPOINT = 'https://api.paycadoo.com';
    private const DEFAULT_TIMEOUT_MS = 10000;
    private const DEFAULT_TOTAL_TIMEOUT_MS = 30000;
    private const DEFAULT_RETRY = ['attempts' => 3, 'baseDelayMs' => 200, 'maxDelayMs' => 5000];
    private const RETRYABLE_STATUSES = [408, 425, 429, 500, 502, 503, 504];
    private const MAX_ERROR_BODY = 2048;

    /** PHP writes an empty array as `[]`; in these fields the API takes only an object. */
    private const OBJECT_FIELDS = ['customer', 'customInterval', 'details', 'metadata', 'paymentMethodData'];

    /** @var string */
    private $apiKey;

    /** @var string */
    private $endpoint;

    /** @var int */
    private $timeoutMs;

    /** @var int */
    private $totalTimeoutMs;

    /** @var array{attempts: int, baseDelayMs: int, maxDelayMs: int} */
    private $retry;

    /** @var array<string, string> */
    private $headers;

    /** @var HttpClient */
    private $httpClient;

    /** @var callable(): float */
    private $clock;

    /** @var callable(int): void */
    private $sleep;

    /** @var callable(int): int */
    private $random;

    /**
     * @param array         $options options of `Paycadoo\Client`
     * @param callable|null $clock   milliseconds that only go forward
     * @param callable|null $sleep   waits that many milliseconds
     * @param callable|null $random  an integer from 0 to the given one
     */
    public function __construct(
        #[\SensitiveParameter]
        array $options,
        ?callable $clock = null,
        ?callable $sleep = null,
        ?callable $random = null
    ) {
        $apiKey = $options['apiKey'] ?? null;
        // Stack traces show arguments as they are now, so the key leaves them first.
        unset($options['apiKey']);
        if (!is_string($apiKey) || preg_match('/^[\x21-\x7e]+$/D', $apiKey) !== 1) {
            unset($apiKey);
            throw new ConfigException('Paycadoo client requires an `apiKey`: a string without spaces or line breaks');
        }
        $this->apiKey = $apiKey;

        $options = Options::known(
            $options,
            ['endpoint', 'timeoutMs', 'totalTimeoutMs', 'retry', 'headers', 'httpClient'],
            'client option'
        );
        Options::int($options, 'timeoutMs', 1);
        Options::int($options, 'totalTimeoutMs', 1);
        $this->timeoutMs = $options['timeoutMs'] ?? self::DEFAULT_TIMEOUT_MS;
        $this->totalTimeoutMs = $options['totalTimeoutMs'] ?? self::DEFAULT_TOTAL_TIMEOUT_MS;

        $retry = $options['retry'] ?? [];
        if (!is_array($retry)) {
            throw new ConfigException('Paycadoo option `retry` must be an array');
        }
        $retry = Options::known($retry, array_keys(self::DEFAULT_RETRY), '`retry` option');
        Options::int($retry, 'attempts', 1);
        Options::int($retry, 'baseDelayMs', 0);
        Options::int($retry, 'maxDelayMs', 0);
        $this->retry = $retry + self::DEFAULT_RETRY;

        $this->endpoint = self::endpoint($options['endpoint'] ?? self::DEFAULT_ENDPOINT);
        $this->headers = Options::headers($options['headers'] ?? []);

        $httpClient = $options['httpClient'] ?? new CurlHttpClient();
        if (!$httpClient instanceof HttpClient) {
            throw new ConfigException('Paycadoo option `httpClient` must implement ' . HttpClient::class);
        }
        $this->httpClient = $httpClient;

        $this->clock = $clock ?? static function (): float {
            return hrtime(true) / 1e6;
        };
        $this->sleep = $sleep ?? static function (int $ms): void {
            usleep($ms * 1000);
        };
        $this->random = $random ?? static function (int $max): int {
            return random_int(0, $max);
        };
    }

    /** Without the API key. */
    public function __debugInfo(): array
    {
        return [
            'endpoint' => $this->endpoint,
            'timeoutMs' => $this->timeoutMs,
            'totalTimeoutMs' => $this->totalTimeoutMs,
            'retry' => $this->retry,
        ];
    }

    /**
     * `$call`: `params` fill the `{…}` of the path, `query`, `body`, and `returns`, the
     * fields the caller is going to read from the response, with their types.
     *
     * Only a GET is repeated by default; `idempotent` in `$options` decides otherwise.
     */
    public function request(string $method, string $path, array $call = [], array $options = []): array
    {
        $options = Options::call($options);
        $operation = "{$method} {$path}";
        $url = $this->endpoint . self::fillPath($path, $call['params'] ?? []) . self::query($call['query'] ?? []);
        $body = isset($call['body']) ? self::encode($call['body']) : null;

        $requestId = $options['requestId'] ?? self::uuid();
        $headers = [
            'x-api-key' => $this->apiKey,
            'x-request-id' => $requestId,
            'accept' => 'application/json',
        ];
        if ($body !== null) {
            $headers['content-type'] = 'application/json';
        }
        $headers += $options['headers'] + $this->headers + ['user-agent' => self::userAgent(self::installedVersion())];

        $timeoutMs = $options['timeoutMs'] ?? $this->timeoutMs;
        $totalTimeoutMs = $options['totalTimeoutMs'] ?? $this->totalTimeoutMs;
        $attempts = ($options['idempotent'] ?? $method === 'GET') ? $this->retry['attempts'] : 1;
        $deadline = ($this->clock)() + $totalTimeoutMs;

        for ($attempt = 1;; $attempt++) {
            $context = ['requestId' => $requestId, 'operation' => $operation, 'attempts' => $attempt];
            // The last attempt gets only what is left of the whole.
            $left = max(1, (int) ceil($deadline - ($this->clock)()));
            $request = new Request($method, $url, $headers, $body, min($timeoutMs, $left));

            $retryAfter = null;
            try {
                $response = $this->httpClient->send($request);
            } catch (\Exception $cause) {
                $response = null;
                if (($this->clock)() >= $deadline
                    || ($left <= $timeoutMs && $cause instanceof ConnectionException && $cause->isTimeout())
                ) {
                    throw new TimeoutException('total', $totalTimeoutMs, $context, $cause);
                }
                $error = $cause instanceof ConnectionException && $cause->isTimeout()
                    ? new TimeoutException('attempt', $timeoutMs, $context, $cause)
                    : new NetworkException(
                        'Paycadoo request failed: ' . $this->redact($cause->getMessage()),
                        $context,
                        $cause
                    );
            }

            if ($response !== null) {
                $context['requestId'] = $response->getHeader('x-request-id') ?: $requestId;
                $status = $response->getStatus();
                if ($status >= 200 && $status < 300) {
                    return self::decode($response, $call['returns'] ?? [], $context);
                }

                $error = $this->httpError($response, $context);
                // An error that names a payment is the outcome of that payment. Asking
                // again would only trade the reason for `PAYMENT_IN_PROGRESS`.
                if ($error->getPaymentId() !== null || !in_array($status, self::RETRYABLE_STATUSES, true)) {
                    throw $error;
                }
                $retryAfter = self::retryAfter($response->getHeader('retry-after'));
            }

            if ($attempt >= $attempts) {
                throw $error;
            }

            $delay = $retryAfter ?? ($this->random)($this->maxDelay($attempt));
            if (($this->clock)() + $delay >= $deadline) {
                throw new TimeoutException('total', $totalTimeoutMs, $context, $error);
            }
            ($this->sleep)((int) $delay);
        }
    }

    /**
     * `null` for a record that does not exist. Only a code naming the record counts
     * (`ORDER_NOT_FOUND`): a bare 404 also comes from a wrong endpoint or a proxy, and
     * reading that as "no such order" is how an order gets created twice.
     */
    public function requestOrNull(string $method, string $path, array $call = [], array $options = []): ?array
    {
        try {
            return $this->request($method, $path, $call, $options);
        } catch (HttpException $error) {
            if ($error->getStatus() === 404 && substr((string) $error->getErrorCode(), -10) === '_NOT_FOUND') {
                return null;
            }
            throw $error;
        }
    }

    /** `paycadoo-php/1.0.1`; only the name when the version is not known. */
    public static function userAgent(?string $version): string
    {
        return 'paycadoo-php' . ($version === null ? '' : '/' . preg_replace('/^v(?=\d)/', '', $version));
    }

    /** `null` when Composer 2 did not install the package. */
    private static function installedVersion(): ?string
    {
        return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('paycadoo/client')
            ? InstalledVersions::getPrettyVersion('paycadoo/client')
            : null;
    }

    /** @param mixed $endpoint */
    private static function endpoint($endpoint): string
    {
        // Only an origin: a path, a query or a password in it would be a mistake.
        if (!is_string($endpoint)
            || preg_match('~^https?://[^\s\x00-\x1f/?#@\\\\]+/?$~iD', $endpoint) !== 1
            || !is_string(parse_url($endpoint, PHP_URL_HOST))
        ) {
            throw new ConfigException(
                'Paycadoo option `endpoint` must be an address without a path, like ' . self::DEFAULT_ENDPOINT
            );
        }

        return rtrim($endpoint, '/');
    }

    private static function fillPath(string $path, array $params): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', static function (array $match) use ($path, $params): string {
            $value = $params[$match[1]] ?? null;
            // An empty id would turn `/orders/{id}` into the list, and `.` or `..`
            // would be resolved away into some other path.
            if ((!is_string($value) && !is_int($value)) || in_array((string) $value, ['', '.', '..'], true)) {
                throw new ConfigException("Paycadoo {$path} requires a valid `{$match[1]}`");
            }

            return rawurlencode((string) $value);
        }, $path);
    }

    /** `null` is left out, an array repeats its parameter: `a=1&a=2`. */
    private static function query(array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $entry) {
                if ($entry !== null) {
                    $text = is_bool($entry) ? ($entry ? 'true' : 'false') : (string) $entry;
                    $pairs[] = rawurlencode($name) . '=' . rawurlencode($text);
                }
            }
        }

        return $pairs === [] ? '' : '?' . implode('&', $pairs);
    }

    private static function encode(array $body): string
    {
        foreach (self::OBJECT_FIELDS as $field) {
            if (isset($body[$field]) && $body[$field] === []) {
                $body[$field] = new \stdClass();
            }
        }

        $json = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new ConfigException('Paycadoo request cannot be written as JSON: ' . json_last_error_msg());
        }

        return $json;
    }

    /** @param array<string, string> $returns */
    private static function decode(Response $response, array $returns, array $context): array
    {
        $data = json_decode($response->getBody(), true);
        if (!is_array($data)) {
            throw new PaycadooException('Paycadoo returned a body that is not a JSON object', $context);
        }
        foreach ($returns as $field => $type) {
            if (gettype($data[$field] ?? null) !== $type) {
                throw new PaycadooException("Paycadoo returned a body without a valid `{$field}`", $context);
            }
        }

        return $data;
    }

    private function httpError(Response $response, array $context): HttpException
    {
        $text = $this->redact($response->getBody());
        // Anything but the API's own object, a proxy's HTML page for one, leaves only the status.
        $data = json_decode($text, true);
        $data = is_array($data) ? $data : [];

        $error = [];
        foreach (['code', 'message', 'paymentId'] as $field) {
            if (is_string($data[$field] ?? null) && $data[$field] !== '') {
                $error[$field] = $data[$field];
            }
        }
        if (is_array($data['errors'] ?? null)) {
            $error['details'] = $data['errors'];
        }
        if (is_string($data['requestId'] ?? null) && $data['requestId'] !== '') {
            $context['requestId'] = $data['requestId'];
        }

        if (strlen($text) > self::MAX_ERROR_BODY) {
            $text = substr($text, 0, self::MAX_ERROR_BODY - 3);
            // Not in the middle of a character, or the text could not be logged as JSON.
            $text = preg_replace('/[\xc0-\xff][\x80-\xbf]*$/D', '', $text) . '...';
        }

        return new HttpException($response->getStatus(), $text, $error, $context);
    }

    /** Some proxies and test servers repeat the headers of the request in their answer. */
    private function redact(string $text): string
    {
        return str_replace($this->apiKey, '***', $text);
    }

    /** The upper end of a random delay; it doubles with every attempt. */
    private function maxDelay(int $attempt): int
    {
        return (int) min($this->retry['maxDelayMs'], $this->retry['baseDelayMs'] * 2 ** ($attempt - 1));
    }

    /** Milliseconds from `Retry-After`: seconds or an HTTP date. */
    private static function retryAfter(?string $header): ?float
    {
        $header = trim((string) $header);
        if (preg_match('/^\d+$/D', $header) === 1) {
            return (float) $header * 1000;
        }
        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $header, new \DateTimeZone('UTC'));

        return $date === false ? null : max(0.0, ($date->getTimestamp() - microtime(true)) * 1000);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
