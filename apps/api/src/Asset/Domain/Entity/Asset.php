<?php

declare(strict_types=1);

namespace App\Asset\Domain\Entity;

use App\Asset\Contracts\Event\AssetDeleted;
use App\Asset\Contracts\Event\AssetMetadataUpdated;
use App\Asset\Contracts\Event\AssetThumbnailsReady;
use App\Asset\Contracts\Event\AssetUploaded;
use App\Asset\Domain\ThumbnailsStatus;
use App\Shared\Application\TenantScoped;
use App\Shared\Domain\AggregateRoot;
use App\Shared\Domain\Tenant;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use LogicException;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Stored binary file (image, PDF, …) with tenant scope.
 *
 * Per ADR-009 Asset is split between two homes: this dedicated table
 * carries storage details (path on object storage, mime type, size,
 * dimensions, content hash) while user-defined metadata flows through
 * the catalog model — every Asset row optionally points at a
 * `CatalogObject` of `kind=asset` so admins can attach localised
 * attributes (`alt_pl`, `caption_en`, …).
 *
 * `storage_path` is relative to the Flysystem bucket — application-layer
 * convention, Flysystem-agnostic.
 *
 * Variants (thumbnails 200/800) live in {@see AssetVariant}; the worker
 * pipeline transitions {@see ThumbnailsStatus} from `pending` to
 * `ready`/`failed`.
 */
class Asset extends AggregateRoot implements TenantScoped
{
    private Uuid $id;

    private ?Tenant $tenant = null;

    #[Assert\NotBlank]
    #[Assert\Length(max: 128)]
    private string $code;

    /**
     * Stored as a bare UUID rather than a Doctrine relation to keep Asset
     * Domain free of cross-BC entity imports — DB-level FK with
     * `ON DELETE SET NULL` keeps orphans out (RF-19).
     */
    private ?Uuid $objectId = null;

    #[Assert\NotBlank]
    private string $originalFilename;

    private string $mimeType;

    /** Random capability independent of application signing keys and filenames. */
    private string $publicToken;

    private bool $publicEnabled;

    private int $size;

    /**
     * SHA-256 hex digest of the original bytes — UNIQUE per tenant for
     * dedupe on POST.
     */
    private ?string $contentHash = null;

    private ?int $width = null;

    private ?int $height = null;

    private ?int $pageCount = null;

    /**
     * @var array<int, string>
     */
    private array $tags = [];

    private string $thumbnailsStatus = ThumbnailsStatus::Pending->value;

    /**
     * Logical folder the file lives in. NULL = library root.
     * `product-<UUID>` indicates a file uploaded inside a product card
     * — the picker uses this to display the folder in the /assets grid.
     */
    private ?string $folderCode = null;

    /**
     * @var array<string, mixed>
     */
    private array $metadata = [];

    #[Assert\NotBlank]
    private string $storagePath;

    private DateTimeImmutable $createdAt;

    /**
     * @var Collection<int, AssetVariant>
     */
    private Collection $variants;

