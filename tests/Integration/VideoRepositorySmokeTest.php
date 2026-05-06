<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/Domain/Category.php';
require_once __DIR__ . '/../../src/Config/AppConfig.php';
require_once __DIR__ . '/../../src/Database.php';
require_once __DIR__ . '/../../src/VideoRepository.php';

use PHPUnit\Framework\TestCase;

final class VideoRepositorySmokeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('INTEGRATION_DB') !== '1' && ($_ENV['INTEGRATION_DB'] ?? '') !== '1') {
            self::markTestSkipped('Set environment INTEGRATION_DB=1 to run integration tests against MySQL.');
        }

        try {
            Database::connect(AppConfig::fromEnv())->query('SELECT 1');
        } catch (Throwable $e) {
            self::markTestSkipped('MySQL not reachable: ' . $e->getMessage());
        }
    }

    public function testFindUnknownReturnsNull(): void
    {
        $repo = new VideoRepository(Database::connect(AppConfig::fromEnv()));
        self::assertNull($repo->find('nonexistent_video_id_xxxxxxxx'));
    }

    public function testCategoriesWithCountsReturnsArray(): void
    {
        $repo = new VideoRepository(Database::connect(AppConfig::fromEnv()));
        $categories = $repo->categoriesWithCounts();
        self::assertIsArray($categories);
        self::assertNotEmpty($categories);
    }
}
