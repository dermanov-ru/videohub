<?php

declare(strict_types=1);

final readonly class Video
{
    public function __construct(
        public string $id,
        public ?int $categoryId,
        public string $categoryName,
        public ?string $categorySlug,
        public string $title,
        public string $originalFilename,
        public string $originalPath,
        public string $hlsPlaylistPath,
        public ?string $thumbnailPath,
        public ?string $previewPath,
        public VideoStatus $status,
        public int $progressPercent,
        public string $ffmpegLog,
        public ?DateTimeImmutable $queuedAt,
        public ?DateTimeImmutable $processingStartedAt,
        public ?DateTimeImmutable $processedAt,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $rawCategoryName = $row['category_name'] ?? null;
        $categoryName = ($rawCategoryName === null || $rawCategoryName === '')
            ? 'Без категории'
            : (string) $rawCategoryName;

        $status = VideoStatus::tryFromDatabase(isset($row['status']) ? (string) $row['status'] : null)
            ?? VideoStatus::Queued;

        return new self(
            id: (string) $row['id'],
            categoryId: isset($row['category_id']) && $row['category_id'] !== null ? (int) $row['category_id'] : null,
            categoryName: $categoryName,
            categorySlug: isset($row['category_slug']) && $row['category_slug'] !== null ? (string) $row['category_slug'] : null,
            title: (string) ($row['title'] ?? ''),
            originalFilename: (string) ($row['original_filename'] ?? ''),
            originalPath: (string) ($row['original_path'] ?? ''),
            hlsPlaylistPath: (string) ($row['hls_playlist_path'] ?? ''),
            thumbnailPath: isset($row['thumbnail_path']) && $row['thumbnail_path'] !== null ? (string) $row['thumbnail_path'] : null,
            previewPath: isset($row['preview_path']) && $row['preview_path'] !== null ? (string) $row['preview_path'] : null,
            status: $status,
            progressPercent: (int) ($row['progress_percent'] ?? 0),
            ffmpegLog: (string) ($row['ffmpeg_log'] ?? ''),
            queuedAt: self::parseOptionalDateTime($row['queued_at'] ?? null),
            processingStartedAt: self::parseOptionalDateTime($row['processing_started_at'] ?? null),
            processedAt: self::parseOptionalDateTime($row['processed_at'] ?? null),
            createdAt: self::parseDateTime($row['created_at'] ?? null),
            updatedAt: self::parseDateTime($row['updated_at'] ?? null),
        );
    }

    public function isReady(): bool
    {
        return $this->status->isReady();
    }

    public function watchUrl(): string
    {
        return 'watch.php?id=' . urlencode($this->id);
    }

    public function clampedProgress(): int
    {
        return max(0, min(100, $this->progressPercent));
    }

    private static function parseOptionalDateTime(mixed $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::parseDateTime($value);
    }

    private static function parseDateTime(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        return new DateTimeImmutable((string) $value, new DateTimeZone('UTC'));
    }
}
