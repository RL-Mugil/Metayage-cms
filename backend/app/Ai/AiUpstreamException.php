<?php

namespace App\Ai;

/** The AI provider failed. 429, 5xx and connection errors (status 0) are worth retrying on another key. */
class AiUpstreamException extends \RuntimeException
{
    public function __construct(string $message, public int $status = 0, public int $retryAfter = 30)
    {
        parent::__construct($message);
    }

    public function retryable(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }
}
