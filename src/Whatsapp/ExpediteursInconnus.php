<?php

namespace App\Whatsapp;

use App\Entity\MessageRecu;
use App\Entity\Personne;
use App\Langue\Impossible;
use App\Planning\Grille\Texte;
use App\Planning\Telephone;
use App\Repository\AffectationRepository;
use App\Repository\MessageRecuRepository;
use App\Repository\PersonneRepository;
use Doctrine\ORM\EntityManagerInterface;

use function Symfony\Component\Translation\t;

/** Ceux qui ont écrit sans être reconnus, et leur résolution. */
final class ExpediteursInconnus
{
    public function __construct(
        private readonly MessageRecuRepository $recus,
        private readonly PersonneRepository $personnes,
        private readonly AffectationRepository $affectations,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param list<MessageRecu> $messages du plus récent au plus ancien
     *
     * @return list<array{message: MessageRecu, nom: string, proche: ?Personne}> un par expéditeur
     */
    public function parmi(array $messages): array
    {
        $inconnus = [];
        foreach ($messages as $message) {
            $cle = $message->getNumero() ?? $message->getExpediteur();
            // Sans numéro ni identifiant, on ne saurait pas reconnaître le message suivant.
            if (null !== $message->getPersonne() || null === $cle || isset($inconnus[$cle])) {
                continue;
            }
            $inconnus[$cle] = [
                'message' => $message,
                'nom' => mb_substr(Texte::nom($message->getNomProfil()), 0, 100),
                'proche' => $this->proche($message),
            ];
        }

        return array_values($inconnus);
    }

    /** Envoyer un message ne vaut pas accord pour recevoir des rappels : il est donné à part. */
    public function creer(MessageRecu $message, string $nom, bool $accord): Personne
    {
        $this->verifier($message);
        if (null !== $refus = $this->personnes->refusDuNom($nom)) {
            throw Impossible::traduisible('%refus%', ['%refus%' => \is_string($refus) ? t($refus) : $refus]);
        }
        $personne = new Personne($nom);
        $personne->donnerAccordWhatsapp($accord);
        $this->em->persist($personne);
        // Ce nom attendait peut-être déjà dans le planning.
        foreach ($this->affectations->findBy(['personne' => null, 'note' => false]) as $affectation) {
            if ($personne->repondA($affectation->getNomDansLeSheet())) {
                $affectation->reconnaitre($personne);
                $personne->ajouterPoste($affectation->getPoste());
            }
        }
        $this->relier($message, $personne);

        return $personne;
    }

    /** @return ?string le numéro de la fiche qui vient d'être remplacé */
    public function associer(MessageRecu $message, Personne $personne): ?string
    {
        $this->verifier($message);
        $ancien = $personne->getTelephoneLisible();
        $this->relier($message, $personne);

        return $ancien === $personne->getTelephoneLisible() ? null : $ancien;
    }

    private function verifier(MessageRecu $message): void
    {
        if (null !== $message->getPersonne()) {
            throw Impossible::traduisible('This message is already linked to %nom%.', ['%nom%' => $message->getPersonne()->getNom()]);
        }
    }

    /** Le numéro va dans la fiche, pour reconnaître les prochains messages, et les anciens sont rattachés. */
    private function relier(MessageRecu $message, Personne $personne): void
    {
        $telephone = Telephone::normaliser($message->getNumero() ?? '');
        if (null !== $telephone) {
            $personne->setTelephone($telephone);
        }
        $message->reconnaitre($personne);
        foreach (['numero' => $message->getNumero(), 'expediteur' => $message->getExpediteur()] as $champ => $valeur) {
            foreach (null === $valeur ? [] : $this->recus->findBy([$champ => $valeur, 'personne' => null]) as $autre) {
                $autre->reconnaitre($personne);
            }
        }
        $this->em->flush();
    }

    /** Par le numéro, sinon par le nom de profil, qui contient souvent aussi le nom de famille. */
    private function proche(MessageRecu $message): ?Personne
    {
        $numero = $message->getNumero();
        $nom = Texte::nom($message->getNomProfil());

        return (null === $numero ? null : $this->personnes->findOneBy(['telephone' => $numero]))
            ?? ('' === $nom ? null : $this->personnes->laPlusProche($nom) ?? $this->personnes->laPlusProche(explode(' ', $nom)[0]));
    }
}
