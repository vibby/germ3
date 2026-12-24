<?php

namespace App\Tests\Support;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

/** Repart d'une base vide à chaque test. */
trait BaseVide
{
    protected function viderLaBase(EntityManagerInterface $em): void
    {
        $outil = new SchemaTool($em);
        $metadonnees = $em->getMetadataFactory()->getAllMetadata();
        $outil->dropSchema($metadonnees);
        $outil->createSchema($metadonnees);
    }
}
