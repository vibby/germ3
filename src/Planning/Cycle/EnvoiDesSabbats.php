<?php

namespace App\Planning\Cycle;

use App\Entity\Alert;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Messagerie\Messagerie;
use App\Messagerie\Modeles\Modeles;
use App\Messagerie\Reponse;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Repository\AssignmentRepository;
use App\Repository\SentMessageRepository;
use App\Whatsapp\EnvoiRefuse;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * J-15, après le remplissage : chaque personne placée reçoit la liste de ses
 * services du trimestre, avec « Tout est bon » et un lien vers ses
 * disponibilités. Une personne placée nulle part ne reçoit rien. Relancée,
 * l'étape n'écrit pas deux fois à la même personne.
 */
final class EnvoiDesSabbats implements EtapeDuCycle
{
    /** Modèle à faire approuver par Meta (Paramètres › WhatsApp). */
    public const MODELE = 'services_du_trimestre';
    public const TEXTE = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Voici tes services de {{2}} : {{3}}. Si tout est bon, dis-le-nous ; sinon, modifie tes disponibilités et ta place sera proposée à quelqu’un d’autre.';
    public const EXEMPLE = ['Camille', 'janvier – mars 2027', 'samedi 2 janv. (sonorisation), samedi 6 mars (vidéo)'];
    public const BOUTON_OUI = 'Tout est bon';

    public function __construct(
        private readonly GenerateurTrimestre $generateur,
        private readonly \App\Repository\AssignmentRepository $affectations,
        private readonly \App\Repository\SentMessageRepository $envoyes,
        private readonly Disponibilites $disponibilites,
        private readonly Messagerie $messagerie,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly Modeles $modeles,
    ) {
    }

    public function code(): string
    {
        return 'sabbats';
    }

    public function executer(PeriodeTrimestre $periode): string
    {
        $trimestre = $this->generateur->trimestreDe($periode)
            ?? throw new \RuntimeException('aucun Google Sheet n’est relié à ce trimestre.');
        $debut = $periode->debut();
        $deja = 0;
        $parCanal = [];
        $injoignables = $echecs = [];
        foreach ($this->services($trimestre) as $id => ['personne' => $personne, 'services' => $services]) {
            if (null !== $empechement = $this->messagerie->empechement($personne)) {
                $injoignables[] = sprintf('%s (%s)', self::prenom($personne), $empechement);
                continue;
            }
            if ($this->dejaEnvoye($personne, $debut)) {
                ++$deja;
                continue;
            }
            $parametres = [self::prenom($personne), mb_strtolower($periode->libelle()), implode(', ', $services)];
            $message = (new \App\Entity\SentMessage($personne, $debut, $this->modeles->remplir('services', $parametres), $this->horloge->now()))
                ->forSubject(\App\Entity\SentMessage::SUBJECT_SERVICES);
            $jeton = $this->disponibilites->creerLien($personne, $periode);
            try {
                $this->messagerie->envoyer($message, self::MODELE, $parametres, $jeton, [Reponse::TOUT_EST_BON]);
                $parCanal[$personne->getChannel()] = ($parCanal[$personne->getChannel()] ?? 0) + 1;
            } catch (EnvoiRefuse $e) {
                $message->failed($e->getMessage());
                $this->disponibilites->revoquer($personne, $periode);
                $echecs[self::prenom($personne)] = $e->getMessage();
            }
            $this->em->persist($message);
            $this->em->flush();
        }

        // Personne de joignable faute de WhatsApp : l'étape sera relancée une fois WhatsApp prêt.
        $joints = array_sum($parCanal);
        if (0 === $joints + $deja && [] !== $injoignables && !$this->messagerie->whatsappEstPret()) {
            throw new \RuntimeException('WhatsApp is not configured.');
        }
        // Tout a échoué : sans doute le modèle n'est pas approuvé. L'étape sera relancée.
        if (0 === $joints && [] !== $echecs) {
            throw new \RuntimeException(sprintf('aucun message envoyé (%s).', reset($echecs)));
        }

        $resume = 0 === $joints ? 'Personne n’a reçu ses services.' : sprintf('%d personne(s) ont reçu leurs services'.' : %s.', $joints, Messagerie::repartition($parCanal));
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
            $this->em->persist(new \App\Entity\Alert($trimestre, sprintf('Services de %s : %s. Depuis leur fiche, invitez-les à choisir comment recevoir les messages.', mb_strtolower($periode->libelle()), implode(' ; ', $aPrevenir))));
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
        $aujourdhui = $this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        $parPersonne = $postes = [];
        foreach ($this->affectations->findBy(['quarter' => $trimestre], ['date' => 'ASC']) as $place) {
            $personne = $place->getPerson();
            $date = $place->getDate()->format('Y-m-d');
            if (null === $personne || $date < $aujourdhui || Statut::Refuse === $place->getStatus()) {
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
                $lignes[] = sprintf('%s (%s)', Synchroniseur::dateLisible($date), implode(' et ', array_unique($libelles)));
            }
            $services[$id] = ['personne' => $personne, 'services' => $lignes];
        }

        return $services;
    }

    private function dejaEnvoye(\App\Entity\Person $personne, \DateTimeImmutable $debut): bool
    {
        foreach ($this->envoyes->findBy(['person' => $personne, 'subject' => \App\Entity\SentMessage::SUBJECT_SERVICES, 'date' => $debut]) as $message) {
            if (null !== $message->getExternalId()) {
                return true;
            }
        }

        return false;
    }

    private static function prenom(\App\Entity\Person $personne): string
    {
        return $personne->getFirstName();
    }
}
