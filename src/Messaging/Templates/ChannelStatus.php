<?php

namespace App\Messaging\Templates;

use Symfony\Contracts\Translation\TranslatableInterface;

/** Où en est un message sur un canal : ce que la personne reçoit vraiment. */
final class ChannelStatus
{
    /**
     * @param string  $tone       ok, attention, erreur ou neutre
     * @param ?string $action    libellé du bouton qui publie le texte sur ce canal (« Soumettre à Meta »), ou null
     * @param ?string $outdated    le texte que ce canal envoie encore, s'il n'est pas celui de germ
     */
    public function __construct(
        public readonly string $tone,
        /** Traduits à l'affichage. */
        public readonly string|TranslatableInterface $summary,
        public readonly string|TranslatableInterface|null $detail = null,
        public readonly ?string $action = null,
        public readonly ?string $outdated = null,
    ) {
    }
}
