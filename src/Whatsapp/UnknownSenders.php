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
        $unknown = [];
        foreach ($messages as $message) {
            $key = $message->getPhone() ?? $message->getSender();
            // Sans numéro ni identifiant, on ne saurait pas reconnaître le message suivant.
            if (null !== $message->getPerson() || null === $key || isset($unknown[$key])) {
                continue;
            }
            $unknown[$key] = [
                'message' => $message,
                'name' => mb_substr(Text::name($message->getProfileName()), 0, 100),
                'near' => $this->closest($message),
            ];
        }

        return array_values($unknown);
    }

    /** Envoyer un message ne vaut pas accord pour recevoir des rappels : il est donné à part. */
    public function create(\App\Entity\ReceivedMessage $message, string $name, bool $consent): \App\Entity\Person
    {
        $this->check($message);
        if (null !== $refusal = $this->people->nameRefusalFor($name)) {
            throw Impossible::translatable('%refusal%', ['%refusal%' => \is_string($refusal) ? t($refusal) : $refusal]);
        }
        $person = new \App\Entity\Person($name);
        $person->giveWhatsappConsent($consent);
        $this->em->persist($person);
        // Ce nom attendait peut-être déjà dans le planning.
        foreach ($this->assignments->findBy(['person' => null, 'note' => false]) as $assignment) {
            if ($person->answersTo($assignment->getNameInSheet())) {
                $assignment->recognize($person);
                $person->addDuty($assignment->getDuty());
            }
        }
        $this->link($message, $person);

        return $person;
    }

    /** @return ?string le numéro de la fiche qui vient d'être remplacé */
    public function associate(\App\Entity\ReceivedMessage $message, \App\Entity\Person $person): ?string
    {
        $this->check($message);
        $old = $person->getReadablePhone();
        $this->link($message, $person);

        return $old === $person->getReadablePhone() ? null : $old;
    }

    private function check(\App\Entity\ReceivedMessage $message): void
    {
        if (null !== $message->getPerson()) {
            throw Impossible::translatable('This message is already linked to %name%.', ['%name%' => $message->getPerson()->getName()]);
        }
    }

    /** Le numéro va dans la fiche, pour reconnaître les prochains messages, et les anciens sont rattachés. */
    private function link(\App\Entity\ReceivedMessage $message, \App\Entity\Person $person): void
    {
        $phone = Phone::normalize($message->getPhone() ?? '');
        if (null !== $phone) {
            $person->setPhone($phone);
        }
        $message->recognize($person);
        foreach (['phone' => $message->getPhone(), 'sender' => $message->getSender()] as $field => $value) {
            foreach (null === $value ? [] : $this->received->findBy([$field => $value, 'person' => null]) as $other) {
                $other->recognize($person);
            }
        }
        $this->em->flush();
    }

    /** Par le numéro, sinon par le nom de profil, qui contient souvent aussi le nom de famille. */
    private function closest(\App\Entity\ReceivedMessage $message): ?\App\Entity\Person
    {
        $number = $message->getPhone();
        $name = Text::name($message->getProfileName());

        return (null === $number ? null : $this->people->findOneBy(['phone' => $number]))
            ?? ('' === $name ? null : $this->people->nearest($name) ?? $this->people->nearest(explode(' ', $name)[0]));
    }
}
