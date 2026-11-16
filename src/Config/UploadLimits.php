<?php

declare(strict_types=1);

final class UploadLimits
{
    public const MAX_BYTES = 3 * 1024 * 1024 * 1024;
    public const LABEL = '3 ГБ';

    private function __construct()
    {
    }
}
