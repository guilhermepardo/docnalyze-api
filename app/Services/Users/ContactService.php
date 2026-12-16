<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Entities\User;
use App\Entities\UserContact;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps each user's contacts ({@see UserContact}). Callers decide what makes two users contacts
 * (today: sharing a file); contacts are only ever added or refreshed here, never removed.
 */
class ContactService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Makes two users contacts of each other, or, when they already are, records a new interaction
     * so they move to the top of each other's contacts. Persisted, not flushed: call flush() with
     * the change that connected them.
     */
    public function connect(User $first, User $second): void
    {
        $this->addOrTouch($first, $second);
        $this->addOrTouch($second, $first);
    }

    private function addOrTouch(User $owner, User $contact): void
    {
        $existing = $this->em->getRepository(UserContact::class)->findOneBy(['owner' => $owner, 'contact' => $contact]);

        if ($existing !== null) {
            $existing->touch();

            return;
        }

        $this->em->persist(new UserContact($owner, $contact));
    }
}
