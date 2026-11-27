---
name: doctrine-entity-change
description: Use when adding or changing a Doctrine entity, column, relation, index or constraint in docnalyze-api (anything in app/Entities, database/doctrine-migrations, config/migrations.php or database/migrations), or when a task says "add a table/field/model" here. Covers the UUIDv7 key, JSON serialization, the doctrine:migrations diff/migrate/validate workflow, and SQLite-vs-MySQL test pitfalls. Not for Eloquent: this app has no Eloquent models.
---

# Doctrine entity change (docnalyze-api)

The ORM is Doctrine (`laravel-doctrine/orm`). There are **no Eloquent models, factories or API Resources**. Never run `make:model` or `make:factory`, and never add `HasFactory`.

## Checklist

1. **Entity** in `app/Entities/<Name>.php`, mapped with PHP attributes (`use Doctrine\ORM\Mapping as ORM;`, `Doctrine\DBAL\Types\Types`). Use `declare(strict_types=1)`, `#[ORM\Entity]`, and `#[ORM\Table(name: 'snake_plural')]`. Columns are camelCase properties with an explicit snake_case `name:`.
2. **Primary key**: `use HasUuid;` (`app/Entities/Concerns/HasUuid.php`, a `GUID` column holding a UUIDv7). Call `$this->generateId()` first in the constructor. Never use an auto-increment id. The id exists before `flush()`.
3. **Foreign keys** are `#[ORM\ManyToOne]` plus `#[ORM\JoinColumn(name: 'x_id', nullable: …, onDelete: 'CASCADE')]` to another `HasUuid` entity, so they are UUIDs too. See `FileShare`, `FileAccess` and `Folder::$parent`.
4. **Constraints and indexes** go in class attributes with explicit names: `#[ORM\UniqueConstraint(name: 'file_shares_file_user_unique', columns: [...])]` and `#[ORM\Index(name: 'file_accesses_file_accessed_at_index', ...)]`.
5. **Timestamps**: add `#[ORM\HasLifecycleCallbacks]` and set `createdAt`/`updatedAt` (`DATETIME_IMMUTABLE`) in `#[ORM\PrePersist]`/`#[ORM\PreUpdate]`, as `FileShare::onPrePersist()` does. **Enums**: use `enumType:`, as `FolderAccess::$type` does with `FolderAccessType`. A new `NOT NULL` column on a table that already has rows needs `options: ['default' => …]` (see `File::$deliveryType`).
6. **Serialization**: implement `JsonSerializable` with an `@return array{…}` shape and `DATE_ATOM` dates. Never include `password`, `remember_token`, tokens, secrets or `secure_url`. See `User::jsonSerialize()` and `File::jsonSerialize()`. If a response must hide more for non-owners, the controller strips keys (`FileController::recent()` uses `Arr::except(..., ['user_id', 'folder_id'])`).
7. **Migration workflow** (MySQL must be running: `docker compose up -d mysql`):
   ```sh
   php artisan doctrine:migrations:diff        # writes database/doctrine-migrations/VersionYYYYMMDDHHMMSS.php
   # review it (see below)
   php artisan doctrine:migrations:migrate --no-interaction
   php artisan doctrine:schema:validate        # mapping and DB must both be OK
   ```
   When reviewing the generated file:
   - Give `getDescription()` a real sentence (see `Version20261126184947.php`).
   - Remove statements that touch unrelated tables.
   - Check the `down()` method.
   - Check defaults and backfills for existing rows.
   - Never hand-edit a migration that has already run; add a new one.
8. **Laravel migrations** (`database/migrations`) are only for framework tables: cache, jobs and password resets. If you add one, also add its table names to the `schema_filter` regex in `config/migrations.php`. Otherwise `doctrine:migrations:diff` generates a `DROP TABLE` for it.
9. **Queries**: inject `Doctrine\ORM\EntityManagerInterface`, use `getRepository(X::class)->findOneBy(...)` or the QueryBuilder/DQL, and call `persist()` plus `flush()`. Validation `exists`/`unique` rules take the entity class: `'exists:'.User::class.',email'`.
10. **Tests**: feature tests `use Tests\Concerns\RefreshDoctrineSchema;`. It rebuilds the schema from the mappings for each test, and `$this->em()` gives you the entity manager. Build rows with real constructors plus `persist()`/`flush()` in private helpers (`createUser()`/`createFile()` in `tests/Feature/FileShareTest.php`), not factories. Run `vendor/bin/pint --dirty --format agent` and `php artisan test --compact`.

## SQLite (tests) vs MySQL 8.4 (real), and why it matters

- **The schema in tests comes from the mappings, not from the migrations.** Tests pass even when a migration is missing or wrong. `doctrine:schema:validate` against MySQL is the only check, so never skip step 7.
- **Foreign keys are not enforced in tests.** The Doctrine SQLite connection does not enable `PRAGMA foreign_keys`; Laravel's `foreign_key_constraints` setting doesn't apply to Doctrine. As a result, `onDelete: 'CASCADE'` and FK violations never fire. Don't write tests that rely on a cascade, and verify cascades on MySQL.
- **Collation**: in MySQL, `=` and unique indexes are case-insensitive (`utf8mb4_0900_ai_ci`); in SQLite they are case-sensitive. Normalize case explicitly, as `LOWER(file.format)` in `FileController::recent()` does, rather than relying on either behaviour.
- **Lengths**: SQLite ignores `VARCHAR(n)`, while MySQL rejects values that are too long (strict mode). Enforce `max:` in the FormRequest to match the column `length`.
- Stick to portable DQL. MySQL-only SQL functions or native queries break the SQLite tests.

## Minimal example

```php
#[ORM\Entity]
#[ORM\Table(name: 'file_comments')]
#[ORM\HasLifecycleCallbacks]
class FileComment implements JsonSerializable
{
    use HasUuid;

    #[ORM\ManyToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(name: 'file_id', nullable: false, onDelete: 'CASCADE')]
    private File $file;

    #[ORM\Column(type: Types::STRING, length: 1000)]
    private string $body;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    public function __construct(File $file, string $body)
    {
        $this->generateId();
        $this->file = $file;
        $this->body = $body;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new DateTimeImmutable;
    }

    /** @return array{id: string, file_id: string, body: string, created_at: string} */
    public function jsonSerialize(): array
    {
        return ['id' => $this->id, 'file_id' => $this->file->getId(), 'body' => $this->body, 'created_at' => $this->createdAt->format(DATE_ATOM)];
    }
}
```
