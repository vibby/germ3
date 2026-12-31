<?php

namespace App\Whatsapp;

use App\Langue\AvecMessage;

/** Le message n'est pas parti, ou on ne sait pas s'il est parti ; le texte est affichable (voir App\Langue\AvecMessage). */
final class EnvoiRefuse extends \RuntimeException
{
    use AvecMessage;
}
