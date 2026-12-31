<?php

namespace App\Tests\Support;

use App\Entity\Person;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

/** Repart à chaque test d'une base vide, avec les postes de départ. */
trait BaseVide
{
    protected function viderLaBase(EntityManagerInterface $em): void
    {
        $outil = new SchemaTool($em);
        $metadonnees = $em->getMetadataFactory()->getAllMetadata();
        $outil->dropSchema($metadonnees);
        $outil->createSchema($metadonnees);
        array_map($em->persist(...), PostesDeDepart::tous());
        $em->flush();
        // Les compteurs des limites de débit (une réponse par heure…) aussi : un test relancé dans l'heure repart de zéro.
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    /**
     * Les bénévoles du planning de test (FauxSheets::planning()) : le Sheet ne
     * crée pas de personne, il place celles que germ connaît déjà.
     */
    protected function connaitreLesBenevoles(EntityManagerInterface $em, string ...$sauf): void
    {
        foreach (['ALINE', 'BRUNO', 'CÉCILE', 'DORIAN', 'FÉLIX', 'GASPARD', 'HUGO', 'IRIS', 'JULES', 'KARL', 'LÉA', 'LOUIS', 'ARTHUR'] as $nom) {
            if (!\in_array($nom, $sauf, true)) {
                $em->persist(new \App\Entity\Person($nom));
            }
        }
        $em->flush();
    }
}
