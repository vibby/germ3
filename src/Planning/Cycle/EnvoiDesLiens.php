<?php

namespace App\Planning\Cycle;

use App\Entity\Alert;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Messagerie\Messagerie;
use App\Messagerie\Modeles\Modeles;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
use App\Whatsapp\EnvoiRefuse;
use Doctrine\ORM\EntityManagerInterface;

/**
 * J-30 : envoie par WhatsApp à chaque bénévole (une personne qui a au moins
 * un poste) son lien personnel vers ses disponibilités. Relancée, l'étape
 * n'écrit pas deux fois à la même personne.
 */
final class EnvoiDesLiens implements EtapeDuCycle
{
    /** Modèle à faire approuver par Meta (Paramètres › WhatsApp). */
    public const MODELE = 'lien_disponibilites';
    public const TEXTE = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Le planning de {{2}} se prépare : indique les samedis où tu es disponible. Sans réponse, tu es compté disponible tout le trimestre.';
    public const EXEMPLE = ['Camille', 'janvier – mars 2027'];
    public const BOUTON = 'Mes disponibilités';

    public function __construct(
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly \App\Repository\SentMessageRepository $envoyes,
        private readonly Disponibilites $disponibilites,
        private readonly Messagerie $messagerie,
        private readonly EntityManagerInterface $em,
        private readonly GenerateurTrimestre $generateur,
        private readonly Modeles $modeles,
    ) {
    }

    public function code(): string
    {
        return 'disponibilites';
    }

    public function executer(PeriodeTrimestre $periode): string
    {
        $debut = $periode->debut();
        $deja = 0;
        $parCanal = [];
        $injoignables = $echecs = [];
        foreach ($this->personnes->findBy([], ['name' => 'ASC']) as $personne) {
            if ([] === $personne->getRoles()) {
                continue;
            }
            if (null !== $empechement = $this->messagerie->empechement($personne)) {
                $injoignables[] = sprintf('%s (%s)', self::prenom($personne), $empechement);
                continue;
            }
            if ($this->dejaEnvoye($personne, $debut)) {
                ++$deja;
                continue;
            }
            $parametres = [self::prenom($personne), mb_strtolower($periode->libelle())];
            $message = (new \App\Entity\SentMessage($personne, $debut, $this->modeles->remplir('disponibilites', $parametres)))
                ->forSubject(\App\Entity\SentMessage::SUBJECT_AVAILABILITY);
            $jeton = $this->disponibilites->creerLien($personne, $periode);
            try {
                $this->messagerie->envoyer($message, self::MODELE, $parametres, $jeton, []);
                $parCanal[$personne->getChannel()] = ($parCanal[$personne->getChannel()] ?? 0) + 1;
            } catch (EnvoiRefuse $e) {
                $message->failed($e->getMessage());
                // Le lien n'est parti nulle part : il ne doit pas traîner.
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
            throw new \RuntimeException(sprintf('aucun lien envoyé (%s).', reset($echecs)));
        }

        $resume = 0 === $joints ? 'Aucun lien envoyé.' : sprintf('%d lien(s) envoyé(s)'.' : %s.', $joints, Messagerie::repartition($parCanal));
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
            $this->em->persist(new \App\Entity\Alert($this->generateur->trimestreDe($periode), sprintf('Disponibilités de %s : %s. Créez-leur un lien depuis la page des disponibilités, ou invitez-les depuis leur fiche à choisir comment recevoir les messages.', mb_strtolower($periode->libelle()), implode(' ; ', $aPrevenir))));
            $this->em->flush();
        }

        return $resume;
    }

    private function dejaEnvoye(\App\Entity\Person $personne, \DateTimeImmutable $debut): bool
    {
        foreach ($this->envoyes->findBy(['person' => $personne, 'subject' => \App\Entity\SentMessage::SUBJECT_AVAILABILITY, 'date' => $debut]) as $message) {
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
