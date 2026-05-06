<?php

declare(strict_types=1);

namespace Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Video;
use VideoStatus;

final class VideoTest extends TestCase
{
    public function testFromRowMinimal(): void
    {
        $now = '2026-05-01 12:00:00';
        $row = [
            'id' => 'abc123',
            'category_id' => null,
            'category_name' => null,
            'category_slug' => null,
            'title' => 'T',
            'original_filename' => 'f.mp4',
            'original_path' => 'storage/originals/abc.mp4',
            'original_size_bytes' => null,
            'hls_playlist_path' => 'storage/hls/abc/index.m3u8',
            'thumbnail_path' => null,
            'preview_path' => null,
            'status' => 'queued',
            'progress_percent' => 0,
            'hls_segment_count' => null,
            'duration_seconds' => null,
            'ffmpeg_log' => '',
            'queued_at' => $now,
            'processing_started_at' => null,
            'processed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $video = Video::fromRow($row);
        self::assertSame('abc123', $video->id);
        self::assertSame(VideoStatus::Queued, $video->status);
        self::assertSame('Без категории', $video->categoryName);
        self::assertNull($video->processingDurationSeconds());
        self::assertSame('—', $video->originalSizeLabel());
        self::assertSame('—', $video->processingDurationLabel());
        self::assertSame('—', $video->hlsSegmentCountLabel());
        self::assertSame('—', $video->durationCompactLabel());
    }

    public function testProcessingDurationSeconds(): void
    {
        $tz = new DateTimeZone('UTC');
        $started = new DateTimeImmutable('2026-05-01 12:00:00', $tz);
        $ended = new DateTimeImmutable('2026-05-01 12:02:30', $tz);
        $video = $this->makeVideo(
            processingStartedAt: $started,
            processedAt: $ended,
        );
        self::assertSame(150, $video->processingDurationSeconds());
    }

    public function testProcessingDurationSecondsNullWhenIncomplete(): void
    {
        $tz = new DateTimeZone('UTC');
        $video = $this->makeVideo(
            processingStartedAt: new DateTimeImmutable('2026-05-01 12:00:00', $tz),
            processedAt: null,
        );
        self::assertNull($video->processingDurationSeconds());
    }

    public function testOriginalSizeLabel(): void
    {
        $video = $this->makeVideo(originalSizeBytes: 1536);
        self::assertStringContainsString('КБ', $video->originalSizeLabel());
    }

    public function testDurationCompactLabel(): void
    {
        self::assertSame('45с', $this->makeVideo(durationSeconds: 45)->durationCompactLabel());
        self::assertSame('1м 30с', $this->makeVideo(durationSeconds: 90)->durationCompactLabel());
        self::assertSame('1ч 1м 1с', $this->makeVideo(durationSeconds: 3661)->durationCompactLabel());
        self::assertSame('1ч', $this->makeVideo(durationSeconds: 3600)->durationCompactLabel());
    }

    public function testHlsSegmentCountLabel(): void
    {
        self::assertSame('12', $this->makeVideo(hlsSegmentCount: 12)->hlsSegmentCountLabel());
        self::assertSame('—', $this->makeVideo(hlsSegmentCount: null)->hlsSegmentCountLabel());
    }

    private function makeVideo(
        ?int $originalSizeBytes = null,
        ?int $hlsSegmentCount = null,
        ?int $durationSeconds = null,
        ?DateTimeImmutable $processingStartedAt = null,
        ?DateTimeImmutable $processedAt = null,
    ): Video {
        $tz = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('2026-05-01 12:00:00', $tz);

        return new Video(
            id: 'id',
            categoryId: 1,
            categoryName: 'Cat',
            categorySlug: 'cat',
            title: 'T',
            originalFilename: 'f.mp4',
            originalPath: 'p',
            originalSizeBytes: $originalSizeBytes,
            hlsPlaylistPath: 'h',
            thumbnailPath: null,
            previewPath: null,
            status: VideoStatus::Ready,
            progressPercent: 100,
            hlsSegmentCount: $hlsSegmentCount,
            durationSeconds: $durationSeconds,
            ffmpegLog: '',
            queuedAt: $now,
            processingStartedAt: $processingStartedAt,
            processedAt: $processedAt,
            createdAt: $now,
            updatedAt: $now,
            viewsCount: 0,
        );
    }
}
