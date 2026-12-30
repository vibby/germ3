<?php

namespace App\Whatsapp;

use App\Entity\Affectation;
use App\Entity\Alerte;
use App\Entity\DemandeRemplacement;
use App\Entity\MessageRecu;
use App\Entity\MessageWhatsapp;
use App\Entity\Personne;
use App\Messagerie\Messagerie;
use App\Messagerie\Modeles\Modeles;
use App\Messagerie\Reponse;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Grille\Texte;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\AffectationRepository;
use App\Repository\DemandeRemplacementRepository;
use App\Repository\MessageWhatsappRepository;
use App\Repository\PersonneRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Après un désistement, propose la place (WhatsApp ou e-mail) à toutes les personnes
 * qui ont le poste, sont disponibles ce samedi et n'y sont pas déjà de service.
 * La première qui accepte prend la place, dans la base et dans le Google Sheet.
 */
final class Remplacements
{
    /** Modèle à faire approuver par Meta (Paramètres › WhatsApp). */
    public const MODELE = 'demande_remplacement';
    public const TEXTE = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. {{2}} ne peut plus être au poste {{3}} le {{4}}. Peux-tu le remplacer ?';
    public const EXEMPLE = ['Camille', 'Noah', 'sonorisation', 'samedi 2 janv'];
    public const BOUTON_OUI = 'Je le remplace';
    public const BOUTON_NON = 'Pas cette fois';

    /** Message entier, sans accents ni ponctuation. */
    private const OUI = ['JE LE REMPLACE', 'JE LA REMPLACE', 'OUI', 'OK', 'D ACCORD', 'JE PEUX'];
    private const NON = ['PAS CETTE FOIS', 'NON', 'JE NE PEUX PAS', 'JE PEUX PAS'];

    /** Délai laissé aux volontaires, au plus. */
    private const DELAI = '+48 hours';

    public function __construct(
        private readonly PersonneRepository $personnes,
        private readonly AffectationRepository $affectations,
        private readonly DemandeRemplacementRepository $demandes,
        private readonly MessageWhatsappRepository $envoyes,
        private readonly Disponibilites $disponibilites,
        private readonly Synchroniseur $synchroniseur,
        private readonly Messagerie $messagerie,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly LoggerInterface $logger,
        private readonly Modeles $modeles,
    ) {
    }

    /**
     * Qui peut remplacer : le poste et son lieu, disponible cette semaine (sans réponse : oui),
     * pas déjà de service ce jour-là, et joignable par son canal.
     *
     * @return list<Personne>
     */
    public function candidats(Affectation $place): array
    {
        $date = $place->getDate()->format('Y-m-d');
        $occupes = [];
        foreach ($this->affectations->findBy(['date' => $place->getDate()]) as $autre) {
            if (null !== $autre->getPersonne()) {
                $occupes[$autre->getPersonne()->getId()] = true;
            }
        }

        return array_values(array_filter(
            $this->personnes->findBy([], ['nom' => 'ASC']),
            fn (Personne $p) => $p->peutTenir($place->getPoste())
                && !isset($occupes[$p->getId()])
                && null === $this->messagerie->empechement($p)
                && $this->disponibilites->estDisponible($p, $place->getPoste()->samediDe($date)),
        ));
    }

    /**
     * Envoie la demande aux candidats.
     *
     * @return int nombre de personnes jointes ; 0 : pas de demande (pas de candidat, samedi passé)
     */
    public function demander(Affectation $place): int
    {
        $maintenant = $this->horloge->now();
        if ($place->getDate()->format('Y-m-d') < $maintenant->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d')
            || null !== $this->demandes->enCoursPour($place)) {
            return 0;
        }
        $candidats = $this->candidats($place);
        if ([] === $candidats) {
            return 0;
        }

        $demande = new DemandeRemplacement($place, $place->getPersonne(), $maintenant, $this->echeance($place, $maintenant));
        $this->em->persist($demande);
        $this->em->flush();

        $joints = 0;
        foreach ($candidats as $candidat) {
            $parametres = [
                self::prenom($candidat),
                null === $place->getPersonne() ? $place->getNomDansLeSheet() : self::prenom($place->getPersonne()),
                self::poste($place),
                // Le modèle met un point après la date : « janv. » le donne déjà.
                rtrim(Synchroniseur::dateLisible($place->getDate()->format('Y-m-d')), '.'),
            ];
            $message = (new MessageWhatsapp($candidat, $place->getDate(), $this->modeles->remplir('remplacement', $parametres)))
                ->pourDemande($demande);
            try {
                $this->messagerie->envoyer($message, self::MODELE, $parametres, null, [Reponse::REMPLACE]);
                ++$joints;
            } catch (EnvoiRefuse $e) {
                $message->echoue($e->getMessage());
            }
            $this->em->persist($message);
            $this->em->flush();
        }
        if (0 === $joints) {
            $demande->terminer(DemandeRemplacement::ANNULEE, $maintenant);
            $this->em->flush();
        }

        return $joints;
    }

    /** Réponse à une demande : bouton « Je le remplace » ou « Pas cette fois ». */
    public function repondre(MessageRecu $recu, MessageWhatsapp $envoye): void
    {
        if ($this->accepte($recu->getTexte())) {
            $this->accepter($envoye, 'réponse WhatsApp', true);
        }
    }

