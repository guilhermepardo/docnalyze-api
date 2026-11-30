<?php

namespace App\Events;

use App\Entities\File;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Str;

/**
 * Tells the uploader, over their private WebSocket channel, what the upload webhook did with a file
 * they uploaded to Cloudinary: recorded it (`processed`) or deleted it for breaking the upload policy (`rejected`).
 *
 * Broadcast right away instead of through the queue, so it does not depend on a queue worker running.
 */
class FileUploadProcessed implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const string STATUS_PROCESSED = 'processed';

    public const string STATUS_REJECTED = 'rejected';

    /**
     * @param  string  $publicId  The asset's public ID as Cloudinary reports it (it may include the folder).
     * @param  self::STATUS_*  $status
     * @param  ?File  $file  The recorded file, when processed.
     * @param  ?string  $reason  Why the upload was rejected.
     */
    public function __construct(
        public readonly string $userId,
        public readonly string $publicId,
        public readonly string $status,
        public readonly ?File $file = null,
        public readonly ?string $reason = null,
    ) {}

    public static function processed(File $file): self
    {
        return new self($file->getUser()->getId(), $file->getPublicId(), self::STATUS_PROCESSED, file: $file);
    }

    public static function rejected(string $userId, string $publicId, string $reason): self
    {
        return new self($userId, $publicId, self::STATUS_REJECTED, reason: $reason);
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'file.upload';
    }

    /**
     * `upload_id` is the `public_id` field of the upload signature, which the client has before the upload
     * starts: the asset's public ID without the folder Cloudinary may prefix it with.
     *
     * @return array{upload_id: string, status: string, file: ?File, reason: ?string}
     */
    public function broadcastWith(): array
    {
        return [
            'upload_id' => Str::afterLast($this->publicId, '/'),
            'status' => $this->status,
            'file' => $this->file,
            'reason' => $this->reason,
        ];
    }
}
