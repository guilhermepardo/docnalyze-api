<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Entities\File;
use App\Entities\FileComment;
use App\Entities\User;
use App\Entities\UserNotification;
use App\Entities\UserNotificationType;
use App\Events\UserNotificationsChanged;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * What users are told about the files they can open ({@see UserNotification}): files shared with them, and what
 * others comment on them. Whoever removes a file, a comment or a user's access removes the notifications about it.
 */
class NotificationService
{
    /** How many notifications are listed at a time. */
    public const int PAGE_SIZE = 5;

    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Persist a notification that a file was shared. Call flush() to save it together with the share, then
     * {@see self::broadcastChange()}.
     */
    public function fileShared(File $file, User $recipient): void
    {
        $this->em->persist(new UserNotification($recipient, $file->getUser(), UserNotificationType::FileShared, $file));
    }

    /**
     * Persist a notification of a new comment or reply for each of these users but its author. Call flush() to
     * save them together with the comment, then {@see self::broadcastChange()}.
     *
     * @param  list<string>  $userIds
     */
    public function fileCommented(FileComment $comment, array $userIds): void
    {
        $author = $comment->getAuthor();

        foreach ($userIds as $userId) {
            if ($userId === $author->getId()) {
                continue;
            }

            /** @var User $recipient */
            $recipient = $this->em->getReference(User::class, $userId);
            $this->em->persist(new UserNotification($recipient, $author, UserNotificationType::FileCommented, $comment->getFile(), $comment));
        }
    }

    /**
     * The user's latest notifications, or the latest of those older than another, newest first. Their IDs are
     * UUIDv7, which sort by the time they were made.
     *
     * @return array{notifications: list<UserNotification>, has_more: bool}
     */
    public function page(User $user, ?string $beforeId = null): array
    {
        $query = $this->em->createQuery(
            'SELECT notification, actor, file, comment FROM '.UserNotification::class.' notification
            JOIN notification.actor actor JOIN notification.file file LEFT JOIN notification.comment comment
            WHERE notification.recipient = :user'.($beforeId === null ? '' : ' AND notification.id < :before').'
            ORDER BY notification.id DESC'
        )->setParameter('user', $user)->setMaxResults(self::PAGE_SIZE + 1); // One more, to know whether there are older ones.

        if ($beforeId !== null) {
            $query->setParameter('before', $beforeId);
        }

        /** @var list<UserNotification> $found */
        $found = $query->getResult();

        return [
            'notifications' => array_slice($found, 0, self::PAGE_SIZE),
            'has_more' => count($found) > self::PAGE_SIZE,
        ];
    }

    public function unreadCount(User $user): int
    {
        return $this->em->getRepository(UserNotification::class)->count(['recipient' => $user, 'readAt' => null]);
    }

    /**
     * False when the user has no such notification.
     */
    public function markAsRead(User $user, string $notificationId): bool
    {
        $notification = $this->em->getRepository(UserNotification::class)->findOneBy(['id' => $notificationId, 'recipient' => $user]);

        if ($notification === null) {
            return false;
        }

        $notification->markAsRead();
        $this->em->flush();

        return true;
    }

    public function markAllAsRead(User $user): void
    {
        $this->em->createQuery(
            'UPDATE '.UserNotification::class.' notification SET notification.readAt = :now
            WHERE notification.recipient = :user AND notification.readAt IS NULL'
        )->setParameter('now', new DateTimeImmutable, Types::DATETIME_IMMUTABLE)->setParameter('user', $user)->execute();
    }

    /**
     * Delete what a user was told about a file they can no longer open.
     */
    public function deleteForUser(File $file, User $user): void
    {
        $this->em->createQuery('DELETE FROM '.UserNotification::class.' notification WHERE notification.file = :file AND notification.recipient = :user')
            ->setParameter('file', $file)->setParameter('user', $user)->execute();
    }

    /**
     * Tell these users' open pages that their notifications about a file changed, once that is saved. A failed
     * broadcast (the WebSocket server is down) is only reported: they see it the next time their list loads.
     *
     * @param  list<string>  $userIds
     */
    public function broadcastChange(array $userIds, File $file): void
    {
        if ($userIds === []) {
            return;
        }

        try {
            broadcast(new UserNotificationsChanged($userIds, $file->getId()));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
