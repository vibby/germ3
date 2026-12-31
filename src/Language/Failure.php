<?php

namespace App\Language;

/** Un échec (service extérieur, fichier…), à montrer à la personne. Son texte se traduit (voir AvecMessage). */
final class Failure extends \RuntimeException
{
    use HasMessage;
}
