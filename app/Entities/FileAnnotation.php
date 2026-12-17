<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;

/**
 * A mark or text box a user made on a PDF, kept apart from the file: the stored PDF never changes, and the
 * web client draws the annotations over it each time it is opened. It shows what a {@see FileComment} is about;
 * its author is the comment's, and it is deleted with it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'file_annotations')]
#[ORM\UniqueConstraint(name: 'file_annotations_file_viewer_id_unique', columns: ['file_id', 'viewer_id'])]
#[ORM\HasLifecycleCallbacks]
class FileAnnotation implements JsonSerializable
{
    use HasUuid;

    #[ORM\OneToOne(targetEntity: FileComment::class)]
    #[ORM\JoinColumn(name: 'comment_id', nullable: false, onDelete: 'CASCADE')]
    private FileComment $comment;

    /** The comment's file, repeated here so that the same annotation cannot be saved on it twice. */
    #[ORM\ManyToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(name: 'file_id', nullable: false, onDelete: 'CASCADE')]
    private File $file;

    /** The ID the PDF viewer gave the annotation; it is drawn again under it, so clicks can be matched to it. */
    #[ORM\Column(name: 'viewer_id', type: Types::STRING, length: 64)]
    private string $viewerId;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: FileAnnotationType::class)]
    private FileAnnotationType $type;

    /** Starts at 0. */
    #[ORM\Column(name: 'page_index', type: Types::INTEGER)]
    private int $pageIndex;

    /**
     * In pixels at 100% zoom, from the top left of the page as it is shown. Text marks have about one per word.
     *
     * @var list<array{x: float, y: float, width: float, height: float}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $bounds;

    /** The marked text, or the text box's content. */
    #[ORM\Column(type: Types::TEXT)]
    private string $text;

    /** @var array<string, string|int|float> */
    #[ORM\Column(type: Types::JSON)]
    private array $style;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    /**
     * @param  list<array{x: float, y: float, width: float, height: float}>  $bounds
     * @param  array<string, string|int|float>  $style
     */
    public function __construct(FileComment $comment, string $viewerId, FileAnnotationType $type, int $pageIndex, array $bounds, string $text, array $style)
    {
        $this->generateId();
        $this->comment = $comment;
        $this->file = $comment->getFile();
        $this->viewerId = $viewerId;
        $this->type = $type;
        $this->change($pageIndex, $bounds, $text, $style);
    }

    /**
     * Move, resize, retype or restyle the annotation.
     *
     * @param  list<array{x: float, y: float, width: float, height: float}>  $bounds
     * @param  array<string, string|int|float>  $style
     */
    public function change(int $pageIndex, array $bounds, string $text, array $style): void
    {
        $this->pageIndex = $pageIndex;
        $this->bounds = $bounds;
        $this->text = $text;
        $this->style = $style;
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

    public function getComment(): FileComment
    {
        return $this->comment;
    }

    public function getPageIndex(): int
    {
        return $this->pageIndex;
    }

    /**
     * @return list<array{x: float, y: float, width: float, height: float}>
     */
    public function getBounds(): array
    {
        return $this->bounds;
    }

    public function getText(): string
    {
        return $this->text;
    }

    /**
     * @return array<string, string|int|float>
     */
    public function getStyle(): array
    {
        return $this->style;
    }

    /**
     * @return array{id: string, viewer_id: string, type: string, page_index: int, bounds: list<array{x: float, y: float, width: float, height: float}>, text: string, style: object}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'viewer_id' => $this->viewerId,
            'type' => $this->type->value,
            'page_index' => $this->pageIndex,
            'bounds' => $this->bounds,
            'text' => $this->text,
            'style' => (object) $this->style,
        ];
    }
}
