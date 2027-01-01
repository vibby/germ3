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

/** Those who wrote without being recognised, and how they are resolved. */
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
     * @param list<\App\Entity\ReceivedMessage> $messages from the most recent to the oldest
     *
     * @return list<array{message: \App\Entity\ReceivedMessage, name: string, near: ?\App\Entity\Person}> one per sender
     */
    public function among(array $messages): array
    {
        $unknown = [];
        foreach ($messages as $message) {
            $key = $message->getPhone() ?? $message->getSender();
            // Without a number or an id, the next message could not be recognised.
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

    /** Sending a message is not consent to receive reminders: it is given separately. */
    public function create(\App\Entity\ReceivedMessage $message, string $name, bool $consent): \App\Entity\Person
    {
        $this->check($message);
        if (null !== $refusal = $this->people->nameRefusalFor($name)) {
            throw Impossible::translatable('%refusal%', ['%refusal%' => \is_string($refusal) ? t($refusal) : $refusal]);
        }
        $person = new \App\Entity\Person($name);
        $person->giveWhatsappConsent($consent);
        $this->em->persist($person);
        // This name may already have been waiting in the schedule.
        foreach ($this->assignments->findBy(['person' => null, 'note' => false]) as $assignment) {
            if ($person->answersTo($assignment->getNameInSheet())) {
                $assignment->recognize($person);
                $person->addDuty($assignment->getDuty());
            }
        }
        $this->link($message, $person);

        return $person;
    }

    /** @return ?string the record's number that has just been replaced */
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

    /** The number goes into the record, to recognise the next messages, and the old ones are attached. */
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

    /** By the number, otherwise by the profile name, which often also holds the surname. */
    private function closest(\App\Entity\ReceivedMessage $message): ?\App\Entity\Person
    {
        $number = $message->getPhone();
        $name = Text::name($message->getProfileName());

        return (null === $number ? null : $this->people->findOneBy(['phone' => $number]))
            ?? ('' === $name ? null : $this->people->nearest($name) ?? $this->people->nearest(explode(' ', $name)[0]));
    }
}
