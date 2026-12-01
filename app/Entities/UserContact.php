<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use App\Http\Controllers\Api\UserController;
use App\Services\Users\ContactService;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A user the owner knows: they can find them by name or part of their email, where anyone else is
 * only found by their exact email (see {@see UserController}). Contacts are made through
 * {@see ContactService} (today when a file is shared) and do not depend on what made them:
 * unsharing or deleting a file keeps them. Deleting either user removes it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'user_contacts')]
#[ORM\UniqueConstraint(name: 'user_contacts_owner_contact_unique', columns: ['owner_id', 'contact_id'])]
#[ORM\Index(name: 'user_contacts_owner_last_interaction_at_index', columns: ['owner_id', 'last_interaction_at'])]
#[ORM\HasLifecycleCallbacks]
class UserContact
{
    use HasUuid;

    /** Whose contact list this belongs to. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'owner_id', nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'contact_id', nullable: false, onDelete: 'CASCADE')]
    private User $contact;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    /** The latest interaction between the two (e.g. a file shared either way); contacts are listed by it. */
    #[ORM\Column(name: 'last_interaction_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $lastInteractionAt;

    public function __construct(User $owner, User $contact)
    {
        $this->generateId();
        $this->owner = $owner;
        $this->contact = $contact;
        $this->lastInteractionAt = new DateTimeImmutable;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new DateTimeImmutable;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getContact(): User
    {
        return $this->contact;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastInteractionAt(): DateTimeImmutable
    {
        return $this->lastInteractionAt;
    }

    /**
     * Records a new interaction now, moving the contact to the top of the owner's list. Call flush() to persist.
     */
    public function touch(): void
    {
        $this->lastInteractionAt = new DateTimeImmutable;
    }
}
