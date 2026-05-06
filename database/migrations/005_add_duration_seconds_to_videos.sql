ALTER TABLE videos
    ADD COLUMN duration_seconds INT UNSIGNED NULL DEFAULT NULL AFTER hls_segment_count;
