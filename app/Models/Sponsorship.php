<?php

namespace App\Models;

use App\Enums\SponsorshipStatus;
use App\Services\SponsorshipBillingService;
use Carbon\CarbonInterface;
use Database\Factories\SponsorshipFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

class Sponsorship extends Model
{
    /** @use HasFactory<SponsorshipFactory> */
    use HasFactory;

    private const AUTOPAY_OFF = [
        'autopay_authorization' => null,
        'autopay_email' => null,
        'autopay_card' => null,
        'autopay_reference' => null,
        'autopay_attempts' => 0,
        'autopay_next_attempt_on' => null,
        'autopay_last_charged_on' => null,
    ];

    protected $fillable = [
        'beneficiary_id', 'contact_message_id', 'sponsor_name', 'sponsor_email', 'sponsor_phone',
        'country', 'mailing_address', 'monthly_amount_cents', 'one_time_gift_cents', 'currency',
        'status', 'started_on', 'next_due_on', 'ended_on', 'reminders_enabled',
        'due_reminder_sent_for', 'overdue_reminder_sent_for', 'last_reminded_at', 'notes',
        'autopay_authorization', 'autopay_email', 'autopay_card', 'autopay_reference',
        'autopay_attempts', 'autopay_next_attempt_on', 'autopay_last_charged_on',
    ];

    protected $hidden = ['autopay_authorization'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => SponsorshipStatus::class,
            'monthly_amount_cents' => 'integer',
            'one_time_gift_cents' => 'integer',
            'started_on' => 'date',
            'next_due_on' => 'date',
            'ended_on' => 'date',
            'reminders_enabled' => 'boolean',
            'due_reminder_sent_for' => 'date',
            'overdue_reminder_sent_for' => 'date',
            'last_reminded_at' => 'datetime',
            'autopay_authorization' => 'encrypted',
            'autopay_attempts' => 'integer',
            'autopay_next_attempt_on' => 'date',
            'autopay_last_charged_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        // The sponsor agreed to a set amount for a running pledge. If either changes, the
        // saved card must not be charged until they agree again.
        static::updating(function (Sponsorship $sponsorship): void {
            if ($sponsorship->status !== SponsorshipStatus::Active || $sponsorship->isDirty(['monthly_amount_cents', 'currency'])) {
                $sponsorship->fill(self::AUTOPAY_OFF);
            }
        });
    }

    /** Whether a saved card is charged each month. Doesn't decrypt the card token. */
    public function hasAutopay(): bool
    {
        return ($this->getAttributes()['autopay_authorization'] ?? null) !== null;
    }

    public function clearAutopay(): void
    {
        $this->update(self::AUTOPAY_OFF);
    }

    /** The sponsor's private page for paying online and managing automatic payments. */
    public function manageUrl(): string
    {
        return URL::signedRoute('sponsorship.manage', ['sponsorship' => $this]);
    }

    /**
     * Pledges whose saved card should be charged now.
     *
     * @param  Builder<Sponsorship>  $query
     */
    public function scopeAutopayDue(Builder $query): void
    {
        $today = today()->toDateString();

        $query->active()
            ->whereNotNull('autopay_authorization')
            ->whereDate('next_due_on', '<=', $today)
            ->where(fn (Builder $q) => $q->whereNull('autopay_next_attempt_on')->orWhereDate('autopay_next_attempt_on', '<=', $today))
            ->where(fn (Builder $q) => $q->whereNull('autopay_last_charged_on')
                ->orWhereDate('autopay_last_charged_on', '<=', today()->subDays(SponsorshipBillingService::MIN_DAYS_BETWEEN_CHARGES)->toDateString()))
            ->whereHas('beneficiary', fn ($beneficiaries) => $beneficiaries->withoutTrashed());
    }

    /** @return BelongsTo<Beneficiary, $this> */
    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class)->withTrashed();
    }

    /** @return HasMany<Donation, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Donation::class);
    }

    /** @return HasMany<SponsorshipUpdate, $this> */
    public function updates(): HasMany
    {
        return $this->hasMany(SponsorshipUpdate::class);
    }

    /** Active, with an address to write to: the only sponsorships that can receive an update. */
    public function canReceiveUpdates(): bool
    {
        return $this->status === SponsorshipStatus::Active && filled($this->sponsor_email);
    }

    /**
     * Active and not written to for a while. Reads `last_update_at`, which the
     * admin list loads with withMax(); without it the start date is used.
     */
    public function isAwaitingUpdate(): bool
    {
        if ($this->status !== SponsorshipStatus::Active) {
            return false;
        }

        $since = $this->last_update_at ? Carbon::parse($this->last_update_at) : $this->started_on;

        return $since !== null && $since->lt(now()->subDays(SponsorshipUpdate::STALE_AFTER_DAYS));
    }

    /** @param Builder<Sponsorship> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', SponsorshipStatus::Active->value);
    }

    /** @param Builder<Sponsorship> $query */
    public function scopeOverdue(Builder $query): void
    {
        $query->active()->whereDate('next_due_on', '<', today()->toDateString());
    }

    public function isOverdue(): bool
    {
        return $this->status === SponsorshipStatus::Active
            && $this->next_due_on !== null
            && $this->next_due_on->lt(today());
    }

    /**
     * Start the pledge. The first month falls due on the start date, unless payments are already logged.
     */
    public function activate(CarbonInterface $startsOn): void
    {
        $this->forceFill([
            'status' => SponsorshipStatus::Active,
            'started_on' => $startsOn->toDateString(),
            'ended_on' => null,
        ]);
        $this->next_due_on = $this->calculateNextDueOn();
        // The activation email already announces the first due date.
        $this->due_reminder_sent_for = $this->next_due_on;
        $this->save();
    }

    /**
     * Re-derive the next due date from the months actually paid, so editing or deleting
     * a linked donation can never leave the pledge out of step with its payments.
     */
    public function syncNextDueOn(): void
    {
        if ($this->started_on === null) {
            return;
        }

        $this->update(['next_due_on' => $this->calculateNextDueOn()]);
    }

    private function calculateNextDueOn(): CarbonInterface
    {
        return $this->started_on->copy()->addMonthsNoOverflow((int) $this->payments()->sum('months_covered'));
    }
}
