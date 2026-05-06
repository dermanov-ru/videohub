<?php

declare(strict_types=1);

/**
 * Allowed video containers (extension + MIME). Keep in sync with upload-service/main.go allowedExts.
 */
final class VideoContainerRules
{
    /** @var list<string> */
    public const EXTENSIONS = [
        'mp4', 'm4v', 'mov', '3gp', '3g2',
        'mkv', 'webm',
        'ts', 'm2ts',
        'avi', 'wmv', 'asf', 'flv',
        'mpeg', 'mpg',
        'ogv',
    ];

    /** @var array<string, true> */
    private const EXTENSION_SET = [
        'mp4' => true, 'm4v' => true, 'mov' => true, '3gp' => true, '3g2' => true,
        'mkv' => true, 'webm' => true,
        'ts' => true, 'm2ts' => true,
        'avi' => true, 'wmv' => true, 'asf' => true, 'flv' => true,
        'mpeg' => true, 'mpg' => true,
        'ogv' => true,
    ];

    /** @var list<string> */
    public const MIME_TYPES = [
        'video/mp4', 'application/mp4', 'video/quicktime', 'video/x-m4v',
        'video/webm', 'video/x-matroska',
        'video/MP2T', 'video/mp2t', 'video/vnd.dlna.mpeg-tts',
        'video/x-msvideo', 'video/avi',
        'video/x-ms-wmv', 'video/x-ms-asf',
        'video/x-flv', 'video/flv',
        'video/mpeg', 'video/mpg',
        'video/ogg', 'video/x-ogg', 'application/ogg',
        'video/3gpp', 'video/3gpp2',
    ];

    public static function isAllowedExtension(string $extensionLower): bool
    {
        return isset(self::EXTENSION_SET[$extensionLower]);
    }

    /**
     * Lowercase extension without dot, or null if missing / invalid chars.
     */
    public static function normalizeExtensionFromFilename(string $filename): ?string
    {
        $base = basename(str_replace('\\', '/', $filename));
        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        if ($ext === '' || !preg_match('/^[a-z0-9]{1,10}$/', $ext)) {
            return null;
        }

        return self::isAllowedExtension($ext) ? $ext : null;
    }

    /**
     * Value for HTML input accept= (extensions + broad video).
     */
    public static function htmlAcceptAttribute(): string
    {
        $dots = array_map(static fn (string $e): string => '.' . $e, self::EXTENSIONS);

        return 'video/*,' . implode(',', $dots);
    }

    /**
     * @return string|null error message, or null if OK
     */
    public static function validateFileOnDisk(string $absolutePath, string $extensionLower): ?string
    {
        if (!is_file($absolutePath)) {
            return 'Файл оригинала не найден на сервере.';
        }

        if ((int) filesize($absolutePath) <= 0) {
            return 'Файл оригинала пустой.';
        }

        if (!self::isAllowedExtension($extensionLower)) {
            return 'Неподдерживаемое расширение файла.';
        }

        $mimeType = function_exists('mime_content_type') ? (string) mime_content_type($absolutePath) : '';

        if ($mimeType === '' || $mimeType === 'application/octet-stream' || $mimeType === 'inode/x-empty') {
            return null;
        }

        if (in_array($mimeType, self::MIME_TYPES, true)) {
            return null;
        }

        if (str_starts_with($mimeType, 'video/')) {
            return null;
        }

        return 'Файл не похож на поддерживаемое видео. MIME type: ' . $mimeType;
    }
}
