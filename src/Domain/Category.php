<?php

declare(strict_types=1);

final readonly class Category
{
    public function __construct(
        public int $id,
        public string $name,
        public string $slug,
        public int $videosCount,
    ) {
    }

    /**
     * Row from categoriesWithCounts query.
     *
     * @param array<string, mixed> $row
     */
    public static function fromCountRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            name: (string) $row['name'],
            slug: (string) $row['slug'],
            videosCount: (int) ($row['videos_count'] ?? 0),
        );
    }

    /**
     * Row from findCategoryBySlug (no aggregate count).
     *
     * @param array<string, mixed> $row
     */
    public static function fromSlugRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            name: (string) $row['name'],
            slug: (string) $row['slug'],
            videosCount: 0,
        );
    }
}
