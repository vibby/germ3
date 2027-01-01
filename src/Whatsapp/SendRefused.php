<?php

namespace App\Whatsapp;

use App\Language\HasMessage;

/** The message was not sent, or it is not known whether it was; the text can be shown (see App\Language\HasMessage). */
final class SendRefused extends \RuntimeException
{
    use HasMessage;
}
