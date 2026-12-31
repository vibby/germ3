<?php

namespace App\Api;

use App\Langue\Traduisible;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Contracts\Translation\TranslatableInterface;

/** 422 : la saisie est refusée ; chaque champ en faute a son message, en français comme toute l'API. */
final class SaisieInvalide extends HttpException
{
    /** @var array<string, string> */
    public readonly array $champs;

    /** @param array<string, string|TranslatableInterface> $champs les messages des pages, traduisibles, servent tels quels */
    public function __construct(array $champs, ?string $message = null)
    {
        $this->champs = array_map(Traduisible::enFrancais(...), $champs);
        parent::__construct(422, $message ?? implode(' ', $this->champs));
    }

    public static function champ(string $champ, string|TranslatableInterface $message): self
    {
        return new self([$champ => $message]);
    }
}
