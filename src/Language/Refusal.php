<?php

namespace App\Language;

/** Une saisie ou une demande refusée, à montrer à la personne. Son texte se traduit (voir AvecMessage). */
final class Refusal extends \InvalidArgumentException
{
    use HasMessage;
}
