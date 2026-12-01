<?php

namespace Database\Seeders;

use App\Entities\User;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Verified accounts for trying the app locally (e.g. sharing files between users), all with the same
 * password. Created directly, so no verification email is sent. Accounts that already exist are left
 * as they are, so it can be run again. Run with `php artisan db:seed --class=TestUsersSeeder`.
 */
class TestUsersSeeder extends Seeder
{
    /** Shared by every test account: local testing only, never production. */
    public const string PASSWORD = 'Docnalyze!2026';

    /** @var list<array{0: string, 1: string, 2: string}> First name, last name, email. */
    private const array USERS = [
        ['Ana', 'Souza', 'ana.souza@docnalyze.test'],
        ['Bruno', 'Lima', 'bruno.lima@docnalyze.test'],
        ['Carla', 'Mendes', 'carla.mendes@docnalyze.test'],
        ['Daniel', 'Costa', 'daniel.costa@docnalyze.test'],
        ['Elisa', 'Rocha', 'elisa.rocha@docnalyze.test'],
        ['Felipe', 'Alves', 'felipe.alves@docnalyze.test'],
    ];

    public function run(EntityManagerInterface $em): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('TestUsersSeeder creates accounts with a known password: it never runs in production.');
        }

        $password = Hash::make(self::PASSWORD);

        foreach (self::USERS as [$firstName, $lastName, $email]) {
            if ($em->getRepository(User::class)->findOneBy(['email' => $email]) !== null) {
                $this->command?->info("Skipped {$email}: it already exists.");

                continue;
            }

            $user = new User($firstName, $lastName, $email, $password);
            $user->markEmailAsVerified();
            $em->persist($user);
            $this->command?->info("Created {$email}");
        }

        $em->flush();
    }
}
