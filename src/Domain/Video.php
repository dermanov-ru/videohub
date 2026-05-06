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
        public ?int $originalSizeBytes,
        public string $hlsPlaylistPath,
        public ?string $thumbnailPath,
        public ?string $previewPath,
        public VideoStatus $status,
        public int $progressPercent,
        public ?int $hlsSegmentCount,
        public ?int $durationSeconds,
        public string $ffmpegLog,
        public ?DateTimeImmutable $queuedAt,
        public ?DateTimeImmutable $processingStartedAt,
        public ?DateTimeImmutable $processedAt,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public int $viewsCount = 0,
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
            originalSizeBytes: isset($row['original_size_bytes']) && $row['original_size_bytes'] !== null && $row['original_size_bytes'] !== ''
                ? (int) $row['original_size_bytes']
                : null,
            hlsPlaylistPath: (string) ($row['hls_playlist_path'] ?? ''),
            thumbnailPath: isset($row['thumbnail_path']) && $row['thumbnail_path'] !== null ? (string) $row['thumbnail_path'] : null,
            previewPath: isset($row['preview_path']) && $row['preview_path'] !== null ? (string) $row['preview_path'] : null,
            status: $status,
            progressPercent: (int) ($row['progress_percent'] ?? 0),
            hlsSegmentCount: isset($row['hls_segment_count']) && $row['hls_segment_count'] !== null && $row['hls_segment_count'] !== ''
                ? (int) $row['hls_segment_count']
                : null,
            durationSeconds: isset($row['duration_seconds']) && $row['duration_seconds'] !== null && $row['duration_seconds'] !== ''
                ? (int) $row['duration_seconds']
                : null,
            ffmpegLog: (string) ($row['ffmpeg_log'] ?? ''),
            queuedAt: self::parseOptionalDateTime($row['queued_at'] ?? null),
            processingStartedAt: self::parseOptionalDateTime($row['processing_started_at'] ?? null),
            processedAt: self::parseOptionalDateTime($row['processed_at'] ?? null),
            createdAt: self::parseDateTime($row['created_at'] ?? null),
            updatedAt: self::parseDateTime($row['updated_at'] ?? null),
            viewsCount: (int) ($row['views_count'] ?? 0),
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

    /**
     * Длительность обработки (worker: от processing_started_at до processed_at).
     */
    public function processingDurationSeconds(): ?int
    {
        if ($this->processingStartedAt === null || $this->processedAt === null) {
            return null;
        }

        $delta = $this->processedAt->getTimestamp() - $this->processingStartedAt->getTimestamp();

        return $delta > 0 ? $delta : 0;
    }

    public function originalSizeLabel(): string
    {
        if ($this->originalSizeBytes === null || $this->originalSizeBytes <= 0) {
            return '—';
        }

        return self::formatBytesRu($this->originalSizeBytes);
    }

    public function processingDurationLabel(): string
    {
        $sec = $this->processingDurationSeconds();
        if ($sec === null) {
            return '—';
        }

        return self::formatDurationRu($sec);
    }

    public function hlsSegmentCountLabel(): string
    {
        if ($this->hlsSegmentCount === null || $this->hlsSegmentCount < 0) {
            return '—';
        }

        return (string) $this->hlsSegmentCount;
    }

    /**
     * Длительность ролика для подписи в ленте (ч / м / с), например «1ч 45м 30с».
     */
    public function durationCompactLabel(): string
    {
        if ($this->durationSeconds === null || $this->durationSeconds < 0) {
            return '—';
        }

        return self::formatDurationCompactRu($this->durationSeconds);
    }

    private static function formatBytesRu(int $bytes): string
    {
        $units = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'];
        $size = (float) $bytes;
        $u = 0;
        while ($size >= 1024.0 && $u < count($units) - 1) {
            $size /= 1024.0;
            $u++;
        }

        if ($u === 0) {
            return sprintf('%d %s', $bytes, $units[0]);
        }

        return sprintf($size >= 10 ? '%.0f %s' : '%.1f %s', $size, $units[$u]);
    }

    private static function formatDurationRu(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' с';
        }
        if ($seconds < 3600) {
            $m = intdiv($seconds, 60);
            $s = $seconds % 60;

            return $s > 0 ? "{$m} мин {$s} с" : "{$m} мин";
        }
        $h = intdiv($seconds, 3600);
        $rest = $seconds % 3600;
        $m = intdiv($rest, 60);
        $s = $rest % 60;
        $parts = ["{$h} ч"];
        if ($m > 0) {
            $parts[] = "{$m} мин";
        }
        if ($s > 0) {
            $parts[] = "{$s} с";
        }

        return implode(' ', $parts);
    }

    private static function formatDurationCompactRu(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        $parts = [];
        if ($h > 0) {
            $parts[] = "{$h}ч";
        }
        if ($m > 0) {
            $parts[] = "{$m}м";
        }
        if ($s > 0 || $parts === []) {
            $parts[] = "{$s}с";
        }

        return implode(' ', $parts);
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
