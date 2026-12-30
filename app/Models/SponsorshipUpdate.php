<?php

namespace App\Models;

use App\Enums\SponsorshipUpdateStatus;
use Database\Factories\SponsorshipUpdateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A personal update emailed to a sponsor about the child they support,
 * with up to MAX_PHOTOS photos chosen from the child's gallery.
 */
class SponsorshipUpdate extends Model
{
    /** @use HasFactory<SponsorshipUpdateFactory> */
    use HasFactory;

    /** Most gallery photos one update may carry. */
    public const MAX_PHOTOS = 4;

    /** Largest combined size of the attached photos, in bytes. */
    public const MAX_ATTACHMENT_BYTES = 15 * 1024 * 1024;

    /** Days without an update after which a sponsor is flagged as not having heard from us. */
    public const STALE_AFTER_DAYS = 90;

    protected $fillable = ['sponsorship_id', 'subject', 'message', 'photo_ids', 'sent_by', 'sent_at', 'status'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'photo_ids' => 'array',
            'sent_at' => 'datetime',
            'status' => SponsorshipUpdateStatus::class,
        ];
    }

    /** @return BelongsTo<Sponsorship, $this> */
    public function sponsorship(): BelongsTo
    {
        return $this->belongsTo(Sponsorship::class);
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @param Builder<SponsorshipUpdate> $query */
    public function scopeSent(Builder $query): void
    {
        $query->where('status', SponsorshipUpdateStatus::Sent->value);
    }

    /**
     * The chosen photos that may still be shared: they must still belong to the
     * child's gallery, and the guardian's consent must still be on record.
     *
     * @return Collection<int, SponsorshipPhoto>
     */
    public function shareablePhotos(): Collection
    {
        $beneficiary = $this->sponsorship?->beneficiary;

        if (! $beneficiary?->hasGuardianConsent() || blank($this->photo_ids)) {
            return new Collection;
        }

        return $beneficiary->sponsorshipPhotos()->whereKey($this->photo_ids)->get();
    }
}
