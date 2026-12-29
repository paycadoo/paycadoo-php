<?php

declare(strict_types=1);

namespace Paycadoo\Http;

final class CurlHttpClient implements HttpClient
{
    public function send(Request $request): Response
    {
        $headers = [];
        $options = [
            CURLOPT_URL => $request->getUrl(),
            CURLOPT_CUSTOMREQUEST => $request->getMethod(),
            CURLOPT_HTTPHEADER => self::headerLines($request),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                if (strncmp($line, 'HTTP/', 5) === 0) {
                    // A new response, after `100 Continue` or the answer of a proxy.
                    $headers = [];
                } elseif (strpos($line, ':') !== false) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
            // A redirect would carry the API key to another host.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT_MS => $request->getTimeoutMs(),
            CURLOPT_CONNECTTIMEOUT_MS => $request->getTimeoutMs(),
            // Without it libcurl may count time in whole seconds and use signals.
            CURLOPT_NOSIGNAL => true,
            // Accept every compression this libcurl can unpack.
            CURLOPT_ENCODING => '',
        ];
        if ($request->getBody() !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->getBody();
        }

        // A new handle each time: on a reused connection that turned out to be
        // closed, libcurl sends the request again by itself, a POST included.
        $curl = curl_init();
        if ($curl === false || !curl_setopt_array($curl, $options)) {
            throw new ConnectionException('Could not set up curl');
        }

        $body = curl_exec($curl);
        if (!is_string($body)) {
            throw new ConnectionException(curl_error($curl), curl_errno($curl) === CURLE_OPERATION_TIMEDOUT);
        }

        return new Response((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $headers, $body);
    }

    /** @return string[] */
    private static function headerLines(Request $request): array
    {
        // Without `Expect:` curl waits for `100 Continue` before a larger body.
        $lines = ['Expect:'];
        foreach ($request->getHeaders() as $name => $value) {
            // `Name;` is how curl is told to send a header with an empty value.
            $lines[] = $value === '' ? "{$name};" : "{$name}: {$value}";
        }

        return $lines;
    }
}
