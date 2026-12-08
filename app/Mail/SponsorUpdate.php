<?php

namespace App\Mail;

use App\Enums\SponsorshipUpdateStatus;
use App\Models\SponsorshipPhoto;
use App\Models\SponsorshipUpdate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * A personal update about a sponsored child. Names the child by the first word
 * of their guardian-approved public display name only. Photos are attached from
 * the gallery disk, and only if guardian consent is still on record at send time.
 *
 * This is a transactional message tied to an active sponsorship, so it carries
 * no unsubscribe link; the reminder opt-out covers payment reminders only.
 */
class SponsorUpdate extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(public SponsorshipUpdate $update) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->update->subject);
    }

    public function content(): Content
    {
        $sponsorship = $this->update->sponsorship;

        return new Content(
            markdown: 'emails.sponsor-update',
            with: [
                'sponsorName' => $sponsorship->sponsor_name,
                'childName' => $sponsorship->beneficiary->publicFirstName(),
                'bodyText' => $this->update->message,
                'photoCount' => count($this->attachments()),
                'contactUrl' => route('contact'),
            ],
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        $childName = $this->update->sponsorship->beneficiary->publicFirstName();

        return $this->update->shareablePhotos()
            ->values()
            ->map(fn (SponsorshipPhoto $photo, int $index): Attachment => Attachment::fromStorageDisk('public', $photo->path)
                ->as($childName.'-'.($index + 1).'.'.strtolower(pathinfo($photo->path, PATHINFO_EXTENSION) ?: 'jpg')))
            ->all();
    }

    public function failed(Throwable $exception): void
    {
        $this->update->update(['status' => SponsorshipUpdateStatus::Failed]);
    }
}
