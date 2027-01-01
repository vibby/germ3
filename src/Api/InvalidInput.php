<?php

namespace App\Api;

use App\Language\Translatable;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Contracts\Translation\TranslatableInterface;

/** 422: the input is refused; each faulty field has its message, in English like the whole API. */
final class InvalidInput extends HttpException
{
    /** @var array<string, string> */
    public readonly array $fields;

    /** @param array<string, string|TranslatableInterface> $fields the pages' translatable messages serve as they are */
    public function __construct(array $fields, ?string $message = null)
    {
        $this->fields = array_map(Translatable::inEnglish(...), $fields);
        parent::__construct(422, $message ?? implode(' ', $this->fields));
    }

    public static function field(string $field, string|TranslatableInterface $message): self
    {
        return new self([$field => $message]);
    }
}
