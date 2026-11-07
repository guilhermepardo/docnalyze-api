# Docnalyze API conventions

These project rules override the generic Laravel guidance above wherever they conflict.

- This app is an **API-only backend**. There are no web routes, Blade views, Vite, or npm. Put routes in `routes/api.php` (served under `/api`); every response is JSON.
- The ORM is **Doctrine** (`laravel-doctrine/orm`), not Eloquent. Do not create Eloquent models, factories, or Eloquent API Resources.
  - Entities live in `app/Entities` and are mapped with PHP attributes (`Doctrine\ORM\Mapping as ORM`).
  - Inject `Doctrine\ORM\EntityManagerInterface` (or repositories) to persist and query; call `flush()` to write.
  - Serialize entities for responses explicitly (e.g. `JsonSerializable`); never expose password or token fields.
  - Auth uses the `doctrine` user provider with `App\Entities\User`.
  - Primary keys are **UUIDs** (UUIDv7, `CHAR(36)` / Doctrine `guid`), never auto-increment integers. Entities `use App\Entities\Concerns\HasUuid` and call `$this->generateId()` in the constructor; foreign keys referencing them are UUIDs too.
- Database: **MySQL 8.4**, run with `docker compose up -d` (service `mysql`, container `docnalyze-mysql`).
- Schema changes for entities: edit the entity, run `php artisan doctrine:migrations:diff`, review the generated file in `database/doctrine-migrations`, then run `php artisan doctrine:migrations:migrate`. Check with `php artisan doctrine:schema:validate`.
- Laravel migrations in `database/migrations` are only for framework infrastructure tables (cache, jobs, password resets). If you add another such table, also add it to `schema_filter` in `config/migrations.php`.
- Tests run on in-memory SQLite (see `phpunit.xml`).
- Authentication: **JWT** via `php-open-source-saver/jwt-auth` (config in `config/jwt.php`). The default guard is `api` (driver `jwt`, Doctrine user provider). Protect routes with the `auth:api` middleware. Endpoints live under `/api/auth` (`register`, `login`, `me`, `refresh`, `logout`); clients send `Authorization: Bearer <token>`. Generate a secret per environment with `php artisan jwt:secret`.
- Validation `unique`/`exists` rules go through Doctrine: use the entity class, e.g. `'unique:'.User::class.',email'`, not table names.
- Feature tests that touch the database use the `Tests\Concerns\RefreshDoctrineSchema` trait, which builds the schema from entity mappings.
