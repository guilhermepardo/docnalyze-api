<?php

namespace App\Jobs;

use App\Services\Cloudinary\CloudinaryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Deletes an upload that broke the upload policy from Cloudinary, from the queue so a Cloudinary outage or
 * rate limit is retried here instead of depending on the webhook being delivered again. The asset has no
 * record in the database, so everything needed to find it is queued.
 */
class DeleteRejectedUpload implements ShouldQueue
{
    use Queueable;

    /** Nothing else removes the asset, so it is retried for a while before the job is recorded as failed. */
    public int $tries = 5;

    public function __construct(
        public readonly string $publicId,
        public readonly string $resourceType,
        public readonly string $deliveryType,
    ) {}

    /**
     * Seconds to wait before each retry.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    /**
     * An asset that is already gone counts as deleted: the webhook can be delivered, and the job queued, twice.
     *
     * @throws RuntimeException When Cloudinary answers without having deleted the asset.
     */
    public function handle(CloudinaryService $cloudinary): void
    {
        $result = $cloudinary->destroyAsset($this->publicId, $this->resourceType, $this->deliveryType);

        if (! in_array($result, ['ok', 'not found'], true)) {
            throw new RuntimeException("Cloudinary did not delete the rejected upload '{$this->publicId}' (result: '{$result}').");
        }
    }
}
