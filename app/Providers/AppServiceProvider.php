<?php

namespace App\Providers;

use App\Services\Cloudinary\CloudinaryService;
use App\Services\Google\GoogleIdTokenVerifier;
use App\Services\Qdrant\QdrantClient;
use Cloudinary\Cloudinary;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\ORM\Configuration;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Factory;
use LaravelDoctrine\ORM\DoctrineManager;
use LaravelDoctrine\ORM\Validation\DoctrinePresenceVerifier;
use PHPOpenSourceSaver\JWTAuth\Providers\Storage\Illuminate as JwtCacheStorage;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CloudinaryService::class, fn (): CloudinaryService => new CloudinaryService(
            new Cloudinary((string) config('services.cloudinary.url')),
            (string) config('services.cloudinary.folder'),
        ));

        $this->app->singleton(GoogleIdTokenVerifier::class, fn (): GoogleIdTokenVerifier => new GoogleIdTokenVerifier(
            config('services.google.client_id'),
        ));

        $this->app->singleton(QdrantClient::class, fn (): QdrantClient => new QdrantClient(
            (string) config('services.qdrant.url'),
            config('services.qdrant.api_key') ?: null,
            (int) config('services.qdrant.timeout'),
        ));

        // Keep the JWT blacklist in its own store (jwt.blacklist_cache_store), one that never evicts entries.
        $this->app->when(JwtCacheStorage::class)
            ->needs(CacheRepository::class)
            ->give(function ($app): CacheRepository {
                $store = config('jwt.blacklist_cache_store');

                return $app['cache']->store(is_string($store) && $store !== '' ? $store : null);
            });

        // Make `unique` / `exists` validation rules query through Doctrine
        // (e.g. 'unique:App\Entities\User,email'). laravel-doctrine's deferred
        // provider gets overridden by Laravel's own validation provider.
        $this->app->extend('validator', function (Factory $validator, $app) {
            $validator->setPresenceVerifier(new DoctrinePresenceVerifier($app['registry']));

            return $validator;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(DoctrineManager $doctrine): void
    {
        // Our verification route is named auth.verification.verify (the framework expects verification.verify).
        VerifyEmail::createUrlUsing(fn (MustVerifyEmail $user): string => URL::temporarySignedRoute(
            'auth.verification.verify',
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        ));

        // Laravel's infrastructure tables (cache, jobs, migrations, ...) live in the
        // same database but are not Doctrine entities. Hide them from Doctrine's
        // schema tools so schema:validate / schema:update never try to drop them.
        //
        // The Doctrine migrations version table is hidden as well, except while a
        // doctrine:migrations:* command runs (it needs to read its own table).
        $doctrine->extendAll(function (Configuration $configuration, Connection $connection): void {
            $pattern = config('migrations.default.table_storage.schema_filter');
            $versionTable = config('migrations.default.table_storage.table_name');
            $command = $this->app->runningInConsole() ? ($_SERVER['argv'][1] ?? '') : '';
            $isMigrationsCommand = str_starts_with($command, 'doctrine:migrations:');

            $connection->getConfiguration()->setSchemaAssetsFilter(
                static function (string|AbstractAsset $asset) use ($pattern, $versionTable, $isMigrationsCommand): bool {
                    $name = $asset instanceof AbstractAsset ? $asset->getName() : $asset;

                    if ($name === $versionTable) {
                        return $isMigrationsCommand;
                    }

                    return (bool) preg_match($pattern, $name);
                }
            );
        });
    }
}
