<?php

declare(strict_types=1);

final class VideoRepository
{
    private string $filePath;
    private string $lockPath;

    public function __construct(string $filePath)
    {
        $this->filePath = $filePath;
        $this->lockPath = $filePath . '.lock';

        $directory = dirname($this->filePath);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        if (!is_file($this->filePath)) {
            file_put_contents($this->filePath, "[]\n");
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        $videos = $this->load();

        usort($videos, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        return $videos;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        foreach ($this->load() as $video) {
            if (($video['id'] ?? null) === $id) {
                return $video;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $video
     * @return array<string, mixed>
     */
    public function create(array $video): array
    {
        $this->withExclusiveLock(function () use ($video): void {
            $videos = $this->load();
            $videos[] = $video;
            $this->persist($videos);
        });

        return $video;
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>|null
     */
    public function update(string $id, array $changes): ?array
    {
        $updated = null;

        $this->withExclusiveLock(function () use ($id, $changes, &$updated): void {
            $videos = $this->load();

            foreach ($videos as $index => $video) {
                if (($video['id'] ?? null) !== $id) {
                    continue;
                }

                $updated = array_merge($video, $changes, ['updated_at' => gmdate(DATE_ATOM)]);
                $videos[$index] = $updated;
                break;
            }

            if ($updated !== null) {
                $this->persist($videos);
            }
        });

        if ($updated === null) {
            return null;
        }

        return $updated;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function load(): array
    {
        $json = is_file($this->filePath) ? file_get_contents($this->filePath) : '[]';
        if ($json === false || trim($json) === '') {
            return [];
        }

        $data = json_decode($json, true);

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    /**
     * @param array<int, array<string, mixed>> $videos
     */
    private function persist(array $videos): void
    {
        $json = json_encode(array_values($videos), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('Could not encode video metadata.');
        }

        $tempFile = $this->filePath . '.tmp';
        if (file_put_contents($tempFile, $json . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Could not write video metadata.');
        }

        if (!rename($tempFile, $this->filePath)) {
            @unlink($tempFile);
            throw new RuntimeException('Could not replace video metadata file.');
        }
    }

    private function withExclusiveLock(callable $callback): void
    {
        $handle = fopen($this->lockPath, 'c');
        if ($handle === false) {
            throw new RuntimeException('Could not open video metadata lock.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Could not lock video metadata.');
            }

            $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
