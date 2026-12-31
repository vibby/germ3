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
    public function invite(\App\Entity\Person $personne, string $invitePar): void
    {
        if (null === $personne->getEmail()) {
            throw new SendRefused('First enter their e-mail address.');
        }
        $jeton = $personne->inviteToChoose($this->clock->now());
        $this->em->flush();
        $variables = [
            'prenom' => $personne->getFirstName(),
            'invite_par' => $invitePar,
            'lien' => $this->urls->generate('signup', ['_locale' => InLanguage::of($personne), 'jeton' => $jeton], UrlGeneratorInterface::ABSOLUTE_URL),
            'canaux' => array_values($this->channels()),
            'langue' => InLanguage::of($personne),
        ];
        try {
            // Dans la langue de la personne, pas dans celle du responsable qui l'invite.
            $this->mailer->send($this->inLanguage->run($variables['langue'], fn () => (new Email())
                ->to($personne->getEmail())
                ->subject($this->translator->trans('Schedule: how do you want to receive your messages?'))
                ->text($this->twig->render('inscription/email.txt.twig', $variables))
                ->html($this->twig->render('inscription/email.html.twig', $variables))));
        } catch (TransportExceptionInterface $e) {
            throw SendRefused::translatable('E-mail refused: %erreur%', ['%erreur%' => $e->getMessage()], $e);
        }
    }

    public function find(string $jeton): ?\App\Entity\Person
    {
        $personne = '' === $jeton ? null : $this->people->findOneBy(['signupToken' => hash('sha256', $jeton)]);

        return null !== $personne && $personne->signupValid($this->clock->now()) ? $personne : null;
    }

    /** @return array<string, string> les canaux que germ peut utiliser aujourd'hui */
    public function channels(): array
    {
        return array_filter(\App\Entity\Person::CHANNELS, fn (string $canal) => match ($canal) {
            \App\Entity\Person::CHANNEL_WHATSAPP => $this->whatsapp->isConfigured(),
            \App\Entity\Person::CHANNEL_TELEGRAM => $this->telegram->isConfigured(),
            default => true,
        }, \ARRAY_FILTER_USE_KEY);
    }
}
