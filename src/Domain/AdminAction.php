<?php

declare(strict_types=1);

enum AdminAction: string
{
    case DropStuck = 'drop_stuck';
    case DeleteOne = 'delete_one';
}
