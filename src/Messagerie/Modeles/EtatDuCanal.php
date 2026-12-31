<?php

namespace App\Messagerie\Modeles;

use Symfony\Contracts\Translation\TranslatableInterface;

/** Où en est un message sur un canal : ce que la personne reçoit vraiment. */
final class EtatDuCanal
{
    /**
     * @param string  $ton       ok, attention, erreur ou neutre
     * @param ?string $action    libellé du bouton qui publie le texte sur ce canal (« Soumettre à Meta »), ou null
     * @param ?string $ancien    le texte que ce canal envoie encore, s'il n'est pas celui de germ
     */
    public function __construct(
        public readonly string $ton,
        /** Traduits à l'affichage. */
        public readonly string|TranslatableInterface $resume,
        public readonly string|TranslatableInterface|null $detail = null,
        public readonly ?string $action = null,
        public readonly ?string $ancien = null,
    ) {
    }
}
