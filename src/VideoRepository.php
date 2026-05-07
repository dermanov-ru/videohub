<?php

declare(strict_types=1);

final class VideoRepository
{
    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    /**
     * @return array<int, Video>
     */
    public function all(): array
    {
        $statement = $this->pdo->query($this->videoSelectSql() . ' ORDER BY v.created_at DESC');
        if ($statement === false) {
            return [];
        }

        return array_map(Video::fromRow(...), $statement->fetchAll());
    }

    /**
     * @return array<int, Video>
     */
    public function allByCategorySlug(string $slug): array
    {
        $statement = $this->pdo->prepare($this->videoSelectSql() . ' WHERE c.slug = :slug ORDER BY v.created_at DESC');
        $statement->execute(['slug' => $slug]);

        return array_map(Video::fromRow(...), $statement->fetchAll());
    }

    public function find(string $id): ?Video
    {
        $statement = $this->pdo->prepare($this->videoSelectSql() . ' WHERE v.id = :id LIMIT 1');
        $statement->execute(['id' => $id]);

        $video = $statement->fetch();
        if (!is_array($video)) {
            return null;
        }

        return Video::fromRow($video);
    }

    /**
     * @param array<int, VideoStatus> $statuses
     * @return array<int, Video>
     */
    public function findByStatuses(array $statuses): array
    {
        if ($statuses === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($statuses), '?'));
        $statement = $this->pdo->prepare(
            $this->videoSelectSql() . ' WHERE v.status IN (' . $placeholders . ') ORDER BY v.created_at DESC'
        );
        $statement->execute(array_map(
            static fn (VideoStatus $s): string => $s->value,
            $statuses
        ));

