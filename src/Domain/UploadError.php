<?php

declare(strict_types=1);

enum UploadError: int
{
    case Ok = UPLOAD_ERR_OK;
    case IniSize = UPLOAD_ERR_INI_SIZE;
    case FormSize = UPLOAD_ERR_FORM_SIZE;
    case Partial = UPLOAD_ERR_PARTIAL;
    case NoFile = UPLOAD_ERR_NO_FILE;
    case NoTmpDir = UPLOAD_ERR_NO_TMP_DIR;
    case CantWrite = UPLOAD_ERR_CANT_WRITE;
    case Extension = UPLOAD_ERR_EXTENSION;
    /** Fallback when `$code` does not match a built-in `UPLOAD_ERR_*` constant */
    case Unknown = 99999;

    public function message(): string
    {
        return match ($this) {
            self::IniSize, self::FormSize => 'Файл слишком большой для текущих настроек PHP.',
            self::Partial => 'Файл был загружен не полностью.',
            self::NoFile => 'Выберите MP4-файл для загрузки.',
            self::NoTmpDir => 'На сервере не настроена временная директория для загрузок.',
            self::CantWrite => 'Не удалось записать загруженный файл на диск.',
            self::Extension => 'PHP-расширение остановило загрузку файла.',
            self::Ok => '',
            self::Unknown => 'Неизвестная ошибка загрузки.',
        };
    }

    public static function fromCode(int $code): self
    {
        return self::tryFrom($code) ?? self::Unknown;
    }
}
