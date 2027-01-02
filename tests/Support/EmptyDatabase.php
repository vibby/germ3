<?php

namespace App\Tests\Support;

use App\Entity\Person;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

/** Starts each test from an empty database, with the starting duties. */
trait EmptyDatabase
{
    /** Built once per PHP process: afterwards, each test only empties the tables (3 ms instead of 900). */
    private static bool $schemaBuilt = false;

    protected function emptyDatabase(EntityManagerInterface $em): void
    {
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        if (!self::$schemaBuilt) {
            $tool = new SchemaTool($em);
            $tool->dropSchema($metadata);
            $tool->createSchema($metadata);
            self::$schemaBuilt = true;
        } else {
            $connection = $em->getConnection();
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            // Every table, the join tables (person_role…) included.
            foreach ($connection->createSchemaManager()->listTableNames() as $name) {
                $table = $connection->quoteSingleIdentifier($name);
                // The ids start again at 1 where rows were written, as in a new database.
                if ($connection->executeStatement('DELETE FROM '.$table) > 0) {
                    $connection->executeStatement('ALTER TABLE '.$table.' AUTO_INCREMENT = 1');
                }
            }
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
            $em->clear();
        }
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
                $em->persist(new Person($name));
            }
        }
        $em->flush();
    }
}
