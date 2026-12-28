<?php

namespace App\Mail;

use App\Models\Sponsorship;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Only ever names the child by their guardian-approved public display name.
 */
class SponsorshipPaymentFailed extends Mailable
{
    use Queueable;
    use SerializesModels;

    /** @param bool $isFinal whether automatic payments have now been switched off */
    public function __construct(public Sponsorship $sponsorship, public bool $isFinal) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "We couldn't take your monthly gift for ".$this->sponsorship->beneficiary->public_display_name,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.sponsorship-payment-failed',
            with: ['childName' => $this->sponsorship->beneficiary->public_display_name],
        );
    }
}
