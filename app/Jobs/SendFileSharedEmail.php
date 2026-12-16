<?php

namespace App\Jobs;

use App\Entities\FileShare;
use App\Entities\User;
use App\Notifications\FileSharedNotification;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Emails a user that a file was shared with them ({@see FileSharedNotification}), from the queue so
 * sharing does not wait on the mail provider. Only IDs are queued: Doctrine entities do not survive
 * serialization, so the share is loaded again when the job runs, and nothing is sent if it was
 * removed (or the file or a user deleted) in the meantime.
 */
class SendFileSharedEmail implements ShouldQueue
{
    use Queueable;

    /** A mail provider outage is retried a few times before the job is recorded as failed. */
    public int $tries = 3;

    public function __construct(
        public readonly string $fileId,
        public readonly string $recipientId,
    ) {}

    /**
     * Seconds to wait before each retry.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(EntityManagerInterface $em): void
    {
        // A long-running worker keeps the entity manager between jobs: start from fresh data.
        $em->clear();

        $share = $em->getRepository(FileShare::class)->findOneBy(['file' => $this->fileId, 'user' => $this->recipientId]);

        if ($share === null) {
            return;
        }

        $file = $share->getFile();
        /** @var User $recipient */
        $recipient = $share->getUser();

        $recipient->notify(new FileSharedNotification($file, $file->getUser()));
    }
}
