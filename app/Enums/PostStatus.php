<?php

namespace App\Enums;

enum PostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Published',
        };
    }

    public function palette(): string
    {
        return match ($this) {
            self::Draft => 'amber',
            self::Published => 'green',
        };
    }
}
