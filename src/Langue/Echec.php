<?php

namespace App\Langue;

/** Un échec (service extérieur, fichier…), à montrer à la personne. Son texte se traduit (voir AvecMessage). */
final class Echec extends \RuntimeException
{
    use AvecMessage;
}
