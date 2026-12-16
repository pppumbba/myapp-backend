<?php

namespace App\Support\Assistant;

use RuntimeException;

/** An AI server call that failed: refused (the key), busy (rate limit), unreachable or failed. */
class AssistantCallFailed extends RuntimeException
{
    public function __construct(public string $kind, string $message)
    {
        parent::__construct($message);
    }
}
