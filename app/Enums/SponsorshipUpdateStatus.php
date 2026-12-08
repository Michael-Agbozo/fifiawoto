<?php

namespace App\Enums;

enum SponsorshipUpdateStatus: string
{
    case Sent = 'sent';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Sent => 'Sent',
            self::Failed => 'Failed',
        };
    }

    public function palette(): string
    {
        return match ($this) {
            self::Sent => 'green',
            self::Failed => 'red',
        };
    }
}
