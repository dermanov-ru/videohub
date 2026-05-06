CREATE TABLE categories (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(140) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uniq_categories_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO categories (name, slug, created_at, updated_at) VALUES
    ('Разное', 'misc', UTC_TIMESTAMP(), UTC_TIMESTAMP()),
    ('Музыка', 'music', UTC_TIMESTAMP(), UTC_TIMESTAMP()),
    ('Спорт', 'sport', UTC_TIMESTAMP(), UTC_TIMESTAMP()),
    ('Обучение', 'education', UTC_TIMESTAMP(), UTC_TIMESTAMP()),
    ('Путешествия', 'travel', UTC_TIMESTAMP(), UTC_TIMESTAMP());

ALTER TABLE videos
    ADD COLUMN category_id BIGINT UNSIGNED NULL AFTER id,
    ADD INDEX idx_videos_category_id (category_id),
    ADD CONSTRAINT fk_videos_category_id
        FOREIGN KEY (category_id)
        REFERENCES categories (id)
        ON DELETE SET NULL;

UPDATE videos
SET category_id = (SELECT id FROM categories WHERE slug = 'misc' LIMIT 1)
WHERE category_id IS NULL;
