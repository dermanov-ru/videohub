<?php

declare(strict_types=1);

final class VideoRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        $statement = $this->pdo->query('SELECT * FROM videos ORDER BY created_at DESC');
        if ($statement === false) {
            return [];
        }

        return array_map([$this, 'normalizeRow'], $statement->fetchAll());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM videos WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);

        $video = $statement->fetch();
        return is_array($video) ? $this->normalizeRow($video) : null;
    }

    /**
     * @param array<string, mixed> $video
     * @return array<string, mixed>
     */
    public function create(array $video): array
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO videos (
                id,
                title,
                original_filename,
                original_path,
                hls_playlist_path,
                thumbnail_path,
                preview_path,
                status,
                progress_percent,
                ffmpeg_log,
                queued_at,
                processing_started_at,
                processed_at,
                created_at,
                updated_at
            ) VALUES (
                :id,
                :title,
                :original_filename,
                :original_path,
                :hls_playlist_path,
                :thumbnail_path,
                :preview_path,
                :status,
                :progress_percent,
                :ffmpeg_log,
                :queued_at,
                :processing_started_at,
                :processed_at,
                :created_at,
                :updated_at
            )'
        );

        $statement->execute([
            'id' => (string) $video['id'],
            'title' => (string) $video['title'],
            'original_filename' => (string) $video['original_filename'],
            'original_path' => (string) $video['original_path'],
            'hls_playlist_path' => (string) $video['hls_playlist_path'],
            'thumbnail_path' => $video['thumbnail_path'] ?? null,
            'preview_path' => $video['preview_path'] ?? null,
            'status' => (string) ($video['status'] ?? 'queued'),
            'progress_percent' => (int) ($video['progress_percent'] ?? 0),
            'ffmpeg_log' => (string) ($video['ffmpeg_log'] ?? ''),
            'queued_at' => $this->toMysqlDate($video['queued_at'] ?? null),
            'processing_started_at' => $this->toMysqlDate($video['processing_started_at'] ?? null),
            'processed_at' => $this->toMysqlDate($video['processed_at'] ?? null),
            'created_at' => $this->toMysqlDate($video['created_at'] ?? null) ?? gmdate('Y-m-d H:i:s'),
            'updated_at' => $this->toMysqlDate($video['updated_at'] ?? null) ?? gmdate('Y-m-d H:i:s'),
        ]);

        return $video;
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>|null
     */
    public function update(string $id, array $changes): ?array
    {
        $assignments = [];
        $parameters = ['id' => $id];
        $allowedFields = [
            'title',
            'original_filename',
            'original_path',
            'hls_playlist_path',
            'thumbnail_path',
            'preview_path',
            'status',
            'progress_percent',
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
            $parameters[$field] = in_array($field, ['queued_at', 'processing_started_at', 'processed_at'], true)
                ? $this->toMysqlDate($changes[$field])
                : $changes[$field];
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

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row): array
    {
        $row['progress_percent'] = (int) ($row['progress_percent'] ?? 0);

        return $row;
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
