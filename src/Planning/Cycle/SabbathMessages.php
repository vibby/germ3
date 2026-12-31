<?php

namespace App\Planning\Cycle;

use App\Entity\Alert;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Messaging\Messenger;
use App\Messaging\Templates\Templates;
use App\Messaging\Reply;
use App\Planning\Availability\Availabilities;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Repository\AssignmentRepository;
use App\Repository\SentMessageRepository;
use App\Whatsapp\SendRefused;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * J-15, après le remplissage : chaque personne placée reçoit la liste de ses
 * services du trimestre, avec « Tout est bon » et un lien vers ses
 * disponibilités. Une personne placée nulle part ne reçoit rien. Relancée,
 * l'étape n'écrit pas deux fois à la même personne.
 */
final class SabbathMessages implements CycleStep
{
    /** Modèle à faire approuver par Meta (Paramètres › WhatsApp). */
    public const TEMPLATE = 'services_du_trimestre';
    public const TEXT = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Voici tes services de {{2}} : {{3}}. Si tout est bon, dis-le-nous ; sinon, modifie tes disponibilités et ta place sera proposée à quelqu’un d’autre.';
    public const EXAMPLE = ['Camille', 'janvier – mars 2027', 'samedi 2 janv. (sonorisation), samedi 6 mars (vidéo)'];
    public const BUTTON_YES = 'Tout est bon';

    public function __construct(
        private readonly QuarterGenerator $generator,
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\SentMessageRepository $sent,
        private readonly Availabilities $availabilities,
        private readonly Messenger $messenger,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly Templates $templates,
    ) {
    }

    public function code(): string
    {
        return 'sabbats';
    }

    public function run(QuarterPeriod $periode): string
    {
        $trimestre = $this->generator->quarterOf($periode)
            ?? throw new \RuntimeException('aucun Google Sheet n’est relié à ce trimestre.');
        $debut = $periode->start();
        $deja = 0;
        $parCanal = [];
        $injoignables = $echecs = [];
        foreach ($this->services($trimestre) as $id => ['personne' => $personne, 'services' => $services]) {
            if (null !== $empechement = $this->messenger->obstacle($personne)) {
                $injoignables[] = sprintf('%s (%s)', self::firstName($personne), $empechement);
                continue;
            }
            if ($this->alreadySent($personne, $debut)) {
                ++$deja;
                continue;
            }
            $parametres = [self::firstName($personne), mb_strtolower($periode->label()), implode(', ', $services)];
            $message = (new \App\Entity\SentMessage($personne, $debut, $this->templates->fill('services', $parametres), $this->clock->now()))
                ->forSubject(\App\Entity\SentMessage::SUBJECT_SERVICES);
            $jeton = $this->availabilities->createLink($personne, $periode);
            try {
                $this->messenger->send($message, self::TEMPLATE, $parametres, $jeton, [Reply::ALL_GOOD]);
                $parCanal[$personne->getChannel()] = ($parCanal[$personne->getChannel()] ?? 0) + 1;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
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
            throw new \RuntimeException(sprintf('aucun message envoyé (%s).', reset($echecs)));
        }

        $resume = 0 === $joints ? 'Personne n’a reçu ses services.' : sprintf('%d personne(s) ont reçu leurs services'.' : %s.', $joints, Messenger::split($parCanal));
        if ($deja > 0) {
            $resume .= sprintf(' %d déjà prévenue(s) avant.', $deja);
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
            $this->em->persist(new \App\Entity\Alert($trimestre, sprintf('Services de %s : %s. Depuis leur fiche, invitez-les à choisir comment recevoir les messages.', mb_strtolower($periode->label()), implode(' ; ', $aPrevenir))));
            $this->em->flush();
        }

        return $resume;
    }

    /**
     * Les services à venir de chacun, par date : « samedi 2 janv. (sonorisation) ».
     *
     * @return array<int, array{personne: \App\Entity\Person, services: list<string>}>
     */
    private function services(\App\Entity\Quarter $trimestre): array
    {
        $aujourdhui = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        $parPersonne = $postes = [];
        foreach ($this->assignments->findBy(['quarter' => $trimestre], ['date' => 'ASC']) as $place) {
            $personne = $place->getPerson();
            $date = $place->getDate()->format('Y-m-d');
            if (null === $personne || $date < $aujourdhui || Status::Refused === $place->getStatus()) {
                continue;
            }
            $parPersonne[$personne->getId()] = $personne;
            $postes[$personne->getId()][$date][$place->getDuty()->getRank().'-'.$place->getDuty()->getId()] = mb_strtolower($place->getDuty()->getLabel());
        }
        uasort($parPersonne, fn (\App\Entity\Person $a, \App\Entity\Person $b) => $a->getName() <=> $b->getName());

        $services = [];
        foreach ($parPersonne as $id => $personne) {
            $lignes = [];
            ksort($postes[$id]);
            foreach ($postes[$id] as $date => $libelles) {
                ksort($libelles, \SORT_NATURAL);
                $lignes[] = sprintf('%s (%s)', Synchronizer::readableDate($date), implode(' et ', array_unique($libelles)));
            }
            $services[$id] = ['personne' => $personne, 'services' => $lignes];
        }

        return $services;
    }

    private function alreadySent(\App\Entity\Person $personne, \DateTimeImmutable $debut): bool
    {
        foreach ($this->sent->findBy(['person' => $personne, 'subject' => \App\Entity\SentMessage::SUBJECT_SERVICES, 'date' => $debut]) as $message) {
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
