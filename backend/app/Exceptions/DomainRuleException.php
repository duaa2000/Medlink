<?php

namespace App\Exceptions;

use App\Enums\ApiErrorCode;
use RuntimeException;
use Throwable;

/**
 * Base class for a violated domain rule.
 *
 * A domain rule failure is an expected outcome, not a bug: it carries its own
 * error code, HTTP status, and structured details so the API layer can render it
 * without a translation table in every controller.
 */
abstract class DomainRuleException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details  Structured context safe to return to the client.
     */
    public function __construct(
        string $message,
        private readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    abstract public function errorCode(): ApiErrorCode;

    /**
     * @return array<string, mixed>
     */
    public function details(): array
    {
        return $this->details;
    }

    public function httpStatus(): int
    {
        return $this->errorCode()->httpStatus();
    }
}
