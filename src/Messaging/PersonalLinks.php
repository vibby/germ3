<?php

namespace App\Messaging;

use App\Language\InLanguage;
use App\Entity\PersonalLink;
use App\Entity\Person;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A person's two personal links, valid for 30 days: their next services and
 * their settings. Sent in reply to a message written to the bot, and at the
 * foot of every e-mail. Only the token's fingerprint is kept.
 */
final class PersonalLinks
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly UrlGeneratorInterface $urls,
        private readonly Outgoing $outgoing,
    ) {
    }

    /** A new personal token (services page, settings), for a message's link button. */
    public function token(\App\Entity\Person $person): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->clock->now();
        $this->em->persist(new \App\Entity\PersonalLink($person, hash('sha256', $token), $now, $now->modify(PersonalSpace::LIFETIME)));
        $this->em->flush();

        return $token;
    }

    /** @return list<array{text: string, address: string}> */
    public function create(\App\Entity\Person $person): array
    {
        $token = $this->token($person);

        return [
            ['text' => $this->outgoing->to($person, 'Your upcoming services'), 'address' => $this->urls->generate('my_services', ['_locale' => InLanguage::of($person), 'token' => $token], UrlGeneratorInterface::ABSOLUTE_URL)],
            ['text' => $this->outgoing->to($person, 'Change your settings'), 'address' => $this->urls->generate('my_account', ['_locale' => InLanguage::of($person), 'token' => $token], UrlGeneratorInterface::ABSOLUTE_URL)],
        ];
    }
}