    /**
     * La personne qui a reçu cette demande prend la place, si elle est encore libre.
     *
     * @param string $par               « réponse par e-mail »… pour l'alerte
     * @param bool   $ecrireLaReponse   envoyer aussi la réponse par message ; sinon, l'appelant l'affiche
     *
     * @return string ce qui lui est répondu
     */
    public function accepter(MessageWhatsapp $envoye, string $par, bool $ecrireLaReponse = false): string
    {
        $repondre = fn (string $texte): string => $ecrireLaReponse ? $this->ecrire($envoye->getPersonne(), $texte) : $texte;
        $demande = $envoye->getDemande();
        $personne = $envoye->getPersonne();
        if (null === $demande) {
            return '';
        }
        $place = $demande->getPlace();
        $date = Synchroniseur::dateLisible($place->getDate()->format('Y-m-d'));
        $maintenant = $this->horloge->now();

        if (!$demande->estEnCours()) {
            return $repondre(sprintf('Merci %s ! La place du %s est déjà prise.', self::prenom($personne), $date));
        }
        // Le responsable a pu corriger le Sheet entre-temps.
        if ($place->getPersonne() !== $demande->getAbsent()) {
            $demande->terminer(DemandeRemplacement::ANNULEE, $maintenant);
            $this->em->flush();
            return $repondre(sprintf('Merci %s ! Un responsable a déjà trouvé quelqu’un pour le %s.', self::prenom($personne), $date));
        }
        if ([] !== $this->affectations->findBy(['date' => $place->getDate(), 'personne' => $personne])) {
            return $repondre(sprintf('Merci %s ! Tu es déjà au planning le %s, un responsable va voir.', self::prenom($personne), $date));
        }

        try {
            $ecrit = $this->synchroniseur->remplacer($place, $personne, Statut::Confirme);
        } catch (\Throwable $e) {
            $this->logger->warning('Remplacement non écrit : {erreur}', ['erreur' => $e->getMessage()]);
            $ecrit = false;
            $this->em->persist(new Alerte($place->getTrimestre(), sprintf('Le %s, %s : %s veut remplacer %s, mais le Google Sheet n’a pas pu être modifié (%s). Faites-le à la main.',
                $date, mb_strtolower($place->getPoste()->getLibelle()), self::prenom($personne), $this->nomAbsent($demande), $e->getMessage()), $place->getPoste()));
        }
        if (!$ecrit) {
            $demande->terminer(DemandeRemplacement::ANNULEE, $maintenant);
            $this->em->flush();
            return $repondre(sprintf('Merci %s ! Un responsable va revenir vers toi pour le %s.', self::prenom($personne), $date));
        }

        $demande->pourvoir($personne, $maintenant);
        $this->em->persist(new Alerte($place->getTrimestre(), sprintf('Le %s, %s : %s remplace %s (%s).',
            $date, mb_strtolower($place->getPoste()->getLibelle()), self::prenom($personne), $this->nomAbsent($demande), $par), $place->getPoste()));
        $this->em->flush();

        $merci = $repondre(sprintf('Merci %s ! C’est noté : le %s, tu es au poste %s.', self::prenom($personne), $date, self::poste($place)));
        foreach ($this->envoyes->findBy(['demande' => $demande]) as $autre) {
            if ($autre->getPersonne() !== $personne && null !== $autre->getIdentifiant()) {
                $this->ecrire($autre->getPersonne(), sprintf('C’est réglé pour le %s, quelqu’un a pris la place. Merci %s !', $date, self::prenom($autre->getPersonne())));
            }
        }

        return $merci;
    }

    /**
     * Demandes sans volontaire à l'échéance : le responsable est prévenu.
     *
     * @return int nombre de demandes closes
     */
    public function cloreLesEchues(): int
    {
        $maintenant = $this->horloge->now();
        $closes = 0;
        foreach ($this->demandes->echues($maintenant) as $demande) {
            $place = $demande->getPlace();
            $demande->terminer(DemandeRemplacement::SANS_REPONSE, $maintenant);
            $this->em->persist(new Alerte($place->getTrimestre(), sprintf('Le %s, %s : personne n’a accepté de remplacer %s. Trouvez un remplaçant et corrigez le Google Sheet.',
                Synchroniseur::dateLisible($place->getDate()->format('Y-m-d')), mb_strtolower($place->getPoste()->getLibelle()), $this->nomAbsent($demande)), $place->getPoste()));
            ++$closes;
        }
        $this->em->flush();

        return $closes;
    }

    /** La réponse accepte-t-elle ? « Pas cette fois » ou un autre texte : non. */
    private function accepte(string $texte): bool
    {
        $texte = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Texte::cle($texte)));

        return \in_array($texte, self::OUI, true) && !\in_array($texte, self::NON, true);
    }

    /** 48 heures au plus, et au plus tard la veille du samedi à 20 h. */
    private function echeance(Affectation $place, \DateTimeImmutable $maintenant): \DateTimeImmutable
    {
        $veille = new \DateTimeImmutable($place->getDate()->format('Y-m-d').' 20:00', new \DateTimeZone('Europe/Paris'));
        $echeance = min($maintenant->modify(self::DELAI), $veille->modify('-1 day'));

        // Désistement de dernière minute : quelques heures quand même.
        return $echeance > $maintenant ? $echeance : $maintenant->modify('+3 hours');
    }

    /** Par WhatsApp, possible seulement dans les 24 h qui suivent un message de la personne. Un refus est ignoré. */
    private function ecrire(Personne $personne, string $texte): string
    {
        $this->messagerie->ecrire($personne, $texte);

        return $texte;
    }

    private function nomAbsent(DemandeRemplacement $demande): string
    {
        return null === $demande->getAbsent() ? $demande->getPlace()->getNomDansLeSheet() : self::prenom($demande->getAbsent());
    }

    private static function prenom(Personne $personne): string
    {
        return mb_convert_case($personne->getNom(), \MB_CASE_TITLE);
    }

    /** « sonorisation » : les postes sont libres, on évite l'article. */
    private static function poste(Affectation $place): string
    {
        return mb_strtolower($place->getPoste()->getLibelle());
    }
}
