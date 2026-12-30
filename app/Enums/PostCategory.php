<?php

namespace App\Enums;

enum PostCategory: string
{
    case News = 'news';
    case Story = 'story';
    case EventRecap = 'event_recap';
    case Update = 'update';

    public function label(): string
    {
        return match ($this) {
            self::News => 'News',
            self::Story => 'Story',
            self::EventRecap => 'Event recap',
            self::Update => 'Update',
        };
    }
}
