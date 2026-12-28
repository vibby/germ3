<?php

namespace App\Tests\Support;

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
    }
}
