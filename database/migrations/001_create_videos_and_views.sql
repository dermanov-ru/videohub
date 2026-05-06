CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(255) PRIMARY KEY,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS videos (
    id VARCHAR(32) PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    original_path VARCHAR(500) NOT NULL,
    hls_playlist_path VARCHAR(500) NOT NULL,
    thumbnail_path VARCHAR(500) NULL,
    preview_path VARCHAR(500) NULL,
    status ENUM('queued', 'processing', 'ready', 'failed') NOT NULL DEFAULT 'queued',
    progress_percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    ffmpeg_log MEDIUMTEXT NOT NULL,
    queued_at DATETIME NULL,
    processing_started_at DATETIME NULL,
    processed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_videos_status (status),
    INDEX idx_videos_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS views (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    video_id VARCHAR(32) NOT NULL,
    viewer_key VARCHAR(128) NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uniq_views_video_viewer (video_id, viewer_key),
    INDEX idx_views_video_id (video_id),
    CONSTRAINT fk_views_video_id
        FOREIGN KEY (video_id)
        REFERENCES videos (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
