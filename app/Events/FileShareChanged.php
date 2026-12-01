<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells a user, over their private WebSocket channel, that a file's owner just shared it with them
 * or removed their access, so an open Recent files page can reload its list.
 *
 * Broadcast right away instead of through the queue, so it does not depend on a queue worker running.
 */
class FileShareChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const string ACTION_SHARED = 'shared';

    public const string ACTION_UNSHARED = 'unshared';

    /**
     * @param  string  $recipientId  The user who gained or lost access.
     * @param  self::ACTION_*  $action
     */
    public function __construct(
        public readonly string $recipientId,
        public readonly string $fileId,
        public readonly string $action,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->recipientId)];
    }

    public function broadcastAs(): string
    {
        return 'file.share';
    }

    /**
     * Only the file ID and what happened: the client reloads its list to get the details it may see.
     *
     * @return array{file_id: string, action: string}
     */
    public function broadcastWith(): array
    {
        return [
            'file_id' => $this->fileId,
            'action' => $this->action,
        ];
    }
}
