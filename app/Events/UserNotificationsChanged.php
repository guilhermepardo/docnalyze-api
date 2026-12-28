<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells users, over their private WebSocket channels, that they were given a notification about a file, or that
 * some about it were removed, so the client can reload their list.
 *
 * Broadcast right away instead of through the queue, so it does not depend on a queue worker running.
 */
class UserNotificationsChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  list<string>  $recipientIds
     */
    public function __construct(
        public readonly array $recipientIds,
        public readonly string $fileId,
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
        return 'notification';
    }

    /**
     * Only the file ID: the client loads the notifications from the API.
     *
     * @return array{file_id: string}
     */
    public function broadcastWith(): array
    {
        return ['file_id' => $this->fileId];
    }
}
