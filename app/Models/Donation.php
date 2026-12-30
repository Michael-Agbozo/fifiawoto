<?php

namespace App\Models;

use App\Enums\DonationStatus;
use App\Support\Money;
use Database\Factories\DonationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Donation extends Model
{
    /** @use HasFactory<DonationFactory> */
    use HasFactory;

    protected $fillable = [
        'event_id',
        'donor_name',
        'donor_email',
        'amount_cents',
        'currency',
        'payment_method',
        'external_reference',
        'status',
        'paid_at',
        'received_at',
        'recorded_by',
        'notes',
        'sponsorship_id',
        'months_covered',
        'autopay_consent',
    ];

    /**
     * Gifts recorded by staff are money already received.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'succeeded',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'status' => DonationStatus::class,
            'paid_at' => 'datetime',
            'received_at' => 'date',
            'months_covered' => 'integer',
            'autopay_consent' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Only money actually received counts anywhere (totals, impact numbers, reports,
        // event progress, pledges). Pending/failed online attempts are reached with anyStatus().
        static::addGlobalScope('completed', function (Builder $query): void {
            $query->where($query->qualifyColumn('status'), DonationStatus::Succeeded->value);
        });

        $syncPledge = fn (Donation $donation) => $donation->sponsorship?->syncNextDueOn();

        static::saved($syncPledge);
        static::deleted($syncPledge);
    }

    /**
     * @return BelongsTo<Sponsorship, $this>
     */
    public function sponsorship(): BelongsTo
    {
        return $this->belongsTo(Sponsorship::class);
    }

    /**
     * Include pending and failed online attempts as well as completed gifts.
     *
     * @param  Builder<Donation>  $query
     */
    public function scopeAnyStatus(Builder $query): void
    {
        $query->withoutGlobalScope('completed');
    }

    public function isCompleted(): bool
    {
        return $this->status === DonationStatus::Succeeded;
    }

    /**
     * Restrict to gifts recorded in the foundation's base currency so
     * aggregates never mix amounts in different currencies.
     *
     * @param  Builder<Donation>  $query
     */
    public function scopeInBaseCurrency(Builder $query): void
    {
        $query->where($query->qualifyColumn('currency'), Money::baseCurrency());
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
