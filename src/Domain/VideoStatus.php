<?php

declare(strict_types=1);

enum VideoStatus: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Ready = 'ready';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'в очереди',
            self::Processing => 'обработка',
            self::Ready => 'готово',
            self::Failed => 'ошибка',
        };
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Ready, self::Failed => true,
            default => false,
        };
    }

    public function isPending(): bool
    {
        return !$this->isTerminal();
    }

    public function isReady(): bool
    {
        return $this === self::Ready;
    }

    public function isFailed(): bool
    {
        return $this === self::Failed;
    }

    /**
     * Fallback for legacy or unexpected DB values (should not happen with ENUM).
     */
    public static function tryFromDatabase(?string $value): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::tryFrom($value);
    }
}
