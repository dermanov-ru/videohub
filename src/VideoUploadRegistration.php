<?php

declare(strict_types=1);

final readonly class VideoEnqueueResult
{
    /**
     * @param list<string> $errors
     */
    public function __construct(
        public bool $ok,
        public array $errors,
        public ?string $videoId = null,
        public ?string $watchUrl = null,
        public bool $duplicate = false,
    ) {
    }
}

final class VideoUploadRegistration
{
    /**
     * @param array<int, Category> $categories
     */
    public static function enqueueFromStoredOriginal(
        VideoRepository $repository,
        string $uploadId,
        string $extensionNoDot,
        int $categoryId,
        string $title,
        string $originalFilename,
        array $categories,
    ): VideoEnqueueResult {
        $errors = [];
        if (!preg_match('/^[a-f0-9]{16}$/', $uploadId)) {
            return new VideoEnqueueResult(false, ['Некорректный идентификатор загрузки.']);
        }

        $ext = strtolower(trim($extensionNoDot));
        if ($ext === '' || !VideoContainerRules::isAllowedExtension($ext)) {
            return new VideoEnqueueResult(false, ['Неподдерживаемый тип файла.']);
        }

        $originalRelativePath = 'storage/originals/' . $uploadId . '.' . $ext;
        $absolutePath = public_path($originalRelativePath);

        $mimeErr = VideoContainerRules::validateFileOnDisk($absolutePath, $ext);
        if ($mimeErr !== null) {
            return new VideoEnqueueResult(false, [$mimeErr]);
        }

        $sizeOnDisk = filesize($absolutePath);
        if ($sizeOnDisk === false || $sizeOnDisk <= 0) {
            return new VideoEnqueueResult(false, ['Не удалось определить размер сохранённого файла.']);
        }
        $originalSizeBytes = (int) $sizeOnDisk;

        $categoryIds = array_map(static fn (Category $c): int => $c->id, $categories);
        if ($categoryId <= 0 || !in_array($categoryId, $categoryIds, true)) {
            return new VideoEnqueueResult(false, ['Выберите категорию видео.']);
        }

        $selectedCategory = null;
        foreach ($categories as $cat) {
            if ($cat->id === $categoryId) {
                $selectedCategory = $cat;
                break;
            }
        }
        if ($selectedCategory === null) {
            return new VideoEnqueueResult(false, ['Выберите категорию видео.']);
        }

        $existing = $repository->find($uploadId);
        if ($existing !== null) {
            $watchUrl = 'watch.php?id=' . urlencode($uploadId);

            return new VideoEnqueueResult(true, [], $uploadId, $watchUrl, duplicate: true);
        }

        $safeTitle = trim($title) !== '' ? trim($title) : pathinfo($originalFilename, PATHINFO_FILENAME);
        if ($safeTitle === '') {
            $safeTitle = 'video';
        }

        $hlsRelativePlaylist = 'storage/hls/' . $uploadId . '/index.m3u8';
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $video = new Video(
            id: $uploadId,
            categoryId: $categoryId,
            categoryName: $selectedCategory->name,
            categorySlug: $selectedCategory->slug,
            title: $safeTitle,
            originalFilename: $originalFilename !== '' ? $originalFilename : ('video.' . $ext),
            originalPath: $originalRelativePath,
            originalSizeBytes: $originalSizeBytes,
            hlsPlaylistPath: $hlsRelativePlaylist,
            thumbnailPath: null,
            previewPath: null,
            status: VideoStatus::Queued,
            progressPercent: 0,
            hlsSegmentCount: null,
            durationSeconds: null,
            ffmpegLog: '',
            queuedAt: $now,
            processingStartedAt: null,
            processedAt: null,
            createdAt: $now,
            updatedAt: $now,
            viewsCount: 0,
        );

        try {
            $repository->create($video);
        } catch (\PDOException $e) {
            $code = (string) $e->getCode();
            if ($code === '23000' || str_contains($e->getMessage(), 'Duplicate')) {
                $watchUrl = 'watch.php?id=' . urlencode($uploadId);

                return new VideoEnqueueResult(true, [], $uploadId, $watchUrl, duplicate: true);
            }

            return new VideoEnqueueResult(false, ['Не удалось сохранить запись о видео: ' . $e->getMessage()]);
        }

        try {
            app_publisher()->publishVideo($uploadId);
        } catch (Throwable $exception) {
            $errorMessage = 'Could not enqueue video job: ' . $exception->getMessage();
            $repository->update($uploadId, [
                'status' => VideoStatus::Failed,
                'ffmpeg_log' => $errorMessage,
                'processed_at' => gmdate(DATE_ATOM),
            ]);

            return new VideoEnqueueResult(false, [$errorMessage], $uploadId, 'watch.php?id=' . urlencode($uploadId));
        }

        $watchUrl = 'watch.php?id=' . urlencode($uploadId);

        return new VideoEnqueueResult(true, [], $uploadId, $watchUrl);
    }
}
