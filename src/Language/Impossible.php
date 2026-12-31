<?php

namespace App\Language;

/** Une action impossible dans l’état présent, à montrer à la personne. Son texte se traduit (voir AvecMessage). */
final class Impossible extends \DomainException
{
    use HasMessage;
}
