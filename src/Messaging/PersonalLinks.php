<?php

namespace App\Messaging;

use App\Language\InLanguage;
use App\Entity\PersonalLink;
use App\Entity\Person;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Les deux liens personnels d'une personne, valables 30 jours : ses prochains
 * services et ses réglages. Envoyés en réponse à un message écrit au bot, et au
 * pied de chaque e-mail. Seule l'empreinte du jeton est gardée.
 */
final class PersonalLinks
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /** @return list<array{texte: string, adresse: string}> */
    public function create(\App\Entity\Person $person): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->clock->now();
        $this->em->persist(new \App\Entity\PersonalLink($person, hash('sha256', $token), $now, $now->modify(PersonalSpace::LIFETIME)));
        $this->em->flush();

        return [
            ['texte' => 'Tes prochains services', 'adresse' => $this->urls->generate('my_services', ['_locale' => InLanguage::of($person), 'token' => $token], UrlGeneratorInterface::ABSOLUTE_URL)],
            ['texte' => 'Modifier tes paramètres', 'adresse' => $this->urls->generate('my_account', ['_locale' => InLanguage::of($person), 'token' => $token], UrlGeneratorInterface::ABSOLUTE_URL)],
        ];
    }
}
