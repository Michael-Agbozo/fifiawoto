<?php

namespace App\Enums;

enum DonationStatus: string
{
    /** Started online; waiting for the payment processor to confirm. */
    case Pending = 'pending';

    /** Money received — the only status that counts toward totals. */
    case Succeeded = 'succeeded';

    /** The online payment was declined, abandoned or did not match. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Succeeded => 'Completed',
            self::Failed => 'Failed',
        };
    }

    /**
     * Badge classes used in the admin donations table.
     */
    public function badgeClasses(): string
    {
        return match ($this) {
            self::Pending => 'bg-amber-50 text-amber-800 ring-amber-200',
            self::Succeeded => 'bg-green-50 text-green-800 ring-green-200',
            self::Failed => 'bg-red-50 text-red-700 ring-red-200',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $status) => [$status->value => $status->label()])
            ->all();
    }
}
