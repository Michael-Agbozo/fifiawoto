<?php

namespace App\Mail;

use App\Services\GivingStatementService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A donor's annual giving statement, with the PDF attached. The PDF is rendered
 * when the queued mail is sent, so it always reflects the latest records.
 */
class GivingStatementMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public string $donorEmail,
        public string $donorName,
        public int $year,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Your {$this->year} giving statement",
            to: [$this->donorEmail],
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.giving-statement',
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $statements = app(GivingStatementService::class);

        return [
            Attachment::fromData(
                fn (): string => (string) $statements->pdf($this->donorEmail, $this->year)?->output(),
                GivingStatementService::filename($this->donorEmail, $this->year),
            )->withMime('application/pdf'),
        ];
    }
}
