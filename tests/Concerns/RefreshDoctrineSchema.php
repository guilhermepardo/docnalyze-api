<?php

namespace Tests\Concerns;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Builds a fresh schema from the Doctrine entity mappings before each test
 * (tests run on in-memory SQLite, see phpunit.xml).
 */
trait RefreshDoctrineSchema
{
    protected function setUpRefreshDoctrineSchema(): void
    {
        $em = $this->app->make(EntityManagerInterface::class);
        $metadata = $em->getMetadataFactory()->getAllMetadata();

        $tool = new SchemaTool($em);
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
    }

    protected function em(): EntityManagerInterface
    {
        return $this->app->make(EntityManagerInterface::class);
    }
}
