<?php

declare(strict_types=1);

final class VideoPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function feedPayload(Video $v): array
    {
        return [
            'id' => $v->id,
            'category_id' => $v->categoryId,
            'category_name' => $v->categoryName,
            'category_slug' => $v->categorySlug,
            'title' => $v->title,
            'original_filename' => $v->originalFilename,
            'status' => $v->status->value,
            'status_label' => $v->status->label(),
            'progress_percent' => $v->clampedProgress(),
            'thumbnail_path' => $v->thumbnailPath,
            'preview_path' => $v->previewPath,
            'hls_playlist_path' => $v->hlsPlaylistPath,
            'created_at' => $v->createdAt->format(DATE_ATOM),
            'duration_compact_label' => $v->durationCompactLabel(),
            'views_count' => $v->viewsCount,
            'is_ready' => $v->isReady(),
            'watch_path' => '/watch/' . rawurlencode($v->id),
            'watch_url' => $v->watchUrl(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detailPayload(Video $v): array
    {
        $base = self::feedPayload($v);

        return array_merge($base, [
            'original_path' => $v->originalPath,
            'original_size_bytes' => $v->originalSizeBytes,
            'original_size_label' => $v->originalSizeLabel(),
            'hls_segment_count' => $v->hlsSegmentCount,
            'hls_segment_count_label' => $v->hlsSegmentCountLabel(),
            'duration_seconds' => $v->durationSeconds,
            'ffmpeg_log' => $v->ffmpegLog,
            'queued_at' => $v->queuedAt?->format(DATE_ATOM),
            'processing_started_at' => $v->processingStartedAt?->format(DATE_ATOM),
            'processed_at' => $v->processedAt?->format(DATE_ATOM),
            'processing_duration_label' => $v->processingDurationLabel(),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function categoriesPayload(array $categories): array
    {
        $out = [];
        foreach ($categories as $c) {
            if (!$c instanceof Category) {
                continue;
            }
            $out[] = [
                'id' => $c->id,
                'name' => $c->name,
                'slug' => $c->slug,
                'videos_count' => $c->videosCount,
            ];
        }

        return $out;
    }
}
