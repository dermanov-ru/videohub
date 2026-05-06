<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

final class Migrator
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $migrationDirectory,
    ) {
    }

    public function run(): void
    {
        $this->applyMigrations();
        $this->ensureDefaultCategories();
        $this->importLegacyVideos();
    }

    private function applyMigrations(): void
    {
        $migrationFiles = glob($this->migrationDirectory . '/*.sql');

        if ($migrationFiles === false) {
            throw new RuntimeException('Could not read migrations directory.');
        }

        sort($migrationFiles);

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(255) PRIMARY KEY,
                applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $appliedStatement = $this->pdo->query('SELECT version FROM schema_migrations');
        $appliedVersions = $appliedStatement === false ? [] : $appliedStatement->fetchAll(PDO::FETCH_COLUMN);
        $applied = array_fill_keys(array_map(static fn (mixed $v): string => (string) $v, $appliedVersions), true);

        foreach ($migrationFiles as $migrationFile) {
            $version = basename($migrationFile);
            if (isset($applied[$version])) {
                echo "Skipping {$version}\n";
                continue;
            }

            $sql = file_get_contents($migrationFile);
            if ($sql === false) {
                throw new RuntimeException("Could not read migration {$version}.");
            }

            foreach (array_filter(array_map(static fn (string $s): string => trim($s), explode(';', $sql))) as $statementSql) {
                try {
                    $this->pdo->exec($statementSql);
                } catch (PDOException $exception) {
                    $driverCode = (int) ($exception->errorInfo[1] ?? 0);
                    // 1060: duplicate column; 1061: duplicate key name; 1091: cannot DROP (e.g. index already gone)
                    if ($driverCode === 1060 || $driverCode === 1061 || $driverCode === 1091) {
                        continue;
                    }

                    throw $exception;
                }
            }

            $statement = $this->pdo->prepare('INSERT INTO schema_migrations (version) VALUES (:version)');
            $statement->execute(['version' => $version]);

            echo "Applied {$version}\n";
        }
    }

    private function ensureDefaultCategories(): void
    {
        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO categories (name, slug, created_at, updated_at)
                VALUES (:name, :slug, :created_at, :updated_at)
                ON DUPLICATE KEY UPDATE name = VALUES(name), updated_at = VALUES(updated_at)'
            );
        } catch (PDOException) {
            return;
        }

        $now = gmdate('Y-m-d H:i:s');
        foreach ([
            'misc' => 'Разное',
            'music' => 'Музыка',
            'sport' => 'Спорт',
            'education' => 'Обучение',
            'travel' => 'Путешествия',
        ] as $slug => $name) {
            $statement->execute([
                'name' => $name,
                'slug' => $slug,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $defaultCategoryId = $this->defaultCategoryId();
        if ($defaultCategoryId !== null) {
            $update = $this->pdo->prepare('UPDATE videos SET category_id = :category_id WHERE category_id IS NULL');
            $update->execute(['category_id' => $defaultCategoryId]);
        }
    }

    private function importLegacyVideos(): void
    {
        $legacyPath = data_path('videos.json');
        if (!is_file($legacyPath)) {
            return;
        }

        $json = file_get_contents($legacyPath);
        if ($json === false || trim($json) === '') {
            return;
        }

        $videos = json_decode($json, true);
        if (!is_array($videos)) {
            return;
        }

        $defaultCategoryId = $this->defaultCategoryId();
        $statement = $this->pdo->prepare(
            'INSERT IGNORE INTO videos (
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

        $imported = 0;
        foreach ($videos as $video) {
            if (!is_array($video) || empty($video['id'])) {
                continue;
            }

            $statement->execute([
                'id' => (string) $video['id'],
                'category_id' => $defaultCategoryId,
                'title' => (string) ($video['title'] ?? 'Untitled'),
                'original_filename' => (string) ($video['original_filename'] ?? 'unknown.mp4'),
                'original_path' => (string) ($video['original_path'] ?? ''),
                'original_size_bytes' => null,
                'hls_playlist_path' => (string) ($video['hls_playlist_path'] ?? ''),
                'thumbnail_path' => $video['thumbnail_path'] ?? null,
                'preview_path' => $video['preview_path'] ?? null,
                'status' => (string) ($video['status'] ?? 'queued'),
                'progress_percent' => (int) ($video['progress_percent'] ?? 0),
                'hls_segment_count' => null,
                'duration_seconds' => null,
                'ffmpeg_log' => (string) ($video['ffmpeg_log'] ?? ''),
                'queued_at' => $this->mysqlDate($video['queued_at'] ?? null),
                'processing_started_at' => $this->mysqlDate($video['processing_started_at'] ?? null),
                'processed_at' => $this->mysqlDate($video['processed_at'] ?? null),
                'created_at' => $this->mysqlDate($video['created_at'] ?? null) ?? gmdate('Y-m-d H:i:s'),
                'updated_at' => $this->mysqlDate($video['updated_at'] ?? null) ?? gmdate('Y-m-d H:i:s'),
            ]);

            $imported += $statement->rowCount();
        }

        if ($imported > 0) {
            echo "Imported {$imported} legacy video records\n";
        }
    }

    private function defaultCategoryId(): ?int
    {
        try {
            $statement = $this->pdo->query("SELECT id FROM categories WHERE slug = 'misc' LIMIT 1");
        } catch (PDOException) {
            return null;
        }

        if ($statement === false) {
            return null;
        }

        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function mysqlDate(mixed $value): ?string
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

$migrator = new Migrator(Database::connect(app_config()), base_path('database/migrations'));
$migrator->run();
