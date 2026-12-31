<?php

namespace App\Api;

use App\Language\Translatable;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Contracts\Translation\TranslatableInterface;

/** 422 : la saisie est refusée ; chaque champ en faute a son message, en français comme toute l'API. */
final class InvalidInput extends HttpException
{
    /** @var array<string, string> */
    public readonly array $fields;

    /** @param array<string, string|TranslatableInterface> $fields les messages des pages, traduisibles, servent tels quels */
    public function __construct(array $fields, ?string $message = null)
    {
        $this->fields = array_map(Translatable::inFrench(...), $fields);
        parent::__construct(422, $message ?? implode(' ', $this->fields));
    }

    public static function field(string $champ, string|TranslatableInterface $message): self
    {
        return new self([$champ => $message]);
    }
}
