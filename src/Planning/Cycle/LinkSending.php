<?php

namespace App\Planning\Cycle;

use App\Entity\Alert;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Messaging\Messenger;
use App\Messaging\Templates\Templates;
use App\Planning\Availability\Availabilities;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
use App\Whatsapp\SendRefused;
use Doctrine\ORM\EntityManagerInterface;

/**
 * J-30 : envoie par WhatsApp à chaque bénévole (une personne qui a au moins
 * un poste) son lien personnel vers ses disponibilités. Relancée, l'étape
 * n'écrit pas deux fois à la même personne.
 */
final class LinkSending implements CycleStep
{
    /** Modèle à faire approuver par Meta (Paramètres › WhatsApp). */
    public const TEMPLATE = 'lien_disponibilites';
    public const TEXT = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Le planning de {{2}} se prépare : indique les samedis où tu es disponible. Sans réponse, tu es compté disponible tout le trimestre.';
    public const EXAMPLE = ['Camille', 'janvier – mars 2027'];
    public const BUTTON = 'Mes disponibilités';

    public function __construct(
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\SentMessageRepository $sent,
        private readonly Availabilities $availabilities,
        private readonly Messenger $messenger,
        private readonly EntityManagerInterface $em,
        private readonly QuarterGenerator $generator,
        private readonly Templates $templates,
    ) {
    }

    public function code(): string
    {
        return 'disponibilites';
    }

    public function run(QuarterPeriod $periode): string
    {
        $debut = $periode->start();
        $deja = 0;
        $parCanal = [];
        $injoignables = $echecs = [];
        foreach ($this->people->findBy([], ['name' => 'ASC']) as $personne) {
            if ([] === $personne->getRoles()) {
                continue;
            }
            if (null !== $empechement = $this->messenger->obstacle($personne)) {
                $injoignables[] = sprintf('%s (%s)', self::firstName($personne), $empechement);
                continue;
            }
            if ($this->alreadySent($personne, $debut)) {
                ++$deja;
                continue;
            }
            $parametres = [self::firstName($personne), mb_strtolower($periode->label())];
            $message = (new \App\Entity\SentMessage($personne, $debut, $this->templates->fill('disponibilites', $parametres)))
                ->forSubject(\App\Entity\SentMessage::SUBJECT_AVAILABILITY);
            $jeton = $this->availabilities->createLink($personne, $periode);
            try {
                $this->messenger->send($message, self::TEMPLATE, $parametres, $jeton, []);
                $parCanal[$personne->getChannel()] = ($parCanal[$personne->getChannel()] ?? 0) + 1;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
                // Le lien n'est parti nulle part : il ne doit pas traîner.
                $this->availabilities->revoke($personne, $periode);
                $echecs[self::firstName($personne)] = $e->getMessage();
            }
            $this->em->persist($message);
            $this->em->flush();
        }

        // Personne de joignable faute de WhatsApp : l'étape sera relancée une fois WhatsApp prêt.
        $joints = array_sum($parCanal);
        if (0 === $joints + $deja && [] !== $injoignables && !$this->messenger->whatsappIsReady()) {
            throw new \RuntimeException('WhatsApp is not configured.');
        }
        // Tout a échoué : sans doute le modèle n'est pas approuvé. L'étape sera relancée.
        if (0 === $joints && [] !== $echecs) {
            throw new \RuntimeException(sprintf('aucun lien envoyé (%s).', reset($echecs)));
        }

        $resume = 0 === $joints ? 'Aucun lien envoyé.' : sprintf('%d lien(s) envoyé(s)'.' : %s.', $joints, Messenger::split($parCanal));
        if ($deja > 0) {
            $resume .= sprintf(' %d déjà envoyé(s) avant.', $deja);
        }
        $aPrevenir = [];
        if ([] !== $injoignables) {
            $aPrevenir[] = 'impossible à joindre : '.implode(', ', $injoignables);
        }
        if ([] !== $echecs) {
            $aPrevenir[] = 'envoi refusé : '.implode(', ', array_keys($echecs));
        }
        if ([] !== $aPrevenir) {
            $resume .= ' À prévenir autrement ('.implode(' ; ', $aPrevenir).').';
            $this->em->persist(new \App\Entity\Alert($this->generator->quarterOf($periode), sprintf('Disponibilités de %s : %s. Créez-leur un lien depuis la page des disponibilités, ou invitez-les depuis leur fiche à choisir comment recevoir les messages.', mb_strtolower($periode->label()), implode(' ; ', $aPrevenir))));
            $this->em->flush();
        }

        return $resume;
    }

    private function alreadySent(\App\Entity\Person $personne, \DateTimeImmutable $debut): bool
    {
        foreach ($this->sent->findBy(['person' => $personne, 'subject' => \App\Entity\SentMessage::SUBJECT_AVAILABILITY, 'date' => $debut]) as $message) {
            if (null !== $message->getExternalId()) {
                return true;
            }
        }

        return false;
    }

    private static function firstName(\App\Entity\Person $personne): string
    {
        return $personne->getFirstName();
    }
}