        return array_map(Video::fromRow(...), $statement->fetchAll());
    }

    public function delete(string $id): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM videos WHERE id = :id');
        $statement->execute(['id' => $id]);

        return $statement->rowCount() > 0;
    }

    /**
     * @return array<int, Category>
     */
    public function categoriesWithCounts(): array
    {
        $statement = $this->pdo->query(
            'SELECT
                c.id,
                c.name,
                c.slug,
                COUNT(v.id) AS videos_count
            FROM categories c
            LEFT JOIN videos v ON v.category_id = c.id
            GROUP BY c.id, c.name, c.slug
            ORDER BY c.name ASC'
        );
        if ($statement === false) {
            return [];
        }

        return array_map(Category::fromCountRow(...), $statement->fetchAll());
    }

    public function findCategoryBySlug(string $slug): ?Category
    {
        $statement = $this->pdo->prepare('SELECT id, name, slug FROM categories WHERE slug = :slug LIMIT 1');
        $statement->execute(['slug' => $slug]);

        $category = $statement->fetch();
        if (!is_array($category)) {
            return null;
        }

        return Category::fromSlugRow($category);
    }

    public function create(Video $video): Video
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO videos (
                id,
                category_id,
                title,
                original_filename,
                original_path,
                original_size_bytes,
                hls_playlist_path,
                thumbnail_path,
                preview_path,
                status,
                progress_percent,
                hls_segment_count,
                duration_seconds,
                ffmpeg_log,
                queued_at,
                processing_started_at,
                processed_at,
                created_at,
                updated_at
            ) VALUES (
                :id,
                :category_id,
                :title,
                :original_filename,
                :original_path,
                :original_size_bytes,
                :hls_playlist_path,
                :thumbnail_path,
                :preview_path,
                :status,
                :progress_percent,
                :hls_segment_count,
                :duration_seconds,
                :ffmpeg_log,
                :queued_at,
                :processing_started_at,
                :processed_at,
                :created_at,
                :updated_at
            )'
        );

        $statement->execute([
            'id' => $video->id,
            'category_id' => $video->categoryId,
            'title' => $video->title,
            'original_filename' => $video->originalFilename,
            'original_path' => $video->originalPath,
            'original_size_bytes' => $video->originalSizeBytes,
            'hls_playlist_path' => $video->hlsPlaylistPath,
            'thumbnail_path' => $video->thumbnailPath,
            'preview_path' => $video->previewPath,
            'status' => $video->status->value,
            'progress_percent' => $video->progressPercent,
            'hls_segment_count' => $video->hlsSegmentCount,
            'duration_seconds' => $video->durationSeconds,
            'ffmpeg_log' => $video->ffmpegLog,
            'queued_at' => $this->dateTimeToMysqlOptional($video->queuedAt),
            'processing_started_at' => $this->dateTimeToMysqlOptional($video->processingStartedAt),
            'processed_at' => $this->dateTimeToMysqlOptional($video->processedAt),
            'created_at' => $this->dateTimeToMysqlRequired($video->createdAt),
            'updated_at' => $this->dateTimeToMysqlRequired($video->updatedAt),
        ]);

        return $this->find($video->id) ?? $video;
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $id, array $changes): ?Video
    {
        $assignments = [];
        $parameters = ['id' => $id];
        $allowedFields = [
            'title',
            'category_id',
            'original_filename',
            'original_path',
            'original_size_bytes',
            'hls_playlist_path',
            'thumbnail_path',
            'preview_path',
            'status',
            'progress_percent',
            'hls_segment_count',
            'duration_seconds',
            'ffmpeg_log',
            'queued_at',
            'processing_started_at',
            'processed_at',
        ];

        foreach ($allowedFields as $field) {
            if (!array_key_exists($field, $changes)) {
                continue;
            }

            $assignments[] = "{$field} = :{$field}";
            $value = $this->normalizeChangeValue($field, $changes[$field]);
            $parameters[$field] = $value;
        }

        if ($assignments === []) {
            return $this->find($id);
        }

        $assignments[] = 'updated_at = :updated_at';
        $parameters['updated_at'] = gmdate('Y-m-d H:i:s');

        $statement = $this->pdo->prepare('UPDATE videos SET ' . implode(', ', $assignments) . ' WHERE id = :id');
        $statement->execute($parameters);

        if ($statement->rowCount() === 0) {
            return null;
        }

        return $this->find($id);
    }

    public function countViews(string $videoId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM views WHERE video_id = :video_id');
        $statement->execute(['video_id' => $videoId]);

        return (int) $statement->fetchColumn();
    }

    public function recordView(string $videoId, string $viewerKey): bool
    {
        $statement = $this->pdo->prepare(
            'INSERT IGNORE INTO views (video_id, viewer_key, created_at)
            VALUES (:video_id, :viewer_key, :created_at)'
        );
        $statement->execute([
            'video_id' => $videoId,
            'viewer_key' => $viewerKey,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return $statement->rowCount() > 0;
    }

    private function videoSelectSql(): string
    {
        /** Один проход по views через GROUP BY вместо COUNT(*) на каждую строку видео — иначе список лагается при росте таблицы просмотров. */
        return 'SELECT
            v.*,
            c.name AS category_name,
            c.slug AS category_slug,
            COALESCE(vcnt.cnt, 0) AS views_count
        FROM videos v
        LEFT JOIN categories c ON c.id = v.category_id
        LEFT JOIN (
            SELECT video_id, COUNT(*) AS cnt
            FROM views
            GROUP BY video_id
        ) vcnt ON vcnt.video_id = v.id';
    }

    private function normalizeChangeValue(string $field, mixed $value): mixed
    {
        if ($field === 'status' && $value instanceof VideoStatus) {
            return $value->value;
        }

        if (in_array($field, ['queued_at', 'processing_started_at', 'processed_at'], true)) {
            return $this->normalizeDateChange($value);
        }

        return $value;
    }

    private function normalizeDateChange(mixed $value): ?string
    {
        if ($value instanceof DateTimeImmutable) {
            return $this->dateTimeToMysqlOptional($value);
        }

        return $this->toMysqlDate($value);
    }

    private function dateTimeToMysqlOptional(?DateTimeImmutable $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function dateTimeToMysqlRequired(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function toMysqlDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $timestamp = strtotime((string) $value);
        if ($timestamp === false) {
            return null;
        }

        return gmdate('Y-m-d H:i:s', $timestamp);
    }
}
