<?php

declare(strict_types=1);

namespace Paycadoo\Http;

/**
 * Sends one request. Implement it to go through a proxy or your own HTTP stack.
 *
 * An implementation must not follow redirects (the API key would travel to another
 * host) and must not repeat a request (a repeated write can charge a buyer twice).
 */
interface HttpClient
{
    /**
     * Returns every response, whatever its status. Throws when there is none;
     * `ConnectionException` can also say that `Request::getTimeoutMs()` ran out.
     */
    public function send(Request $request): Response;
}
