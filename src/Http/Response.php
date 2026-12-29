<?php

declare(strict_types=1);

namespace Paycadoo\Http;

final class Response
{
    /** @var int */
    private $status;

    /** @var array<string, string> */
    private $headers;

    /** @var string */
    private $body;

    /** @param array<string, string> $headers */
    public function __construct(int $status, array $headers, string $body)
    {
        $this->status = $status;
        $this->headers = array_change_key_case($headers, CASE_LOWER);
        $this->body = $body;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getHeader(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    /** Keeps the body out of dumps: it has data of buyers, and some proxies echo the API key in it. */
    public function __debugInfo(): array
    {
        return ['status' => $this->status];
    }
}
