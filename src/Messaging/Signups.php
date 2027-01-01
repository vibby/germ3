<?php

namespace App\Messaging;

use App\Entity\Person;
use App\Language\InLanguage;
use App\Repository\PersonRepository;
use App\Telegram\TelegramSettings;
use App\Whatsapp\SendRefused;
use App\Whatsapp\WhatsappSettings;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Un admin renseigne l'e-mail d'une personne : elle reçoit un lien pour elle
 * seule, où elle choisit comment recevoir les messages du planning (canal,
 * téléphone et accord pour WhatsApp, inscription au bot Telegram). Ce n'est pas
 * un compte : la personne ne se connecte pas à germ.
 */
final class Signups
{
    public function __construct(
        private readonly \App\Repository\PersonRepository $people,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
        private readonly WhatsappSettings $whatsapp,
        private readonly TelegramSettings $telegram,
        private readonly InLanguage $inLanguage,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Envoie le lien ; le précédent ne sert plus.
     *
     * @throws SendRefused
     */
    public function invite(\App\Entity\Person $person, string $invitedBy): void
    {
        if (null === $person->getEmail()) {
            throw new SendRefused('First enter their e-mail address.');
        }
        $token = $person->inviteToChoose($this->clock->now());
        $this->em->flush();
        $variables = [
            'first_name' => $person->getFirstName(),
            'invited_by' => $invitedBy,
            'link' => $this->urls->generate('signup', ['_locale' => InLanguage::of($person), 'token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
            'channels' => array_values($this->channels()),
            'language' => InLanguage::of($person),
        ];
        try {
            // Dans la langue de la personne, pas dans celle du responsable qui l'invite.
            $this->mailer->send($this->inLanguage->run($variables['language'], fn () => (new Email())
                ->to($person->getEmail())
                ->subject($this->translator->trans('Schedule: how do you want to receive your messages?'))
                ->text($this->twig->render('signup/email.txt.twig', $variables))
                ->html($this->twig->render('signup/email.html.twig', $variables))));
        } catch (TransportExceptionInterface $e) {
            throw SendRefused::translatable('E-mail refused: %erreur%', ['%erreur%' => $e->getMessage()], $e);
        }
    }

    public function find(string $token): ?\App\Entity\Person
    {
        $person = '' === $token ? null : $this->people->findOneBy(['signupToken' => hash('sha256', $token)]);

        return null !== $person && $person->signupValid($this->clock->now()) ? $person : null;
    }

    /** @return array<string, string> les canaux que germ peut utiliser aujourd'hui */
    public function channels(): array
    {
        return array_filter(\App\Entity\Person::CHANNELS, fn (string $channel) => match ($channel) {
            \App\Entity\Person::CHANNEL_WHATSAPP => $this->whatsapp->isConfigured(),
            \App\Entity\Person::CHANNEL_TELEGRAM => $this->telegram->isConfigured(),
            default => true,
        }, \ARRAY_FILTER_USE_KEY);
    }
}
