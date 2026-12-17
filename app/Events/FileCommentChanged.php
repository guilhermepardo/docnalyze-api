<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells everyone who can open a file, over their private WebSocket channels, that a comment on it (or its
 * annotation) or a reply was added, changed or deleted, so a page showing the file can reload it.
 *
 * Broadcast right away instead of through the queue, so it does not depend on a queue worker running. Sent on
 * each user's own channel rather than one for the file, so whoever loses access stops receiving it at once.
 */
class FileCommentChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  list<string>  $recipientIds  The users who can open the file.
     * @param  ?string  $parentId  The comment it replies to; null for a main comment.
     */
    public function __construct(
        public readonly array $recipientIds,
        public readonly string $fileId,
        public readonly string $commentId,
        public readonly ?string $parentId,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return array_map(fn (string $recipientId): PrivateChannel => new PrivateChannel('users.'.$recipientId), $this->recipientIds);
    }

    public function broadcastAs(): string
    {
        return 'file.comment';
    }

    /**
     * Only IDs: the client loads the comment from the API, which tells each user what they may do with it.
     *
     * @return array{file_id: string, comment_id: string, parent_id: ?string}
     */
    public function broadcastWith(): array
    {
        return [
            'file_id' => $this->fileId,
            'comment_id' => $this->commentId,
            'parent_id' => $this->parentId,
        ];
    }
}
