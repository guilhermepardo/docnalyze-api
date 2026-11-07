<?php

declare(strict_types=1);

namespace App\Entities\Concerns;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Illuminate\Support\Str;

/**
 * UUID primary key for entities. Call generateId() from the entity constructor.
 *
 * Uses time-ordered UUIDv7 values so inserts stay index-friendly, and the id is
 * known before the entity is flushed.
 */
trait HasUuid
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    public function getId(): string
    {
        return $this->id;
    }

    private function generateId(): void
    {
        $this->id = Str::uuid7()->toString();
    }
}
