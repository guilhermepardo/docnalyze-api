<?php

declare(strict_types=1);

namespace App\Services\Activities;

use App\Entities\Activity;
use App\Entities\ActivityType;
use App\Entities\File;
use App\Entities\Folder;
use App\Entities\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Records what users do with files and folders ({@see Activity}), and finds the latest of it.
 */
class ActivityService
{
    /**
     * The date and ID of an activity as one string, for DQL: the greatest is the latest activity. Within the same
     * second, the later UUIDv7 is the later one. {@see self::findByKeys()} loads the activities they stand for.
     */
    public const string LATEST_KEY = 'MAX(CONCAT(activity.occurredAt, activity.id))';

    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Persist an activity, with where the current request came from. Call flush() to save it together with the
     * action itself.
     */
    public function record(ActivityType $type, User $user, File|Folder $item, ?User $targetUser = null): void
    {
        /** @var User $user */
        $user = $this->em->getReference(User::class, $user->getId());

        $this->em->persist(new Activity($type, $user, $item, $targetUser, request()->ip(), request()->userAgent()));
    }

    /**
     * The latest activity of these types on each file, and on each folder or anything now inside it at any depth,
     * keyed by the file's or folder's ID; those without any are left out.
     *
     * @param  list<Folder>  $folders
     * @param  list<File>  $files
     * @param  list<ActivityType>  $types
     * @return array<string, Activity>
     */
    public function latest(array $folders, array $files, array $types): array
    {
        $rows = [];

        if ($files !== []) {
            $rows = $this->em->createQuery(
                'SELECT IDENTITY(activity.file) AS itemId, '.self::LATEST_KEY.' AS latestKey FROM '.Activity::class.' activity
                WHERE activity.file IN (:files) AND activity.type IN (:types) GROUP BY activity.file'
            )->setParameter('files', $files)->setParameter('types', $types)->getScalarResult();
        }

        if ($folders !== []) {
            // Asked apart: one join on either the file or the folder would use neither index.
            foreach ([
                'JOIN '.File::class.' file WITH file.folder = inside JOIN '.Activity::class.' activity WITH activity.file = file',
                'JOIN '.Activity::class.' activity WITH activity.folder = inside',
            ] as $activitiesInside) {
                $rows = [...$rows, ...$this->em->createQuery(
                    'SELECT folder.id AS itemId, '.self::LATEST_KEY.' AS latestKey FROM '.Folder::class.' folder
                    JOIN '.Folder::class." inside WITH inside.user = folder.user
                        AND LOCATE(CONCAT(folder.path, '/'), CONCAT(inside.path, '/')) = 1
                    {$activitiesInside}
                    WHERE folder IN (:folders) AND activity.type IN (:types) GROUP BY folder.id"
                )->setParameter('folders', $folders)->setParameter('types', $types)->getScalarResult()];
            }
        }

        $latestKeys = [];
        foreach ($rows as ['itemId' => $itemId, 'latestKey' => $key]) {
            $latestKeys[$itemId] = max($latestKeys[$itemId] ?? '', $key);
        }

        return $this->findByKeys($latestKeys);
    }

    /**
     * The activities these {@see self::LATEST_KEY} values stand for, under the same array keys, with the users,
     * file and folder they involve.
     *
     * @param  array<string, string>  $latestKeys
     * @return array<string, Activity>
     */
    public function findByKeys(array $latestKeys): array
    {
        if ($latestKeys === []) {
            return [];
        }

        $ids = array_map(fn (string $key): string => substr($key, -36), $latestKeys);

        /** @var array<string, Activity> $activities */
        $activities = $this->em->createQueryBuilder()
            ->select('activity', 'user', 'targetUser', 'file', 'folder')
            ->from(Activity::class, 'activity', 'activity.id')
            ->join('activity.user', 'user')
            ->leftJoin('activity.targetUser', 'targetUser')
            ->leftJoin('activity.file', 'file')
            ->leftJoin('activity.folder', 'folder')
            ->where('activity.id IN (:ids)')
            ->setParameter('ids', array_values($ids))
            ->getQuery()
            ->getResult();

        return array_filter(array_map(fn (string $id): ?Activity => $activities[$id] ?? null, $ids));
    }
}
