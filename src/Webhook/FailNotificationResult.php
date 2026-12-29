<?php

declare(strict_types=1);

namespace Paycadoo\Webhook;

/** What came out of reading a notification that a webhook could not be delivered. */
final class FailNotificationResult
{
    /** @var array|null */
    private $notification;

    /** @var string|null */
    private $reason;

    /** @var string|null */
    private $message;

    /** @internal */
    public function __construct(?array $notification, ?string $reason = null, ?string $message = null)
    {
        $this->notification = $notification;
        $this->reason = $reason;
        $this->message = $message;
    }

    public function isOk(): bool
    {
        return $this->notification !== null;
    }

    /**
     * @return array|null `webhookId`, `url`, `status`, `tries`, `timeoutStrategy`, `orderId`,
     *                    `event`; `null` for each one that could not be read
     */
    public function getNotification(): ?array
    {
        return $this->notification;
    }

    /** `invalid_json` or `malformed`. */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /** The reason in words, for your logs. */
    public function getMessage(): ?string
    {
        return $this->message;
    }
}
