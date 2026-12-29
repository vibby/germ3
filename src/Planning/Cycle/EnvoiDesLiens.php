<?php

namespace App\Planning\Cycle;

use App\Entity\Alerte;
use App\Entity\MessageWhatsapp;
use App\Entity\Personne;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Repository\MessageWhatsappRepository;
use App\Repository\PersonneRepository;
use App\Messagerie\Messagerie;
use App\Whatsapp\EnvoiRefuse;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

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
        private readonly PersonneRepository $personnes,
        private readonly MessageWhatsappRepository $envoyes,
        private readonly Disponibilites $disponibilites,
        private readonly Messagerie $messagerie,
        private readonly UrlGeneratorInterface $urls,
        private readonly EntityManagerInterface $em,
        private readonly GenerateurTrimestre $generateur,
    ) {
    }

    public function code(): string
    {
        return 'disponibilites';
    }

    /** @return array{texte: string, adresse: string, exemple: string} le bouton lien du modèle */
    public function bouton(): array
    {
        $adresse = $this->urls->generate('disponibilites', ['jeton' => 'JETON'], UrlGeneratorInterface::ABSOLUTE_URL);

        return ['texte' => self::BOUTON, 'adresse' => str_replace('JETON', '{{1}}', $adresse), 'exemple' => str_replace('JETON', 'exemple', $adresse)];
    }

    public function executer(PeriodeTrimestre $periode): string
    {
        $debut = $periode->debut();
        $deja = 0;
        $parCanal = [];
        $injoignables = $echecs = [];
        foreach ($this->personnes->findBy([], ['nom' => 'ASC']) as $personne) {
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
            $message = (new MessageWhatsapp($personne, $debut, strtr(self::TEXTE, ['{{1}}' => $parametres[0], '{{2}}' => $parametres[1]])))
                ->pourSujet(MessageWhatsapp::SUJET_DISPONIBILITES);
            $jeton = $this->disponibilites->creerLien($personne, $periode);
            try {
                $this->messagerie->envoyer($message, self::MODELE, $parametres, $jeton, []);
                $parCanal[$personne->getCanal()] = ($parCanal[$personne->getCanal()] ?? 0) + 1;
            } catch (EnvoiRefuse $e) {
                $message->echoue($e->getMessage());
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
            throw new \RuntimeException('WhatsApp n’est pas configuré.');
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
            $this->em->persist(new Alerte($this->generateur->trimestreDe($periode), sprintf('Disponibilités de %s : %s. Créez-leur un lien depuis la page des disponibilités, ou invitez-les depuis leur fiche à choisir comment recevoir les messages.', mb_strtolower($periode->libelle()), implode(' ; ', $aPrevenir))));
            $this->em->flush();
        }

        return $resume;
    }

    private function dejaEnvoye(Personne $personne, \DateTimeImmutable $debut): bool
    {
        foreach ($this->envoyes->findBy(['personne' => $personne, 'sujet' => MessageWhatsapp::SUJET_DISPONIBILITES, 'date' => $debut]) as $message) {
            if (null !== $message->getIdentifiant()) {
                return true;
            }
        }

        return false;
    }

    private static function prenom(Personne $personne): string
    {
        return mb_convert_case($personne->getNom(), \MB_CASE_TITLE);
    }
}
