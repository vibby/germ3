<?php

namespace App\Messagerie;

use App\Entity\MessageRecu;
use App\Entity\Personne;
use App\Entity\ReponseDisponibilites;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Repository\MessageRecuRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ce qu'une personne a transmis, du plus récent au plus ancien : ses messages
 * WhatsApp et Telegram, ses réponses par les boutons (e-mail, Telegram) et
 * ses réponses aux disponibilités sur le site.
 */
final class Historique
{
    public const MAX = 10;

    public function __construct(
        private readonly MessageRecuRepository $recus,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return list<array{le: \DateTimeImmutable, par: string, texte: string, reponse: ?Statut, jour: ?\DateTimeImmutable}>
     */
    public function derniers(Personne $personne): array
    {
        $lignes = [];
        foreach ($this->recus->findBy(['personne' => $personne], ['envoyeLe' => 'DESC', 'id' => 'DESC'], self::MAX) as $m) {
            $lignes[] = [
                'le' => $m->getEnvoyeLe(),
                'par' => self::par($m),
                'texte' => $m->getTexte(),
                'reponse' => $m->getReponse(),
                'jour' => $m->getJour(),
            ];
        }
        $reponses = $this->em->getRepository(ReponseDisponibilites::class)->findBy(['personne' => $personne], ['reponduLe' => 'DESC'], self::MAX);
        foreach ($reponses as $r) {
            $lignes[] = ['le' => $r->getReponduLe(), 'par' => 'page des disponibilités', 'texte' => self::disponibilites($r), 'reponse' => null, 'jour' => null];
        }
        usort($lignes, fn (array $a, array $b) => $b['le'] <=> $a['le']);

        return \array_slice($lignes, 0, self::MAX);
    }

    private static function par(MessageRecu $m): string
    {
        $bouton = '' === $m->getNomProfil() && str_contains($m->getIdentifiant(), ':reponse:');

        return match ($m->getCanal()) {
            Personne::CANAL_EMAIL => 'lien d’un e-mail',
            Personne::CANAL_TELEGRAM => $bouton ? 'bouton Telegram' : 'Telegram',
            default => 'WhatsApp',
        };
    }

    /** « Disponibilités de janvier – mars 2027 : pas disponible le samedi 16 janv. ; ne sait pas encore pour… » */
    private static function disponibilites(ReponseDisponibilites $r): string
    {
        [$annee, $numero] = explode('-T', $r->getPeriode());
        $morceaux = [];
        if ([] !== $r->getIndisponible()) {
            $morceaux[] = 'pas disponible le '.implode(', ', array_map([Synchroniseur::class, 'dateLisible'], $r->getIndisponible()));
        }
        if ([] !== $r->getIncertain()) {
            $morceaux[] = 'ne sait pas encore pour le '.implode(', ', array_map([Synchroniseur::class, 'dateLisible'], $r->getIncertain()));
        }

        // « janv. » finit déjà par un point.
        return rtrim(sprintf('Disponibilités de %s : %s', mb_strtolower((new PeriodeTrimestre((int) $annee, (int) $numero))->libelle()), [] === $morceaux ? 'disponible tous les samedis' : implode(' ; ', $morceaux)), '.').'.';
    }
}
