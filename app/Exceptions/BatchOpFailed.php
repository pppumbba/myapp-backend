<?php

namespace App\Exceptions;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** An op of a batch that did not go through: the batch is undone and its answer given instead. */
class BatchOpFailed extends RuntimeException
{
    public function __construct(public readonly int $op, public readonly Response $response)
    {
        parent::__construct('Batch op '.$op.' failed.');
    }
}
