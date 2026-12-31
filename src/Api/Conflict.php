<?php

namespace App\Api;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** 409: the state has changed (slot taken, Google Sheet edited meanwhile); nothing is written. */
final class Conflict extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct(409, $message);
    }
}
