<?php

declare(strict_types=1);

namespace Paycadoo\Http;

final class Request
{
    /** @var string */
    private $method;

    /** @var string */
    private $url;

    /** @var array<string, string> */
    private $headers;

    /** @var string|null */
    private $body;

    /** @var int */
    private $timeoutMs;

    /** @param array<string, string> $headers names in lower case */
    public function __construct(string $method, string $url, array $headers, ?string $body, int $timeoutMs)
    {
        $this->method = $method;
        $this->url = $url;
        $this->headers = $headers;
        $this->body = $body;
        $this->timeoutMs = $timeoutMs;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    /** @return array<string, string> names in lower case; `x-api-key` is a secret */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    /** How long this request may take, connecting included. */
    public function getTimeoutMs(): int
    {
        return $this->timeoutMs;
    }

    /** Keeps the API key and the buyer's data out of dumps. */
    public function __debugInfo(): array
    {
        return ['method' => $this->method, 'url' => $this->url, 'timeoutMs' => $this->timeoutMs];
    }
}
