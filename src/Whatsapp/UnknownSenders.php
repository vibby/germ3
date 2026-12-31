<?php

namespace App\Whatsapp;

use App\Entity\ReceivedMessage;
use App\Entity\Person;
use App\Language\Impossible;
use App\Planning\Grid\Text;
use App\Planning\Phone;
use App\Repository\AssignmentRepository;
use App\Repository\ReceivedMessageRepository;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;

use function Symfony\Component\Translation\t;

/** Ceux qui ont écrit sans être reconnus, et leur résolution. */
final class UnknownSenders
{
    public function __construct(
        private readonly \App\Repository\ReceivedMessageRepository $received,
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param list<\App\Entity\ReceivedMessage> $messages du plus récent au plus ancien
     *
     * @return list<array{message: \App\Entity\ReceivedMessage, nom: string, proche: ?\App\Entity\Person}> un par expéditeur
     */
    public function among(array $messages): array
    {
        $inconnus = [];
        foreach ($messages as $message) {
            $cle = $message->getPhone() ?? $message->getSender();
            // Sans numéro ni identifiant, on ne saurait pas reconnaître le message suivant.
            if (null !== $message->getPerson() || null === $cle || isset($inconnus[$cle])) {
                continue;
            }
            $inconnus[$cle] = [
                'message' => $message,
                'nom' => mb_substr(Text::name($message->getProfileName()), 0, 100),
                'proche' => $this->closest($message),
            ];
        }

        return array_values($inconnus);
    }

    /** Envoyer un message ne vaut pas accord pour recevoir des rappels : il est donné à part. */
    public function create(\App\Entity\ReceivedMessage $message, string $nom, bool $accord): \App\Entity\Person
    {
        $this->check($message);
        if (null !== $refus = $this->people->refusDuNom($nom)) {
            throw Impossible::translatable('%refus%', ['%refus%' => \is_string($refus) ? t($refus) : $refus]);
        }
        $personne = new \App\Entity\Person($nom);
        $personne->giveWhatsappConsent($accord);
        $this->em->persist($personne);
        // Ce nom attendait peut-être déjà dans le planning.
        foreach ($this->assignments->findBy(['person' => null, 'note' => false]) as $affectation) {
            if ($personne->answersTo($affectation->getNameInSheet())) {
                $affectation->recognize($personne);
                $personne->addDuty($affectation->getDuty());
            }
        }
        $this->link($message, $personne);

        return $personne;
    }

    /** @return ?string le numéro de la fiche qui vient d'être remplacé */
    public function associate(\App\Entity\ReceivedMessage $message, \App\Entity\Person $personne): ?string
    {
        $this->check($message);
        $ancien = $personne->getReadablePhone();
        $this->link($message, $personne);

        return $ancien === $personne->getReadablePhone() ? null : $ancien;
    }

    private function check(\App\Entity\ReceivedMessage $message): void
    {
        if (null !== $message->getPerson()) {
            throw Impossible::translatable('This message is already linked to %nom%.', ['%nom%' => $message->getPerson()->getName()]);
        }
    }

    /** Le numéro va dans la fiche, pour reconnaître les prochains messages, et les anciens sont rattachés. */
    private function link(\App\Entity\ReceivedMessage $message, \App\Entity\Person $personne): void
    {
        $telephone = Phone::normalize($message->getPhone() ?? '');
        if (null !== $telephone) {
            $personne->setPhone($telephone);
        }
        $message->recognize($personne);
        foreach (['phone' => $message->getPhone(), 'sender' => $message->getSender()] as $champ => $valeur) {
            foreach (null === $valeur ? [] : $this->received->findBy([$champ => $valeur, 'person' => null]) as $autre) {
                $autre->recognize($personne);
            }
        }
        $this->em->flush();
    }

    /** Par le numéro, sinon par le nom de profil, qui contient souvent aussi le nom de famille. */
    private function closest(\App\Entity\ReceivedMessage $message): ?\App\Entity\Person
    {
        $numero = $message->getPhone();
        $nom = Text::name($message->getProfileName());

        return (null === $numero ? null : $this->people->findOneBy(['phone' => $numero]))
            ?? ('' === $nom ? null : $this->people->laPlusProche($nom) ?? $this->people->laPlusProche(explode(' ', $nom)[0]));
    }
}
