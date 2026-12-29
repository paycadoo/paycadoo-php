<?php

declare(strict_types=1);

namespace Paycadoo\Exception;

/** One of the client's time limits ran out. A write may still have been applied. */
class TimeoutException extends PaycadooException
{
    /** @var string */
    private $scope;

    /** @var int */
    private $timeoutMs;

    /** @internal */
    public function __construct(string $scope, int $timeoutMs, array $context = [], ?\Throwable $previous = null)
    {
        parent::__construct(
            $scope === 'attempt'
                ? "Paycadoo request attempt timed out after {$timeoutMs} ms"
                : "Paycadoo request did not succeed within its total limit of {$timeoutMs} ms",
            $context,
            $previous
        );
        $this->scope = $scope;
        $this->timeoutMs = $timeoutMs;
    }

    /** `attempt` when a single request ran out of time, `total` when the whole call did. */
    public function getScope(): string
    {
        return $this->scope;
    }

    /** The limit that ran out. */
    public function getTimeoutMs(): int
    {
        return $this->timeoutMs;
    }
}
