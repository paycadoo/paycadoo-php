<?php

declare(strict_types=1);

namespace Paycadoo\Exception;

/** The API answered with an error. `getCode()` is the HTTP status, `getErrorCode()` the code of the API. */
class HttpException extends PaycadooException
{
    /** @var int */
    private $status;

    /** @var string|null */
    private $errorCode;

    /** @var array|null */
    private $details;

    /** @var string|null */
    private $paymentId;

    /** @var string */
    private $body;

    /**
     * @internal
     * @param array{code?: string, message?: string, details?: array, paymentId?: string} $error
     */
    public function __construct(int $status, string $body, array $error = [], array $context = [])
    {
        $message = "Paycadoo responded with HTTP {$status}";
        if (isset($error['code'])) {
            $message .= " {$error['code']}";
        }
        if (isset($error['message'])) {
            $message .= ": {$error['message']}";
        }
        parent::__construct($message, $context, null, $status);
        $this->status = $status;
        $this->body = $body;
        $this->errorCode = $error['code'] ?? null;
        $this->details = $error['details'] ?? null;
        $this->paymentId = $error['paymentId'] ?? null;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** Stable code of the API, see `Paycadoo\ErrorCode`; `null` when the response carried none. */
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    /** `errors` of the response: what exactly failed validation. */
    public function getDetails(): ?array
    {
        return $this->details;
    }

    /** The payment the error is about. When it is there, the payment exists. */
    public function getPaymentId(): ?string
    {
        return $this->paymentId;
    }

    /** Response body, cut to 2 KB. */
    public function getBody(): string
    {
        return $this->body;
    }
}
