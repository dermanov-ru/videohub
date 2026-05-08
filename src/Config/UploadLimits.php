<?php

declare(strict_types=1);

final class UploadLimits
{
    public const MAX_BYTES = 2 * 1024 * 1024 * 1024;
    public const LABEL = '2 ГБ';

    private function __construct()
    {
    }
}
