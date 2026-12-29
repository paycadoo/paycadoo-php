<?php

declare(strict_types=1);

namespace Paycadoo\Exception;

/** Base class of everything this package throws. */
class PaycadooException extends \RuntimeException
{
    /** @var string|null */
    private $requestId;

    /** @var string|null */
    private $operation;

    /** @var int|null */
    private $attempts;

    /**
     * @internal
     * @param array{requestId?: string, operation?: string, attempts?: int} $context
     */
    public function __construct(
        string $message,
        array $context = [],
        ?\Throwable $previous = null,
        int $code = 0
    ) {
        parent::__construct($message, $code, $previous);
        $this->requestId = $context['requestId'] ?? null;
        $this->operation = $context['operation'] ?? null;
        $this->attempts = $context['attempts'] ?? null;
    }

    /** Id of the request, for support: the server's own one when it sent it. */
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    /** What was called, e.g. `GET /v2/orders/{id}`. */
    public function getOperation(): ?string
    {
        return $this->operation;
    }

    /** How many requests were sent before this error. */
    public function getAttempts(): ?int
    {
        return $this->attempts;
    }
}
