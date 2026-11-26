<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;

/**
 * A file the user uploaded to Cloudinary, recorded when Cloudinary's upload webhook arrives.
 *
 * `asset_id` is Cloudinary's immutable identifier: it stays the same when an upload overwrites
 * an existing public ID, so it is what the webhook upserts on.
 */
#[ORM\Entity]
#[ORM\Table(name: 'files')]
#[ORM\HasLifecycleCallbacks]
class File implements JsonSerializable
{
    use HasUuid;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** Null when the file is in the user's root folder. */
    #[ORM\ManyToOne(targetEntity: Folder::class)]
    #[ORM\JoinColumn(name: 'folder_id', nullable: true, onDelete: 'CASCADE')]
    private ?Folder $folder = null;

    #[ORM\Column(name: 'asset_id', type: Types::STRING, length: 64, unique: true)]
    private string $assetId;

    #[ORM\Column(name: 'public_id', type: Types::STRING, length: 512)]
    private string $publicId;

    #[ORM\Column(name: 'resource_type', type: Types::STRING, length: 16)]
    private string $resourceType;

    #[ORM\Column(name: 'original_filename', type: Types::STRING, length: 255)]
    private string $originalFilename;

    /** Null for `raw` uploads, which Cloudinary reports without a format. */
    #[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
    private ?string $format;

    #[ORM\Column(type: Types::BIGINT)]
    private int $bytes;

    /** Unix timestamp of the upload; changes when the asset is overwritten. */
    #[ORM\Column(type: Types::BIGINT)]
    private int $version;

    /**
     * Cloudinary delivery type: `authenticated` for uploads made through this API, so the file is only
     * reachable through signed URLs. Files uploaded before that are public `upload` assets.
     */
    #[ORM\Column(name: 'delivery_type', type: Types::STRING, length: 16, options: ['default' => 'upload'])]
    private string $deliveryType;

    /** Not exposed by the API: clients view files through short-lived signed URLs only. */
    #[ORM\Column(name: 'secure_url', type: Types::STRING, length: 2048)]
    private string $secureUrl;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(User $user, string $assetId)
    {
        $this->generateId();
        $this->user = $user;
        $this->assetId = $assetId;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new DateTimeImmutable;
        $this->updatedAt = $this->createdAt;
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new DateTimeImmutable;
    }

    /**
     * Copy the asset details from a Cloudinary upload (a new upload or an overwrite).
     */
    public function updateFromUpload(
        string $publicId,
        string $resourceType,
        string $deliveryType,
        string $originalFilename,
        ?string $format,
        int $bytes,
        int $version,
        string $secureUrl,
    ): void {
        $this->publicId = $publicId;
        $this->resourceType = $resourceType;
        $this->deliveryType = $deliveryType;
        $this->originalFilename = $originalFilename;
        $this->format = $format;
        $this->bytes = $bytes;
        $this->version = $version;
        $this->secureUrl = $secureUrl;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getFolder(): ?Folder
    {
        return $this->folder;
    }

    /**
     * @param  ?Folder  $folder  Null for the user's root folder.
     */
    public function placeIn(?Folder $folder): void
    {
        $this->folder = $folder;
    }

    public function getAssetId(): string
    {
        return $this->assetId;
    }

    public function getPublicId(): string
    {
        return $this->publicId;
    }

    public function getResourceType(): string
    {
        return $this->resourceType;
    }

    public function getDeliveryType(): string
    {
        return $this->deliveryType;
    }

    public function getOriginalFilename(): string
    {
        return $this->originalFilename;
    }

    public function getFormat(): ?string
    {
        return $this->format;
    }

    /**
     * Lower-cased file extension without the dot: the format, or for `raw` uploads (which have none)
     * the extension their public ID keeps. Null when neither has one.
     */
    public function getExtension(): ?string
    {
        $extension = $this->resourceType === 'raw' ? pathinfo($this->publicId, PATHINFO_EXTENSION) : (string) $this->format;

        return $extension === '' ? null : strtolower($extension);
    }

    /** The original file name with its extension, e.g. `contract.docx`. */
    public function getFilenameWithExtension(): string
    {
        $extension = $this->getExtension();

        return $extension === null || str_ends_with(strtolower($this->originalFilename), '.'.$extension)
            ? $this->originalFilename
            : $this->originalFilename.'.'.$extension;
    }

    public function getBytes(): int
    {
        return $this->bytes;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getSecureUrl(): string
    {
        return $this->secureUrl;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @return array{id: string, user_id: string, folder_id: ?string, asset_id: string, public_id: string, resource_type: string, original_filename: string, format: ?string, bytes: int, version: int, created_at: string, updated_at: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user->getId(),
            'folder_id' => $this->folder?->getId(),
            'asset_id' => $this->assetId,
            'public_id' => $this->publicId,
            'resource_type' => $this->resourceType,
            'original_filename' => $this->originalFilename,
            'format' => $this->format,
            'bytes' => $this->bytes,
            'version' => $this->version,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'updated_at' => $this->updatedAt->format(DATE_ATOM),
        ];
    }
}
