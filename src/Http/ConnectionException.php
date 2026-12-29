<?php

declare(strict_types=1);

namespace Paycadoo\Http;

/** Thrown by an `HttpClient` that got no response. Callers of the API see `NetworkException` or `TimeoutException`. */
class ConnectionException extends \RuntimeException
{
    /** @var bool */
    private $timedOut;

    public function __construct(string $message, bool $timedOut = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->timedOut = $timedOut;
    }

    public function isTimeout(): bool
    {
        return $this->timedOut;
    }
}
