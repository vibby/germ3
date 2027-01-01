<?php

namespace App\Tests\Support;

use App\Entity\Person;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

/** Repart à chaque test d'une base vide, avec les postes de départ. */
trait BaseVide
{
    protected function emptyDatabase(EntityManagerInterface $em): void
    {
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        array_map($em->persist(...), PostesDeDepart::all());
        $em->flush();
        // Les compteurs des limites de débit (une réponse par heure…) aussi : un test relancé dans l'heure repart de zéro.
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    /**
     * Les bénévoles du planning de test (FauxSheets::planning()) : le Sheet ne
     * crée pas de personne, il place celles que germ connaît déjà.
     */
    protected function knowVolunteers(EntityManagerInterface $em, string ...$except): void
    {
        foreach (['ALINE', 'BRUNO', 'CÉCILE', 'DORIAN', 'FÉLIX', 'GASPARD', 'HUGO', 'IRIS', 'JULES', 'KARL', 'LÉA', 'LOUIS', 'ARTHUR'] as $name) {
            if (!\in_array($name, $except, true)) {
                $em->persist(new \App\Entity\Person($name));
            }
        }
        $em->flush();
    }
}