    /**
     * @param array<int, string>   $tags
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        string $code,
        string $originalFilename,
        string $mimeType,
        int $size,
        string $storagePath,
        ?Uuid $id = null,
        ?string $contentHash = null,
        ?int $width = null,
        ?int $height = null,
        ?int $pageCount = null,
        array $tags = [],
        array $metadata = [],
        ?string $folderCode = null,
    ) {
        $this->id = $id ?? Uuid::v7();
        $this->code = $code;
        $this->originalFilename = $originalFilename;
        $this->mimeType = $mimeType;
        $this->publicToken = bin2hex(random_bytes(32));
        $this->publicEnabled = str_starts_with($mimeType, 'image/');
        $this->size = $size;
        $this->storagePath = $storagePath;
        $this->contentHash = $contentHash;
        $this->width = $width;
        $this->height = $height;
        $this->pageCount = $pageCount;
        $this->tags = array_values(array_unique($tags));
        $this->metadata = $metadata;
        $this->folderCode = $folderCode;
        $this->createdAt = new DateTimeImmutable();
        $this->variants = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    /**
     * @internal stamped by TenantAssignmentListener on prePersist
     */
    public function assignTenant(Tenant $tenant): void
    {
        if (null !== $this->tenant) {
            throw new LogicException('Tenant is already assigned and cannot be reassigned.');
        }

        $this->tenant = $tenant;
        $this->recordThat(new AssetUploaded(
            assetId: $this->id,
            tenantId: $tenant->getId(),
            code: $this->code,
            mimeType: $this->mimeType,
            linkedObjectId: $this->objectId,
        ));
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function rename(string $code): void
    {
        $this->code = $code;
    }

    public function getObjectId(): ?Uuid
    {
        return $this->objectId;
    }

    public function linkToObject(?Uuid $objectId): void
    {
        $this->objectId = $objectId;
    }

    public function getOriginalFilename(): string
    {
        return $this->originalFilename;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getPublicToken(): string
    {
        return $this->publicToken;
    }

    public function isPublicEnabled(): bool
    {
        return $this->publicEnabled;
    }

    public function setPublicEnabled(bool $enabled): void
    {
        $this->publicEnabled = $enabled;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getContentHash(): ?string
    {
        return $this->contentHash;
    }

    public function getWidth(): ?int
    {
        return $this->width;
    }

    public function getHeight(): ?int
    {
        return $this->height;
    }

    public function getPageCount(): ?int
    {
        return $this->pageCount;
    }

    /**
     * @return array<int, string>
     */
    public function getTags(): array
    {
        return $this->tags;
    }

    /**
     * @param array<int, string> $tags
     */
    public function setTags(array $tags): void
    {
        $this->tags = array_values(array_unique(array_filter(
            array_map('trim', $tags),
            static fn (string $tag): bool => '' !== $tag,
        )));
    }

    public function getThumbnailsStatus(): ThumbnailsStatus
    {
        return ThumbnailsStatus::from($this->thumbnailsStatus);
    }

    public function markThumbnailsReady(?int $width, ?int $height, ?int $pageCount): void
    {
        $this->thumbnailsStatus = ThumbnailsStatus::Ready->value;
        if (null !== $width) {
            $this->width = $width;
        }
        if (null !== $height) {
            $this->height = $height;
        }
        if (null !== $pageCount) {
            $this->pageCount = $pageCount;
        }

        if (null !== $this->tenant) {
            $this->recordThat(new AssetThumbnailsReady(
                assetId: $this->id,
                tenantId: $this->tenant->getId(),
                width: $this->width,
                height: $this->height,
                pageCount: $this->pageCount,
            ));
        }
    }

    public function markThumbnailsFailed(): void
    {
        $this->thumbnailsStatus = ThumbnailsStatus::Failed->value;
    }

    public function getFolderCode(): ?string
    {
        return $this->folderCode;
    }

    public function moveToFolder(?string $folderCode): void
    {
        $this->folderCode = $folderCode;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function updateMetadata(array $metadata): void
    {
        $this->metadata = $metadata;
    }

    /**
     * Record a metadata update event — payload mirrors the changed
     * fields (caller passes only what changed).
     *
     * @param array<string, string> $alt
     * @param array<int, string>    $tags
     */
    public function trackMetadataUpdated(?string $code, ?array $alt, ?array $tags): void
    {
        if (null === $this->tenant) {
            return;
        }

        $this->recordThat(new AssetMetadataUpdated(
            assetId: $this->id,
            tenantId: $this->tenant->getId(),
            code: $code,
            alt: $alt,
            tags: $tags,
        ));
    }

    public function trackDeleted(): void
    {
        if (null === $this->tenant) {
            return;
        }

        $variantPaths = [];
        foreach ($this->variants as $variant) {
            $variantPaths[] = $variant->getStoragePath();
        }

        $this->recordThat(new AssetDeleted(
            assetId: $this->id,
            tenantId: $this->tenant->getId(),
            originalStoragePath: $this->storagePath,
            variantStoragePaths: $variantPaths,
        ));
    }

    public function getStoragePath(): string
    {
        return $this->storagePath;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return Collection<int, AssetVariant>
     */
    public function getVariants(): Collection
    {
        return $this->variants;
    }

    public function addVariant(AssetVariant $variant): void
    {
        if (!$this->variants->contains($variant)) {
            $this->variants->add($variant);
        }
    }
}
