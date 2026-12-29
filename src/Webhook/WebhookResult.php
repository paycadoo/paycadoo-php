<?php

declare(strict_types=1);

namespace Paycadoo\Webhook;

/** What came out of reading a webhook: an event with a valid signature, or the reason there is none. */
final class WebhookResult
{
    /** @var array|null */
    private $event;

    /** @var string|null */
    private $reason;

    /** @var string|null */
    private $message;

    /** @internal */
    public function __construct(?array $event, ?string $reason = null, ?string $message = null)
    {
        $this->event = $event;
        $this->reason = $reason;
        $this->message = $message;
    }

    public function isOk(): bool
    {
        return $this->event !== null;
    }

    /** @return array|null `type`, `order`, `signature` */
    public function getEvent(): ?array
    {
        return $this->event;
    }

    /** `invalid_json`, `malformed` (not a webhook) or `bad_signature`. */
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
