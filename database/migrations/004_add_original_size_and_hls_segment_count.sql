ALTER TABLE videos
    ADD COLUMN original_size_bytes BIGINT UNSIGNED NULL DEFAULT NULL AFTER original_path,
    ADD COLUMN hls_segment_count INT UNSIGNED NULL DEFAULT NULL AFTER progress_percent;
