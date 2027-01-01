<?php

namespace App\Language;

use App\Entity\Person;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * A person's language on their personal pages (availability, settings, services, reply):
 *  - if they chose a language with the selector, their record keeps it;
 *  - otherwise, the page takes their record's language;
 *  - with neither, their browser's language is kept when they reply (form sent).
 * Their e-mails are then sent in that language.
 */
final class PersonLanguage
{
    public function __construct(
        private readonly LocaleSwitcher $locales,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function follow(Request $request, \App\Entity\Person $person): void
    {
        $picked = $request->cookies->get(Languages::COOKIE);
        if (Languages::isOffered($picked)) {
            $this->remember($person, $picked);
        } elseif (null !== $person->getLanguage()) {
            $request->setLocale($person->getLanguage());
            $this->locales->setLocale($person->getLanguage());
        } elseif ($request->isMethod('POST')) {
            $this->remember($person, $request->getLocale());
        }
    }

    private function remember(\App\Entity\Person $person, string $language): void
    {
        if ($person->getLanguage() !== $language) {
            $person->setLanguage($language);
            $this->em->flush();
        }
    }
}
