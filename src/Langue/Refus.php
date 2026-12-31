<?php

namespace App\Langue;

/** Une saisie ou une demande refusée, à montrer à la personne. Son texte se traduit (voir AvecMessage). */
final class Refus extends \InvalidArgumentException
{
    use AvecMessage;
}
