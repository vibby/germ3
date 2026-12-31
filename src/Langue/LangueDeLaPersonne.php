<?php

namespace App\Langue;

use App\Entity\Personne;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * La langue d'une personne sur ses pages personnelles (disponibilités, réglages, services, réponse) :
 *  - si elle a choisi une langue avec le sélecteur, sa fiche la retient ;
 *  - sinon, la page prend la langue de sa fiche ;
 *  - sans l'une ni l'autre, la langue de son navigateur est retenue quand elle répond (formulaire envoyé).
 * Ses e-mails partent ensuite dans cette langue.
 */
final class LangueDeLaPersonne
{
    public function __construct(
        private readonly LocaleSwitcher $locales,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function suivre(Request $request, Personne $personne): void
    {
        $choisie = $request->cookies->get(Langues::COOKIE);
        if (Langues::estProposee($choisie)) {
            $this->retenir($personne, $choisie);
        } elseif (null !== $personne->getLangue()) {
            $request->setLocale($personne->getLangue());
            $this->locales->setLocale($personne->getLangue());
        } elseif ($request->isMethod('POST')) {
            $this->retenir($personne, $request->getLocale());
        }
    }

    private function retenir(Personne $personne, string $langue): void
    {
        if ($personne->getLangue() !== $langue) {
            $personne->setLangue($langue);
            $this->em->flush();
        }
    }
}
