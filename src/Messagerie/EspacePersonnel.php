<?php

namespace App\Messagerie;

use App\Entity\Affectation;
use App\Entity\LienPersonnel;
use App\Entity\MessageRecu;
use App\Entity\Personne;
use App\Messagerie\Modeles\Modeles;
use App\Planning\Statut;
use App\Whatsapp\Reponses;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Le bot ne sait pas répondre aux messages écrits. À qui lui écrit, il envoie
 * deux liens personnels : ses réglages (canal, téléphone) et ses prochains
 * services, où la personne peut se dire indisponible.
 */
final class EspacePersonnel
{
    public const DUREE = '+30 days';
    public const CANAL_PAGE = 'web';

    public const TEXTE = 'Je suis Onésime, l’assistant du planning : je ne sais pas répondre aux messages écrits. Ton message est gardé pour les responsables du planning.';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly UrlGeneratorInterface $urls,
        private readonly Reponses $reponses,
        private readonly RateLimiterFactory $reponseAuxMessagesLimiter,
        private readonly Modeles $modeles,
    ) {
    }

    /**
     * La réponse à un message écrit, ou null si elle a déjà été faite depuis
     * peu (une personne qui écrit trois messages n'en reçoit qu'une).
     *
     * @return array{texte: string, liens: list<array{texte: string, adresse: string}>}|null
     */
    public function reponse(Personne $personne): ?array
    {
        if (null === $personne->getId() || !$this->reponseAuxMessagesLimiter->create('personne_'.$personne->getId())->consume()->isAccepted()) {
            return null;
        }
        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $maintenant = $this->horloge->now();
        $this->em->persist(new LienPersonnel($personne, hash('sha256', $jeton), $maintenant, $maintenant->modify(self::DUREE)));
        $this->em->flush();

        return ['texte' => $this->modeles->texte('reponse_libre'), 'liens' => [
            ['texte' => 'Mes prochains services', 'adresse' => $this->urls->generate('mes_services', ['jeton' => $jeton], UrlGeneratorInterface::ABSOLUTE_URL)],
            ['texte' => 'Modifier mes réglages', 'adresse' => $this->urls->generate('mon_compte', ['jeton' => $jeton], UrlGeneratorInterface::ABSOLUTE_URL)],
        ]];
    }

    /** Pour WhatsApp, où les liens sont dans le texte. */
    public static function enTexte(array $reponse): string
    {
        $lignes = [$reponse['texte'], ''];
        foreach ($reponse['liens'] as $lien) {
            $lignes[] = $lien['texte'].' : '.$lien['adresse'];
        }

        return implode("\n", $lignes);
    }

    public function trouver(string $jeton): ?LienPersonnel
    {
        $lien = '' === $jeton ? null : $this->em->getRepository(LienPersonnel::class)->findOneBy(['empreinte' => hash('sha256', $jeton)]);

        return null !== $lien && $lien->estValable($this->horloge->now()) ? $lien : null;
    }

    /** @return list<Affectation> à partir d'aujourd'hui, dans l'ordre */
    public function prochainsServices(Personne $personne): array
    {
        return $this->em->createQueryBuilder()
            ->select('a', 'p')
            ->from(Affectation::class, 'a')
            ->join('a.poste', 'p')
            ->where('a.personne = :personne')
            ->andWhere('a.date >= :aujourdhui')
            ->setParameter('personne', $personne)
            ->setParameter('aujourdhui', $this->aujourdhui(), Types::DATE_IMMUTABLE)
            ->orderBy('a.date', 'ASC')
            ->addOrderBy('a.position', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return string ce qui est montré à la personne */
    public function seDireIndisponible(Personne $personne, Affectation $place): string
    {
        if ($place->getPersonne() !== $personne || $place->getDate() < $this->aujourdhui()) {
            return 'Ce service n’est plus le tien.';
        }
        if (Statut::Refuse === $place->getStatut()) {
            return 'C’était déjà noté.';
        }
        $recu = MessageRecu::reponseParBouton(self::CANAL_PAGE, $personne, sprintf('Indisponible pour %s', mb_strtolower($place->getPoste()->getLibelle())), $this->horloge->now());
        $recu->comprendre(Statut::Refuse, $place->getDate());
        $this->em->persist($recu);
        $this->reponses->appliquer([$place], Statut::Refuse);
        $this->em->flush();

        return 'C’est noté : ta place est libérée, et ton responsable est prévenu. Merci d’avoir prévenu.';
    }

    public function effacerLesAnciens(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(LienPersonnel::class, 'l')
            ->where('l.expireLe < :maintenant')
            ->setParameter('maintenant', $this->horloge->now(), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    private function aujourdhui(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
    }
}
