<?php

namespace App\Ai;

/** Every API key is busy or resting; the user is asked to try again in a moment. */
class AiBusyException extends \RuntimeException
{
    public function __construct(public readonly string $scope = 'provider', public readonly int $retryAfter = 5)
    {
        parent::__construct($scope === 'user'
            ? 'You already have two assistant answers in progress. Please wait for one to finish.'
            : 'The assistant is at capacity right now. Please try again shortly.');
    }
}
