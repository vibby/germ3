<?php

namespace App\Api;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** 422 : la saisie est refusée ; chaque champ en faute a son message. */
final class SaisieInvalide extends HttpException
{
    /** @param array<string, string> $champs */
    public function __construct(public readonly array $champs, ?string $message = null)
    {
        parent::__construct(422, $message ?? implode(' ', $champs));
    }

    public static function champ(string $champ, string $message): self
    {
        return new self([$champ => $message]);
    }
}
