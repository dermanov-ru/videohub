<?php

declare(strict_types=1);

final readonly class ConversionResult
{
    public function __construct(
        public bool $success,
        public string $log,
        public ?string $playlistPath,
    ) {
    }
}
