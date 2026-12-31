<?php

namespace App\Messagerie;

use App\Entity\Person;
use App\Langue\EnLangue;
use App\Repository\PersonRepository;
use App\Telegram\ReglagesTelegram;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\ReglagesWhatsapp;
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
final class Inscriptions
{
    public function __construct(
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
        private readonly ReglagesWhatsapp $whatsapp,
        private readonly ReglagesTelegram $telegram,
        private readonly EnLangue $enLangue,
        private readonly TranslatorInterface $traducteur,
    ) {
    }

    /**
     * Envoie le lien ; le précédent ne sert plus.
     *
     * @throws EnvoiRefuse
     */
    public function inviter(\App\Entity\Person $personne, string $invitePar): void
    {
        if (null === $personne->getEmail()) {
            throw new EnvoiRefuse('First enter their e-mail address.');
        }
        $jeton = $personne->inviteToChoose($this->horloge->now());
        $this->em->flush();
        $variables = [
            'prenom' => $personne->getFirstName(),
            'invite_par' => $invitePar,
            'lien' => $this->urls->generate('inscription', ['jeton' => $jeton], UrlGeneratorInterface::ABSOLUTE_URL),
            'canaux' => array_values($this->canaux()),
            'langue' => EnLangue::de($personne),
        ];
        try {
            // Dans la langue de la personne, pas dans celle du responsable qui l'invite.
            $this->mailer->send($this->enLangue->faire($variables['langue'], fn () => (new Email())
                ->to($personne->getEmail())
                ->subject($this->traducteur->trans('Schedule: how do you want to receive your messages?'))
                ->text($this->twig->render('inscription/email.txt.twig', $variables))
                ->html($this->twig->render('inscription/email.html.twig', $variables))));
        } catch (TransportExceptionInterface $e) {
            throw EnvoiRefuse::traduisible('E-mail refused: %erreur%', ['%erreur%' => $e->getMessage()], $e);
        }
    }

    public function trouver(string $jeton): ?\App\Entity\Person
    {
        $personne = '' === $jeton ? null : $this->personnes->findOneBy(['signupToken' => hash('sha256', $jeton)]);

        return null !== $personne && $personne->signupValid($this->horloge->now()) ? $personne : null;
    }

    /** @return array<string, string> les canaux que germ peut utiliser aujourd'hui */
    public function canaux(): array
    {
        return array_filter(\App\Entity\Person::CHANNELS, fn (string $canal) => match ($canal) {
            \App\Entity\Person::CHANNEL_WHATSAPP => $this->whatsapp->estConfigure(),
            \App\Entity\Person::CHANNEL_TELEGRAM => $this->telegram->estConfigure(),
            default => true,
        }, \ARRAY_FILTER_USE_KEY);
    }
}
