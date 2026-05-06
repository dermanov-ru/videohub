-- Составной индекс под выборку ленты по категории: WHERE category_id = … ORDER BY created_at DESC.
-- Сначала добавляем новый индекс (первый столбец category_id удовлетворяет требованиям FK к categories),
-- затем удаляем одиночный idx_videos_category_id как избыточный.
ALTER TABLE videos ADD INDEX idx_videos_category_created (category_id, created_at);
ALTER TABLE videos DROP INDEX idx_videos_category_id;
