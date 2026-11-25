<?php

namespace Database\Seeders;

use App\Entities\User;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(EntityManagerInterface $em): void
    {
        $exists = $em->getRepository(User::class)->findOneBy(['email' => 'test@example.com']);

        if ($exists === null) {
            $em->persist(new User('Test', 'User', 'test@example.com', Hash::make('password')));
            $em->flush();
        }
    }
}
