<?php

namespace App\Whatsapp;

use App\Language\HasMessage;

/** The message was not sent, or it is not known whether it was; the text can be shown (see App\Language\HasMessage). */
class SendRefused extends \RuntimeException
{
    use HasMessage;

    /** The same for the subclasses (TemplateNotInLanguage): HasMessage builds them with new static(). */
    final public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
