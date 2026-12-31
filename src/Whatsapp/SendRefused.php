<?php

namespace App\Whatsapp;

use App\Language\HasMessage;

/** Le message n'est pas parti, ou on ne sait pas s'il est parti ; le texte est affichable (voir App\Language\HasMessage). */
final class SendRefused extends \RuntimeException
{
    use HasMessage;
}
