<?php

namespace App\Api;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** 409 : l'état a changé (place prise, Google Sheet modifié entre-temps) ; rien n'est écrit. */
final class Conflict extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct(409, $message);
    }
}
