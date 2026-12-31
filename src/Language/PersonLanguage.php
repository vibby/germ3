<?php

namespace App\Language;

use App\Entity\Person;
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
final class PersonLanguage
{
    public function __construct(
        private readonly LocaleSwitcher $locales,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function follow(Request $request, \App\Entity\Person $personne): void
    {
        $choisie = $request->cookies->get(Languages::COOKIE);
        if (Languages::isOffered($choisie)) {
            $this->remember($personne, $choisie);
        } elseif (null !== $personne->getLanguage()) {
            $request->setLocale($personne->getLanguage());
            $this->locales->setLocale($personne->getLanguage());
        } elseif ($request->isMethod('POST')) {
            $this->remember($personne, $request->getLocale());
        }
    }

    private function remember(\App\Entity\Person $personne, string $langue): void
    {
        if ($personne->getLanguage() !== $langue) {
            $personne->setLanguage($langue);
            $this->em->flush();
        }
    }
}
