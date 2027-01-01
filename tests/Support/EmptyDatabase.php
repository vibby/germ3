<?php

namespace App\Tests\Support;

use App\Entity\Person;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

/** Starts each test from an empty database, with the starting duties. */
trait EmptyDatabase
{
    protected function emptyDatabase(EntityManagerInterface $em): void
    {
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        array_map($em->persist(...), StartingDuties::all());
        $em->flush();
        // The rate limits' counters (one reply per hour…) too: a test run again within the hour starts from zero.
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    /**
     * The volunteers of the test schedule (FakeSheets::schedule()): the Sheet does
     * not create people, it places those germ already knows.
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
